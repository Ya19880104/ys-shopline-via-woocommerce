<?php
/**
 * Asynchronous SHOPLINE refund reconciliation.
 *
 * @package YangSheep\ShoplinePayment\Handlers
 */

declare(strict_types=1);

namespace YangSheep\ShoplinePayment\Handlers;

use YangSheep\ShoplinePayment\Utils\YSApiError;
use YangSheep\ShoplinePayment\Utils\YSConfirmationPolicy;
use YangSheep\ShoplinePayment\Utils\YSLogger;
use YangSheep\ShoplinePayment\Utils\YSOrderMeta;
use YangSheep\ShoplinePayment\Utils\YSRefundStatus;
use YangSheep\ShoplinePayment\Utils\YSTradeStatus;

defined( 'ABSPATH' ) || exit;

final class YSRefundReconciliation {

    public const SCHEDULE_HOOK = 'ys_shopline_reconcile_refund';

    private const SCHEDULE_GROUP = 'ys-shopline-refund-reconciliation';

    /** @var int[] Cumulative delays from the attempt start. */
    /**
     * 退款查詢節奏（累計秒）：30s／1m／3m／5m／10m／1h／6h。
     *
     * 前段密集（30s–5m）讓絕大多數退款在商家還停留在後台時就收斂——沙盒實測中租約 5 秒完成，
     * 但通路耗時依 SHOPLINE 官方說明而異，故不以單次量測值當上限；
     * 末點 6h 與付款端卡類觀察窗一致，給足收斂空間後仍不明才進人工審核，
     * 避免過早把「還在處理」誤判成需要人工。
     */
    private const SCHEDULE_DELAYS = array( 30, 60, 180, 300, 600, 3600, 21600 );

    /** @var array<int, array<string, mixed>> */
    private static array $request_snapshots = array();

    /** @var array<int, float> 退款前的可退餘額，每張訂單一個。 */
    private static array $balances = array();

    /** @var array<int, object> Woo's temporary refunds. */
    private static array $request_refunds = array();

    /** @var array<string, mixed>|null */
    private static ?array $local_creation_context = null;

    /** @var string 這個程序還握著的訂單鎖。 */
    private static string $held_lock = '';

    public static function init(): void {
        add_action( 'woocommerce_before_order_refund_object_save', array( self::class, 'remember_balance' ) );
        add_action( 'woocommerce_create_refund', array( self::class, 'capture_refund_request' ), 10, 2 );
        add_filter( 'woocommerce_can_restock_refunded_items', array( self::class, 'prevent_second_restock' ), PHP_INT_MAX, 3 );
        // wc_create_refund() 的最後一個掛鉤，而且排在最後執行：走到這裡，WooCommerce 才真的留下退款紀錄。
        add_action( 'woocommerce_order_refunded', array( self::class, 'confirm_local_refund' ), PHP_INT_MAX, 2 );
        add_action( 'shutdown', array( self::class, 'release_held_lock' ) );
        add_action( self::SCHEDULE_HOOK, array( self::class, 'reconcile' ), 10, 3 );
    }

    /**
     * 記下退款前的可退餘額。
     *
     * WooCommerce 計算稅額時就先存了暫存退款，走到 woocommerce_create_refund 時，餘額多半已經扣掉這一筆。
     *
     * @param object $refund 即將存檔的退款。
     */
    public static function remember_balance( $refund ): void {
        $order = $refund->get_id() ? null : wc_get_order( $refund->get_parent_id() );
        if ( $order instanceof \WC_Order ) {
            self::$balances[ $order->get_id() ] = (float) $order->get_remaining_refund_amount();
        }
    }

    /**
     * Capture the arguments of a WooCommerce refund that goes through the gateway.
     *
     * @param object $refund Temporary WC_Order_Refund object.
     * @param array  $args   wc_create_refund() arguments.
     */
    public static function capture_refund_request( $refund, array $args ): void {
        $order_id = absint( $args['order_id'] ?? 0 );
        if ( empty( $args['refund_payment'] ) ) {
            $context   = self::$local_creation_context;
            $reference = is_array( $context ) && $order_id === (int) ( $context['order_id'] ?? 0 )
                ? (string) $context['reference']
                : self::missing_record_reference( $order_id, (float) ( $args['amount'] ?? 0 ) );
            if ( '' !== $reference && is_object( $refund ) && method_exists( $refund, 'update_meta_data' ) ) {
                $refund->update_meta_data( YSOrderMeta::REFUND_REFERENCE, $reference );
            }
            return;
        }

        if ( $order_id <= 0 ) {
            return;
        }

        $snapshot = self::normalize_snapshot( $args );
        $order    = wc_get_order( $order_id );
        if ( $order instanceof \WC_Order && method_exists( $order, 'get_remaining_refund_amount' ) ) {
            $snapshot['refundable_before_request'] = self::$balances[ $order_id ] ?? (float) $order->get_remaining_refund_amount();
        }
        unset( self::$balances[ $order_id ] );

        self::$request_snapshots[ $order_id ] = $snapshot;
        if ( is_object( $refund ) && method_exists( $refund, 'update_meta_data' ) ) {
            self::$request_refunds[ $order_id ] = $refund;
        }
    }

    /**
     * Process one merchant-initiated refund while Woo's temporary refund exists.
     *
     * The order lock is kept after this returns: Woo still has to finish (or remove) its record,
     * and a webhook or job must not take that unfinished record for the final one.
     *
     * @param \WC_Order $order           Parent order.
     * @param float     $amount          Refund amount in major units.
     * @param string    $reason          Merchant reason.
     * @param object    $api             SHOPLINE API facade.
     * @param string    $gateway_id      WooCommerce gateway ID.
     * @param string    $shopline_method SHOPLINE payment method.
     * @return bool|\WP_Error
     */
    public static function process( \WC_Order $order, float $amount, string $reason, $api, string $gateway_id, string $shopline_method ) {
        self::release_held_lock();
        return self::with_lock(
            $order->get_id(),
            static function () use ( $order, $amount, $reason, $api, $gateway_id, $shopline_method ) {
                return self::process_locked( $order, $amount, $reason, $api, $gateway_id, $shopline_method );
            },
            true
        );
    }

    /**
     * WooCommerce 走完整個退款流程、紀錄確定留下，才清掉這筆退款的記號。
     *
     * SHOPLINE 退款成功之後，WooCommerce 還要處理庫存、訂單狀態與其他外掛的掛鉤，任何一個丟出例外
     * 都會刪掉退款紀錄。記號太早清掉，店家再按一次退款，錢就會真的再退一次。
     *
     * @param int $order_id  訂單 ID。
     * @param int $refund_id WooCommerce 退款 ID。
     */
    public static function confirm_local_refund( $order_id, $refund_id = 0 ): void {
        if ( null !== self::$local_creation_context ) {
            return; // create_local_refund() 會自己收尾。
        }

        try {
            $order   = wc_get_order( $order_id );
            $attempt = $order instanceof \WC_Order ? self::refunded_attempt( $order ) : null;
            $refund  = null !== $attempt ? self::find_local_refund( $order, (string) $attempt['refund_reference'] ) : null;
            if ( null === $refund || (int) $refund_id !== (int) $refund->get_id() ) {
                return;
            }

            self::append_history( $order, $attempt, 'local_refund_created', 'woocommerce_order_refunded', (int) $refund_id );
            $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
            $order->delete_meta_data( YSOrderMeta::REFUND_REVIEW );
            $order->save();
            self::release_held_lock();
        } catch ( \Throwable $error ) {
            // 從這裡丟出去，WooCommerce 會刪掉紀錄；記號還在，交給排程收尾。
            YSLogger::error(
                'Could not finish a recorded SHOPLINE refund',
                array( 'order_id' => (int) $order_id, 'refund_id' => (int) $refund_id, 'error' => $error->getMessage() )
            );
        }
    }

