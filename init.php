<?php

/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
define( 'WOOMP_VERSION', '3.5.42' );
define( 'WOOMP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WOOMP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WOOMP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WOOMP_ACTIVE_PLUGINS', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) );

if ( ! function_exists( 'woomp_get_log_file_path' ) ) {
	/**
	 * 取得日誌位置說明文字（設定頁顯示用）
	 *
	 * WooCommerce 8.6 起 wc_get_log_file_path() 已棄用（WP_DEBUG 下會出現棄用訊息），
	 * 新版改顯示日誌目錄與檔名格式；舊版維持原本的完整路徑。
	 *
	 * @param string $source 日誌來源（handle）.
	 * @return string
	 */
	function woomp_get_log_file_path( $source ) {
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.6.0', '<' ) && function_exists( 'wc_get_log_file_path' ) ) {
			return wc_get_log_file_path( $source );
		}
		$dir = defined( 'WC_LOG_DIR' ) ? WC_LOG_DIR : '';
		return $dir . sanitize_file_name( $source ) . '-*.log';
	}
}


// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}


/**
 * Check WooCommerce exist
 */
// 檢查 WooCommerce 是否存在（支援不同目錄名稱，如 wp-env 的 woocommerce.latest-stable）。
$woomp_wc_active = class_exists( 'WooCommerce' );
if ( ! $woomp_wc_active ) {
	$active_plugins = apply_filters( 'active_plugins', get_option( 'active_plugins' ) );
	foreach ( $active_plugins as $plugin ) {
		if ( strpos( $plugin, 'woocommerce.php' ) !== false ) {
			$woomp_wc_active = true;
			break;
		}
	}
}
if ( ! $woomp_wc_active ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	function require_woocommerce_notice() {
		echo '<div class="error"><p>好用版擴充啟用失敗，需要安裝並啟用 WooCommerce 5.3 以上版本。</p></div>';
	}

	if ( is_plugin_active( plugin_basename( __FILE__ ) ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		add_action( 'admin_notices', 'require_woocommerce_notice' );

		return;
	}
	add_action( 'admin_notices', 'require_woocommerce_notice' );

	return;
}

/**
 * 載入 Composer 依賴，但不載入 guzzle 7 的 functions_include.php（已棄用的全域函式，Woomp 沒有用到）。
 *
 * Composer 以相同的檔案代碼判斷「這個檔案載過了沒」，guzzle 6 和 7 的代碼一樣。Woomp 先載入 guzzle 7 的函式後，
 * 同站帶 guzzle 6 的外掛就不會再載入自己的函式，guzzle 6 的類別會呼叫到 guzzle 7 的函式而 fatal。
 * 所以載入期間先標記為已載入，載完再拿掉標記，讓其他外掛照常載入自己的版本（issue #181）。
 */
$woomp_guzzle_functions_id     = '37a3dc5111fe8f707ab4c132ef1dbc62'; // md5( 'guzzlehttp/guzzle:src/functions_include.php' )
$woomp_guzzle_functions_loaded = ! empty( $GLOBALS['__composer_autoload_files'][ $woomp_guzzle_functions_id ] );

$GLOBALS['__composer_autoload_files'][ $woomp_guzzle_functions_id ] = true;
require WOOMP_PLUGIN_DIR . 'vendor/autoload.php';
if ( ! $woomp_guzzle_functions_loaded ) {
	unset( $GLOBALS['__composer_autoload_files'][ $woomp_guzzle_functions_id ] );
}
unset( $woomp_guzzle_functions_id, $woomp_guzzle_functions_loaded );


/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-woomp-activator.php
 */
function activate_woomp() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-woomp-activator.php';
	Woomp_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-woomp-deactivator.php
 */
function deactivate_woomp() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-woomp-deactivator.php';
	Woomp_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'activate_woomp' );
register_deactivation_hook( __FILE__, 'deactivate_woomp' );

