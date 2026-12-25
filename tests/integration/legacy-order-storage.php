<?php
/**
 * 用 wp --require=這個檔案 執行時，這一次改用舊的訂單儲存方式（只在記憶體裡改，不動網站設定）。
 */
foreach (['woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled'] as $name) {
    WP_CLI::add_wp_hook('pre_option_' . $name, static fn() => 'no');
}