    /**
     * 補回退款紀錄時，前一次已經加回去的庫存不再加一次。
     *
     * @param bool  $allowed    是否加回庫存。
     * @param mixed $order      訂單。
     * @param mixed $line_items 這次退款的品項。
     * @return bool
     */
    public static function prevent_second_restock( $allowed, $order = null, $line_items = array() ) {
        $order   = $allowed && $order instanceof \WC_Order ? wc_get_order( $order->get_id() ) : null;
        $attempt = $order instanceof \WC_Order ? self::refunded_attempt( $order ) : null;
        if ( null === $attempt
            || ! isset( $attempt['restocked_before'] )
            || self::normalize_snapshot( array( 'line_items' => $line_items ) )['line_items'] !== ( $attempt['snapshot']['line_items'] ?? null ) ) {
            return $allowed;
        }
        return $attempt['restocked_before'] === self::restocked_quantities( $order, $attempt ) ? $allowed : false;
    }

    public static function reconcile( int $order_id, string $reference, int $stage ): void {
        $result = self::with_lock(
            $order_id,
            static function () use ( $order_id, $reference, $stage ): void {
                $order = self::read_locked_order( $order_id );
                if ( ! $order instanceof \WC_Order ) {
                    return;
                }

                $attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
                if ( ! is_array( $attempt )
                    || $reference !== (string) ( $attempt['refund_reference'] ?? '' )
                    || $stage !== (int) ( $attempt['stage'] ?? -1 ) ) {
                    return;
                }

                if ( YSRefundStatus::is_succeeded( (string) ( $attempt['last_status'] ?? '' ) ) ) {
                    self::create_local_refund( $order, $attempt, 'scheduled_retry' );
                    return;
                }
                self::drop_unfinished_refund( $order, $attempt );

                $refund_order_id = (string) ( $attempt['refund_order_id'] ?? '' );
                if ( '' === $refund_order_id && ! array_key_exists( $stage, self::SCHEDULE_DELAYS ) ) {
                    return; // 已轉人工：店家可能正在 SHOPLINE 後台自己退款，不再自動送出，只等通知。
                }

                $api = \YSShoplinePayment::get_api();
                if ( ! $api ) {
                    self::advance_or_review( $order, $attempt, 'api_unavailable' );
                    return;
                }

                $response = '' !== $refund_order_id
                    ? $api->query_refund( $refund_order_id )
                    : $api->create_refund( self::request_from_attempt( $attempt ), (string) $attempt['idempotent_key'] );

                if ( is_wp_error( $response ) ) {
                    if ( '' === $refund_order_id && YSApiError::is_refund_refused( $response ) ) {
                        self::review_refused_repeat( $order, $attempt, $response );
                        return;
                    }
                    $attempt['last_status'] = 'UNKNOWN';
                    self::advance_or_review( $order, $attempt, 'query_unknown' );
                    return;
                }

                if ( ! is_array( $response ) ) {
                    $attempt['last_status'] = 'UNKNOWN';
                    self::advance_or_review( $order, $attempt, 'query_unknown' );
                    return;
                }

                if ( ! self::response_matches_attempt( $attempt, $response ) ) {
                    self::mark_remote_envelope_mismatch( $order, $attempt, $response, 'scheduled_query' );
                    return;
                }

                $attempt = self::merge_response( $attempt, $response );
                $family  = YSRefundStatus::family( (string) $attempt['last_status'] );

                if ( YSRefundStatus::FAMILY_SUCCEEDED === $family ) {
                    self::persist_attempt( $order, $attempt );
                    self::create_local_refund( $order, $attempt, 'scheduled_query' );
                    return;
                }
                if ( YSRefundStatus::FAMILY_FAILED === $family ) {
                    self::complete_failed_attempt( $order, $attempt, $response, 'scheduled_query' );
                    return;
                }

                self::advance_or_review( $order, $attempt, 'still_in_flight' );
            }
        );

        if ( is_wp_error( $result ) && 'ys_shopline_refund_locked' === $result->get_error_code() ) {
            $order = wc_get_order( $order_id );
            if ( ! $order instanceof \WC_Order ) {
                return;
            }

            $attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
            if ( is_array( $attempt )
                && $reference === (string) ( $attempt['refund_reference'] ?? '' )
                && $stage === (int) ( $attempt['stage'] ?? -1 ) ) {
                self::schedule_next( $order, $attempt, true, 15 );
            }
        }
    }

    /**
     * Converge one signed refund webhook only when its complete envelope matches
     * the active order-scoped attempt.
     *
     * @throws \RuntimeException 拿不到鎖時。通知端點會回錯誤，SHOPLINE 才會再送一次；
     *                           送出時沒收到回應的退款，編號只有通知裡有，不能漏掉。
     */
    public static function handle_webhook( \WC_Order $candidate, array $payload, string $event_type ): bool {
        $result = self::with_lock(
            $candidate->get_id(),
            static function () use ( $candidate, $payload, $event_type ): bool {
                $order = self::read_locked_order( $candidate->get_id() );
                if ( ! $order instanceof \WC_Order ) {
                    return false;
                }

                $attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
                if ( ! is_array( $attempt ) || ! self::webhook_matches_attempt( $attempt, $payload ) ) {
                    YSLogger::warning(
                        'Refund webhook rejected: envelope does not match active attempt',
                        array(
                            'order_id'           => $order->get_id(),
                            'refund_order_id'    => (string) ( $payload['refundOrderId'] ?? '' ),
                            'reference_order_id' => (string) ( $payload['referenceOrderId'] ?? '' ),
                        )
                    );
                    return false;
                }

                $status = strtoupper( (string) ( $payload['status'] ?? '' ) );
                $is_success_event = in_array( $event_type, array( 'trade.refund.succeeded', 'refund.succeeded', 'refund.success' ), true );
                $is_failed_event  = in_array( $event_type, array( 'trade.refund.failed', 'refund.failed' ), true );

                if ( $is_success_event && ! YSRefundStatus::is_succeeded( $status ) ) {
                    return false;
                }
                if ( $is_failed_event && ! YSRefundStatus::is_failed( $status ) ) {
                    return false;
                }
                if ( ! $is_success_event && ! $is_failed_event ) {
                    return false;
                }

                self::drop_unfinished_refund( $order, $attempt );
                $attempt = self::merge_response( $attempt, $payload );
                if ( $is_success_event ) {
                    self::persist_attempt( $order, $attempt );
                    self::create_local_refund( $order, $attempt, 'webhook' );
                    return true;
                }

                self::complete_failed_attempt( $order, $attempt, $payload, 'webhook' );
                return true;
            }
        );

        if ( is_wp_error( $result ) ) {
            throw new \RuntimeException( $result->get_error_message() );
        }
        return $result;
    }