/**
 * HPOS 相容性工具類別
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-woomp-hpos-helper.php';

/**
 * 金流回呼共用驗證
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-woomp-payment-callback-guard.php';

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-woomp.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function run_woomp() {
	$plugin = new Woomp();
	$plugin->run();
}

run_woomp();



/**
 * 指定 WC 結帳頁模板路徑
 *
 * @param string $template Default template file path.
 * @param string $template_name Template file slug.
 * @param string $template_path Template file name.
 *
 * @return string The new Template file path.
 */
if ( in_array( get_option( 'wc_woomp_setting_mode', 1 ), [ 'onepage', 'twopage', 'onepage_v2' ], true ) ) {
	add_filter( 'wc_get_template', 'intercept_wc_template', 99, 3 );
	function intercept_wc_template( $template, $template_name, $template_path ) {
		$template_directory = trailingslashit( plugin_dir_path( __FILE__ ) ) . 'woocommerce/';
		$path               = $template_directory . $template_name;

		return file_exists( $path ) ? $path : $template;
	}
}


/**
 * 引入 ry-woocommerce-tools
 */

if ( ! defined( 'RY_WT_VERSION' ) ) {
	define( 'RY_WT_VERSION', '1.0.0' );
	define( 'RY_WT_PLUGIN_URL', plugin_dir_url( __FILE__ ) . 'includes/ry-woocommerce-tools/' );
	define( 'RY_WT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) . 'includes/ry-woocommerce-tools/' );
	define( 'RY_WT_PLUGIN_BASENAME', plugin_basename( __FILE__ ) . 'includes/ry-woocommerce-tools/' );

	require_once RY_WT_PLUGIN_DIR . 'class.ry-wt.main.php';

	register_activation_hook( __FILE__, [ 'RY_WT', 'plugin_activation' ] );
	register_deactivation_hook( __FILE__, [ 'RY_WT', 'plugin_deactivation' ] );
	// 改用 plugins_loaded 載入，避免 WooCommerce Blocks 在 init:5 提前
	// 初始化 WC_Payment_Gateways 後，綠界 gateway 的 add_filter 來不及生效。
	// 詳見 issue #99。
	add_action( 'plugins_loaded', [ 'RY_WT', 'ry_init' ], 20 );
	add_action( 'init', [ 'RY_WT', 'load_plugin_textdomain_ry_woocommerce_tools' ] );

}

/**
 * 引入 paynow-payment
 */
if ( ! defined( 'PAYNOW_PLUGIN_URL' ) && 'yes' === get_option( 'wc_woomp_setting_paynow_gateway' ) ) {
	define( 'PAYNOW_PLUGIN_URL', plugin_dir_url( __FILE__ ) . 'includes/paynow-payment/' );
	define( 'PAYNOW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) . 'includes/paynow-payment/' );
	define( 'PAYNOW_BASENAME', plugin_basename( __FILE__ ) . 'includes/paynow-payment/' );

	/**
	 * Run PayNow Payment plugin.
	 *
	 * @return void
	 */
	function run_paynow_payment() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			wp_die( 'WC_Payment_Gateway not found' );
		}

		require_once PAYNOW_PLUGIN_DIR . 'includes/class-paynow-payment.php';
		Paynow_Payment::init();
	}

	add_action( 'init', 'run_paynow_payment', 30 );
}

/**
 * 引入 paynow-shipping
 */
