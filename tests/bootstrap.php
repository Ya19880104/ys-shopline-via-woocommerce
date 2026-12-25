<?php
/**
 * SHOPLINE 契約測試 bootstrap（standalone，無 PHPUnit、無 WordPress）。
 *
 * 直接載入受測純類別（YSTradeStatus 無依賴；YSSessionDTO 僅依賴 YSTradeStatus），
 * 並提供極簡斷言器 YS_Assert。固定命令見 tests/run.php。
 *
 * @package YangSheep\ShoplinePayment\Tests
 */

declare(strict_types=1);

// 受測類別內含 `defined( 'ABSPATH' ) || exit;` 守衛，測試環境先行定義以放行載入。
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct(
			private string $code,
			private string $message = '',
			private $data = null
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
	class WC_Payment_Gateway {
		/** @var string */
		public $id = '';

		/** 設定值 stub：測試子類以 $test_options 供值。 */
		public array $test_options = array();

		public function get_option( string $key, $default = '' ) {
			return $this->test_options[ $key ] ?? $default;
		}
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	// 型別 stub：YSStatusManager::handle_order_status_change 的 \WC_Order type hint 用。
	class WC_Order {}
}

if ( ! class_exists( 'WC_Payment_Tokens' ) ) {
	final class WC_Payment_Tokens {
		/** @var array<int, array<string, array<int, mixed>>> */
		public static array $customer_tokens = array();

		public static function get_customer_tokens( int $user_id, string $gateway_id = '' ): array {
			return self::$customer_tokens[ $user_id ][ $gateway_id ] ?? array();
		}
	}
}

if ( ! class_exists( 'WC_Logger' ) ) {
	class WC_Logger {
		public function log( string $level, string $message, array $context = array() ): void {
			$GLOBALS['ys_test_logs'][] = compact( 'level', 'message', 'context' );
		}
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public bool $lock_available;
		public array $queries = array();

		public function __construct( bool $lock_available = true ) {
			$this->lock_available = $lock_available;
		}

		public function prepare( string $query, ...$args ): string {
			return $query . ' | ' . implode( ' | ', array_map( 'strval', $args ) );
		}

		public function get_var( string $query ) {
			$this->queries[] = $query;
			if ( str_contains( $query, 'GET_LOCK' ) ) {
				return $this->lock_available ? '1' : '0';
			}
			return '1';
		}
	}
}

$GLOBALS['wpdb'] = null;

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string {
		return $text;
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( string $text, string $domain = '' ): string {
		return $text;
	}
}

$GLOBALS['ys_test_options'] = array();
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['ys_test_options'] )
			? $GLOBALS['ys_test_options'][ $name ]
			: $default;
	}
}

