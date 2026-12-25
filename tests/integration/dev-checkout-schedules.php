<?php
/**
 * 每一張等待付款確認的訂單都要有自己的排程；查完還沒有結果，也要排得進下一次。
 *
 * 用真的 Action Scheduler 驗證：它的「不重複」只看工作名稱與群組，不看是哪一張訂單。
 *   wp --user=1 eval-file tests/integration/dev-checkout-schedules.php
 */
declare(strict_types=1);

use YangSheep\ShoplinePayment\Handlers\YSPaymentConfirmation;
use YangSheep\ShoplinePayment\Handlers\YSStatusManager;

if (!defined('WP_CLI') || !WP_CLI || 'dev-checkout.wppro.cloud' !== wp_parse_url(home_url(), PHP_URL_HOST)
    || !current_user_can('manage_woocommerce') || true !== apply_filters('pre_wp_mail', null, [])
    || 'yes' !== get_option('ys_shopline_testmode')) {
    throw new RuntimeException('Requires dev-checkout WP-CLI, admin, sandbox and email suppression.');
}

/** SHOPLINE 一直回「處理中」；其他對外連線一律阻擋。 */
add_filter('pre_http_request', static function ($pre, $args, $url) {
    $data = json_decode((string) ($args['body'] ?? ''), true);
    if (!str_ends_with((string) wp_parse_url($url, PHP_URL_PATH), '/trade/payment/get')) {
        return new WP_Error('ys_slp_http_blocked', 'Outbound HTTP blocked by dev-checkout test.');
    }
    return ['headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'body' => (string) wp_json_encode([
        'tradeOrderId' => $data['tradeOrderId'], 'status' => 'PROCESSING', 'paymentMethod' => 'CreditCard',
        'amount' => ['value' => 10000, 'currency' => 'TWD'],
    ])];
}, PHP_INT_MAX, 3);
add_filter('pre_option_woocommerce_allow_tracking', '__return_false');

$pass = 0;
$fail = 0;
$same = static function (string $label, $expected, $actual) use (&$pass, &$fail): void {
    $expected === $actual ? ++$pass : ++$fail;
    WP_CLI::log(($expected === $actual ? 'PASS | ' : 'FAIL | ') . $label
        . ($expected === $actual ? '' : ' | expected ' . wp_json_encode($expected) . ', got ' . wp_json_encode($actual)));
};
$jobs = static fn(int $order_id, string $status = 'pending'): array => array_filter(
    as_get_scheduled_actions(['hook' => YSPaymentConfirmation::SCHEDULE_HOOK, 'status' => $status, 'per_page' => 500], OBJECT),
    static fn($action): bool => $order_id === (int) $action->get_args()[0]
);

$orders = [];
try {
    foreach ([1, 2] as $number) {
        $order = new WC_Order();
        $order->set_created_via('ys-slp-schedules');
        $order->set_currency('TWD');
        $order->set_payment_method('ys_shopline_credit');
        $order->set_total('100');
        $order->save();
        $orders[] = $id = $order->get_id();
        $attempt  = YSPaymentConfirmation::attempt_from_order($order, 'PROCESSING', [], [
            'reference' => $id . '_1', 'trade_order_id' => 'fake-trade-' . $id, 'amount' => 10000, 'currency' => 'TWD',
            'gateway' => 'ys_shopline_credit', 'shopline_method' => 'CreditCard',
        ]);
        $same("order $number enters payment confirmation", true, YSPaymentConfirmation::enter_confirmation($order, $attempt, 'dev_test'));
    }
    $same('both waiting orders have a planned job', [1, 1], array_map(static fn(int $id): int => count($jobs($id)), $orders));
    foreach (array_keys($jobs($orders[0])) as $action_id) {
        ActionScheduler::runner()->process_action($action_id, 'ys-slp-test');
    }
    $stages = static fn(int $id): array => array_map(static fn($action): int => (int) $action->get_args()[2], array_values($jobs($id)));
    $same('next stage is planned from inside the running job', [1], $stages($orders[0]));
    $notes = count(wc_get_order_notes(['order_id' => $orders[0]]));
    foreach ([1, 2, 3] as $time) {
        (new YSStatusManager())->sync_payment_status(wc_get_order($orders[0]));
    }
    $same('hourly sync neither uses up a stage nor adds notes', [[1], 0], [$stages($orders[0]), count(wc_get_order_notes(['order_id' => $orders[0]])) - $notes]);
} finally {
    foreach ($orders as $id) {
        foreach (['pending', 'complete', 'canceled', 'failed'] as $status) {
            foreach (array_keys($jobs($id, $status)) as $action_id) {
                ActionScheduler::store()->delete_action($action_id);
            }
        }
        wc_get_order($id)->delete(true);
        delete_transient('wc_order_' . $id . '_needs_processing');
    }
}
WP_CLI::log("RESULT: $pass PASS / $fail FAIL");
if ($fail) {
    WP_CLI::halt(1);
}
