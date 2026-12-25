<?php
/**
 * Contract tests: a confirmed SHOPLINE refund stays known until WooCommerce has kept its refund record.
 *
 * WooCommerce deletes the refund record when another plugin throws after the money has left. If the
 * attempt were already forgotten by then, pressing "refund" again would send the money a second time.
 *
 * @package YangSheep\ShoplinePayment\Tests
 */

declare(strict_types=1);

use YangSheep\ShoplinePayment\Handlers\YSRefundReconciliation;
use YangSheep\ShoplinePayment\Utils\YSOrderMeta;

/** 可以多次部分退款的信用卡訂單；品項 12 記著 WooCommerce 已加回多少庫存。 */
function ys_refund_record_fixture(): array {
	YSRefundReconciliation::release_held_lock();
	$order        = ys_refund_test_order( 'ys_shopline_credit', 300.0 );
	$order->total = 300.0;
	$order->items = array( 12 => new YS_Test_Refund_Object() );
	$GLOBALS['ys_test_refund_creations']       = array();
	$GLOBALS['ys_test_refund_creation_result'] = null;
	$api = new YS_Refund_Test_Api( $order );
	$api->create_responses = array_fill( 0, 5, array( 'status' => 'SUCCEEDED' ) );
	\YSShoplinePayment::$test_api = $api;
	return array( $order, $api );
}

/** 店家按一次退款：WooCommerce 先存暫存紀錄，再呼叫金流。 */
function ys_refund_record_press( YS_Refund_Test_Order $order, YS_Refund_Test_Api $api, float $amount = 100.0 ): array {
	$record           = ys_refund_capture( $amount );
	$order->refunds[] = $record;
	return array( YSRefundReconciliation::process( $order, $amount, 'Customer requested refund', $api, 'ys_shopline_credit', 'CreditCard' ), $record );
}

function ys_refund_record_attempt( YS_Refund_Test_Order $order ): string {
	$attempt = $order->get_meta( YSOrderMeta::REFUND_CONFIRMATION_DATA );
	return is_array( $attempt ) ? $attempt['refund_reference'] . ' ' . $attempt['last_status'] : '';
}

function ys_refund_record_locks(): string {
	$locks = array_map(
		static fn( string $query ): string => str_contains( $query, 'GET_LOCK' ) ? 'get' : 'release',
		$GLOBALS['wpdb']->queries
	);
	return implode( ' ', $locks );
}