    /** @return bool|\WP_Error */
    private static function process_locked( \WC_Order $order, float $amount, string $reason, $api, string $gateway_id, string $shopline_method ) {
        $order_id = $order->get_id();
        $snapshot = self::$request_snapshots[ $order_id ] ?? null;
        $temporary_refund = self::$request_refunds[ $order_id ] ?? null;
        unset( self::$request_snapshots[ $order_id ] );
        unset( self::$request_refunds[ $order_id ] );

        if ( ! is_array( $snapshot ) ) {
            return new \WP_Error(
                'ys_shopline_refund_snapshot_missing',
                __( '無法取得完整退款資料，SHOPLINE 尚未送出退款。請重新整理後再試。', 'ys-shopline-via-woocommerce' )
            );
        }

        $currency = strtoupper( (string) $order->get_currency() );
        $minor     = \YSShoplinePayment::get_formatted_amount( $amount, $currency );

        $snapshot_minor = \YSShoplinePayment::get_formatted_amount( (float) ( $snapshot['amount'] ?? 0 ), $currency );
        if ( (int) $snapshot_minor !== (int) $minor ) {
            return new \WP_Error(
                'ys_shopline_refund_snapshot_mismatch',
                __( '退款金額與 WooCommerce 暫存退款資料不一致，SHOPLINE 尚未送出退款。請重新整理後再試。', 'ys-shopline-via-woocommerce' )
            );
        }

        // 等鎖的時候，排程或另一個人可能剛完成一筆退款；店家是看著舊的餘額按的，照送就會多退一次。
        self::forget_cached_orders();
        $order->read_meta_data( true );
        $others = isset( $snapshot['refundable_before_request'] )
            ? \YSShoplinePayment::get_formatted_amount( (float) $snapshot['refundable_before_request'], $currency )
                - \YSShoplinePayment::get_formatted_amount( (float) $order->get_remaining_refund_amount(), $currency )
                - $minor
            : 0;
        if ( $others > 1 ) { // 1 是小數進位的誤差。
            return new \WP_Error(
                'ys_shopline_refund_balance_changed',
                __( '這張訂單剛剛登記了另一筆退款，可退金額已經改變，所以這次沒有送出退款。請重新整理訂單，確認後再操作。', 'ys-shopline-via-woocommerce' )
            );
        }

        if ( 'ys_shopline_bnpl' === $gateway_id ) {
            $refundable_before_request = isset( $snapshot['refundable_before_request'] )
                ? (float) $snapshot['refundable_before_request']
                : $amount;
            $refundable_minor = \YSShoplinePayment::get_formatted_amount( $refundable_before_request, $currency );
            if ( (int) $minor < (int) $refundable_minor ) {
                return new \WP_Error(
                    'ys_shopline_chailease_partial_refund',
                    __( '中租 zingala 銀角零卡不支援部分退款，請改用全額退款。', 'ys-shopline-via-woocommerce' )
                );
            }
        }

        $refunded = self::refunded_attempt( $order );
        $recorded = null !== $refunded ? self::find_local_refund( $order, (string) $refunded['refund_reference'] ) : null;
        if ( null !== $recorded ) {
            // 上一筆的紀錄其實有留下（別的外掛當掉，WooCommerce 沒走到最後）：先收尾，再處理這一筆。
            self::finish_local_success( $order, $refunded, $recorded, 'next_refund_adopted' );
            $refunded = null;
        }

        $existing = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        if ( is_array( $existing ) && ! empty( $existing['refund_reference'] ) ) {
            if ( ! self::attempt_matches_request( $existing, (int) $minor, $currency, $gateway_id, $snapshot ) ) {
                self::schedule_next( $order, $existing );
                if ( null !== $refunded ) {
                    return new \WP_Error(
                        'ys_shopline_refund_record_missing',
                        sprintf(
                            /* translators: 1: refunded amount, 2: currency */
                            __( 'SHOPLINE 已經退了一筆 %1$s %2$s，但 WooCommerce 還沒有這筆退款的紀錄，所以這次沒有送出退款。系統會自動補回紀錄，請一分鐘後重新整理訂單再操作；若仍沒有，請在「訂單付款資訊」按「立即補回退款紀錄」。', 'ys-shopline-via-woocommerce' ),
                            (string) ( $refunded['snapshot']['amount'] ?? '' ),
                            (string) $refunded['currency']
                        )
                    );
                }
                return new \WP_Error(
                    'ys_shopline_refund_in_progress',
                    __( '此訂單已有另一筆 SHOPLINE 退款正在確認中，請勿重複操作。', 'ys-shopline-via-woocommerce' )
                );
            }

            if ( ! self::tag_temporary_refund( $temporary_refund, (string) $existing['refund_reference'] ) ) {
                return new \WP_Error(
                    'ys_shopline_refund_tag_failed',
                    __( '無法標記 WooCommerce 暫存退款，SHOPLINE 尚未再次查詢。請重新整理後再試。', 'ys-shopline-via-woocommerce' )
                );
            }

            if ( null !== $refunded ) {
                return self::await_local_refund(
                    $order,
                    $refunded,
                    sprintf(
                        /* translators: %s: SHOPLINE refund ID */
                        __( '這筆退款 SHOPLINE 先前已經退出，這次只補回 WooCommerce 的退款紀錄，沒有再送一次。退款編號：%s', 'ys-shopline-via-woocommerce' ),
                        (string) $refunded['refund_order_id']
                    )
                );
            }

            return self::resume_existing_attempt( $order, $existing, $api );
        }

        $trade_order_id = (string) $order->get_meta( YSOrderMeta::TRADE_ORDER_ID );
        if ( '' === $trade_order_id ) {
            return new \WP_Error( 'no_trade_id', __( 'Trade order ID not found.', 'ys-shopline-via-woocommerce' ) );
        }

        // 尚未結算的交易不得退款。SHOPLINE 官方界線是「於請款後方可進行退款」；
        // 對未收款交易發退款，遠端只回通用的 `1008 Status error`（實測 order#11740），
        // 商家看不出原因。此處在呼叫 API 前擋下並說明，避免把無效請求送出去。
        //
        // 判定採「本地已知的付款證據」而非樂觀放行：付款狀態屬已收款家族，
        // 或訂單已有 date_paid（WooCommerce 實收）。兩者皆無 → 視為尚未結算。
        $remote_paid = YSTradeStatus::is_paid( strtoupper( trim( (string) $order->get_meta( YSOrderMeta::PAYMENT_STATUS ) ) ) );
        $locally_paid = method_exists( $order, 'get_date_paid' ) && $order->get_date_paid();
        if ( ! $remote_paid && ! $locally_paid ) {
            return new \WP_Error(
                'ys_shopline_refund_not_settled',
                __( '此訂單的 SHOPLINE 付款尚未完成結算，暫時無法退款。請待付款確認完成後再操作；若付款最終失敗，訂單會自動回到等待付款，不需退款。', 'ys-shopline-via-woocommerce' )
            );
        }

        $counter   = absint( $order->get_meta( YSOrderMeta::REFUND_ATTEMPT ) ) + 1;
        $reference = sprintf( '%d_refund_%d', $order_id, $counter );
        if ( strlen( $reference ) > 32 ) {
            $reference = substr( 'r' . hash( 'sha256', $reference ), 0, 32 );
        }
        $idempotent_key = substr( 'refund_' . hash( 'sha256', $reference ), 0, 32 );

        $attempt = array(
            'refund_reference' => $reference,
            'idempotent_key'    => $idempotent_key,
            'refund_order_id'   => '',
            'trade_order_id'    => $trade_order_id,
            'amount'            => (int) $minor,
            'currency'          => $currency,
            'gateway'           => $gateway_id,
            'shopline_method'   => $shopline_method,
            'snapshot'          => $snapshot,
            'stage'             => 0,
            'started_at'        => time(),
            'last_status'       => 'CREATING',
        );

        $order->update_meta_data( YSOrderMeta::REFUND_ATTEMPT, $counter );
        $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
        $order->save();

        if ( ! self::tag_temporary_refund( $temporary_refund, $reference ) ) {
            $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
            $order->save();
            return new \WP_Error(
                'ys_shopline_refund_tag_failed',
                __( '無法標記 WooCommerce 暫存退款，SHOPLINE 尚未送出退款。請重新整理後再試。', 'ys-shopline-via-woocommerce' )
            );
        }

        // 先排好查詢再送出：送出途中 PHP 若被主機強制中斷，還有排程會收尾。
        self::plan_ahead( $order, $attempt );
        $request = self::request_from_attempt( $attempt );
        $response = $api->create_refund( $request, $idempotent_key );

        if ( is_wp_error( $response ) ) {
            if ( YSApiError::is_refund_refused( $response ) ) {
                return self::reject_create_error( $order, $attempt, $response );
            }
            $attempt['last_status'] = 'UNKNOWN';
            self::persist_attempt( $order, $attempt );
            self::schedule_next( $order, $attempt );
            self::add_pending_note_once( $order, $attempt );
            return self::pending_error();
        }

        if ( ! is_array( $response ) || ! self::response_matches_attempt( $attempt, $response ) ) {
            return self::mark_remote_envelope_mismatch( $order, $attempt, is_array( $response ) ? $response : array(), 'create' );
        }

        $attempt = self::merge_response( $attempt, $response );
        self::persist_attempt( $order, $attempt );

        $family = YSRefundStatus::family( (string) $attempt['last_status'] );
        if ( YSRefundStatus::FAMILY_SUCCEEDED === $family ) {
            return self::complete_current_request( $order, $attempt, $response );
        }
        if ( YSRefundStatus::FAMILY_FAILED === $family ) {
            return self::fail_current_request( $order, $attempt, $response );
        }

        if ( '' !== (string) $attempt['refund_order_id'] ) {
            // 單次立即查詢：沿用本來就要發出的一次 API 往返，**不得 sleep、不得阻塞 admin request**。
            //
            // 早期設計曾提「立即／2s／5s 短輪詢」，已否決：沙盒量到的 5 秒是單次量測值而非 SLA，
            // 用它決定同步等待長度等於拿不可靠的數字換體驗；且排程／webhook 收斂路徑無論如何都
            // 必須存在並自身正確，阻塞輪詢對正確性零貢獻，只會綁住 PHP-FPM worker 並多養一條
            // 會漂移的路徑。**收斂的正確性只由排程／webhook 保證。**
            $query = $api->query_refund( (string) $attempt['refund_order_id'] );

            if ( is_wp_error( $query ) ) {
                $attempt['last_status'] = 'UNKNOWN';
                self::persist_attempt( $order, $attempt );
            } elseif ( ! is_array( $query ) || ! self::response_matches_attempt( $attempt, $query ) ) {
                return self::mark_remote_envelope_mismatch( $order, $attempt, is_array( $query ) ? $query : array(), 'immediate_query' );
            } else {
                $attempt = self::merge_response( $attempt, $query );
                self::persist_attempt( $order, $attempt );
                $family = YSRefundStatus::family( (string) $attempt['last_status'] );
                if ( YSRefundStatus::FAMILY_SUCCEEDED === $family ) {
                    return self::complete_current_request( $order, $attempt, $query );
                }
                if ( YSRefundStatus::FAMILY_FAILED === $family ) {
                    return self::fail_current_request( $order, $attempt, $query );
                }
            }
        }

        self::schedule_next( $order, $attempt );
        self::add_pending_note_once( $order, $attempt );
        return self::pending_error();
    }

