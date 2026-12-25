<?php
/**
 * SHOPLINE 已經退款、WooCommerce 卻沒有存下退款紀錄時，不得再退一次。
 *
 * 於 dev-checkout 執行（情境可以只挑幾個，也可以分成幾個指令同時跑）：
 *   wp --user=1 eval-file tests/integration/dev-checkout-refund-record.php [情境…]
 *   wp --user=1 --require=tests/integration/legacy-order-storage.php eval-file tests/integration/dev-checkout-refund-record.php
 *   wp --user=1 eval-file tests/integration/dev-checkout-refund-record.php clean      # 上次中斷時清除殘留
 *
 * 每一次退款、通知與排程都在自己的 PHP 程序執行，和真實的請求一樣：程序結束才放掉資料庫鎖。
 * SHOPLINE 由 pre_http_request 模擬，狀態放在暫存檔給各程序共用；其他對外連線一律阻擋。
 * 測試訂單、商品與排程在 finally 刪除。
 */
declare(strict_types=1);

use YangSheep\ShoplinePayment\Handlers\YSRefundReconciliation;
use YangSheep\ShoplinePayment\Utils\YSOrderMeta;
use YangSheep\ShoplinePayment\Utils\YSSignatureVerifier;

if (!defined('WP_CLI') || !WP_CLI || 'dev-checkout.wppro.cloud' !== wp_parse_url(home_url(), PHP_URL_HOST)
    || !current_user_can('manage_woocommerce') || true !== apply_filters('pre_wp_mail', null, [])
    || 'yes' !== get_option('ys_shopline_testmode')) {
    throw new RuntimeException('Requires dev-checkout WP-CLI, admin, sandbox and email suppression.');
}

const YS_SLP_REFUND_MARKER = 'ys-slp-refund-record';
const YS_SLP_REFUND_HOOK   = 'ys_shopline_reconcile_refund';

/** 模擬的 SHOPLINE：記住退過哪幾筆；同一個 referenceOrderId 再送一律回 1001（2026-12-25 沙盒實測，idempotentKey 相同也一樣）。 */
$remote = static function (callable $change) {
    $handle = fopen((string) getenv('YS_SLP_STATE'), 'c+');
    flock($handle, LOCK_EX);
    $state  = json_decode((string) stream_get_contents($handle), true);
    $state  = is_array($state) ? $state : ['paid' => 30000, 'status' => 'SUCCEEDED', 'refunds' => [], 'blocked' => []];
    $result = $change($state);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) wp_json_encode($state));
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result;
};
$respond = static function (int $code, array $body): array {
    return ['headers' => [], 'response' => ['code' => $code, 'message' => ''], 'body' => (string) wp_json_encode($body), 'cookies' => []];
};
add_filter('pre_http_request', static function ($pre, $args, $url) use ($remote, $respond) {
    $data = json_decode((string) ($args['body'] ?? ''), true);
    return $remote(static function (array &$state) use ($args, $url, $data, $respond) {
        if (str_ends_with((string) wp_parse_url($url, PHP_URL_PATH), '/trade/refund/create')) {
            if (in_array($data['referenceOrderId'], array_column($state['refunds'], 'referenceOrderId'), true)) {
                return $respond(400, ['code' => '1001', 'msg' => 'Order exsit']);
            }
            $used = array_sum(array_map(static fn($refund) => 'FAILED' === $refund['status'] ? 0 : $refund['amount']['value'], $state['refunds']));
            if ($used + $data['amount']['value'] > $state['paid']) {
                return $respond(400, ['code' => '1014', 'msg' => 'The refund failed due to exceeded the allowable refund amount.']);
            }
            $state['refunds'][] = [
                'refundOrderId' => 'fake-' . $data['referenceOrderId'], 'referenceOrderId' => $data['referenceOrderId'],
                'tradeOrderId' => $data['tradeOrderId'], 'amount' => $data['amount'], 'status' => $state['status'],
            ];
            return $respond(200, end($state['refunds']));
        }
        if (str_ends_with((string) wp_parse_url($url, PHP_URL_PATH), '/trade/refund/get')) {
            foreach ($state['refunds'] as $refund) {
                if ($data['refundOrderId'] === $refund['refundOrderId']) {
                    return $respond(200, $refund);
                }
            }
        }
        $state['blocked'][] = wp_parse_url($url, PHP_URL_HOST) . wp_parse_url($url, PHP_URL_PATH);
        return new WP_Error('ys_slp_http_blocked', 'Outbound HTTP blocked by dev-checkout test.');
    });
}, PHP_INT_MAX, 3);
add_filter('pre_option_woocommerce_allow_tracking', '__return_false');