$GLOBALS['ys_test_user_meta'] = array();
$GLOBALS['ys_test_users']     = array();

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( int $user_id, string $key = '', bool $single = false ) {
		if ( '' === $key ) {
			return $GLOBALS['ys_test_user_meta'][ $user_id ] ?? array();
		}
		return $GLOBALS['ys_test_user_meta'][ $user_id ][ $key ] ?? ( $single ? '' : array() );
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( int $user_id, string $key, $value ) {
		$GLOBALS['ys_test_user_meta'][ $user_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( int $user_id, string $key, $value = null ): bool {
		if ( ! array_key_exists( $key, $GLOBALS['ys_test_user_meta'][ $user_id ] ?? array() ) ) {
			return false;
		}
		if ( null !== $value && $GLOBALS['ys_test_user_meta'][ $user_id ][ $key ] !== $value ) {
			return false;
		}
		unset( $GLOBALS['ys_test_user_meta'][ $user_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( int $user_id ) {
		return $GLOBALS['ys_test_users'][ $user_id ] ?? false;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, int $flags = 0 ): string {
		return (string) json_encode( $value, $flags );
	}
}

if ( ! function_exists( 'esc_sql' ) ) {
	function esc_sql( string $value ): string {
		return addslashes( $value );
	}
}

if ( ! function_exists( 'wc_get_logger' ) ) {
	function wc_get_logger(): WC_Logger {
		return new WC_Logger();
	}
}

$GLOBALS['ys_test_order'] = null;
$GLOBALS['ys_test_orders'] = array();
$GLOBALS['ys_test_notices'] = array();
$GLOBALS['ys_test_refund_creations'] = array();
$GLOBALS['ys_test_refund_creation_result'] = null;
$GLOBALS['ys_test_actions'] = array();
$GLOBALS['ys_test_filter_registrations'] = array();
$GLOBALS['ys_test_query_vars'] = array();
$GLOBALS['ys_test_logs'] = array();
$GLOBALS['ys_test_admin_menu_pages'] = array();
$GLOBALS['ys_test_admin_submenu_pages'] = array();
$GLOBALS['ys_test_enqueued_styles'] = array();
$GLOBALS['ys_test_enqueued_scripts'] = array();

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['ys_test_actions'][] = compact( 'hook', 'callback', 'priority', 'accepted_args' );
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['ys_test_filter_registrations'][] = compact( 'hook', 'callback', 'priority', 'accepted_args' );
		$GLOBALS['ys_test_filters'][ $hook ][] = $callback;
	}
}

if ( ! function_exists( 'add_menu_page' ) ) {
	function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null ): string {
		$GLOBALS['ys_test_admin_menu_pages'][] = compact(
			'page_title',
			'menu_title',
			'capability',
			'menu_slug',
			'callback',
			'icon_url',
			'position'
		);
		return 'toplevel_page_' . $menu_slug;
	}
}

if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ): string {
		$GLOBALS['ys_test_admin_submenu_pages'][] = compact(
			'parent_slug',
			'page_title',
			'menu_title',
			'capability',
			'menu_slug',
			'callback',
			'position'
		);
		return $parent_slug . '_page_' . $menu_slug;
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( string $handle ): void {
		$GLOBALS['ys_test_enqueued_styles'][] = $handle;
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( string $handle ): void {
		$GLOBALS['ys_test_enqueued_scripts'][] = $handle;
	}
}

if ( ! function_exists( 'get_query_var' ) ) {
	function get_query_var( string $name, $default = '' ) {
		return $GLOBALS['ys_test_query_vars'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ): int {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( string $text, string $domain = '' ): void {
		echo esc_html( $text );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $value ): string {
		return (string) $value;
	}
}

if ( ! function_exists( 'wc_get_account_endpoint_url' ) ) {
	function wc_get_account_endpoint_url( string $endpoint ): string {
		return '/my-account/' . $endpoint . '/';
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $order_id ) {
		return $GLOBALS['ys_test_order'];
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	function wc_get_orders( array $args = array() ): array {
		return $GLOBALS['ys_test_orders'];
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ): string {
		return trim( (string) $value );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
	}
}

if ( ! function_exists( 'wc_add_notice' ) ) {
	function wc_add_notice( string $message, string $type = 'success' ): void {
		$GLOBALS['ys_test_notices'][] = array( $type, $message );
	}
}

if ( ! function_exists( 'wc_price' ) ) {
	function wc_price( $amount ): string {
		return 'NT$' . number_format( (float) $amount, 2, '.', '' );
	}
}

if ( ! class_exists( 'YS_Test_Refund_Object' ) ) {
	final class YS_Test_Refund_Object {
		private static int $next_id = 7001;
		public int $id;
		public array $meta = array();
		public int $save_count = 0;

		public function __construct( ?int $id = null ) {
			$this->id = $id ?? self::$next_id++;
		}

		public function get_parent_id(): int {
			return 9201;
		}

		public function get_id(): int {
			return $this->id;
		}

		public function get_meta( string $key ) {
			return $this->meta[ $key ] ?? '';
		}

		public function update_meta_data( string $key, $value ): void {
			$this->meta[ $key ] = $value;
		}

		public function save(): void {
			$this->save_count++;
		}

		public function delete( bool $force_delete = false ): bool {
			$order          = $GLOBALS['ys_test_order'];
			$order->refunds = array_values( array_filter( $order->refunds, fn( $refund ): bool => $refund !== $this ) );
			return true;
		}
	}
}

if ( ! function_exists( 'wc_create_refund' ) ) {
	function wc_create_refund( array $args = array() ) {
		$GLOBALS['ys_test_refund_creations'][] = $args;
		if ( $GLOBALS['ys_test_stale_refund_total'] ) {
			return new WP_Error( 'error', 'Invalid refund amount.' );
		}
		if ( $GLOBALS['ys_test_refund_creation_result'] instanceof Throwable ) {
			throw $GLOBALS['ys_test_refund_creation_result'];
		}
		if ( is_wp_error( $GLOBALS['ys_test_refund_creation_result'] ) ) {
			return $GLOBALS['ys_test_refund_creation_result'];
		}

		$refund = new YS_Test_Refund_Object();
		if ( class_exists( 'YangSheep\\ShoplinePayment\\Handlers\\YSRefundReconciliation' ) ) {
			\YangSheep\ShoplinePayment\Handlers\YSRefundReconciliation::capture_refund_request( $refund, $args );
		}
		$refund->save();
		if ( isset( $GLOBALS['ys_test_order']->refunds ) && is_array( $GLOBALS['ys_test_order']->refunds ) ) {
			$GLOBALS['ys_test_order']->refunds[] = $refund;
		}
		return $refund;
	}
}

// WooCommerce 刪除退款時不清「已退總額」的快取；持久快取會把已經刪掉的那筆算進去。
$GLOBALS['ys_test_stale_refund_total'] = false;
if ( ! class_exists( 'WC_Cache_Helper' ) ) {
	class WC_Cache_Helper {
		public static function invalidate_cache_group( $group ): void {
			$GLOBALS['ys_test_stale_refund_total'] = 'orders' === $group ? false : $GLOBALS['ys_test_stale_refund_total'];
		}
	}
}

$GLOBALS['ys_test_stock_calls'] = array(
	'direct'   => 0,
	'maybe'    => 0,
	'increase' => 0,
);

if ( ! function_exists( 'wc_reduce_stock_levels' ) ) {
	function wc_reduce_stock_levels( $order_id ): void {
		$GLOBALS['ys_test_stock_calls']['direct']++;
	}
}

if ( ! function_exists( 'wc_maybe_reduce_stock_levels' ) ) {
	function wc_maybe_reduce_stock_levels( $order_id ): void {
		$GLOBALS['ys_test_stock_calls']['maybe']++;
	}
}

if ( ! function_exists( 'wc_maybe_increase_stock_levels' ) ) {
	function wc_maybe_increase_stock_levels( $order_id ): void {
		$GLOBALS['ys_test_stock_calls']['increase']++;
	}
}

// --- get_sdk_config 依賴 stubs（YSCreditInstallment SDK 契約用）---

$GLOBALS['ys_test_user_id'] = 0;

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) $GLOBALS['ys_test_user_id'];
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user(): object {
		return (object) array( 'display_name' => 'Test Admin' );
	}
}

if ( ! function_exists( 'is_add_payment_method_page' ) ) {
	function is_add_payment_method_page(): bool {
		return false;
	}
}

if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'TWD';
	}
}

$GLOBALS['ys_test_filters'] = array();

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $tag, $value, ...$args ) {
		foreach ( $GLOBALS['ys_test_filters'][ $tag ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}

$GLOBALS['ys_test_registered_statuses'] = array();

if ( ! function_exists( 'register_post_status' ) ) {
	function register_post_status( string $status, array $args ): void {
		$GLOBALS['ys_test_registered_statuses'][ $status ] = $args;
	}
}

if ( ! function_exists( '_n_noop' ) ) {
	function _n_noop( string $singular, string $plural, string $domain = '' ): array {
		return compact( 'singular', 'plural', 'domain' );
	}
}

if ( ! class_exists( 'YSShoplinePayment' ) ) {
	final class YSShoplinePayment {
		public static $test_api = null;

		public static function get_api() {
			return self::$test_api;
		}

		public static function get_sdk_amount( $raw ): int {
			return (int) round( (float) $raw * 100 );
		}
		public static function get_formatted_amount( $raw, $currency = 'TWD' ): int {
			return (int) round( (float) $raw * 100 );
		}
	}
}

$GLOBALS['ys_test_scheduled_actions'] = array();
$GLOBALS['ys_test_schedule_result'] = null;
$GLOBALS['ys_test_is_renewal_order'] = false;

if ( ! function_exists( 'wcs_order_contains_renewal' ) ) {
	function wcs_order_contains_renewal( $order ): bool {
		return (bool) $GLOBALS['ys_test_is_renewal_order'];
	}
}

// 測試裡直接呼叫 reconcile() 等於每小時同步；要當作排程執行時，先把這個變數設成掛鉤名稱。
$GLOBALS['ys_test_doing_action'] = '';
if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( ?string $hook = null ): bool {
		return $hook === $GLOBALS['ys_test_doing_action'];
	}
}

if ( ! function_exists( 'as_has_scheduled_action' ) ) {
	function as_has_scheduled_action( string $hook, array $args = array(), string $group = '' ) {
		foreach ( $GLOBALS['ys_test_scheduled_actions'] as $action ) {
			if ( $hook === $action['hook'] && $args === $action['args'] && $group === $action['group'] ) {
				return 1;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ): int {
		if ( null !== $GLOBALS['ys_test_schedule_result'] ) {
			return (int) $GLOBALS['ys_test_schedule_result'];
		}
		// 和真的 Action Scheduler 一樣：$unique 只比對 hook 與 group，不看參數，執行中的工作也算。
		foreach ( $unique ? $GLOBALS['ys_test_scheduled_actions'] : array() as $action ) {
			if ( $hook === $action['hook'] && $group === $action['group'] ) {
				return 0;
			}
		}
		$GLOBALS['ys_test_scheduled_actions'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique', 'priority' );
		return count( $GLOBALS['ys_test_scheduled_actions'] );
	}
}

if ( ! class_exists( 'YangSheep\ShoplinePayment\Api\YSShoplineRequester' ) ) {
	final class YS_Test_Shopline_Requester {
		public static function redact_sensitive( $value ) {
			return $value;
		}
	}
	class_alias( YS_Test_Shopline_Requester::class, 'YangSheep\ShoplinePayment\Api\YSShoplineRequester' );
}

if ( ! class_exists( 'YS_Test_Cart' ) ) {
	final class YS_Test_Cart {
		public int $empty_calls = 0;
		/** @var float 供 get_sdk_config 金額來源 stub */
		public float $total = 5000.0;

		public function empty_cart(): void {
			$this->empty_calls++;
		}

		public function get_total( string $context = 'view' ): float {
			return $this->total;
		}
	}
}

if ( ! class_exists( 'YS_Test_Mailer' ) ) {
	final class YS_Test_Mailer {
		/** @var array<string, object> */
		public array $emails = array();

		public function wrap_message( string $heading, string $body ): string {
			return '<h1>' . $heading . '</h1><p>' . $body . '</p>';
		}

		/** @return array<string, object> */
		public function get_emails(): array {
			return $this->emails;
		}
	}
}

if ( ! class_exists( 'YS_Test_WC' ) ) {
	final class YS_Test_WC {
		public YS_Test_Cart $cart;
		public YS_Test_Mailer $mailer;

		public function __construct() {
			$this->cart = new YS_Test_Cart();
			$this->mailer = new YS_Test_Mailer();
		}

		public function mailer(): YS_Test_Mailer {
			return $this->mailer;
		}
	}
}

$GLOBALS['ys_test_mails'] = array();

if ( ! function_exists( 'wc_mail' ) ) {
	function wc_mail( string $to, string $subject, string $message, string $headers = '' ): bool {
		$GLOBALS['ys_test_mails'][] = compact( 'to', 'subject', 'message', 'headers' );
		return true;
	}
}

if ( ! function_exists( 'WC' ) ) {
	function WC() {
		static $wc = null;
		if ( null === $wc ) {
			$wc = new YS_Test_WC();
		}
		return $wc;
	}
}

$ys_src = dirname( __DIR__ ) . '/src';
require_once $ys_src . '/Api/YSApiException.php';
require_once $ys_src . '/Api/YSApiPartialSuccessException.php';
require_once $ys_src . '/Utils/YSTradeStatus.php';
require_once $ys_src . '/Utils/YSRefundStatus.php';
require_once $ys_src . '/Utils/YSConfirmationPolicy.php';
require_once $ys_src . '/Utils/YSApiError.php';
require_once $ys_src . '/Utils/YSLogger.php';
require_once $ys_src . '/Api/YSApi.php';
require_once $ys_src . '/Utils/YSOrderMeta.php';
require_once $ys_src . '/Utils/YSPaymentEvidence.php';
require_once $ys_src . '/Handlers/YSRefundReconciliation.php';
require_once $ys_src . '/DTOs/YSPaymentDTO.php';
require_once $ys_src . '/DTOs/YSSessionDTO.php';
require_once $ys_src . '/Customer/YSCustomer.php';
require_once $ys_src . '/Customer/YSSubscriptionBinding.php';
require_once $ys_src . '/Handlers/YSRedirectHandler.php';
require_once $ys_src . '/Gateways/YSGatewayBase.php';
require_once $ys_src . '/Gateways/YSCreditSubscription.php';
require_once $ys_src . '/Gateways/YSVirtualAccount.php';
require_once $ys_src . '/Gateways/YSCreditInstallment.php';
require_once $ys_src . '/Handlers/YSStatusManager.php';
require_once $ys_src . '/Handlers/YSPaymentConfirmation.php';
require_once $ys_src . '/Handlers/YSWebhookHandler.php';
require_once $ys_src . '/Admin/YSOrderPaymentAdmin.php';
require_once $ys_src . '/Admin/YSAdminSettings.php';
require_once $ys_src . '/Frontend/YSOrderDisplay.php';

/**
 * 極簡斷言器：累計 pass/fail，逐筆輸出，最終以 exit code 回報。
 */
final class YS_Assert {

	/** @var int */
	public static $pass = 0;
	/** @var int */
	public static $fail = 0;
	/** @var string[] */
	public static $failures = array();

	/**
	 * 嚴格相等斷言（===）。
	 *
	 * @param string $name     案名。
	 * @param mixed  $expected 期望值。
	 * @param mixed  $actual   實際值。
	 * @return void
	 */
	public static function eq( string $name, $expected, $actual ): void {
		if ( $expected === $actual ) {
			self::$pass++;
			echo 'PASS | ' . $name . "\n";
			return;
		}
		self::$fail++;
		self::$failures[] = $name;
		echo 'FAIL | ' . $name . ' | expected=' . var_export( $expected, true ) . ' got=' . var_export( $actual, true ) . "\n";
	}

	/**
	 * 真值斷言。
	 *
	 * @param string $name 案名。
	 * @param mixed  $cond 條件。
	 * @return void
	 */
	public static function is_true( string $name, $cond ): void {
		self::eq( $name, true, (bool) $cond );
	}

	/**
	 * 期望拋出例外。
	 *
	 * @param string   $name 案名。
	 * @param callable $fn   受測封包。
	 * @return void
	 */
	public static function throws( string $name, callable $fn ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			self::$pass++;
			echo 'PASS | ' . $name . "\n";
			return;
		}
		self::$fail++;
		self::$failures[] = $name;
		echo 'FAIL | ' . $name . ' | expected exception, none thrown' . "\n";
	}

	/**
	 * 輸出彙總並以 exit code 結束（0＝全過、1＝有失敗）。
	 *
	 * @return void
	 */
	public static function summary_exit(): void {
		echo "----\n";
		echo 'RESULT: ' . self::$pass . ' PASS / ' . self::$fail . " FAIL\n";
		exit( self::$fail > 0 ? 1 : 0 );
	}
}