    /** @return array<string, mixed> */
    private static function normalize_snapshot( array $args ): array {
        $line_items = array();
        foreach ( is_array( $args['line_items'] ?? null ) ? $args['line_items'] : array() as $item_id => $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $line_items[ $item_id ] = array(
                'qty'          => $item['qty'] ?? 0,
                'refund_total' => $item['refund_total'] ?? 0,
                'refund_tax'   => is_array( $item['refund_tax'] ?? null ) ? $item['refund_tax'] : array(),
            );
        }

        return array(
            'amount'        => (float) ( $args['amount'] ?? 0 ),
            'reason'        => (string) ( $args['reason'] ?? '' ),
            'line_items'    => $line_items,
            'restock_items' => ! empty( $args['restock_items'] ),
        );
    }

    private static function tag_temporary_refund( $refund, string $reference ): bool {
        if ( ! is_object( $refund ) || ! method_exists( $refund, 'update_meta_data' ) ) {
            return true;
        }

        $refund->update_meta_data( YSOrderMeta::REFUND_REFERENCE, $reference );
        if ( method_exists( $refund, 'save' ) && false === $refund->save() ) {
            return false;
        }
        return true;
    }

    /** @return array<string, mixed> */
    private static function request_from_attempt( array $attempt ): array {
        $request = array(
            'tradeOrderId'     => (string) $attempt['trade_order_id'],
            'referenceOrderId' => (string) $attempt['refund_reference'],
            'amount'           => array(
                'value'    => (int) $attempt['amount'],
                'currency' => (string) $attempt['currency'],
            ),
        );
        $reason = (string) ( $attempt['snapshot']['reason'] ?? '' );
        if ( '' !== $reason ) {
            $request['reason'] = $reason;
        }
        return $request;
    }

    private static function attempt_matches_request( array $attempt, int $amount, string $currency, string $gateway_id, array $snapshot ): bool {
        return $amount === (int) ( $attempt['amount'] ?? -1 )
            && strtoupper( $currency ) === strtoupper( (string) ( $attempt['currency'] ?? '' ) )
            && $gateway_id === (string) ( $attempt['gateway'] ?? '' )
            && $snapshot === ( $attempt['snapshot'] ?? null );
    }

    private static function webhook_matches_attempt( array $attempt, array $payload ): bool {
        $amount   = isset( $payload['amount'] ) && is_array( $payload['amount'] ) ? $payload['amount'] : array();
        $expected = (string) ( $attempt['refund_order_id'] ?? '' );
        $received = (string) ( $payload['refundOrderId'] ?? '' );

        // 送出時沒收到回應，就還不知道 SHOPLINE 的退款編號：這時由下面的參考編號、交易與金額認出它。
        return '' !== $received
            && ( '' === $expected || $expected === $received )
            && (string) $attempt['refund_reference'] === (string) ( $payload['referenceOrderId'] ?? '' )
            && (string) $attempt['trade_order_id'] === (string) ( $payload['tradeOrderId'] ?? '' )
            && (int) $attempt['amount'] === (int) ( $amount['value'] ?? -1 )
            && strtoupper( (string) $attempt['currency'] ) === strtoupper( (string) ( $amount['currency'] ?? '' ) );
    }

    private static function response_matches_attempt( array $attempt, array $response ): bool {
        $body   = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
        $amount = isset( $body['amount'] ) && is_array( $body['amount'] ) ? $body['amount'] : array();
        $refund_order_id = (string) ( $body['refundOrderId'] ?? '' );
        $expected_refund_order_id = (string) ( $attempt['refund_order_id'] ?? '' );

        return '' !== $refund_order_id
            && ( '' === $expected_refund_order_id || $expected_refund_order_id === $refund_order_id )
            && (string) $attempt['refund_reference'] === (string) ( $body['referenceOrderId'] ?? '' )
            && (string) $attempt['trade_order_id'] === (string) ( $body['tradeOrderId'] ?? '' )
            && (int) $attempt['amount'] === (int) ( $amount['value'] ?? -1 )
            && strtoupper( (string) $attempt['currency'] ) === strtoupper( (string) ( $amount['currency'] ?? '' ) );
    }

    private static function mark_remote_envelope_mismatch( \WC_Order $order, array $attempt, array $response, string $source ): \WP_Error {
        $body = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
        $attempt['last_status'] = 'UNKNOWN';
        $attempt['local_state'] = 'manual_review';
        $attempt['observed_refund_order_id'] = (string) ( $body['refundOrderId'] ?? '' );
        $already_recorded = self::has_review( $order, $attempt, 'remote_envelope_mismatch' );
        $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
        $order->update_meta_data(
            YSOrderMeta::REFUND_REVIEW,
            array(
                'type'                        => 'remote_envelope_mismatch',
                'reference'                   => (string) $attempt['refund_reference'],
                'expected_refund_order_id'    => (string) ( $attempt['refund_order_id'] ?? '' ),
                'observed_refund_order_id'    => (string) ( $body['refundOrderId'] ?? '' ),
                'observed_reference_order_id' => (string) ( $body['referenceOrderId'] ?? '' ),
                'source'                      => $source,
                'ts'                          => time(),
            )
        );
        if ( ! $already_recorded ) {
            $order->add_order_note(
                __( '🔴 SHOPLINE 退款回應與本次訂單退款資料不符（退款編號／參考編號／交易／金額／幣別至少一項不一致）。WooCommerce 未建立退款，請至 SHOPLINE 後台人工核對。', 'ys-shopline-via-woocommerce' )
            );
        }
        $order->save();

        return new \WP_Error(
            'ys_shopline_refund_response_mismatch',
            __( 'SHOPLINE 退款回應資料不一致，系統已停止自動處理。請查看訂單備註並人工核對。', 'ys-shopline-via-woocommerce' )
        );
    }