// WooCommerce 的實驗功能「訂單資料儲存快取」，只在測試程序裡開：YS_SLP_ORDER_CACHE=1 wp …
if (getenv('YS_SLP_ORDER_CACHE')) {
    add_filter('pre_option_woocommerce_hpos_datastore_caching_enabled', static fn(): string => 'yes');
}
$storage = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'legacy';

/** 在另一個 PHP 程序執行一個動作，回傳它的結果。 */
$run = static function (array $step): array {
    $before = getenv('YS_SLP_STEP');
    putenv('YS_SLP_STEP=' . wp_json_encode($step));
    $done = WP_CLI::runcommand('eval-file ' . escapeshellarg(__FILE__), ['launch' => true, 'return' => 'all', 'exit_error' => false]);
    putenv(false === $before ? 'YS_SLP_STEP' : 'YS_SLP_STEP=' . $before);
    if (!preg_match('/^STEP=(.*)$/m', $done->stdout, $found)) {
        throw new RuntimeException('Step failed: ' . wp_json_encode($step) . "\n" . substr($done->stdout . $done->stderr, -1500));
    }
    return json_decode($found[1], true);
};

/** 這張訂單還沒執行的排程。 */
$planned = static fn(int $order_id): array => array_filter(
    as_get_scheduled_actions(['hook' => YS_SLP_REFUND_HOOK, 'status' => 'pending', 'per_page' => 500], OBJECT),
    static fn($action): bool => $order_id === (int) $action->get_args()[0]
);