function ys_run_refund_record_contract(): void {
	echo "== Refund record: the attempt lives until WooCommerce is done ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	list( $result, $record ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'confirmed refund lets Woo keep its record', true, $result );
	YS_Assert::eq( 'confirmed refund is still remembered while Woo works', '9201_refund_1 SUCCEEDED', ys_refund_record_attempt( $order ) );
	YS_Assert::eq( 'a job is planned in case Woo loses the record', array( 9201, '9201_refund_1', 0 ), $GLOBALS['ys_test_scheduled_actions'][0]['args'] ?? array() );
	YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() + 1000 );
	YS_Assert::eq( 'another refund does not end this attempt', '9201_refund_1 SUCCEEDED', ys_refund_record_attempt( $order ) );
	YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() );
	YS_Assert::eq( 'the attempt ends when Woo has finished this refund', '', ys_refund_record_attempt( $order ) );
	$history = $order->get_meta( YSOrderMeta::REFUND_HISTORY );
	YS_Assert::eq( 'history keeps the Woo refund ID', array( 'local_refund_created', $record->get_id() ), array( end( $history )['event'], end( $history )['wc_refund_id'] ) );

	echo "== Refund record: lost record, refund pressed again ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	$order->refunds = array(); // 別的外掛丟出例外，WooCommerce 刪掉紀錄。
	$order->notes   = array();
	list( $result, $record ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'same refund again succeeds', true, $result );
	YS_Assert::eq( 'same refund again sends nothing to SHOPLINE', array( 1, 0 ), array( $api->create_calls, $api->query_calls ) );
	YS_Assert::eq( 'restored record carries the first reference', '9201_refund_1', $record->get_meta( YSOrderMeta::REFUND_REFERENCE ) );
	YS_Assert::is_true( 'order note says that no money was sent again', str_contains( $order->notes[0] ?? '', '沒有再送一次' ) );
	YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() );
	list( $result ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'the next refund is a real one', array( true, 2, '9201_refund_2 SUCCEEDED' ), array( $result, $api->create_calls, ys_refund_record_attempt( $order ) ) );

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	$order->refunds = array();
	$GLOBALS['ys_test_scheduled_actions'] = array();
	list( $result ) = ys_refund_record_press( $order, $api, 50.0 );
	YS_Assert::eq( 'different refund is refused while a record is missing', 'ys_shopline_refund_record_missing', ys_refund_error_code( $result ) );
	YS_Assert::is_true( 'refusal names the refunded amount', is_wp_error( $result ) && str_contains( $result->get_error_message(), '100' ) );
	YS_Assert::eq( 'different refund sends nothing to SHOPLINE', array( 1, 0 ), array( $api->create_calls, $api->query_calls ) );
	YS_Assert::eq( 'missing record stays known', '9201_refund_1 SUCCEEDED', ys_refund_record_attempt( $order ) );
	YS_Assert::eq( 'refusal plans the repair', 1, count( $GLOBALS['ys_test_scheduled_actions'] ) );

	echo "== Refund record: the refunded total never comes from a stale cache ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api, 300.0 );
	$order->refunds = array();
	$GLOBALS['ys_test_stale_refund_total'] = true;
	YSRefundReconciliation::release_held_lock();
	YS_Assert::eq( 'end of the request forgets the deleted record', false, $GLOBALS['ys_test_stale_refund_total'] );
	$GLOBALS['ys_test_stale_refund_total'] = true;
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
	YS_Assert::eq( 'repair does not trust a stale refunded total', array( 1, '' ), array( count( $order->refunds ), ys_refund_record_attempt( $order ) ) );
	$GLOBALS['ys_test_stale_refund_total'] = false;

	echo "== Refund record: the order changed while this request waited for the lock ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_capture( 100.0 );
	$order->remaining_refund = 100.0; // 300 - 剛補回的 100 - 這次暫存的 100。
	$result = YSRefundReconciliation::process( $order, 100.0, 'Customer requested refund', $api, 'ys_shopline_credit', 'CreditCard' );
	YS_Assert::eq( 'a refund recorded meanwhile stops this one', 'ys_shopline_refund_balance_changed', ys_refund_error_code( $result ) );
	YS_Assert::eq( 'a refund recorded meanwhile: nothing is sent', array( 0, '' ), array( $api->create_calls, ys_refund_record_attempt( $order ) ) );
	ys_refund_capture( 100.0 );
	$order->remaining_refund = 0.0; // 100 - 這次暫存的 100。
	$result = YSRefundReconciliation::process( $order, 100.0, 'Customer requested refund', $api, 'ys_shopline_credit', 'CreditCard' );
	YS_Assert::eq( 'the same refund goes ahead when nothing changed meanwhile', array( true, 1 ), array( $result, $api->create_calls ) );

	list( $order, $api ) = ys_refund_record_fixture();
	$api->create_responses = array( array( 'status' => 'PROCESSING' ) );
	$api->query_responses  = array( ys_refund_response( 'PROCESSING' ) );
	ys_refund_record_press( $order, $api, 50.0 );
	$open = ys_refund_record_attempt( $order );
	$order->stored_meta = $order->meta;
	unset( $order->meta[ YSOrderMeta::REFUND_CONFIRMATION_DATA ], $order->meta[ YSOrderMeta::REFUND_ATTEMPT ] );
	list( $result ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'an open refund saved meanwhile is seen', 'ys_shopline_refund_in_progress', ys_refund_error_code( $result ) );
	YS_Assert::eq( 'an open refund saved meanwhile is not overwritten', array( 1, $open ), array( $api->create_calls, ys_refund_record_attempt( $order ) ) );

	echo "== Refund record: the balance before the refund is read before Woo saves anything ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	YSRefundReconciliation::remember_balance( new YS_Test_Refund_Object( 0 ) );
	$order->remaining_refund = 100.0; // 300 - 這次暫存的 200：WooCommerce 已經先存了。
	YSRefundReconciliation::remember_balance( new YS_Test_Refund_Object() );
	ys_refund_capture( 200.0 );
	$result = YSRefundReconciliation::process( $order, 200.0, 'Customer requested refund', $api, 'ys_shopline_bnpl', 'ChaileaseBNPL' );
	YS_Assert::eq( 'Chailease: 200 of 300 is a partial refund', array( 'ys_shopline_chailease_partial_refund', 0 ), array( ys_refund_error_code( $result ), $api->create_calls ) );
	ys_refund_capture( 100.0 );
	$order->remaining_refund = 0.0;
	$result = YSRefundReconciliation::process( $order, 100.0, 'Customer requested refund', $api, 'ys_shopline_credit', 'CreditCard' );
	YS_Assert::eq( 'a remembered balance is used only once', array( true, 1 ), array( $result, $api->create_calls ) );

	echo "== Refund record: record kept although Woo did not finish ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	list( , $kept ) = ys_refund_record_press( $order, $api );
	list( $result ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'the next refund goes ahead when the record exists', array( true, 2 ), array( $result, $api->create_calls ) );
	YS_Assert::eq( 'the next refund has its own idempotency key', 2, count( array_unique( $api->create_keys ) ) );
	YS_Assert::eq( 'the next refund has its own attempt', '9201_refund_2 SUCCEEDED', ys_refund_record_attempt( $order ) );
	YS_Assert::eq( 'the kept record keeps its reference', '9201_refund_1', $kept->get_meta( YSOrderMeta::REFUND_REFERENCE ) );

	echo "== Refund record: nobody else touches the record while Woo works ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	list( , $record ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'lock is held after a confirmed refund', 'get', ys_refund_record_locks() );
	YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() );
	YS_Assert::eq( 'lock is released when Woo has finished', 'get release', ys_refund_record_locks() );

	list( $order, $api ) = ys_refund_record_fixture();
	$api->create_responses = array();
	$api->query_responses  = array( ys_refund_response( 'PROCESSING' ) );
	ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'lock is held until Woo has removed the record of a pending refund', 'get', ys_refund_record_locks() );
	YSRefundReconciliation::release_held_lock();
	YSRefundReconciliation::release_held_lock();
	YS_Assert::eq( 'lock is released once at the end of the request', 'get release', ys_refund_record_locks() );

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'the next refund in the same request releases the lock first', 'get release get', ys_refund_record_locks() );
	YSRefundReconciliation::release_held_lock();

	echo "== Refund record: stock is put back once ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	$restock = static fn( bool $allowed, int $quantity = 2 ) => YSRefundReconciliation::prevent_second_restock(
		$allowed,
		$order,
		array_replace_recursive( ys_refund_snapshot_args()['line_items'], array( 12 => array( 'qty' => $quantity ) ) )
	);
	YS_Assert::eq( 'restock is untouched without an attempt', true, $restock( true ) );
	$order->items[12]->update_meta_data( '_restock_refunded_items', 1 );
	list( , $record ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'first restock of a refund is allowed', true, $restock( true ) );
	YS_Assert::eq( 'a refusal by another plugin is kept', false, $restock( false ) );
	$order->items[12]->update_meta_data( '_restock_refunded_items', 3 );
	$order->refunds = array();
	list( , $record ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'restoring the record does not restock again', false, $restock( true ) );
	YS_Assert::eq( 'a different refund of the same product may restock', true, $restock( true, 1 ) );
	YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() );
	YS_Assert::eq( 'restock is allowed again afterwards', true, $restock( true ) );

	echo "== Refund record: the shop registers the refund by hand ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	$order->refunds = array();
	$other = ys_refund_capture( 50.0, array( 'refund_payment' => false ) );
	YS_Assert::eq( 'manual refund of another amount is not taken for it', '', $other->get_meta( YSOrderMeta::REFUND_REFERENCE ) );
	$manual = ys_refund_capture( 100.0, array( 'refund_payment' => false ) );
	YS_Assert::eq( 'manual refund of the same amount is the missing record', '9201_refund_1', $manual->get_meta( YSOrderMeta::REFUND_REFERENCE ) );
	$order->refunds[] = $manual;
	$second = ys_refund_capture( 100.0, array( 'refund_payment' => false ) );
	YS_Assert::eq( 'a second manual refund is an ordinary one', '', $second->get_meta( YSOrderMeta::REFUND_REFERENCE ) );
	YSRefundReconciliation::confirm_local_refund( 9201, $manual->get_id() );
	YS_Assert::eq( 'manual record ends the attempt', '', ys_refund_record_attempt( $order ) );

	echo "== Refund record: repair by job and by button ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	$order->refunds = array();
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
	YS_Assert::eq( 'job restores the record without the gateway', array( 1, false ), array( count( $GLOBALS['ys_test_refund_creations'] ), $GLOBALS['ys_test_refund_creations'][0]['refund_payment'] ?? null ) );
	YS_Assert::eq( 'job ends the attempt', '', ys_refund_record_attempt( $order ) );
	YS_Assert::eq( 'job asks SHOPLINE nothing', array( 1, 0 ), array( $api->create_calls, $api->query_calls ) );

	list( $order, $api ) = ys_refund_record_fixture();
	ys_refund_record_press( $order, $api );
	$order->refunds = array();
	$GLOBALS['ys_test_refund_creation_result'] = new WP_Error( 'error', 'Another plugin is broken' );
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
	YS_Assert::eq( 'failed repair raises the review mark', 'local_refund_creation_failed', $order->get_meta( YSOrderMeta::REFUND_REVIEW )['type'] ?? '' );
	$failed = YSRefundReconciliation::manual_recheck( 9201 );
	YS_Assert::eq( 'button tries again', 2, count( $GLOBALS['ys_test_refund_creations'] ) );
	YS_Assert::eq( 'button does not claim a success that did not happen', 'review', $failed['state'] );
	list( $result ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'pressing refund again is possible after a failed repair', array( true, 1 ), array( $result, $api->create_calls ) );
	YS_Assert::eq( 'review mark stays until the record exists', 'local_refund_creation_failed', $order->get_meta( YSOrderMeta::REFUND_REVIEW )['type'] ?? '' );
	$order->refunds = array();
	$GLOBALS['ys_test_refund_creation_result'] = null;
	$repaired = YSRefundReconciliation::manual_recheck( 9201 );
	YS_Assert::eq( 'button restores the record once the plugin works', array( 'succeeded', 1 ), array( $repaired['state'], count( $order->refunds ) ) );
	YS_Assert::eq( 'nothing is left open', array( '', '' ), array( ys_refund_record_attempt( $order ), $order->get_meta( YSOrderMeta::REFUND_REVIEW ) ) );

	echo "== Refund record: SHOPLINE has the refund, its answer never arrived ==\n";

	$notice = ys_refund_response( 'SUCCEEDED' );
	foreach ( array( '1001', '1013' ) as $code ) {
		// 沙盒實測：同一個參考編號再送一次，SHOPLINE 回 HTTP 400 與 1001，不會回原本那一筆。
		$exists = new WP_Error( $code, 'Order exsit', array( 'http_status' => 400 ) );
		list( $order, $api ) = ys_refund_record_fixture();
		$api->create_responses = array( new WP_Error( 'http_request_failed', 'Operation timed out' ), $exists, $exists );
		ys_refund_record_press( $order, $api ); // PHP 在這裡被中斷：暫存紀錄還留在訂單上。
		YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
		YS_Assert::eq( "$code: the refund stays open", '9201_refund_1 UNKNOWN', ys_refund_record_attempt( $order ) );
		YS_Assert::eq( "$code: the unfinished record is removed", array(), $order->refunds );
		list( $result ) = ys_refund_record_press( $order, $api );
		YS_Assert::eq( "$code: pressing again starts no second refund", array( 'ys_shopline_refund_pending', '9201_refund_1 UNKNOWN' ), array( ys_refund_error_code( $result ), ys_refund_record_attempt( $order ) ) );
		$order->refunds = array();
		YS_Assert::eq( "$code: the button cannot ask without a number", array( 'pending', 0 ), array( YSRefundReconciliation::manual_recheck( 9201 )['state'], $api->query_calls ) );
		foreach ( array( 'refundOrderId' => '', 'referenceOrderId' => '9201_refund_2', 'tradeOrderId' => 'trade-other', 'amount' => array( 'value' => 9999, 'currency' => 'TWD' ) ) as $field => $value ) {
			YS_Assert::eq( "$code: a notice with another $field is not taken for it", array( false, '9201_refund_1 UNKNOWN' ), array( YSRefundReconciliation::handle_webhook( $order, array_merge( $notice, array( $field => $value ) ), 'trade.refund.succeeded' ), ys_refund_record_attempt( $order ) ) );
		}
		YS_Assert::eq( "$code: the notice ends it", array( true, 1, '' ), array( YSRefundReconciliation::handle_webhook( $order, $notice, 'trade.refund.succeeded' ), count( $order->refunds ), ys_refund_record_attempt( $order ) ) );
	}

	// 第一次送出：只有 SHOPLINE 明確說沒有退款的代碼才解除鎖定，其他（系統異常、通路逾時、仍在處理、沒看過的代碼）都可能已經退了。
	foreach ( array(
		array( '1004', 400, false ),
		array( '1008', 400, false ),
		array( '1014', 400, false ),
		array( '1022', 400, false ),
		array( '4707', 400, false ),
		array( '2005', 400, false ),
		array( 'ACCESS_DENIED', 400, false ),
		array( 'api_error', 403, false ),
		array( '1018', 400, true ),
		array( '1901', 400, true ),
		array( '1999', 400, true ),
		array( '4003', 400, true ),
		array( '4458', 400, true ),
		array( '9999', 400, true ),
		array( '1014', 502, true ),
	) as list( $code, $http_status, $stays ) ) {
		list( $order, $api ) = ys_refund_record_fixture();
		$api->create_responses = array( new WP_Error( $code, 'Refused', array( 'http_status' => $http_status ) ) );
		list( $result ) = ys_refund_record_press( $order, $api );
		YS_Assert::eq(
			"first answer is $code ($http_status): " . ( $stays ? 'stays open' : 'can be started again' ),
			$stays ? array( 'ys_shopline_refund_pending', '9201_refund_1 UNKNOWN' ) : array( $code, '' ),
			array( ys_refund_error_code( $result ), ys_refund_record_attempt( $order ) )
		);
	}

	// 重送被拒，不代表第一次沒有成立（餘額不足、狀態不符，正可能是第一次已經退了）：不解除鎖定，直接請店家核對。
	foreach ( array( array( '1014', 400 ), array( '1021', 400 ), array( '4707', 400 ), array( '2005', 400 ), array( 'api_error', 403 ) ) as list( $code, $http_status ) ) {
		foreach ( array( 'job', 'shop' ) as $who ) {
			list( $order, $api ) = ys_refund_record_fixture();
			$api->create_responses = array( new WP_Error( 'http_request_failed', 'Operation timed out' ), new WP_Error( $code, 'Refused', array( 'http_status' => $http_status ) ) );
			ys_refund_record_press( $order, $api );
			$order->refunds = array();
			'job' === $who ? YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 ) : ys_refund_record_press( $order, $api );
			YS_Assert::eq( "unknown refund, then $code for the $who: the shop has to check", array( '9201_refund_1 UNKNOWN', 'remote_status_unresolved' ), array( ys_refund_record_attempt( $order ), $order->get_meta( YSOrderMeta::REFUND_REVIEW )['type'] ?? '' ) );
			YS_Assert::is_true( "unknown refund, then $code for the $who: a note gives the reason", str_contains( implode( "\n", $order->notes ), $code ) );
			$order->refunds = array();
			list( $result ) = ys_refund_record_press( $order, $api );
			YS_Assert::eq( "unknown refund, then $code for the $who: nothing is sent before the shop has checked", array( 'ys_shopline_refund_review', 2 ), array( ys_refund_error_code( $result ), $api->create_calls ) );
			$order->refunds = array();
			YS_Assert::eq( "unknown refund, then $code for the $who: a late notice still ends it", array( true, 1, '', '' ), array( YSRefundReconciliation::handle_webhook( $order, $notice, 'trade.refund.succeeded' ), count( $order->refunds ), ys_refund_record_attempt( $order ), $order->get_meta( YSOrderMeta::REFUND_REVIEW ) ) );
		}
	}

	list( $order, $api ) = ys_refund_record_fixture();
	$api->create_responses = array_fill( 0, 9, new WP_Error( 'http_request_failed', 'Operation timed out' ) );
	ys_refund_record_press( $order, $api );
	$GLOBALS['ys_test_doing_action'] = YSRefundReconciliation::SCHEDULE_HOOK;
	foreach ( range( 0, 6 ) as $stage ) {
		YSRefundReconciliation::reconcile( 9201, '9201_refund_1', $stage );
	}
	$GLOBALS['ys_test_doing_action'] = '';
	YS_Assert::eq( 'SHOPLINE never answers: the shop has to check after the last job', array( 8, 'remote_status_unresolved' ), array( $api->create_calls, $order->get_meta( YSOrderMeta::REFUND_REVIEW )['type'] ?? '' ) );
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 7 );
	YS_Assert::eq( 'while the shop is checking, the hourly check sends no refund', 8, $api->create_calls );
	YS_Assert::eq( 'a late notice still ends it', array( true, '', '' ), array( YSRefundReconciliation::handle_webhook( $order, $notice, 'trade.refund.succeeded' ), ys_refund_record_attempt( $order ), $order->get_meta( YSOrderMeta::REFUND_REVIEW ) ) );

	list( $order, $api ) = ys_refund_record_fixture();
	$api->create_responses = array_fill( 0, 3, array( 'amount' => array( 'value' => 9999, 'currency' => 'TWD' ) ) );
	ys_refund_record_press( $order, $api );
	$order->refunds = array();
	$notes          = count( $order->notes );
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
	YSRefundReconciliation::reconcile( 9201, '9201_refund_1', 0 );
	YS_Assert::eq( 'answer with another amount: the note is written once', array( 'remote_envelope_mismatch', $notes ), array( $order->get_meta( YSOrderMeta::REFUND_REVIEW )['type'] ?? '', count( $order->notes ) ) );

	list( $order, $api ) = ys_refund_record_fixture();
	$api->create_responses = array( new WP_Error( 'http_request_failed', 'Operation timed out' ) );
	ys_refund_record_press( $order, $api );
	YSRefundReconciliation::release_held_lock();
	$GLOBALS['wpdb']->lock_available = false;
	$asked_again = false;
	try {
		YSRefundReconciliation::handle_webhook( $order, $notice, 'trade.refund.succeeded' );
	} catch ( RuntimeException $error ) {
		$asked_again = true;
	}
	YS_Assert::eq( 'notice while the order is locked: SHOPLINE has to send it again', array( true, '9201_refund_1 UNKNOWN' ), array( $asked_again, ys_refund_record_attempt( $order ) ) );
	$GLOBALS['wpdb']->lock_available = true;
	YSRefundReconciliation::handle_webhook( $order, array_merge( $notice, array( 'status' => 'FAILED' ) ), 'trade.refund.failed' );
	YS_Assert::eq( 'notice of a failed refund removes the unfinished record too', array( array(), '' ), array( $order->refunds, ys_refund_record_attempt( $order ) ) );

	echo "== Refund record: another plugin breaks while the review note is written ==\n";

	foreach ( array( 'refused repeat' => array( 0, new WP_Error( '1014', 'Refused', array( 'http_status' => 400 ) ) ), 'last job' => array( 6, new WP_Error( 'http_request_failed', 'Operation timed out' ) ) ) as $name => list( $stage, $answer ) ) {
		list( $order, $api ) = ys_refund_record_fixture();
		$api->create_responses = array( new WP_Error( 'http_request_failed', 'Operation timed out' ), $answer );
		ys_refund_record_press( $order, $api );
		$order->meta[ YSOrderMeta::REFUND_CONFIRMATION_DATA ]['stage'] = $stage;
		$order->note_error               = new RuntimeException( 'Another plugin broke in woocommerce_order_note_added' );
		$GLOBALS['ys_test_doing_action'] = YSRefundReconciliation::SCHEDULE_HOOK;
		try {
			YSRefundReconciliation::reconcile( 9201, '9201_refund_1', $stage );
		} catch ( RuntimeException $error ) {
			unset( $error ); // 排程記為失敗，不影響這裡要看的結果。
		}
		$GLOBALS['ys_test_doing_action'] = '';
		YS_Assert::eq( "$name: the review is saved before the note", array( 'remote_status_unresolved', true ), array( $order->saved_meta[ YSOrderMeta::REFUND_REVIEW ]['type'] ?? '', 7 <= ( $order->saved_meta[ YSOrderMeta::REFUND_CONFIRMATION_DATA ]['stage'] ?? -1 ) ) );
	}

	echo "== Refund record: the safety net never harms the refund ==\n";

	list( $order, $api ) = ys_refund_record_fixture();
	$GLOBALS['ys_test_schedule_result'] = 0;
	list( $result ) = ys_refund_record_press( $order, $api );
	YS_Assert::eq( 'refund succeeds although the job could not be planned', true, $result );
	YS_Assert::eq( 'no alarm for a refund that is fine', '', $order->get_meta( YSOrderMeta::REFUND_REVIEW ) );
	$GLOBALS['ys_test_schedule_result'] = null;

	list( $order, $api ) = ys_refund_record_fixture();
	list( , $record ) = ys_refund_record_press( $order, $api );
	$order->save_error = new RuntimeException( 'Another plugin broke while saving the order' );
	$escaped = false;
	try {
		YSRefundReconciliation::confirm_local_refund( 9201, $record->get_id() );
	} catch ( Throwable $error ) {
		$escaped = true; // WooCommerce 會因此刪掉紀錄。
	}
	YS_Assert::eq( 'finishing never throws into WooCommerce', false, $escaped );
	YSRefundReconciliation::release_held_lock();
}