    /** @return bool|\WP_Error */
    private static function resume_existing_attempt( \WC_Order $order, array $attempt, $api ) {
        $refund_order_id = (string) ( $attempt['refund_order_id'] ?? '' );

        if ( '' === $refund_order_id && ! array_key_exists( (int) ( $attempt['stage'] ?? 0 ), self::SCHEDULE_DELAYS ) ) {
            return self::review_error();
        }
        if ( '' === $refund_order_id ) {
            $response = $api->create_refund(
                self::request_from_attempt( $attempt ),
                (string) $attempt['idempotent_key']
            );
        } else {
            $response = $api->query_refund( $refund_order_id );
        }

        if ( is_wp_error( $response ) ) {
            if ( '' === $refund_order_id && YSApiError::is_refund_refused( $response ) ) {
                return self::review_refused_repeat( $order, $attempt, $response );
            }
            $attempt['last_status'] = 'UNKNOWN';
            self::persist_attempt( $order, $attempt );
            self::schedule_next( $order, $attempt );
            return self::pending_error();
        }
        if ( ! is_array( $response ) ) {
            $attempt['last_status'] = 'UNKNOWN';
            self::persist_attempt( $order, $attempt );
            self::schedule_next( $order, $attempt );
            return self::pending_error();
        }

        if ( ! self::response_matches_attempt( $attempt, $response ) ) {
            return self::mark_remote_envelope_mismatch( $order, $attempt, $response, 'merchant_retry' );
        }

        $attempt = self::merge_response( $attempt, $response );
        self::persist_attempt( $order, $attempt );
        $family = YSRefundStatus::family( (string) $attempt['last_status'] );

        if ( YSRefundStatus::FAMILY_SUCCEEDED === $family ) {
            return self::complete_current_request( $order, $attempt, $response );
        }
        if ( YSRefundStatus::FAMILY_FAILED === $family ) {
            return self::fail_current_request( $order, $attempt, $response );
        }

        self::schedule_next( $order, $attempt );
        self::add_pending_note_once( $order, $attempt );
        return self::pending_error();
    }

    /** @return array<string, mixed> */
    private static function merge_response( array $attempt, array $response ): array {
        $body = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
        if ( ! empty( $body['refundOrderId'] ) ) {
            $attempt['refund_order_id'] = (string) $body['refundOrderId'];
        }
        $attempt['last_status'] = strtoupper( (string) ( $body['status'] ?? '' ) );
        return $attempt;
    }

    private static function persist_attempt( \WC_Order $order, array $attempt ): void {
        $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
        $order->save();
    }

    /** @return true */
    private static function complete_current_request( \WC_Order $order, array $attempt, array $response ): bool {
        $order->update_meta_data( YSOrderMeta::REFUND_DETAIL, $response );
        self::append_history( $order, $attempt, 'remote_refund_succeeded', 'current_request', 0 );
        return self::await_local_refund(
            $order,
            $attempt,
            sprintf(
                __( 'SHOPLINE 退款已確認完成。退款編號：%s', 'ys-shopline-via-woocommerce' ),
                (string) $attempt['refund_order_id']
            )
        );
    }

    /**
     * SHOPLINE 已經退款，等 WooCommerce 存好紀錄：記號留到 confirm_local_refund() 才清掉。
     *
     * 紀錄若沒有留下，排程會補回；店家先按了同一筆退款，也只補紀錄，不會再送錢出去。
     *
     * @return true
     */
    private static function await_local_refund( \WC_Order $order, array $attempt, string $note ): bool {
        unset( $attempt['local_state'] );
        $attempt['stage']              = 0;
        $attempt['started_at']         = time();
        $attempt['restocked_before'] ??= self::restocked_quantities( $order, $attempt );
        self::persist_attempt( $order, $attempt );

        self::plan_ahead( $order, $attempt );

        // 備註放最後：別的外掛在備註掛鉤出錯時，記號與排程都已經存好。
        $order->add_order_note( $note );
        return true;
    }

    /** SHOPLINE 已經退款、但還沒確認 WooCommerce 留下紀錄的那一筆退款。 */
    private static function refunded_attempt( \WC_Order $order ): ?array {
        $attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        return is_array( $attempt )
            && ! empty( $attempt['refund_reference'] )
            && YSRefundStatus::is_succeeded( (string) ( $attempt['last_status'] ?? '' ) ) ? $attempt : null;
    }

    /** 店家用「手動退款」補登的如果就是缺紀錄的那一筆，回傳它的參考編號，排程才不會再補一筆。 */
    private static function missing_record_reference( int $order_id, float $amount ): string {
        $order   = $order_id > 0 ? wc_get_order( $order_id ) : null;
        $attempt = $order instanceof \WC_Order ? self::refunded_attempt( $order ) : null;
        if ( null === $attempt
            || (int) $attempt['amount'] !== (int) \YSShoplinePayment::get_formatted_amount( $amount, (string) $attempt['currency'] )
            || null !== self::find_local_refund( $order, (string) $attempt['refund_reference'] ) ) {
            return '';
        }
        return (string) $attempt['refund_reference'];
    }

    /** @return array<int, int> 這筆退款的品項，WooCommerce 到現在已經加回多少庫存。 */
    private static function restocked_quantities( \WC_Order $order, array $attempt ): array {
        $quantities = array();
        foreach ( array_intersect_key( $order->get_items(), (array) ( $attempt['snapshot']['line_items'] ?? array() ) ) as $item_id => $item ) {
            $quantities[ $item_id ] = (int) $item->get_meta( '_restock_refunded_items' );
        }
        return $quantities;
    }

    /** @return \WP_Error */
    private static function fail_current_request( \WC_Order $order, array $attempt, array $response ): \WP_Error {
        $order->update_meta_data( YSOrderMeta::REFUND_DETAIL, $response );
        self::append_history( $order, $attempt, 'remote_refund_failed', 'current_request', 0 );
        $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        $order->delete_meta_data( YSOrderMeta::REFUND_REVIEW );
        $order->add_order_note( __( 'SHOPLINE 退款未成功，WooCommerce 未建立退款。', 'ys-shopline-via-woocommerce' ) );
        $order->save();
        return new \WP_Error( 'ys_shopline_refund_failed', __( 'SHOPLINE 退款未成功，請檢查訂單備註後再試。', 'ys-shopline-via-woocommerce' ) );
    }

    private static function add_pending_note_once( \WC_Order $order, array $attempt ): void {
        if ( ! empty( $attempt['pending_note_added'] ) ) {
            return;
        }
        $attempt['pending_note_added'] = true;
        $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
        $order->add_order_note(
            sprintf(
                __( 'SHOPLINE 退款請求已送出 API，但尚未收到確認結果。退款參考編號：%s。系統會自動排程查詢（30 秒／1／3／5／10 分鐘／1／6 小時），也可在「訂單付款資訊」按「立即查詢退款結果」。確認成功後才會建立 WooCommerce 退款單並回補庫存，請勿重複操作。', 'ys-shopline-via-woocommerce' ),
                (string) $attempt['refund_reference']
            )
        );
        $order->save();
    }

    private static function pending_error(): \WP_Error {
        return new \WP_Error(
            'ys_shopline_refund_pending',
            __( '退款已送出、正在等待 SHOPLINE 確認。確認成功後系統會自動建立退款紀錄，請勿重複操作。', 'ys-shopline-via-woocommerce' )
        );
    }