/** 一個程序裡要做的動作。 */
$step = json_decode((string) getenv('YS_SLP_STEP'), true);
if (is_array($step)) {
    if ($storage !== getenv('YS_SLP_STORAGE')) {
        throw new RuntimeException('The step does not use the same order storage as its parent.');
    }
    $order_id = (int) $step['order'];
    $result   = [];
    $break    = static fn() => null;
    $next     = $step['then'] ?? null;
    // late：這個程序已經讀過訂單、正要拿鎖時，另一個程序先把同一筆退款收尾。
    if (isset($step['late'])) {
        wc_get_order($order_id)->get_meta(YSOrderMeta::REFUND_CONFIRMATION_DATA);
        add_filter('query', static function ($query) use ($step, $run, &$result) {
            if (str_contains($query, 'GET_LOCK') && !isset($result['late'])) {
                $result['late'] = true;
                $result['late'] = $run($step['late']);
            }
            return $query;
        });
    }
    perform:
    switch ($step['do']) {
        case 'refund':
            // meanwhile：WooCommerce 走到某個掛鉤時，另一個程序正好在處理同一筆退款。
            if (isset($step['meanwhile'])) {
                [$hook, $other] = $step['meanwhile'];
                add_filter($hook, static function ($value) use ($other, $run, &$result) {
                    $result['meanwhile'] ??= $run($other);
                    return $value;
                }, 1);
            }
            // break：別的外掛在這個掛鉤丟出例外。
            if (isset($step['break'])) {
                [$hook, $class] = $step['break'];
                $break = static function ($id) use ($hook, $class): void {
                    if ('woocommerce_order_refunded' === $hook) {
                        wc_get_order($id)->get_total_refunded();
                    }
                    if ('woocommerce_order_note_added' !== $hook || str_contains((string) get_comment($id)->comment_content, '退款編號')) {
                        throw new $class('Another plugin broke in ' . $hook);
                    }
                };
                add_action($hook, $break, 20);
            }
            // cut：[網址, 何時, 怎麼斷]。何時：1 = SHOPLINE 還沒收到，PHP_INT_MAX = 已經收到。
            // 怎麼斷：kill = PHP 被主機強制中斷，lost = 等不到回應，notice = 等不到回應、通知卻先到了。
            if (isset($step['cut'])) {
                add_filter('pre_http_request', static function ($pre, $args, $url) use ($step, $order_id, $run, &$result) {
                    if (!str_ends_with((string) wp_parse_url($url, PHP_URL_PATH), $step['cut'][0])) {
                        return $pre;
                    }
                    if ('kill' === $step['cut'][2]) {
                        WP_CLI::log('STEP={"error":"killed"}');
                        posix_kill(getmypid(), SIGKILL);
                    }
                    if ('notice' === $step['cut'][2]) {
                        $result['meanwhile'] = $run(['do' => 'webhook', 'order' => $order_id]);
                    }
                    return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
                }, $step['cut'][1], 3);
            }
            $item = array_key_first(wc_get_order($order_id)->get_items());
            try {
                $refund = wc_create_refund([
                    'order_id'       => $order_id,
                    'amount'         => $step['amount'],
                    'reason'         => $step['reason'] ?? 'One piece returned',
                    'line_items'     => [$item => ['qty' => 300 === $step['amount'] ? 3 : 1, 'refund_total' => $step['amount'], 'refund_tax' => []]],
                    'refund_payment' => $step['api'] ?? true,
                    'restock_items'  => true,
                ]);
                $result['error'] = is_wp_error($refund) ? $refund->get_error_message() : '';
            } catch (Throwable $error) {
                $result['error'] = get_class($error) . ': ' . $error->getMessage();
            }
            break;
        case 'webhook':
            $refund = $remote(static function (array &$state): array {
                $last = array_key_last($state['refunds']);
                $state['refunds'][$last]['status'] = 'SUCCEEDED';
                return $state['refunds'][$last];
            });
            $body      = (string) wp_json_encode(['type' => 'trade.refund.succeeded', 'data' => $refund]);
            $timestamp = (string) (time() * 1000);
            $request   = new WP_REST_Request('POST', '/ys-shopline/v1/webhook');
            $request->set_header('content-type', 'application/json');
            $request->set_header('timestamp', $timestamp);
            $request->set_header('sign', YSSignatureVerifier::generate_signature($timestamp . '.' . $body));
            $request->set_body($body);
            $result['status'] = rest_do_request($request)->get_status();
            break;
        case 'schedule':
            if (isset($step['break'])) {
                add_action($step['break'][0], static function () use ($step): void {
                    throw new $step['break'][1]('Another plugin broke in ' . $step['break'][0]);
                }, 20);
            }
            // 用 Action Scheduler 自己的方式提前執行：執行中的工作狀態是 in-progress，和真的排程一樣。
            $result['ran'] = 0;
            foreach ($planned($order_id) as $id => $action) {
                ActionScheduler::runner()->process_action($id, 'ys-slp-test');
                ++$result['ran'];
            }
            break;
        case 'recheck':
            $result = YSRefundReconciliation::manual_recheck($order_id) + $result;
            break;
    }
    // then：在同一個程序接著做，物件快取還在，等於有持久快取（如 Redis）的網站的下一個請求。
    if ($next) {
        remove_action($step['break'][0], $break, 20);
        YSRefundReconciliation::release_held_lock();
        [$step, $next] = [$next, null];
        goto perform;
    }
    WP_CLI::log('STEP=' . wp_json_encode($result));
    return;
}