if ( ! defined( 'PAYNOW_SHIPPING_PLUGIN_URL' ) && 'yes' === get_option( 'wc_woomp_setting_paynow_shipping' ) ) {
	define( 'PAYNOW_SHIPPING_PLUGIN_URL', plugin_dir_url( __FILE__ ) . 'includes/paynow-shipping/' );
	define( 'PAYNOW_SHIPPING_PLUGIN_DIR', plugin_dir_path( __FILE__ ) . 'includes/paynow-shipping/' );
	define( 'PAYNOW_SHIPPING_BASENAME', plugin_basename( __FILE__ ) . 'includes/paynow-shipping/' );
	define( 'PAYNOW_SHIPPING_TEMPLATE_DIR', plugin_dir_path( __FILE__ ) . 'includes/paynow-shipping//templates/' );

	/**
	 * Add PayNow shipping methods.
	 *
	 * @param array $methods Payment methods.
	 *
	 * @return array
	 */
	function add_paynow_shipping_methods( $methods ) {
		$methods['paynow_shipping_c2c_711']    = 'PayNow_Shipping_C2C_711';
		$methods['paynow_shipping_c2c_family'] = 'PayNow_Shipping_C2C_Family';
		$methods['paynow_shipping_c2c_hilife'] = 'PayNow_Shipping_C2C_Hilife';
		$methods['paynow_shipping_hd_tcat']    = 'PayNow_Shipping_HD_TCat';

		return $methods;
	}


	/**
	 * Initialize PayNow shipping.
	 *
	 * @return void
	 */
	function run_paynow_shipping() {
		if ( ! class_exists( 'WC_Shipping_Method' ) ) {
			return;
		}

		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/class-paynow-shipping.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/admin/meta-boxes/class-paynow-shipping-order-meta-box.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/admin/meta-boxes/class-paynow-shipping-order-admin.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/utils/class-paynow-shipping-logistic-service.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/utils/class-paynow-shipping-order-meta.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/utils/class-paynow-shipping-status.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/utils/paynow-shipping-functions.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/abstract-paynow-shipping.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/class-paynow-shipping-c2c-711.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/class-paynow-shipping-c2c-family.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/class-paynow-shipping-c2c-hilife.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/class-paynow-shipping-hd-tcat.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/api/class-paynow-shipping-request.php';
		include_once PAYNOW_SHIPPING_PLUGIN_DIR . 'includes/shippings/api/class-paynow-shipping-response.php';

		add_filter( 'woocommerce_shipping_methods', 'add_paynow_shipping_methods' );

		PayNow_Shipping_Order_Admin::instance();
		PayNow_Shipping::init();
		PayNow_Shipping_Request::init();
		PayNow_Shipping_Response::init();
	}

	add_action( 'plugins_loaded', 'run_paynow_shipping' );
}

/**
 * 引入電子發票權限檢查與防重複開立
 */
require_once WOOMP_PLUGIN_DIR . 'includes/class-woomp-invoice-permission.php';
require_once WOOMP_PLUGIN_DIR . 'includes/class-woomp-invoice-issuer.php';
require_once WOOMP_PLUGIN_DIR . 'includes/class-woomp-invoice-data.php';

/**
 * 引入 paynow-invoice
 */