    private static function schedule_next( \WC_Order $order, array $attempt, bool $force = false, int $minimum_delay = 5 ): void {
        $error = self::plan_job( $order->get_id(), $attempt, $force, $minimum_delay );
        if ( '' !== $error ) {
            self::mark_schedule_failure( $order, $attempt, $error );
        }
    }

    /** 事情還沒走完就先排好的查詢。排不進去不影響這次退款：每小時的檢查與店家再按一次退款，都還能收尾。 */
    private static function plan_ahead( \WC_Order $order, array $attempt ): void {
        $error = self::plan_job( $order->get_id(), $attempt );
        if ( '' !== $error ) {
            YSLogger::warning( 'Refund check could not be scheduled', array( 'order_id' => $order->get_id(), 'error' => $error ) );
        }
    }

    /** @return string 排不進去的原因；排好了、已經排過或不需要再排時是空字串。 */
    private static function plan_job( int $order_id, array $attempt, bool $force = false, int $minimum_delay = 5 ): string {
        $stage = (int) ( $attempt['stage'] ?? 0 );
        $delay = self::SCHEDULE_DELAYS[ $stage ] ?? null;
        if ( null === $delay ) {
            return '';
        }

        $args      = array( $order_id, (string) $attempt['refund_reference'], $stage );
        $timestamp = max( time() + max( 5, $minimum_delay ), (int) $attempt['started_at'] + $delay );
        if ( function_exists( 'as_schedule_single_action' ) ) {
            if ( ! $force
                && function_exists( 'as_has_scheduled_action' )
                && as_has_scheduled_action( self::SCHEDULE_HOOK, $args, self::SCHEDULE_GROUP ) ) {
                return '';
            }
            try {
                // 不用 Action Scheduler 的 $unique：它只比對 hook 與 group、不看參數，執行中的工作也算，
                // 會擋掉別張訂單與下一階段的排程。重複已由上面依參數檢查，reconcile() 也會核對階段。
                $action_id = as_schedule_single_action( $timestamp, self::SCHEDULE_HOOK, $args, self::SCHEDULE_GROUP );
            } catch ( \Throwable $error ) {
                return $error->getMessage();
            }
            return (int) $action_id > 0 ? '' : 'Action Scheduler did not return an action ID.';
        }

        if ( ! $force && wp_next_scheduled( self::SCHEDULE_HOOK, $args ) ) {
            return '';
        }

        $scheduled = wp_schedule_single_event( $timestamp, self::SCHEDULE_HOOK, $args, true );
        if ( is_wp_error( $scheduled ) ) {
            return $scheduled->get_error_message();
        }
        return $scheduled ? '' : 'WP-Cron did not schedule the event.';
    }

    private static function mark_schedule_failure( \WC_Order $order, array $attempt, string $message ): void {
        $already_recorded = self::has_review( $order, $attempt, 'reconcile_schedule_failed' );

        $order->update_meta_data(
            YSOrderMeta::REFUND_REVIEW,
            array(
                'type'      => 'reconcile_schedule_failed',
                'reference' => (string) $attempt['refund_reference'],
                'stage'     => (int) ( $attempt['stage'] ?? 0 ),
                'error'     => $message,
                'ts'        => time(),
            )
        );
        if ( ! $already_recorded ) {
            $order->add_order_note(
                __( '🔴 SHOPLINE 退款已送出，但自動確認排程建立失敗。WooCommerce 尚未建立退款，請至 SHOPLINE 後台核對，確認前請勿再次退款。', 'ys-shopline-via-woocommerce' )
            );
        }
        $order->save();

        YSLogger::error(
            'Failed to schedule SHOPLINE refund reconciliation',
            array(
                'order_id' => $order->get_id(),
                'reference' => (string) $attempt['refund_reference'],
                'stage' => (int) ( $attempt['stage'] ?? 0 ),
                'error' => $message,
            )
        );
    }

    private static function has_review( \WC_Order $order, array $attempt, string $type ): bool {
        $review = $order->get_meta( YSOrderMeta::REFUND_REVIEW );
        return is_array( $review )
            && $type === (string) ( $review['type'] ?? '' )
            && (string) $attempt['refund_reference'] === (string) ( $review['reference'] ?? '' );
    }

    private static function advance_or_review( \WC_Order $order, array $attempt, string $reason ): void {
        // 排程自己一定往前走一個階段；每小時同步照時間表。
        $attempt['stage'] = YSConfirmationPolicy::next_stage(
            self::SCHEDULE_DELAYS,
            (int) ( $attempt['stage'] ?? 0 ) + ( doing_action( self::SCHEDULE_HOOK ) ? 1 : 0 ),
            time() - (int) $attempt['started_at']
        );
        if ( ! array_key_exists( (int) $attempt['stage'], self::SCHEDULE_DELAYS ) ) {
            $already_recorded = self::has_review( $order, $attempt, 'remote_status_unresolved' );
            $attempt['review_reason'] = $reason;
            $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
            $order->update_meta_data(
                YSOrderMeta::REFUND_REVIEW,
                array(
                    'type'            => 'remote_status_unresolved',
                    'reference'       => (string) $attempt['refund_reference'],
                    'refund_order_id' => (string) ( $attempt['refund_order_id'] ?? '' ),
                    'last_status'     => (string) ( $attempt['last_status'] ?? 'UNKNOWN' ),
                    'ts'              => time(),
                )
            );
            $order->save();
            if ( ! $already_recorded ) { // 備註放最後：別的外掛在備註掛鉤出錯時，人工核對已經存好。
                $order->add_order_note(
                    __( '⚠️ SHOPLINE 退款結果仍無法確認；SHOPLINE 可能已退款，但 WooCommerce 尚未建立退款。請至 SHOPLINE 後台核對，確認前請勿再次退款。', 'ys-shopline-via-woocommerce' )
                );
            }
            return;
        }

        self::persist_attempt( $order, $attempt );
        self::schedule_next( $order, $attempt );
    }

    /** @return bool WooCommerce 現在有沒有這筆退款的紀錄。 */
    private static function create_local_refund( \WC_Order $order, array $attempt, string $source ): bool {
        if ( 'manual_review' === (string) ( $attempt['local_state'] ?? '' ) ) {
            return false;
        }

        $reference = (string) $attempt['refund_reference'];
        $existing_refund = self::find_local_refund( $order, $reference );
        if ( is_object( $existing_refund ) ) {
            self::finish_local_success( $order, $attempt, $existing_refund, $source . '_adopted' );
            return true;
        }

        if ( ! isset( $attempt['restocked_before'] ) ) {
            $attempt['restocked_before'] = self::restocked_quantities( $order, $attempt );
            self::persist_attempt( $order, $attempt );
        }

        $snapshot = is_array( $attempt['snapshot'] ?? null ) ? $attempt['snapshot'] : array();
        $args = array(
            'amount'         => (float) ( $snapshot['amount'] ?? 0 ),
            'reason'         => (string) ( $snapshot['reason'] ?? '' ),
            'order_id'       => $order->get_id(),
            'line_items'     => is_array( $snapshot['line_items'] ?? null ) ? $snapshot['line_items'] : array(),
            'refund_payment' => false,
            'restock_items'  => ! empty( $snapshot['restock_items'] ),
        );

        self::forget_cached_orders();
        self::$local_creation_context = array(
            'order_id'  => $order->get_id(),
            'reference' => $reference,
        );
        try {
            $refund = wc_create_refund( $args );
        } catch ( \Throwable $error ) {
            $refund = new \WP_Error( 'ys_shopline_local_refund_exception', $error->getMessage() );
        } finally {
            self::$local_creation_context = null;
        }

        if ( is_wp_error( $refund ) || ! is_object( $refund ) ) {
            $fresh_order = wc_get_order( $order->get_id() );
            if ( $fresh_order instanceof \WC_Order ) {
                $existing_refund = self::find_local_refund( $fresh_order, $reference );
                if ( is_object( $existing_refund ) ) {
                    self::finish_local_success( $fresh_order, $attempt, $existing_refund, $source . '_recovered' );
                    return true;
                }
                $order = $fresh_order;
            }
            self::mark_local_creation_failed( $order, $attempt, $refund );
            return false;
        }

        self::finish_local_success( $order, $attempt, $refund, $source );
        return true;
    }