$pass  = 0;
$fail  = 0;
$same  = static function (string $label, $expected, $actual) use (&$pass, &$fail): void {
    $expected === $actual ? ++$pass : ++$fail;
    WP_CLI::log(($expected === $actual ? 'PASS | ' : 'FAIL | ') . $label
        . ($expected === $actual ? '' : ' | expected ' . wp_json_encode($expected) . ', got ' . wp_json_encode($actual)));
};
$orders  = [];
$product = null;
$drop    = static function (int $order_id): void {
    $order = wc_get_order($order_id);
    if ($order && YS_SLP_REFUND_MARKER === $order->get_created_via()) {
        $order->delete(true);
        delete_transient('wc_order_' . $order_id . '_needs_processing');
    }
    foreach (['pending', 'complete', 'canceled', 'failed'] as $status) {
        foreach (as_get_scheduled_actions(['hook' => YS_SLP_REFUND_HOOK, 'status' => $status, 'per_page' => 500], OBJECT) as $id => $action) {
            if ($order_id === (int) $action->get_args()[0]) {
                ActionScheduler::store()->delete_action($id);
            }
        }
    }
};
if (['clean'] === $args) {
    foreach (wc_get_orders(['created_via' => YS_SLP_REFUND_MARKER, 'limit' => -1, 'return' => 'ids', 'type' => 'shop_order']) as $id) {
        $drop((int) $id);
        WP_CLI::log("Deleted order $id");
    }
    foreach (wc_get_products(['sku' => YS_SLP_REFUND_MARKER, 'limit' => -1, 'status' => 'any']) as $left) {
        $left->delete(true);
        WP_CLI::log('Deleted product ' . $left->get_id());
    }
    return;
}

/** 一張已付款的訂單：三件、每件 100 元，扣過庫存。 */
$start = static function (string $status = 'SUCCEEDED', string $gateway = 'ys_shopline_credit') use (&$orders, &$product, $remote): int {
    putenv('YS_SLP_STATE=' . tempnam(sys_get_temp_dir(), 'ys-slp-refund'));
    $remote(static function (array &$state) use ($status): void {
        $state['status'] = $status;
    });
    $product = new WC_Product_Simple();
    $product->set_name('SLP refund record test only');
    $product->set_status('draft');
    $product->set_regular_price('100');
    $product->set_manage_stock(true);
    $product->set_stock_quantity(10);
    $product->save();
    $order = new WC_Order();
    $order->set_created_via(YS_SLP_REFUND_MARKER);
    $order->set_currency('TWD');
    $order->set_billing_email('slp-refund@example.invalid');
    $order->set_payment_method($gateway);
    $order->add_product($product, 3);
    $order->calculate_totals(false);
    $order->save();
    $orders[$order->get_id()] = [$product->get_id(), (string) getenv('YS_SLP_STATE')];
    $order->update_meta_data(YSOrderMeta::TRADE_ORDER_ID, 'fake-trade-' . $order->get_id());
    $order->update_meta_data(YSOrderMeta::PAYMENT_STATUS, 'SUCCEEDED');
    $order->payment_complete('fake-trade-' . $order->get_id());
    return $order->get_id();
};
/** 現況：SHOPLINE 退出去的錢、WooCommerce 記的錢、紀錄幾筆、還在等嗎、庫存。 */
$look = static function (int $order_id) use (&$orders, $remote): array {
    wp_cache_flush_runtime();
    $order = wc_get_order($order_id);
    return [
        'sent'     => $remote(static fn(array &$state) => array_sum(array_map(static fn($refund) => 'SUCCEEDED' === $refund['status'] ? $refund['amount']['value'] / 100 : 0, $state['refunds']))),
        'recorded' => (int) $order->get_total_refunded(),
        'records'  => count($order->get_refunds()),
        'waiting'  => is_array($order->get_meta(YSOrderMeta::REFUND_CONFIRMATION_DATA)),
        'stock'    => (int) wc_get_product($orders[$order_id][0])->get_stock_quantity(),
    ];
};
$review = static function (int $order_id): string {
    wp_cache_flush_runtime();
    $found = wc_get_order($order_id)->get_meta(YSOrderMeta::REFUND_REVIEW);
    return is_array($found) ? (string) $found['type'] : '';
};
/** 還在確認的那一筆：SHOPLINE 編號與金額。 */
$open   = static function (int $order_id): string {
    wp_cache_flush_runtime();
    $found = wc_get_order($order_id)->get_meta(YSOrderMeta::REFUND_CONFIRMATION_DATA);
    return is_array($found) ? $found['refund_order_id'] . ' ' . $found['amount'] / 100 : '';
};
$state  = static fn(int $sent, int $recorded, int $records, bool $waiting, int $stock): array => compact('sent', 'recorded', 'records', 'waiting', 'stock');
$broken = ['woocommerce_order_refunded', 'Exception'];