if ( ! defined( 'PAYNOW_EINVOICE_PLUGIN_URL' ) && 'yes' === get_option( 'wc_settings_tab_active_paynow_einvoice' ) ) {
	define( 'PAYNOW_EINVOICE_PLUGIN_URL', plugin_dir_url( __FILE__ ) . 'includes/paynow-einvoice/' );
	define( 'PAYNOW_EINVOICE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) . 'includes/paynow-einvoice/' );
	define( 'PAYNOW_EINVOICE_BASENAME', plugin_basename( __FILE__ ) . 'includes/paynow-einvoice/' );

	/**
	 * Currently plugin version.
	 * Start at version 1.0.0 and use SemVer - https://semver.org
	 * Rename this for your plugin and update it as you release new versions.
	 */
	define( 'PAYNOW_EINVOICE_VERSION', '1.0.0' );

	/**
	 * The code that runs during plugin activation.
	 * This action is documented in includes/class-paynow-einvoice-activator.php
	 */
	function activate_paynow_einvoice() {
		require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/class-paynow-einvoice-activator.php';
		Paynow_Einvoice_Activator::activate();
	}

	/**
	 * The code that runs during plugin deactivation.
	 * This action is documented in includes/class-paynow-einvoice-deactivator.php
	 */
	function deactivate_paynow_einvoice() {
		require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/class-paynow-einvoice-deactivator.php';
		Paynow_Einvoice_Deactivator::deactivate();
	}

	register_activation_hook( __FILE__, 'activate_paynow_einvoice' );
	register_deactivation_hook( __FILE__, 'deactivate_paynow_einvoice' );

	/**
	 * The core plugin class that is used to define internationalization,
	 * admin-specific hooks, and public-facing site hooks.
	 */
	require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/class-paynow-einvoice.php';


	/**
	 * Begins execution of the plugin.
	 *
	 * Since everything within the plugin is registered via hooks,
	 * then kicking off the plugin from this point in the file does
	 * not affect the page life cycle.
	 *
	 * @since    1.0.0
	 */
	function run_paynow_einvoice() {
		$plugin = new Paynow_Einvoice();
		$plugin->run();
	}

	run_paynow_einvoice();
}

/**
 * 引入 line-pay
 */
require_once WOOMP_PLUGIN_DIR . 'includes/line-pay-for-woo/line-pay-for-woo.php';

/**
 * 引入 wmp-ecpay-invoice
 */
require_once WOOMP_PLUGIN_DIR . 'includes/woomp-ecpay-invoice/woomp-ecpay-invoice.php';

/**
 * 引入 wmp-ezpay-invoice
 */
require_once WOOMP_PLUGIN_DIR . 'includes/woomp-ezpay-invoice/woomp-ezpay-invoice.php';

/**
 * 引入 woomp-paynow-shipping
 */
if ( ! defined( 'WOOMP_PAYNOW_SHIPPING_PLUGIN_URL' ) && 'yes' === get_option( 'wc_woomp_setting_paynow_shipping' ) ) {
	define( 'WOOMP_PAYNOW_SHIPPING_PLUGIN_URL', plugin_dir_url( __FILE__ ) . 'includes/woomp-paynow-shipping/' );
	define( 'WOOMP_PAYNOW_SHIPPING_PLUGIN_DIR', plugin_dir_path( __FILE__ ) . 'includes/woomp-paynow-shipping/' );
	define( 'WOOMP_PAYNOW_SHIPPING_BASENAME', plugin_basename( __FILE__ ) . 'includes/woomp-paynow-shipping/' );
	define( 'WOOMP_PAYNOW_SHIPPING_VERSION', '1.0.0' );

	require_once WOOMP_PLUGIN_DIR . 'includes/woomp-paynow-shipping/woomp-paynow-shipping.php';
}

/**
 * 引入支付連
 */
if ( ! in_array(
	'PChomePay-Cart-for-WooCommerce/pchomepay.php',
	WOOMP_ACTIVE_PLUGINS,
	true
) && ! in_array( 'PChomePay-Cart-for-WooCommerce-master/pchomepay.php', WOOMP_ACTIVE_PLUGINS, true ) ) {
	require_once WOOMP_PLUGIN_DIR . 'includes/PChomePay-Cart-for-WooCommerce/PChomePay.php';
}

if ( in_array( 'woomp/woomp.php', WOOMP_ACTIVE_PLUGINS, true ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( is_plugin_active( 'PChomePay-Cart-for-WooCommerce/pchomepay.php' ) || is_plugin_active( 'PChomePay-Cart-for-WooCommerce/pchomepay-master.php' ) ) {
		deactivate_plugins( 'PChomePay-Cart-for-WooCommerce/pchomepay.php' );
		deactivate_plugins( 'PChomePay-Cart-for-WooCommerce/pchomepay-master.php' );
		function require_woocommerce_notice() {
			echo '<div class="notice notice-warning"><p>PChomePay Gateway for WooCommerce 已停用，請使用好用版擴充支付連金流</p></div>';
		}

		add_action( 'admin_notices', 'require_woocommerce_notice' );

		return;
	}
}

/**
 * 引入統一金物流
 */
require_once WOOMP_PLUGIN_DIR . 'includes/payuni/payuni.php';

/**
 * 添加統一金信用法付款描述
 */
\add_action( 'woocommerce_credit_card_form_start', 'add_payment_description', 10 );

function add_payment_description( string $payment_method_id ): void {
	$payment_gateways        = \WC()->payment_gateways()->payment_gateways();
	$selected_payment_method = $payment_gateways[ $payment_method_id ] ?? null;

	if (method_exists($selected_payment_method, 'get_description')) {
		$description = $selected_payment_method?->get_description();

		if ( $description ) {
			echo \wpautop( \wptexturize( $description ) );
		}
	}
}


/**
 * 套件更新機制
 */
\add_action( 'plugins_loaded', 'woomp_plugin_update_checker', 10 );


function woomp_plugin_update_checker(): void {

	try {
		$update_checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
			'https://github.com/zenbuapps/woomp',
			WOOMP_PLUGIN_DIR . 'woomp.php',
			'woomp',
			24 // 每 24 小時檢查一次，降低匿名 GitHub API 的呼叫量（PUC 預設 12）
		);
		/**
		 * Type
		 *
		 * @var \Puc_v4p4_Vcs_PluginUpdateChecker $update_checker
		 */
		$update_checker->setBranch( 'master' );
		// 只接受 release 附件 woomp.zip；release 沒有這個附件就視為沒有更新，不會改用原始碼 zipball
		// 2 = Api::REQUIRE_RELEASE_ASSETS
		$update_checker->getVcsApi()->enableReleaseAssets( '/^woomp\.zip$/i', 2 );
		// 只保留 latest_release：GitHub API 被限流時 /releases/latest 失敗，PUC 原本會退回 tag / branch 的原始碼 zipball
		\add_filter( 'puc_vcs_update_detection_strategies-woomp', 'woomp_only_latest_release_strategy', PHP_INT_MAX );
	} catch ( \Throwable $th ) { // phpcs:ignore
		// throw $th;
	}

	\add_filter( 'upgrader_pre_download', 'woomp_reject_github_source_archive', 10, 4 );
}

/**
 * 只保留 PUC 的 latest_release 偵測策略
 *
 * @param mixed $strategies PUC 偵測策略 [ strategy_name => callable ]
 * @return array<string, callable>
 */
function woomp_only_latest_release_strategy( $strategies ): array {
	if ( ! is_array( $strategies ) || ! isset( $strategies['latest_release'] ) || ! is_callable( $strategies['latest_release'] ) ) {
		return [];
	}
	return [ 'latest_release' => $strategies['latest_release'] ];
}

/**
 * 更新 woomp 時，下載網址是 GitHub 原始碼壓縮檔（zipball / tarball / archive / codeload）就拒絕
 * 擋住「PUC 快取在舊版時已經存了 zipball 網址」的站
 *
 * @param mixed $reply 預設 false
 * @param mixed $package 下載網址
 * @param mixed $upgrader WP_Upgrader
 * @param mixed $hook_extra 額外資訊
 * @return mixed false|\WP_Error
 */
function woomp_reject_github_source_archive( $reply, $package = '', $upgrader = null, $hook_extra = [] ) {
	if ( false !== $reply || ! is_string( $package ) || ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== plugin_basename( WOOMP_PLUGIN_DIR . 'woomp.php' ) ) {
		return $reply;
	}
	$is_source_archive = preg_match( '#^https?://codeload\.github\.com/#i', $package )
		|| preg_match( '#^https?://api\.github\.com/repos/[^/]+/[^/]+/(zipball|tarball)(/|$|\?)#i', $package )
		|| preg_match( '#^https?://github\.com/[^/]+/[^/]+/archive/#i', $package );
	if ( ! $is_source_archive ) {
		return $reply;
	}
	return new \WP_Error( 'woomp_source_archive_rejected', 'woomp 的更新來源是 GitHub 原始碼壓縮檔，已拒絕更新。請重新檢查更新，或改用 GitHub Release 附件的 woomp.zip。' );
}

/**
 * FIX: 當支付成功跳回感謝頁面的時候會一直要求要登入
 *
 * @see https://github.com/woocommerce/woocommerce/issues/39598#issuecomment-1853410332
 */
\add_filter( 'woocommerce_order_received_verify_known_shoppers', '__return_false' );

/**
 * 複製訂單
 *
 * @param \WC_Order $order 訂單物件。
 * @return int 新訂單的 ID。
 */
function woomp_copy_order( \WC_Order $order ): int {
	// 創建新訂單
	$new_order = new \WC_Order();

	// 複製訂單的所有 props
	$props = $order->get_data();
	unset($props['id']);
	$new_order->set_props($props);

	// 不可跨訂單沿用的訂單層級狀態：前一張訂單的金流回應與付款完成戳記。
	//
	// 若一併複製，新訂單會「天生帶著別人的付款結果」，造成兩個問題：
	// 1. 訂單明細（Credit::get_detail_after_order_table()）顯示前一張訂單的交易編號，客服會據此查錯交易。
	// 2. 付款完成的冪等保護若以「這些 meta 有沒有值」判斷，會把新訂單的首次付款誤判為重複通知而整筆
	// 略過，等於再製造一次掉單（issue #127）。
	$order_meta_blocklist = [
		'_payuni_paid_order_id',
		'_payuni_order_suffix',
		'_payuni_mer_trade_no',
		'_payuni_resp_status',
		'_payuni_resp_message',
		'_payuni_resp_trade_no',
		'_payuni_resp_card_bank',
		'_payuni_resp_card_inst',
		'_payuni_resp_first_amt',
		'_payuni_resp_each_amt',
		'_payuni_card_number',
		'_payuni_token_bind_failed',
		'_payuni_v3_resp',
		'_payuni_v3_mer_trade_no',
	];

	// 複製訂單的所有 meta data
	//
	// 注意：value 不可強轉字串，否則陣列型 meta（例如 _ecpay_invoice_data）
	// 會被毀成字面字串 "Array"，發票載具等資料全部遺失。
	/**
	 * @var \WC_Meta_Data[] $meta_data
	 */
	$meta_data = $order->get_meta_data();
	foreach ( $meta_data as $meta ) {
		$meta_key = (string) $meta->__get( 'key' );

		if ( in_array( $meta_key, $order_meta_blocklist, true ) ) {
			continue;
		}

		$new_order->update_meta_data( $meta_key, $meta->__get( 'value' ) );
	}

	// 不可跨訂單沿用的品項層級狀態：已扣庫存 / 已回補庫存的紀錄。
	// 若一併複製，新訂單付款成功時 wc_maybe_reduce_stock_levels() 會判定已扣而跳過，造成超賣。
	$item_meta_blocklist = [ '_reduced_stock', '_restock_refunded_items' ];

	// 複製訂單項目（line_item / shipping / tax / coupon / fee 一次處理）
	//
	// 必須 clone 並將 ID 歸零：WC_Abstract_Order::add_item() 不會重置 item ID，
	// 帶著既有 ID 的 item 於 save_items() 時會走 data store 的 update()，
	// 執行 `UPDATE ... SET order_id = {新訂單}`，等同把原訂單的品項「搬移」過來，
	// 使原訂單被清空、總額歸零。
	// clone 會觸發 WC_Data::__clone()，一併深拷貝 meta 並重置 meta ID。
	foreach ( $order->get_items( [ 'line_item', 'shipping', 'tax', 'coupon', 'fee' ] ) as $item ) {
		$new_item = clone $item;
		$new_item->set_id( 0 );

		foreach ( $item_meta_blocklist as $meta_key ) {
			$new_item->delete_meta_data( $meta_key );
		}

		$new_order->add_item( $new_item );
	}

	// 儲存新訂單
	$new_order->save();

	$new_order->add_order_note('從 #' . $order->get_id() . ' 複製訂單');
	$order->add_order_note('統一金錯誤 "已存在相同商店訂單編號"，建立新訂單 #' . $new_order->get_id() . ' 下單');

	return $new_order->get_id();
}


// \add_filter(
// 'woocommerce_create_order',
// function ( $order_id, $checkout ) {
// $awaiting_payment_order_id = WC()->session->get( 'order_awaiting_payment' );

// return $awaiting_payment_order_id;
// },
// 10,
// 2
// );