    /** @return object|null */
    private static function find_local_refund( \WC_Order $order, string $reference ) {
        foreach ( method_exists( $order, 'get_refunds' ) ? $order->get_refunds() : array() as $refund ) {
            if ( is_object( $refund )
                && method_exists( $refund, 'get_meta' )
                && $reference === (string) $refund->get_meta( YSOrderMeta::REFUND_REFERENCE ) ) {
                return $refund;
            }
        }
        return null;
    }

    /**
     * SHOPLINE 還沒確認成功，訂單上卻有這筆退款：PHP 在退款途中被強制中斷，WooCommerce 來不及刪掉暫存紀錄。
     * 它沒有加回庫存、沒有改訂單狀態，留著會被當成正式紀錄。要先拿到鎖才能呼叫：進行中的退款還握著鎖。
     */
    private static function drop_unfinished_refund( \WC_Order $order, array $attempt ): void {
        $unfinished = YSRefundStatus::is_succeeded( (string) ( $attempt['last_status'] ?? '' ) )
            ? null
            : self::find_local_refund( $order, (string) $attempt['refund_reference'] );
        if ( null !== $unfinished ) {
            $unfinished->delete( true );
            self::forget_cached_orders();
        }
    }

    private static function finish_local_success( \WC_Order $order, array $attempt, $refund, string $source ): void {
        $refund_id = method_exists( $refund, 'get_id' ) ? (int) $refund->get_id() : 0;
        $order->update_meta_data(
            YSOrderMeta::REFUND_DETAIL,
            array(
                'refundOrderId'    => (string) ( $attempt['refund_order_id'] ?? '' ),
                'referenceOrderId' => (string) $attempt['refund_reference'],
                'tradeOrderId'     => (string) $attempt['trade_order_id'],
                'amount'           => array(
                    'value'    => (int) $attempt['amount'],
                    'currency' => (string) $attempt['currency'],
                ),
                'status'           => 'SUCCEEDED',
                'wcRefundId'       => $refund_id,
            )
        );
        self::append_history( $order, $attempt, 'local_refund_created', $source, $refund_id );
        $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        $order->delete_meta_data( YSOrderMeta::REFUND_REVIEW );
        $order->save();
        $order->add_order_note(
            sprintf(
                __( 'SHOPLINE 退款已確認完成，WooCommerce 退款 #%1$d 已建立。退款編號：%2$s', 'ys-shopline-via-woocommerce' ),
                $refund_id,
                (string) ( $attempt['refund_order_id'] ?? '' )
            )
        );
    }