$scenarios = [
    'plain' => static function () use ($start, $run, $look, $same, $state, $remote): void {
        $id = $start();
        $same('plain refund succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('plain refund is recorded and leaves nothing waiting', $state(100, 100, 1, false, 8), $look($id));
        $same('identical second refund succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('identical second refund is sent and recorded', $state(200, 200, 2, false, 9), $look($id));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('late scheduled jobs change nothing', $state(200, 200, 2, false, 9), $look($id));
        $remote(static function (array &$state): void {
            $state['status'] = 'FAILED';
        });
        $same('refused refund reports an error', true, '' !== $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error']);
        $same('refused refund is neither recorded nor waiting', $state(200, 200, 2, false, 9), $look($id));
        $remote(static function (array &$state): void {
            $state['status'] = 'SUCCEEDED';
        });
        $same('refund after a refused one succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error']);
        $same('refund after a refused one is sent once', $state(250, 250, 3, false, 10), $look($id));
    },
    'again' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $same('broken plugin: WooCommerce reports an error', 'Another plugin broke in woocommerce_order_refunded', $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken])['error']);
        $same('broken plugin: money is out, record is gone', $state(100, 0, 0, true, 8), $look($id));
        $same('pressing refund again succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('pressing refund again only restores the record', $state(100, 100, 1, false, 8), $look($id));
        $same('next real refund succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('next real refund is sent', $state(200, 200, 2, false, 9), $look($id));
    },
    'other' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken]);
        $error = $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error'];
        $same('different refund is refused while a record is missing', true, str_contains($error, 'SHOPLINE') && str_contains($error, '100'));
        $same('different refund sends no money', $state(100, 0, 0, true, 8), $look($id));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('scheduled job restores the record', $state(100, 100, 1, false, 8), $look($id));
        $same('different refund works afterwards', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error']);
        $same('different refund is sent once', $state(150, 150, 2, false, 9), $look($id));
    },
    'alone' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken]);
        $same('a job is planned without anybody pressing again', true, $run(['do' => 'schedule', 'order' => $id])['ran'] > 0);
        $same('scheduled job restores record, stock counted once', $state(100, 100, 1, false, 8), $look($id));
        $same('restored refund keeps reason', 'One piece returned', (wc_get_order($id)->get_refunds()[0] ?? null)?->get_reason());
    },
    'broken' => static function () use ($start, $run, $look, $same, $state, $review, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken]);
        $run(['do' => 'schedule', 'order' => $id, 'break' => $broken]);
        $same('plugin still broken: record stays missing', $state(100, 0, 0, true, 8), $look($id));
        $same('plugin still broken: shop gets the review mark', 'local_refund_creation_failed', $review($id));
        $same('plugin still broken: pressing again fails', true, '' !== $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken])['error']);
        $same('plugin still broken: different refund is refused', true, '' !== $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error']);
        $same('plugin still broken: no more money is sent', $state(100, 0, 0, true, 8), $look($id));
        $same('plugin repaired: admin button restores the record', 'succeeded', $run(['do' => 'recheck', 'order' => $id])['state']);
        $same('plugin repaired: record restored, stock counted once', $state(100, 100, 1, false, 8), $look($id));
        $same('plugin repaired: review mark is gone', '', $review($id));
    },
    'webhook' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id   = $start();
        $done = $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken,
            'meanwhile' => ['woocommerce_order_partially_refunded', ['do' => 'webhook', 'order' => $id]]]);
        $same('notice arrives while WooCommerce is still working: SHOPLINE is asked to send it again', 400, $done['meanwhile']['status'] ?? 0);
        $same('early notice does not end the refund', $state(100, 0, 0, true, 8), $look($id));
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100]);
        $same('early notice: pressing again sends no money', $state(100, 100, 1, false, 8), $look($id));
    },
    'pending' => static function () use ($start, $run, $look, $same, $state): void {
        $id   = $start('PROCESSING');
        $done = $run(['do' => 'refund', 'order' => $id, 'amount' => 100,
            'meanwhile' => ['woocommerce_pre_delete_order_refund', ['do' => 'webhook', 'order' => $id]]]);
        $same('notice arrives while WooCommerce removes the temporary record: SHOPLINE is asked to send it again', 400, $done['meanwhile']['status'] ?? 0);
        $same('temporary record is not taken for the real one', $state(100, 0, 0, true, 7), $look($id));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('scheduled job records the refund', $state(100, 100, 1, false, 8), $look($id));
    },
    'two' => static function () use ($start, $run, $look, $same, $state, $review, $planned, &$orders, $remote): void {
        $first = $start('PROCESSING');
        $run(['do' => 'refund', 'order' => $first, 'amount' => 100]);
        $second = $start('PROCESSING');
        $run(['do' => 'refund', 'order' => $second, 'amount' => 100]);
        $same('two orders wait for SHOPLINE: both have a planned job', [1, 1], [count($planned($first)), count($planned($second))]);
        $same('two orders wait for SHOPLINE: no false alarm', ['', ''], [$review($first), $review($second)]);
        putenv('YS_SLP_STATE=' . $orders[$first][1]);
        $run(['do' => 'schedule', 'order' => $first]);
        $next = array_values($planned($first));
        $same('still waiting after the first job: next job is planned', 1, (int) ($next ? $next[0]->get_args()[2] : -1));
        $same('still waiting after the first job: no false alarm', '', $review($first));
        $remote(static function (array &$state): void {
            $state['refunds'][0]['status'] = 'SUCCEEDED';
        });
        $run(['do' => 'schedule', 'order' => $first]);
        $same('next job records the refund', $state(100, 100, 1, false, 8), $look($first));
    },
    'fatal' => static function () use ($start, $run, $look, $same, $state): void {
        $fatal = ['woocommerce_order_refunded', 'TypeError'];
        $id    = $start();
        $same('fatal error leaves the WooCommerce code', true, str_starts_with($run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $fatal])['error'], 'TypeError'));
        $same('fatal error keeps the record', [100, 100, 1], array_slice(array_values($look($id)), 0, 3));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('scheduled job adopts the kept record', $state(100, 100, 1, false, 8), $look($id));
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $fatal]);
        $same('different refund right after a fatal error succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error']);
        $same('different refund right after a fatal error is sent once', $state(250, 250, 3, false, 10), $look($id));
    },
    'byhand' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken]);
        $same('shop records the refund by hand', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'api' => false])['error']);
        $run(['do' => 'schedule', 'order' => $id]);
        $same('record made by hand is not doubled', $state(100, 100, 1, false, 8), $look($id));
    },
    'full' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 300, 'break' => $broken]);
        $same('full refund: money is out, record is gone', $state(300, 0, 0, true, 10), $look($id));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('full refund is restored', $state(300, 300, 1, false, 10), $look($id));
        $same('full refund leaves the order refunded', 'refunded', wc_get_order($id)->get_status());
    },
    'cached' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 150, 'break' => $broken, 'then' => ['do' => 'refund', 'amount' => 150]]);
        $same('persistent cache: pressing again restores the record', $state(150, 150, 1, false, 8), $look($id));
        $same('persistent cache: half a refund is not taken for a full one', 'processing', wc_get_order($id)->get_status());
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 300, 'break' => $broken, 'then' => ['do' => 'schedule']]);
        $same('persistent cache: scheduled job restores a full refund', $state(300, 300, 1, false, 10), $look($id));
    },
    'race' => static function () use ($start, $run, $look, $same, $state, $broken): void {
        // 這個掛鉤在 WooCommerce 記下「退款前餘額」之後、送出之前：等鎖的請求就停在這裡。
        $waits = 'woocommerce_before_order_refund_object_save';
        $id    = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => $broken]);
        $done = $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'meanwhile' => [$waits, ['do' => 'schedule', 'order' => $id]]]);
        $same('record restored while the shop presses again: refund is refused', true, str_contains($done['error'], '重新整理'));
        $same('record restored while the shop presses again: no more money is sent', $state(100, 100, 1, false, 8), $look($id));
        $same('after reloading, the next refund is a real one', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('after reloading, the next refund is sent once', $state(200, 200, 2, false, 9), $look($id));
        $id   = $start();
        $done = $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'meanwhile' => [$waits, ['do' => 'refund', 'order' => $id, 'amount' => 100]]]);
        $same('pressed twice at the same time: the second is refused', ['', true], [$done['meanwhile']['error'], str_contains($done['error'], '重新整理')]);
        $same('pressed twice at the same time: sent once', $state(100, 100, 1, false, 8), $look($id));
        $id   = $start('PROCESSING');
        $done = $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'meanwhile' => [$waits, ['do' => 'refund', 'order' => $id, 'amount' => 50]]]);
        $same('two different refunds, the first still open: the second is refused', true, str_contains($done['error'], '正在確認中'));
        $run(['do' => 'webhook', 'order' => $id]);
        $run(['do' => 'schedule', 'order' => $id]);
        $same('two different refunds, the first still open: only the first is sent and recorded', $state(50, 50, 1, false, 8), $look($id));
    },
    'lost' => static function () use ($start, $run, $look, $same, $state): void {
        $create = '/trade/refund/create';
        $id     = $start();
        $same('answer lost: the shop is told to wait', true, str_contains($run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, PHP_INT_MAX, 'lost']])['error'], '正在等待'));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('answer lost: SHOPLINE says it already has the refund, so it stays open', $state(100, 0, 0, true, 7), $look($id));
        $same('answer lost: pressing again is refused', true, '' !== $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('answer lost: pressing again sends no money', $state(100, 0, 0, true, 7), $look($id));
        $same('answer lost: the notice is accepted', 200, $run(['do' => 'webhook', 'order' => $id])['status']);
        $same('answer lost: the notice records the refund', $state(100, 100, 1, false, 8), $look($id));
        $same('answer lost: next refund succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error']);
        $same('answer lost: next refund is sent once', $state(200, 200, 2, false, 9), $look($id));
        $id = $start();
        $same('notice before the answer: SHOPLINE is asked to send it again', 400, $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, PHP_INT_MAX, 'notice']])['meanwhile']['status']);
        $run(['do' => 'webhook', 'order' => $id]);
        $same('notice before the answer: the second notice records the refund', $state(100, 100, 1, false, 8), $look($id));
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, 1, 'lost']]);
        $run(['do' => 'schedule', 'order' => $id]);
        $same('SHOPLINE never got it: the job sends it once', $state(100, 100, 1, false, 8), $look($id));
    },
    'late' => static function () use ($start, $run, $look, $same, $state, $open): void {
        $lost = ['/trade/refund/create', PHP_INT_MAX, 'lost'];
        foreach (['webhook', 'recheck', 'schedule'] as $second) {
            $id = $start('PROCESSING');
            $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => $lost]);
            $run(['do' => $second, 'order' => $id, 'late' => ['do' => 'webhook', 'order' => $id]]);
            $same("$second gets the lock just after the notice has finished the refund: nothing is done twice", $state(100, 100, 1, false, 8), $look($id));
        }
        foreach ([50, 100] as $amount) {
            $id   = $start('PROCESSING');
            $done = $run(['do' => 'refund', 'order' => $id, 'amount' => $amount, 'late' => ['do' => 'refund', 'order' => $id, 'amount' => 100]]);
            $same("refund of $amount gets the lock while another one of 100 is open: the shop is told so", true, str_contains($done['error'], '正在確認中'));
            $same("refund of $amount gets the lock while another one of 100 is open: the open one keeps its number", "fake-{$id}_refund_1 100", $open($id));
            $run(['do' => 'webhook', 'order' => $id]);
            $same("refund of $amount gets the lock while another one of 100 is open: only the open one is sent and recorded", $state(100, 100, 1, false, 8), $look($id));
        }
    },
    'killed' => static function () use ($start, $run, $look, $same, $state, $remote, $review): void {
        $create = '/trade/refund/create';
        $id     = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, PHP_INT_MAX, 'kill']]);
        $same('killed after sending: another refund is refused', true, str_contains($run(['do' => 'refund', 'order' => $id, 'amount' => 50])['error'], '正在確認中'));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('killed after sending: the unfinished record is gone, the refund stays open', $state(100, 0, 0, true, 7), $look($id));
        $run(['do' => 'webhook', 'order' => $id]);
        $same('killed after sending: recorded once, stock is back', $state(100, 100, 1, false, 8), $look($id));
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 300, 'cut' => [$create, PHP_INT_MAX, 'kill']]);
        $run(['do' => 'webhook', 'order' => $id]);
        $same('full refund killed after sending: recorded once, stock is back', $state(300, 300, 1, false, 10), $look($id));
        $same('full refund killed after sending: order is refunded', 'refunded', wc_get_order($id)->get_status());
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, 1, 'kill']]);
        $same('killed before sending: a job is already planned', 1, $run(['do' => 'schedule', 'order' => $id])['ran']);
        $same('killed before sending: the job sends it once', $state(100, 100, 1, false, 8), $look($id));
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => [$create, 1, 'kill']]);
        $remote(static function (array &$state): void {
            $state['paid'] = 0;
        });
        $run(['do' => 'schedule', 'order' => $id]);
        $same('killed before sending, then SHOPLINE refuses: nothing sent, nothing recorded, the shop has to check', [$state(0, 0, 0, true, 7), 'remote_status_unresolved'], [$look($id), $review($id)]);
        $same('killed before sending, then SHOPLINE refuses: pressing again sends nothing', true, str_contains($run(['do' => 'refund', 'order' => $id, 'amount' => 100])['error'], '需要人工核對'));
        foreach (['webhook', 'recheck'] as $end) {
            $id = $start('PROCESSING');
            $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'cut' => ['/trade/refund/get', 1, 'kill']]);
            $remote(static function (array &$state): void {
                $state['refunds'][0]['status'] = 'SUCCEEDED';
            });
            $run(['do' => $end, 'order' => $id]);
            $same("killed while asking for the result, ended by $end", $state(100, 100, 1, false, 8), $look($id));
        }
    },
    'bnpl' => static function () use ($start, $run, $look, $same, $state): void {
        $id = $start('SUCCEEDED', 'ys_shopline_bnpl');
        foreach ([100, 200] as $amount) {
            $same("Chailease: $amount of 300 is refused", true, str_contains($run(['do' => 'refund', 'order' => $id, 'amount' => $amount])['error'], '不支援部分退款'));
        }
        $same('Chailease: a partial refund sends nothing', $state(0, 0, 0, false, 7), $look($id));
        $same('Chailease: full refund succeeds', '', $run(['do' => 'refund', 'order' => $id, 'amount' => 300])['error']);
        $same('Chailease: full refund is sent and recorded', $state(300, 300, 1, false, 10), $look($id));
    },
    'note' => static function () use ($start, $run, $look, $same, $state): void {
        $id = $start();
        $run(['do' => 'refund', 'order' => $id, 'amount' => 100, 'break' => ['woocommerce_order_note_added', 'Exception']]);
        $same('order note breaks: money is out, record is gone', $state(100, 0, 0, true, 7), $look($id));
        $run(['do' => 'schedule', 'order' => $id]);
        $same('order note breaks: scheduled job restores the record', $state(100, 100, 1, false, 8), $look($id));
    },
];

putenv("YS_SLP_STORAGE=$storage");
WP_CLI::log("STORAGE=$storage");
$chosen  = $args ?: array_keys($scenarios);
$blocked = [];
try {
    foreach ($chosen as $name) {
        WP_CLI::log("== $name ==");
        $scenarios[$name]();
        $blocked = array_merge($blocked, $remote(static fn(array &$state) => $state['blocked']));
    }
} finally {
    foreach ($orders as $id => [$product_id, $file]) {
        $drop($id);
        wc_get_product($product_id)->delete(true);
        unlink($file);
    }
}
if ($blocked) {
    WP_CLI::log('BLOCKED_HTTP=' . wp_json_encode(array_values(array_unique($blocked))));
}
WP_CLI::log("RESULT: $pass PASS / $fail FAIL");
if ($fail) {
    WP_CLI::halt(1);
}
