<?php
/**
 * Woomp 整合測試啟動檔案
 *
 * 載入 WordPress 測試套件、WooCommerce 與 Woomp 外掛，
 * 並設定測試所需的預設選項。
 *
 * @package Woomp\Tests
 */

// 定義外掛根目錄路徑。
define( 'WOOMP_PLUGIN_DIR_TEST', dirname( dirname( __DIR__ ) ) . '/' );

// 嘗試取得 WordPress 測試套件路徑（wp-env 預設路徑）。
$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	// wp-env 預設路徑（新版在 /wordpress-phpunit，舊版在 /tmp/wordpress-tests-lib）。
	$fallback_dirs = [
		'/wordpress-phpunit',
		'/tmp/wordpress-tests-lib',
	];
	foreach ( $fallback_dirs as $dir ) {
		if ( file_exists( $dir . '/includes/functions.php' ) ) {
			$_tests_dir = $dir;
			break;
		}
	}
}

if ( ! $_tests_dir || ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	// 嘗試 Local by Flywheel / 其他環境的備用路徑。
	$_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
}

if ( ! $_tests_dir || ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "無法找到 WordPress 測試套件。請設定 WP_TESTS_DIR 環境變數。\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// 關閉 WooCommerce 的 SQL 交易：WP_UnitTestCase 每個測試都包在一個交易裡、結束時 ROLLBACK。
// wc_transaction_query('start') 送出的 START TRANSACTION 會隱含 COMMIT 這個外層交易
// （例如 wcs_create_renewal_order() 經 WCS_SQL_Transaction），測試建立的付款 token、HPOS 訂單因此永久留在 DB。
// _delete_all_data() 只清 WP 核心資料表，token 會一路殘留；下一輪 wp_users 重建後 user ID 重新編號，
// 撞號的新客戶就會「多出」別的測試的 token（T-N5「只有一張 token」偶發失敗的根因）。
if ( ! defined( 'WC_USE_TRANSACTIONS' ) ) {
	define( 'WC_USE_TRANSACTIONS', false );
}

// 載入 WordPress 測試套件的 functions.php，以便在載入 WordPress 前註冊外掛。
require_once $_tests_dir . '/includes/functions.php';

/**
 * 在 WordPress 測試初始化時手動載入 WooCommerce 與 Woomp。
 */
function _manually_load_plugins() {
	// 設定模組載入所需的預設選項。
	$default_options = array(
		'wc_woomp_enabled_payuni_gateway'       => 'yes',
		'wc_woomp_enabled_ecpay_invoice'        => 'yes',
		'wc_woomp_enabled_ezpay_invoice'        => 'yes',
		'wc_woomp_setting_paynow_gateway'       => 'yes',
		'wc_woomp_setting_paynow_shipping'      => 'yes',
		'wc_settings_tab_active_paynow_einvoice' => 'yes',
		'ry_wt_enabled_ecpay_gateway'           => 'yes',
		'ry_wt_enabled_ecpay_shipping'          => 'yes',
		'ry_wt_enabled_newebpay_gateway'        => 'yes',
		'ry_wt_enabled_newebpay_shipping'       => 'yes',
		'ry_wt_enabled_smilepay_gateway'        => 'yes',
		'ry_wt_enabled_smilepay_shipping'       => 'yes',
	);

	foreach ( $default_options as $key => $value ) {
		update_option( $key, $value );
	}

	// 載入 WooCommerce（支援不同目錄名稱）。
	$wc_candidates = [
		WP_PLUGIN_DIR . '/woocommerce/woocommerce.php',
		WP_PLUGIN_DIR . '/woocommerce.latest-stable/woocommerce.php',
	];
	// 動態搜尋 woocommerce*/woocommerce.php。
	$wc_glob = glob( WP_PLUGIN_DIR . '/woocommerce*/woocommerce.php' );
	if ( $wc_glob ) {
		$wc_candidates = array_merge( $wc_candidates, $wc_glob );
	}
	foreach ( array_unique( $wc_candidates ) as $wc_dir ) {
		if ( file_exists( $wc_dir ) ) {
			require $wc_dir;
			break;
		}
	}

	// 載入 WooCommerce Subscriptions（若存在）：PayUni V3 定期定額測試需要真正的 WC_Subscription。
	// 必須在 WooCommerce 之後（WCS 依 WC_VERSION 檢查相依）、woomp 之前（woomp 依 WCS 是否存在註冊 hook）。
	$wcs_file = WP_PLUGIN_DIR . '/woocommerce-subscriptions/woocommerce-subscriptions.php';
	if ( file_exists( $wcs_file ) ) {
		require $wcs_file;
	}

	// 載入 Woomp 主外掛檔案。
	require WOOMP_PLUGIN_DIR_TEST . 'woomp.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugins' );

// 載入 WordPress 測試套件。
require $_tests_dir . '/includes/bootstrap.php';

// 確保 WooCommerce 已安裝測試用資料表等。
if ( class_exists( 'WC_Install' ) ) {
	WC_Install::install();
	// 全新資料庫第一次安裝時，WC 只更新 WP_Roles::$roles，記憶體裡的角色物件（role_objects）仍是舊的，
	// 管理員會沒有 shop_order 權限（REST 回 403）。重新從資料庫載入。
	wp_roles()->for_site();
}

// 重新載入角色：WC 安裝時用 $wp_roles->add_cap() 加權限，同一個請求裡已建立的角色物件不會更新，
// 全新資料庫第一次跑時，管理員與商店經理會沒有訂單權限（網站的下一個請求就會重新載入，不受影響）。
$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
wp_roles();

// 清掉前幾輪殘留的付款 token：WP 測試安裝每輪重建 wp_users（user ID 從頭編號），
// 但不會清 WC 資料表；舊 token 的 user_id 會撞到本輪新建的測試客戶。
global $wpdb;
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'woocommerce_payment_tokens' ) ) ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_payment_tokenmeta" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_payment_tokens" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