    private static function mark_local_creation_failed( \WC_Order $order, array $attempt, $error ): void {
        $message = is_wp_error( $error ) ? $error->get_error_message() : 'Invalid local refund result';
        $attempt['last_status'] = 'SUCCEEDED';
        $attempt['local_state'] = 'manual_review';
        $order->update_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA, $attempt );
        $order->update_meta_data(
            YSOrderMeta::REFUND_REVIEW,
            array(
                'type'            => 'local_refund_creation_failed',
                'reference'       => (string) $attempt['refund_reference'],
                'refund_order_id' => (string) ( $attempt['refund_order_id'] ?? '' ),
                'error'           => $message,
                'ts'              => time(),
            )
        );
        $order->save();
        $order->add_order_note(
            sprintf(
                __( '🔴 SHOPLINE 已退款，但 WooCommerce 退款建立失敗：%s。請在「訂單付款資訊」按「立即補回退款紀錄」或人工補登，系統不會再次呼叫遠端退款。', 'ys-shopline-via-woocommerce' ),
                $message
            )
        );
        YSLogger::error(
            'Remote refund succeeded but local WooCommerce refund creation failed',
            array( 'order_id' => $order->get_id(), 'reference' => $attempt['refund_reference'], 'error' => $message )
        );
    }

    private static function complete_failed_attempt( \WC_Order $order, array $attempt, array $response, string $source ): void {
        $order->update_meta_data( YSOrderMeta::REFUND_DETAIL, $response );
        self::append_history( $order, $attempt, 'remote_refund_failed', $source, 0 );
        $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        $order->delete_meta_data( YSOrderMeta::REFUND_REVIEW );
        $order->add_order_note( __( 'SHOPLINE 已確認退款未成功，WooCommerce 未建立退款；您可以重新操作。', 'ys-shopline-via-woocommerce' ) );
        $order->save();
    }

    /**
     * 重送被拒，不代表先前那一次沒有成立（餘額不足、狀態不符，正可能是先前那一次已經退了）：
     * 不解除鎖定、不再自動重送，留下原因請店家核對。
     */
    private static function review_refused_repeat( \WC_Order $order, array $attempt, \WP_Error $error ): \WP_Error {
        $attempt['last_status'] = 'UNKNOWN';
        $attempt['stage']       = count( self::SCHEDULE_DELAYS );
        self::advance_or_review( $order, $attempt, 'query_unknown' );
        $order->add_order_note(
            sprintf(
                /* translators: 1: SHOPLINE error code, 2: SHOPLINE error message */
                __( '再次向 SHOPLINE 確認退款時，SHOPLINE 回覆（%1$s）：%2$s', 'ys-shopline-via-woocommerce' ),
                (string) $error->get_error_code(),
                (string) $error->get_error_message()
            )
        );
        return self::review_error();
    }

    private static function review_error(): \WP_Error {
        return new \WP_Error(
            'ys_shopline_refund_review',
            __( '這筆退款需要人工核對，核對前不會再送出退款。請先到 SHOPLINE 後台查看是否已經退款，再依訂單頁上方的紅色說明處理。', 'ys-shopline-via-woocommerce' )
        );
    }

    private static function reject_create_error( \WC_Order $order, array $attempt, \WP_Error $error ): \WP_Error {
        $order->update_meta_data(
            YSOrderMeta::REFUND_DETAIL,
            array(
                'referenceOrderId' => (string) $attempt['refund_reference'],
                'tradeOrderId'     => (string) $attempt['trade_order_id'],
                'amount'           => array(
                    'value'    => (int) $attempt['amount'],
                    'currency' => (string) $attempt['currency'],
                ),
                'status'           => 'FAILED',
                'errorCode'        => (string) $error->get_error_code(),
                'errorMessage'     => (string) $error->get_error_message(),
            )
        );
        self::append_history( $order, $attempt, 'remote_create_rejected', 'create', 0 );
        $order->delete_meta_data( YSOrderMeta::REFUND_CONFIRMATION_DATA );
        $order->delete_meta_data( YSOrderMeta::REFUND_REVIEW );
        $order->add_order_note(
            sprintf(
                __( 'SHOPLINE 退款送出失敗（%1$s）：%2$s。WooCommerce 未建立退款。', 'ys-shopline-via-woocommerce' ),
                (string) $error->get_error_code(),
                (string) $error->get_error_message()
            )
        );
        $order->save();
        return $error;
    }

    private static function append_history( \WC_Order $order, array $attempt, string $event, string $source, int $refund_id ): void {
        $history = $order->get_meta( YSOrderMeta::REFUND_HISTORY );
        $history = is_array( $history ) ? $history : array();
        $history[] = array(
            'reference'       => (string) $attempt['refund_reference'],
            'refund_order_id' => (string) ( $attempt['refund_order_id'] ?? '' ),
            'status'          => (string) ( $attempt['last_status'] ?? '' ),
            'event'           => $event,
            'source'          => $source,
            'wc_refund_id'    => $refund_id,
            'ts'              => time(),
        );
        $order->update_meta_data( YSOrderMeta::REFUND_HISTORY, $history );
    }

    /**
     * 手動重查一次退款結果（後台按鈕用）。
     *
     * 與排程 reconcile() 的差別：**在途時不推進 stage**——避免商家按一次就吃掉一個排程
     * 階段、縮短自動確認的總時窗。只有明確 SUCCEEDED／FAILED 才收斂。
     *
     * @param int $order_id 訂單 ID。
     * @return array{state:string,message:string,order_status:string}
     */
    public static function manual_recheck( int $order_id ): array {
        $result = self::with_lock(
            $order_id,
            static function () use ( $order_id ): array {
                $order = self::read_locked_order( $order_id );
                if ( ! $order instanceof \WC_Order ) {
                    return array( 'state' => 'error', 'message' => __( '找不到訂單。', 'ys-shopline-via-woocommerce' ) );
                }

                $attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
                if ( ! is_array( $attempt ) || empty( $attempt['refund_reference'] ) ) {
                    return array( 'state' => 'none', 'message' => __( '此訂單目前沒有進行中的 SHOPLINE 退款。', 'ys-shopline-via-woocommerce' ) );
                }

                // 先前已確認成功但本地補建失敗 → 直接重試補建，不再打遠端（避免重複退款）。
                if ( YSRefundStatus::is_succeeded( (string) ( $attempt['last_status'] ?? '' ) ) ) {
                    unset( $attempt['local_state'] );
                    return self::recheck_result( self::create_local_refund( $order, $attempt, 'manual_recheck' ) );
                }
                self::drop_unfinished_refund( $order, $attempt );

                $api = \YSShoplinePayment::get_api();
                if ( ! $api ) {
                    return array( 'state' => 'pending', 'message' => __( 'SHOPLINE API 目前無法使用，排程會自動再試。', 'ys-shopline-via-woocommerce' ) );
                }

                $refund_order_id = (string) ( $attempt['refund_order_id'] ?? '' );
                if ( '' === $refund_order_id ) {
                    return array( 'state' => 'pending', 'message' => __( '還沒有收到 SHOPLINE 的退款編號，系統會繼續等 SHOPLINE 通知。若一直沒有結果，請到 SHOPLINE 後台核對，確認前請勿再次退款。', 'ys-shopline-via-woocommerce' ) );
                }

                $response = $api->query_refund( $refund_order_id );
                if ( is_wp_error( $response ) || ! is_array( $response ) ) {
                    return array( 'state' => 'pending', 'message' => __( '查詢未取得明確結果，排程會持續確認。', 'ys-shopline-via-woocommerce' ) );
                }
                if ( ! self::response_matches_attempt( $attempt, $response ) ) {
                    self::mark_remote_envelope_mismatch( $order, $attempt, $response, 'manual_recheck' );
                    return array( 'state' => 'review', 'message' => __( 'SHOPLINE 回應與本次退款不符，已轉人工審核。', 'ys-shopline-via-woocommerce' ) );
                }

                $attempt = self::merge_response( $attempt, $response );
                $family  = YSRefundStatus::family( (string) $attempt['last_status'] );

                if ( YSRefundStatus::FAMILY_SUCCEEDED === $family ) {
                    self::persist_attempt( $order, $attempt );
                    return self::recheck_result( self::create_local_refund( $order, $attempt, 'manual_recheck' ) );
                }
                if ( YSRefundStatus::FAMILY_FAILED === $family ) {
                    self::complete_failed_attempt( $order, $attempt, $response, 'manual_recheck' );
                    return array( 'state' => 'failed', 'message' => __( 'SHOPLINE 回報本次退款未成功，已解除鎖定，可重新操作退款。', 'ys-shopline-via-woocommerce' ) );
                }

                // 仍在途：更新最後狀態但不推進 stage、不改動既有排程。
                self::persist_attempt( $order, $attempt );
                return array(
                    'state'   => 'pending',
                    'message' => sprintf(
                        /* translators: %s: SHOPLINE refund status */
                        __( 'SHOPLINE 仍在處理這筆退款（目前狀態：%s），排程會持續確認。', 'ys-shopline-via-woocommerce' ),
                        (string) $attempt['last_status']
                    ),
                );
            }
        );

        if ( is_wp_error( $result ) || ! is_array( $result ) ) {
            return array(
                'state'        => 'pending',
                'message'      => __( '另一個程序正在確認此退款，請稍候再試。', 'ys-shopline-via-woocommerce' ),
                'order_status' => '',
            );
        }

        $fresh                  = wc_get_order( $order_id );
        $result['order_status'] = ( $fresh instanceof \WC_Order && method_exists( $fresh, 'get_status' ) )
            ? (string) $fresh->get_status()
            : '';
        return $result;
    }

    /** @return array{state:string,message:string} */
    private static function recheck_result( bool $recorded ): array {
        return $recorded
            ? array( 'state' => 'succeeded', 'message' => __( 'SHOPLINE 已確認退款成功，已建立 WooCommerce 退款單。', 'ys-shopline-via-woocommerce' ) )
            : array( 'state' => 'review', 'message' => __( 'SHOPLINE 已確認退款成功，但 WooCommerce 退款紀錄沒有建立成功，原因請看訂單備註。', 'ys-shopline-via-woocommerce' ) );
    }

    /** 放開 process() 留著的鎖：WooCommerce 已處理完、同一個程序開始下一筆退款，或程序結束。 */
    public static function release_held_lock(): void {
        global $wpdb;

        if ( '' !== self::$held_lock && $wpdb ) {
            self::forget_cached_orders();
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::$held_lock ) );
        }
        self::$held_lock = '';
    }

    /**
     * WooCommerce 刪除退款時不清「已退總額」的快取。有持久快取（如 Redis）的網站，之後的請求會把
     * 已經刪掉的那筆算進去：全額退款補不回來，退一半會被當成全額退款。
     * orders_meta 是 WooCommerce「訂單資料儲存快取」開啟時，訂單欄位的快取。
     */
    private static function forget_cached_orders(): void {
        \WC_Cache_Helper::invalidate_cache_group( 'orders' );
        \WC_Cache_Helper::invalidate_cache_group( 'orders_meta' );
    }

    /**
     * 拿到鎖以後才讀訂單，而且不用快取：等鎖的時候，別的程序可能剛把同一筆退款收尾。
     *
     * @return \WC_Order|mixed
     */
    private static function read_locked_order( int $order_id ) {
        self::forget_cached_orders();
        $order = wc_get_order( $order_id );
        if ( $order instanceof \WC_Order ) {
            $order->read_meta_data( true );
        }
        return $order;
    }

    /**
     * @param bool $hold 做完先不放開，留給 release_held_lock()；程序中斷時資料庫會自動放開。
     * @return mixed
     */
    private static function with_lock( int $order_id, callable $callback, bool $hold = false ) {
        global $wpdb;

        if ( ! $wpdb ) {
            return new \WP_Error( 'ys_shopline_refund_lock_unavailable', __( '退款鎖目前無法使用，請稍後再試。', 'ys-shopline-via-woocommerce' ) );
        }

        $lock_name = 'ys_slp_refund_' . $order_id;
        $acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 2 ) );
        if ( '1' !== (string) $acquired ) {
            return new \WP_Error( 'ys_shopline_refund_locked', __( '此訂單已有退款作業進行中，請稍後再試。', 'ys-shopline-via-woocommerce' ) );
        }

        if ( $hold ) {
            self::$held_lock = $lock_name;
            return $callback();
        }

        try {
            return $callback();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }
}
