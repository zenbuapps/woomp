<?php

/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       https://www.paynow.com.tw/
 * @since      1.0.0
 *
 * @package    Paynow_Einvoice
 * @subpackage Paynow_Einvoice/includes
 */

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    Paynow_Einvoice
 * @subpackage Paynow_Einvoice/includes
 * @author     PayNow <hello@paynow.com.tw>
 */
class Paynow_Einvoice {


	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Paynow_Einvoice_Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name    The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;

	public $sandbox;

	public $log_enabled = false;

	/** @var WC_Logger Logger instance */
	public $log = false;

	protected $log_context;

	private $mer_id;
	private $mer_password;
	private $api_url;
	/**
	 * 商家編號
	 *
	 * @var string
	 */
	private $mem_cid;

	/**
	 * 商家密碼
	 *
	 * @var string
	 */
	private $mem_password;

	/**
	 * 批次開立時，連續幾張結果不明就停止
	 */
	private const BULK_MAX_UNKNOWN = 3;

	/**
	 * 防重複開立
	 *
	 * @var Paynow_Einvoice_Issuer
	 */
	private $issuer;

	/**
	 * Constructor
	 */
	public function __construct() {
		if ( defined( 'PAYNOW_EINVOICE_VERSION' ) ) {
			$this->version = PAYNOW_EINVOICE_VERSION;
		} else {
			$this->version = '4.0.0';
		}
		$this->plugin_name = 'paynow-einvoice';

		$this->sandbox     = ( \get_option( 'wc_settings_tab_paynow_einvoice_sandbox' ) == 'yes' ) ? true : false;
		$this->log_enabled = ( 'yes' === \get_option( 'paynow_einvoice_log_enabled', 'no' ) ) ? true : false;

		$this->mem_cid      = \get_option( 'wc_settings_tab_mem_cid' );
		$this->mem_password = \get_option( 'wc_settings_tab_mem_password' );
		$this->api_url      = ( $this->sandbox ) ? 'https://testinvoice.paynow.com.tw' : 'https://invoice.paynow.com.tw';

		$this->load_dependencies();
		$this->issuer = new Paynow_Einvoice_Issuer( $this );
		$this->set_locale();
		$this->define_admin_hooks();
		$this->define_public_hooks();

		// $this->loader->add_filter( 'woocommerce_get_settings_pages', $this, 'paynow_einvoice_add_settings', 15);

		if ( get_option( 'wc_settings_tab_active_paynow_einvoice' ) === 'yes' ) {

			// if (empty($this->mem_cid) || empty($this->mem_password)) {
			// $this->loader->add_action( 'admin_notices',   $this, 'paynow_unset_credential_wanrning' );
			// }

			// 顯示電子發票欄位
			\add_action( 'woocommerce_after_order_notes', [ __CLASS__, 'paynow_einvoice_field' ], 10, 1 );

			// 成立訂單後 inside create_order and just after $order->save()
			$this->loader->add_action( 'woocommerce_checkout_update_order_meta', $this, 'paynow_update_order_einvoice_data' );

			// 當訂單狀態改變時
			$this->loader->add_action( 'woocommerce_order_status_changed', $this, 'paynow_after_order_status_changed', -10, 3 );

			// order action（傳統 + HPOS 雙重掛載）
			$this->loader->add_filter( 'bulk_actions-edit-shop_order', $this, 'paynow_register_paynow_actions' );
			$this->loader->add_filter( 'handle_bulk_actions-edit-shop_order', $this, 'paynow_bulk_action_handler', 10, 3 );
			$this->loader->add_filter( 'bulk_actions-woocommerce_page_wc-orders', $this, 'paynow_register_paynow_actions' );
			$this->loader->add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', $this, 'paynow_bulk_action_handler', 10, 3 );
			$this->loader->add_action( 'admin_notices', $this, 'paynow_bulk_action_admin_notice' );

			// 手動開立發票
			$this->loader->add_action( 'wp_ajax_paynow_issue_einvoice', $this, 'paynow_ajax_issue_einvoice' );

			// 上次開立結果不明時，讓店家確認後重新開立
			$this->loader->add_filter( 'woocommerce_order_actions', $this->issuer, 'add_confirm_action', 10, 2 );
			$this->loader->add_action( 'woocommerce_order_action_' . $this->issuer->get_action_name(), $this->issuer, 'confirm_reissue' );

			// 作廢發票
			$this->loader->add_action( 'wp_ajax_paynow_cancel_einvoice', $this, 'paynow_ajax_cancel_einvoice' );

			// 發票資訊
			$this->loader->add_action( 'add_meta_boxes', $this, 'paynow_admin_order_meta_boxes' );
			$this->loader->add_action( 'woocommerce_order_details_after_order_table', $this, 'paynow_ei_detail_after_order_table', 10, 1 );

			// 驗證結帳欄位
			$this->loader->add_action( 'woocommerce_checkout_process', $this, 'paynow_validate_einvoice_fields', 10, 1 );

			// 訂單列表欄位（傳統 + HPOS 雙重掛載）
			$this->loader->add_filter( 'manage_edit-shop_order_columns', $this, 'paynow_columns_head' );
			$this->loader->add_action( 'manage_shop_order_posts_custom_column', $this, 'paynow_columns_content', 10, 2 );
			$this->loader->add_filter( 'manage_woocommerce_page_wc-orders_columns', $this, 'paynow_columns_head' );
			$this->loader->add_action( 'manage_woocommerce_page_wc-orders_custom_column', $this, 'paynow_columns_content', 10, 2 );

			$this->loader->add_action( 'paynow_einvoice_after_issued_success', $this, 'paynow_get_einvoice_url', 10, 2 );
		}
	}

	public function paynow_after_order_status_changed( $order_id, $old_status, $new_status ) {

		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// 手動開立，不進行後續動作
		if ( \get_option( 'wc_settings_tab_issue_mode' ) == 'manual' ) {
			return;
		}

		$issue_ei_order_status = \get_option( 'wc_settings_tab_issue_at' );

		// 訂單狀態非可發行狀態
		if ( $new_status !== $issue_ei_order_status ) {
			return;
		}

		// 已開立時 issue() 不會再送，結果寫在訂單備註。
		$this->issuer->issue( (int) $order_id );
	}

	// 手動開立發票可以在任何訂單狀態下執行
	function paynow_ajax_issue_einvoice() {

		if ( check_ajax_referer( 'paynow_issue_einvoice', '_wpnonce', false ) ) {

			$order_id = (int) ( $_GET['order_id'] ?? 0 );
			$result   = $this->issuer->issue( $order_id );

			if ( in_array( $result['result'], [ 'issued', 'recovered' ], true ) ) {
				wp_send_json_success( [ 'order_id' => $order_id ] );
			}

			$prefix = 'failed' === $result['result'] ? __( 'E-Invoice issued failed.', 'paynow-einvoice' ) : '';
			wp_send_json_error( [ 'message' => $prefix . $result['message'] ] );
		} else {
			wp_send_json_error( 'unsecure ajax call' );
		}

		wp_die();
	}

	/**
	 * 在訂單列表的批次動作加上「開立 PayNow 電子發票」，保留 WooCommerce 與其他外掛原有的動作
	 *
	 * @param array $bulk_actions 原有的批次動作.
	 * @return array
	 */
	function paynow_register_paynow_actions( $bulk_actions = [] ) {
		$bulk_actions = is_array( $bulk_actions ) ? $bulk_actions : [];

		$bulk_actions['paynow_bulk_issue_einvoice'] = __( 'Issue PayNow E-Invoice', 'paynow-einvoice' );
		return $bulk_actions;
	}

	function paynow_bulk_action_handler( $redirect_to, $doaction, $post_ids ) {
		$allowed_actions = [ 'paynow_bulk_issue_einvoice' ];
		if ( ! in_array( $doaction, $allowed_actions ) ) {
			return $redirect_to;
		}

		// 同一個 filter 較早的 callback（WooMP_Order::print_shipping_note）不回傳網址。
		$redirect_to = $redirect_to ? $redirect_to : Woomp_HPOS_Helper::get_order_list_url();
		$redirect_to = remove_query_arg( array_merge( [ 'issued_orders', 'issue_invoice_error' ], array_keys( self::get_bulk_notices() ) ), $redirect_to );
		$issued      = 0;
		$error       = '';
		$unknown_run = 0;
		$lists       = array_fill_keys( array_keys( self::get_bulk_notices() ), [] );

		// 逐筆處理：每張有自己的鎖與結果，一張失敗不影響其他張。
		foreach ( $post_ids as $post_id ) {
			$order = wc_get_order( $post_id );
			if ( ! $order || ! Woomp_Invoice_Permission::can_edit_order( $order->get_id() ) ) {
				continue;
			}
			$order_id = $order->get_id();
			if ( $unknown_run >= self::BULK_MAX_UNKNOWN ) {
				$lists['paynow_ei_stopped'][] = $order_id;
				continue;
			}

			$result      = $this->issuer->issue( $order_id );
			$unknown_run = 'unknown' === $result['result'] ? $unknown_run + 1 : 0;
			switch ( $result['result'] ) {
				case 'issued':
				case 'recovered':
					++$issued;
					break;
				case 'exists':
					$lists['paynow_ei_skipped'][] = $order_id;
					break;
				case 'busy':
					$lists['paynow_ei_busy'][] = $order_id;
					break;
				case 'unknown':
					$lists['paynow_ei_unknown'][] = $order_id;
					break;
				default:
					$lists['paynow_ei_failed'][] = $order_id;
					$error                       = '' === $error ? $result['message'] : $error;
			}
		}

		$args = [ 'issued_orders' => $issued ];
		if ( '' !== $error ) {
			$args['issue_invoice_error'] = rawurlencode( mb_substr( $error, 0, 200 ) );
		}
		foreach ( array_filter( $lists ) as $key => $order_ids ) {
			// 只帶前 50 筆，避免網址過長；總數另外帶。
			$args[ $key ] = count( $order_ids ) . ':' . implode( '.', array_slice( $order_ids, 0, 50 ) );
		}
		return add_query_arg( $args, $redirect_to );
	}

	/**
	 * 批次開立後要列出訂單的結果：網址參數 => 說明
	 *
	 * @return array<string,string>
	 */
	private static function get_bulk_notices(): array {
		return [
			/* translators: 1: 訂單數 2: 訂單編號 */
			'paynow_ei_skipped' => __( '%1$d 張訂單已經開立過發票，已跳過：%2$s', 'woomp' ),
			/* translators: 1: 訂單數 2: 訂單編號 */
			'paynow_ei_failed'  => __( '%1$d 張訂單開立失敗，原因請看訂單備註：%2$s', 'woomp' ),
			/* translators: 1: 訂單數 2: 訂單編號 */
			'paynow_ei_unknown' => __( '%1$d 張訂單開立結果不明，沒有重複送出，處理方式請看訂單備註：%2$s', 'woomp' ),
			/* translators: 1: 訂單數 2: 訂單編號 */
			'paynow_ei_busy'    => __( '%1$d 張訂單正由另一個操作處理發票，這次沒有送出：%2$s', 'woomp' ),
			/* translators: 1: 訂單數 2: 訂單編號 */
			'paynow_ei_stopped' => __( '連續多張結果不明，已停止，%1$d 張訂單還沒有送出：%2$s', 'woomp' ),
		];
	}

	function paynow_bulk_action_admin_notice() {
		if ( ! empty( $_REQUEST['issued_orders'] ) ) {
			$issued_count = intval( $_REQUEST['issued_orders'] );
			printf(
				'<div id="message" class="updated fade">' .
				_n(
					'%s E-Invoice is issued.',
					'%s E-Invoice are issued',
					$issued_count,
					'paynow_issue_ordr'
				) . '</div>',
				$issued_count
			);
		}

		if ( ! empty( $_REQUEST['issue_invoice_error'] ) ) {
			$error = esc_html( sanitize_text_field( wp_unslash( $_REQUEST['issue_invoice_error'] ) ) );
			printf(
				'<div id="error" class="updated fade">' .
				'E-Invoice issued failed：%s' . '</div>',
				$error
			);
		}

		foreach ( self::get_bulk_notices() as $key => $text ) {
			$value = sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! preg_match( '/^(\d+):([\d.]+)$/', $value, $matches ) ) {
				continue;
			}
			$numbers = [];
			foreach ( array_slice( array_filter( explode( '.', $matches[2] ) ), 0, 50 ) as $order_id ) {
				$order     = Woomp_Invoice_Permission::can_edit_order( (int) $order_id ) ? wc_get_order( (int) $order_id ) : false;
				$numbers[] = '#' . ( $order ? $order->get_order_number() : $order_id );
			}
			$list = implode( '、', $numbers ) . ( (int) $matches[1] > count( $numbers ) ? '…' : '' );
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( sprintf( $text, (int) $matches[1], $list ) ) );
		}
	}

	/**
	 * 作廢發票 AJAX callback
	 *
	 * @return void
	 */
	public function paynow_ajax_cancel_einvoice(): void {

		if ( !\check_ajax_referer( 'paynow_cancel_einvoice', '_wpnonce', false ) ) {
			\wp_send_json_error();
			\wp_die();
		}

		$order_id = (int) $_GET['order_id']; // phpcs:ignore
		$result   = $this->void_order_invoice( $order_id );

		if ( 'S' === $result ) {
			\wp_send_json_success( [ 'order_id' => $order_id ] );
		} else {
			\wp_send_json_error( [ 'message' => __( 'Cancel E-Invoice Failed:', 'paynow-einvoice' ) . $result ] );
		}
		\wp_die();
	}

	/**
	 * 作廢訂單的發票
	 *
	 * 和開立共用同一把鎖：舊的作廢請求晚到時，才不會清掉剛重開的發票號碼。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string 成功為 S，否則為錯誤訊息
	 */
	private function void_order_invoice( int $order_id ): string {
		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return __( 'Invalid order', 'woomp' );
		}

		// 資料庫無法鎖定時照舊作廢，不影響重複開立。
		$lock = $this->issuer->get_lock( $order_id );
		if ( ! $lock->acquire() && ! $lock->has_failed() ) {
			return Paynow_Einvoice_Issuer::get_busy_message();
		}

		try {
			$order->read_meta_data( true );
			$invoice_no = $order->get_meta( '_paynow_ei_result_invoice_number' );
			$result     = $this->cancel_invoice( $invoice_no );

			if ( 'S' === $result ) {
				$order->add_order_note( __( 'Cancel E-Invoice Successfully:', 'paynow-einvoice' ) . $invoice_no );
				$order->update_meta_data( '_paynow_ei_issued', 'no' );
				$order->delete_meta_data( '_paynow_ei_result_invoice_number' );
				$order->delete_meta_data( '_paynow_invoice_url' );
				$order->save();
			} else {
				$order->add_order_note( __( 'Cancel E-Invoice Failed:', 'paynow-einvoice' ) . esc_html( $result ) );
			}
			return $result;
		} finally {
			$lock->release();
		}
	}


	/**
	 * 直接送出開立，不檢查是否重複。後台與自動開立請用 Paynow_Einvoice_Issuer::issue()
	 *
	 * @param array<int> $order_ids 訂單 ID.
	 * @return array
	 */
	private function issue_einvoice( $order_ids ) {
		$ei_datas = [];
		foreach ( $order_ids as $order_id ) {
			$order    = \wc_get_order( $order_id );
			$ei_datas = $order ? array_merge( $ei_datas, $this->build_invoice_rows( $order ) ) : $ei_datas;
		}
		return $this->upload_invoices( $ei_datas );
	}

	/**
	 * 組合一張訂單的發票明細
	 *
	 * @param \WC_Order $order 訂單.
	 * @return array<int,array<string,string>> 沒有商品金額時為空陣列
	 */
	public function build_invoice_rows( \WC_Order $order ): array {
		$ei_datas = [];

		if ( ! $order->get_subtotal() ) {
			return $ei_datas;
		}

		$issue_type = $order->get_meta( '_paynow_ei_issue_type' );
		// $this->pn_write_log( '發行方式：' . $issue_type );

		// 統一編號，若為個人為空
		$carrier_type = ''; // 載具類型
		$carrier_id1  = ''; // 載具明碼
		$carrier_id2  = ''; // 載具隱碼
		$love_code    = ''; // 愛心碼

		$buyer_addr = $this->get_buyer_addr( $order );

		if ( $issue_type === 'b2b' ) {
			$ubn        = $order->get_meta( '_paynow_ei_ubn' );
			$buyer_name = $order->get_meta( '_paynow_ei_buyer_name' );
		} elseif ( $issue_type == 'b2c' ) {

			$ubn        = '';
			$buyer_name = $order->get_billing_last_name() . $order->get_billing_first_name();

			$selected_carrier_type = $order->get_meta( '_paynow_ei_carrier_type' );
			if ( $selected_carrier_type === 'ei_carrier_type_easycard_code' ) {
				$carrier_type = '1K0001'; // 悠遊卡
				$carrier_id1  = $order->get_meta( '_paynow_ei_carrier_num' );
				$carrier_id2  = $carrier_id1;
			} elseif ( $selected_carrier_type === 'ei_carrier_type_cdc_code' ) {
				$carrier_type = 'CQ0001'; // 自然人憑證
				$carrier_id1  = $order->get_meta( '_paynow_ei_carrier_num' );
				$carrier_id2  = $carrier_id1;
			} elseif ( $selected_carrier_type === 'ei_carrier_type_mobile_code' ) {
				$carrier_type = '3J0002'; // 通用載具
				$carrier_id1  = $order->get_meta( '_paynow_ei_carrier_num' );
				$carrier_id2  = $carrier_id1;
			} elseif ( $selected_carrier_type == '' ) {
				$carrier_type = '';
			}
		} else {
			// donate
			$ubn        = '';
			$buyer_name = $order->get_billing_last_name() . $order->get_billing_first_name();
			$buyer_addr = '';
			$love_code  = ( $issue_type == 'donate' ) ? $order->get_meta( '_paynow_ei_donate_org' ) : ''; // 愛心碼
		}

		// 1=應稅,2=零稅率,3=免稅,
		// 9=混合應稅與免稅或零稅率(限收銀機發票無法分辨時使用) =>不支援
		$tax_type = \get_option( 'wc_settings_tab_tax_type' );
		if ( $tax_type == '1' ) {
			$tax_rate = 5;
		} elseif ( $tax_type == '2' || $tax_type == '3' ) {
			$tax_rate = 0;
		}

		$comment = '';
		$comment = \apply_filters( 'paynow_ei_comment', $comment ); // 發票備註，字數限 25 字。

		$order_items = $order->get_items( [ 'line_item', 'fee', 'shipping' ] );
		if ( ! is_wp_error( $order_items ) ) {
			foreach ( $order_items as $item_id => $order_item ) {
				$qty = ( $order_item->get_type() == 'line_item' ) ? $order_item->get_quantity() : '1';

				$row = [

					'orderno'       => $order->get_order_number(),  // 商店訂單編號

					'buyer_id'      => $ubn, // 統編
					'buyer_name'    => $buyer_name, // 買受人名稱
					'buyer_add'     => $buyer_addr, // 若填入代表要寄送紙本發票，不寄送紙本發票請填空，如最前面為 BRING+ 地址則會保留地址資訊但不寄送發票
					'buyer_phone'   => $order->get_billing_phone(),
					'buyer_email'   => $order->get_billing_email(),

					'CarrierType'   => $carrier_type,
					'CarrierID_1'   => $carrier_id1,
					'CarrierID_2'   => $carrier_id2, // 發票隱碼
					'LoveCode'      => substr( $love_code, 0, 8 ),

					'Description'   => $order_item->get_name(),
					'Quantity'      => $qty,
					'UnitPrice'     => round( ( (float) $order_item->get_total() / $qty ), 2 ),
					'Amount'        => round( $order_item->get_total() ),
					'Remark'        => substr( $comment, 0, 25 ),

					'ItemTaxtype'   => $tax_type,
					'IsPassCustoms' => '', // 1:未經海關出口,2:經海關出口 (零稅率為必填非零稅率發票請留空)

				];

				$ei_datas[] = $this->format_invoice_row( $row, $order, $order_item );
			}
		}

		return $ei_datas;
	}

	/**
	 * SOAP 1.2 over plain HTTP — avoids dependency on PHP ext-soap.
	 *
	 * Mimics SoapClient::__soapCall return shape for simple operations whose
	 * inputs are flat scalar parameters and output is a single string result.
	 *
	 * @param string               $method SOAP operation name (e.g. UploadInvoice_Patch).
	 * @param array<string,string> $params Flat string parameters.
	 * @return \stdClass Object with `$method . 'Result'` property holding the response string.
	 * @throws \Exception When the HTTP request fails or the response cannot be parsed.
	 */
	private function pn_soap_post( $method, $params ) {
		$ns       = 'https://invoice.PayNow.com.tw/';
		$endpoint = $this->api_url . '/PayNowEInvoice.asmx';

		$param_xml = '';
		foreach ( $params as $key => $value ) {
			$param_xml .= sprintf(
				'<%1$s>%2$s</%1$s>',
				$key,
				htmlspecialchars( (string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' )
			);
		}
		$envelope = '<?xml version="1.0" encoding="utf-8"?>'
			. '<soap12:Envelope xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">'
			. '<soap12:Body><' . $method . ' xmlns="' . $ns . '">' . $param_xml . '</' . $method . '></soap12:Body>'
			. '</soap12:Envelope>';

		$response = \wp_remote_post(
			$endpoint,
			[
				'timeout'   => 30,
				// SOAP 1.2 將 action 帶在 Content-Type 內，對齊 WSDL soapAction，避免嚴格伺服器拒絕派發。
				'headers'   => [ 'Content-Type' => 'application/soap+xml; charset=utf-8; action="' . $ns . $method . '"' ],
				'body'      => $envelope,
				'sslverify' => false,
				// 轉址會重新計時；開立加查詢的總等待時間要比發票鎖短。
				'redirection' => 0,
			]
		);

		if ( \is_wp_error( $response ) ) {
			throw new \Exception( 'PayNow SOAP request failed: ' . $response->get_error_message() );
		}

		$code = \wp_remote_retrieve_response_code( $response );
		$body = \wp_remote_retrieve_body( $response );
		if ( 200 !== (int) $code ) {
			throw new \Exception( 'PayNow SOAP HTTP ' . $code . ': ' . substr( (string) $body, 0, 200 ) );
		}

		$prev_errors = libxml_use_internal_errors( true );
		$xml         = simplexml_load_string( (string) $body );
		libxml_use_internal_errors( $prev_errors );
		if ( false === $xml ) {
			throw new \Exception( 'PayNow SOAP invalid XML response: ' . substr( (string) $body, 0, 200 ) );
		}

		$xml->registerXPathNamespace( 'pn', $ns );
		$nodes        = $xml->xpath( '//pn:' . $method . 'Result' );
		$result_value = ( ! empty( $nodes ) ) ? (string) $nodes[0] : '';

		$obj                       = new \stdClass();
		$obj->{$method . 'Result'} = $result_value;
		return $obj;
	}

	/**
	 * 呼叫 PayNow API 並回傳字串結果
	 *
	 * @param string               $method API 名稱.
	 * @param array<string,string> $params 商家帳號以外的參數.
	 * @return string
	 * @throws \Exception 連線失敗或回應無法解析.
	 */
	public function call_api( string $method, array $params ): string {
		return trim( $this->pn_soap_post( $method, [ 'mem_cid' => $this->mem_cid ] + $params )->{$method . 'Result'} );
	}

	/**
	 * 檢查明細的訂單編號是否已經開立過
	 *
	 * @param array $rows build_invoice_rows() 的結果.
	 * @return string S_ 開頭代表沒有開立過
	 * @throws \Exception 連線失敗或回應無法解析.
	 */
	public function check_invoices( array $rows ): string {
		return $this->call_api( 'Invoice_PatchData_Check', $this->get_upload_params( $rows ) );
	}

	/**
	 * 上傳並開立發票
	 *
	 * @param array $rows build_invoice_rows() 的結果.
	 * @return array{0:string,invoices?:array<string,string>} 第一個元素為 PayNow 的回應，invoices 為訂單編號 => 發票號碼
	 * @throws \Exception 連線失敗或回應無法解析.
	 */
	public function upload_invoices( array $rows ): array {
		$result = $this->call_api( 'UploadInvoice_Patch', $this->get_upload_params( $rows ) );
		if ( 0 !== strpos( $result, 'S_' ) ) {
			return [ $result ];
		}

		// 格式：S_筆數,訂單編號_發票號碼,…（訂單編號本身可能有底線）
		$response = [
			$result,
			'invoices' => [],
		];
		foreach ( array_slice( explode( ',', $result ), 1 ) as $invoice ) {
			$position = strrpos( $invoice, '_' );
			if ( false !== $position ) {
				$response['invoices'][ trim( substr( $invoice, 0, $position ) ) ] = trim( substr( $invoice, $position + 1 ) );
			}
		}
		return $response;
	}

	/**
	 * 上傳明細共用的參數
	 *
	 * @param array $rows build_invoice_rows() 的結果.
	 * @return array<string,string>
	 */
	private function get_upload_params( array $rows ): array {
		return [
			'mem_password' => $this->mem_password,
			'csvStr'       => urlencode( base64_encode( $this->build_invoice_str( $rows ) ) ),
		];
	}

	/**
	 * 作廢發票
	 *
	 * @param string $invoice_no 發票號碼
	 * @return string 'S' | 'F_XXXXXXXXXX'
	 * @throws \Exception When the HTTP request to PayNow fails.
	 */
	private function cancel_invoice( string $invoice_no ): string {
		$params = [
			'mem_cid'   => $this->mem_cid,
			'InvoiceNo' => $invoice_no,
		];

		try {
			$soap_result = $this->pn_soap_post( 'CancelInvoice_I', $params );
		} catch ( \Exception $e ) {
			// 維持既有失敗契約：回傳 F_ 前綴字串，AJAX callback 視為作廢失敗。
			return 'F_' . $e->getMessage();
		}

		/** @var string $result 成功:S 失敗:F_  EX: S | F_電子發票(開立/作廢)失敗:資料庫存取失敗 */
		$result = $soap_result->CancelInvoice_IResult; // phpcs:ignore

		return $result;
	}

	/**
	 * 後台訂單頁面 meta box（HPOS 相容）
	 *
	 * @return void
	 */
	public function paynow_admin_order_meta_boxes() {
		foreach ( Woomp_HPOS_Helper::get_order_screen_ids() as $screen ) {
			\add_meta_box(
				'paynow-ei-meta-boxes',
				__( 'PayNow E-Invoice', 'paynow-einvoice' ),
				[
					$this,
					'paynow_ei_admin_meta',
				],
				$screen,
				'side',
				'high'
			);
		}
	}

	/**
	 * 後台訂單頁面 meta box 內容（HPOS 相容）
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post 或 Order 物件
	 * @return void
	 */
	public function paynow_ei_admin_meta( $post_or_order ) {

		$order = Woomp_HPOS_Helper::get_order( $post_or_order );
		if ( ! $order ) {
			return;
		}
		$order_id = $order->get_id();

		$issue_type   = $order->get_meta( '_paynow_ei_issue_type' );
		$carrier_type = $order->get_meta( '_paynow_ei_carrier_type' );

		$display_array = [
			[
				'label' => '索取方式',
				'value' => PayNow_EInvoice_Issue_Type::getType( $issue_type ),
			],
		];

		if ( $issue_type === PayNow_EInvoice_Issue_Type::B2B ) {
			$display_array[] = [
				'label' => \__( 'Buyer Name', 'paynow-einvoice' ),
				'value' => $order->get_meta( '_paynow_ei_buyer_name' ),
			];
		}

		if ( $issue_type === PayNow_EInvoice_Issue_Type::B2C ) {
			$display_array[] = [
				'label' => \__( 'Carrier Number', 'paynow-einvoice' ),
				'value' => $order->get_meta( '_paynow_ei_carrier_num' ),
			];
		}

		if ( $issue_type == PayNow_EInvoice_Issue_Type::DONATE ) {
			$display_array[] = [
				'label' => \__( 'Love Code', 'paynow-einvoice' ),
				'value' => $order->get_meta( '_paynow_ei_donate_org' ),
			];
		}

		$is_issued = $order->get_meta( '_paynow_ei_issued' ) === 'yes';

		if ( $is_issued ) {
			$invoice_url    = $order->get_meta( '_paynow_invoice_url' );
			$invoice_number = $order->get_meta( '_paynow_ei_result_invoice_number' );

			$display_array[] = [
				'label' => \__( 'E-Invoice NO', 'paynow-einvoice' ),
				'value' => $invoice_url ? sprintf(
				/*html*/'<a href="%1$s" target="_blank">%2$s</a>',
				$invoice_url,
				$invoice_number
					) : $invoice_number,
			];

			// render
			foreach ( $display_array as $display ) {
				printf(
				/*html*/'<div>%1$s:%2$s</div>',
				$display['label'],
				$display['value']
				);
			}

			$url = \wp_nonce_url(
			\admin_url(
				\add_query_arg(
					[
						'action'   => 'paynow_cancel_einvoice',
						'order_id' => $order_id,
					],
					'admin-ajax.php'
				)
			),
			'paynow_cancel_einvoice'
			);
			printf(
			/*html*/'<div><button type="button" data-url="%1$s" class="button cancel_einvoice" data-id="%2$s">%3$s</button></div>',
			$url,
			$order_id,
			__( 'Cancel E-Invoice', 'paynow-einvoice' )
			);

			return;
		}

		$display_array[] = [
			'label' => __( 'E-Invoice NO', 'paynow-einvoice' ),
			'value' => __( 'N/A', 'paynow-einvoice' ),
		];

		// render
		foreach ( $display_array as $display ) {
			printf(
			/*html*/'<div>%1$s:%2$s</div>',
			$display['label'],
			$display['value']
			);
		}

		$url = \wp_nonce_url(
			\admin_url(
				\add_query_arg(
					[
						'action'   => 'paynow_issue_einvoice',
						'order_id' => $order_id,
					],
					'admin-ajax.php'
				)
			),
			'paynow_issue_einvoice'
		);

		printf(
		/*html*/'<div><button type="button" data-url="%1$s" class="button issue_einvoice" data-id="%2$s">%3$s</button></div>',
		$url,
		$order_id,
		__( 'Issue E-Invoice', 'paynow-einvoice' )
		);
	}

	function paynow_ei_detail_after_order_table( $order ) {

		echo '<h2>' . __( 'PayNow E-Invoice Details', 'paynow-einvoice' ) . '</h2><table class="shop_table paynow-einvoice-details"><tbody>';

		$issue_type   = $order->get_meta( '_paynow_ei_issue_type' );
		$carrier_type = $order->get_meta( '_paynow_ei_carrier_type' );

		echo '<tr><td><strong>' . _x( 'Issue Type', 'checkout', 'paynow-einvoice' ) . '</strong></td>';
		echo '<td>' . PayNow_EInvoice_Issue_Type::getType( $issue_type ) . '</td></tr>';

		if ( $issue_type == PayNow_EInvoice_Issue_Type::B2B ) {

			echo '<tr><td><strong>' . __( 'Buyer Name', 'paynow-einvoice' ) . '</strong></td>';
			echo '<td>' . $order->get_meta( '_paynow_ei_buyer_name' ) . '</td></tr>';
			echo '<tr><td><strong>' . __( 'Unified Business NO', 'paynow-einvoice' ) . '</strong></td>';
			echo '<td>' . $order->get_meta( '_paynow_ei_ubn' ) . '</td></tr>';
		}

		if ( $issue_type == PayNow_EInvoice_Issue_Type::B2C ) {
			echo '<tr><td><strong>' . __( 'Carrier Number', 'paynow-einvoice' ) . '</strong></td>';
			echo '<td>' . $order->get_meta( '_paynow_ei_carrier_num' ) . '</td></tr>';
		}

		if ( $issue_type == PayNow_EInvoice_Issue_Type::DONATE ) {
			echo '<tr><td><strong>' . __( 'Love Code', 'paynow-einvoice' ) . '</strong></td>';
			echo '<td>' . $order->get_meta( '_paynow_ei_donate_org' ) . '</td></tr>';
		}

		if ( $order->get_meta( '_paynow_ei_issued' ) != 'yes' ) {
			echo '<tr><td><strong>' . __( 'Issue Status', 'paynow-einvoice' ) . '</strong></td>';
			echo '<td>未開立</td></tr>';
		} else {
			$invoice_url = $order->get_meta( '_paynow_invoice_url' );
			echo '<tr><td><strong>' . __( 'E-Invoice NO', 'paynow-einvoice' ) . '</strong></td>';
			if ( $invoice_url ) {
				echo '<td><a href="' . $invoice_url . '" target="_blank">' . $order->get_meta( '_paynow_ei_result_invoice_number' ) . '</a></td></tr>';
			} else {
				echo '<td>' . $order->get_meta( '_paynow_ei_result_invoice_number' ) . '</td></tr>';
			}
		}

		echo '</tbody></table>';
	}

	function paynow_validate_einvoice_fields() {

		$issue_type = $_POST['paynow_ei_issue_type'] ?? '';
		if ( $issue_type == 'b2b' ) {
			$buyer_name = $_POST['paynow_ei_buyer_name'] ?? '';
			$buyer_ubn  = $_POST['paynow_ei_ubn'] ?? '';
			if ( ! $buyer_name || ! $buyer_ubn ) {
				\wc_add_notice( __( 'Please input the company name and Unified Business NO', 'paynow-einvoice' ), 'error' );
			}
		} elseif ( $issue_type == 'b2c' && ! empty( $_POST['paynow_ei_carrier_type'] ) ) {
			$carrier_num = $_POST['paynow_ei_carrier_num'] ?? '';
			if ( ! $carrier_num ) {
				\wc_add_notice( __( 'Please input the carrier number', 'paynow-einvoice' ), 'error' );
			}
		}
	}

	function paynow_columns_head( $defaults ) {
		$defaults['paynow_einvoice'] = __( 'PayNow E-Invoice', 'paynow-einvoice' );
		return $defaults;
	}

	function paynow_columns_content( $column_name, $post_id ) {
		if ( $column_name == 'paynow_einvoice' ) {
			$order = wc_get_order( $post_id );
			if ( ! $order ) {
				return;
			}
			$is_issued   = $order->get_meta( '_paynow_ei_issued' );
			$einvoice_no = $order->get_meta( '_paynow_ei_result_invoice_number' );
			if ( $is_issued ) {
				echo '<span class="paynow dashicons dashicons-text-page issued" title=' . $einvoice_no . '></span>';
			} else {
				echo '<span class="paynow dashicons dashicons-text-page unissue"></span>';
			}
		}
	}

	function paynow_get_einvoice_url( $order_id, $invoice_no ) {

		$params = [
			'mem_cid'   => $this->mem_cid,
			'InvoiceNo' => $invoice_no,
		];

		// 此方法掛於 paynow_einvoice_after_issued_success action，未捕捉的例外會中斷後續訂單處理。
		try {
			$aryResult   = $this->pn_soap_post( 'Get_InvoiceURL_I', $params );
			$invoice_url = ( empty( $aryResult->Get_InvoiceURL_IResult ) ) ? '' : $aryResult->Get_InvoiceURL_IResult;
		} catch ( \Exception $e ) {
			$invoice_url = '';
		}

		$order = \wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( '_paynow_invoice_url', $invoice_url );
			$order->save();
		}
		return $invoice_url;
	}

	private function build_invoice_str( $datas ) {
		$csvStr = '';
		$count  = count( $datas );
		$index  = 1;
		foreach ( $datas as $data ) {
			$csvStr .= implode( ',', $data );
			if ( $index < $count ) {
				$csvStr .= PHP_EOL;
				++$index;
			}
		}
		return $csvStr;
	}

	/**
	 * 買受人地址
	 *
	 * 外掛不寄送紙本發票，地址對開立電子發票沒有用途，預設不送（issue #150）。
	 * 以前回傳 BRING + 帳單地址（保留地址但不寄送），只是讓 PayNow 多存一份買家個資。
	 * 確實需要時可用 `paynow_ei_send_buyer_address` filter 回傳 true 恢復舊行為。
	 *
	 * @param \WC_Order|false $order 訂單
	 * @return string
	 */
	private function get_buyer_addr( $order ) {
		if ( ! $order || self::is_minimal_buyer_data() || ! \apply_filters( 'paynow_ei_send_buyer_address', false, $order ) ) {
			return '';
		}
		// BRING 前綴：保留地址資訊但不寄送紙本發票。
		return 'BRING' . $order->get_billing_state() . $order->get_billing_city() . $order->get_billing_address_1() . $order->get_billing_address_2();
	}

	/**
	 * 是否只傳開立發票必要欄位（不傳買家電話、地址）
	 *
	 * 開立電子發票用不到電話與地址：通知走 Email，載具／統編另有欄位。
	 * 預設關閉以維持既有站台行為，由站台在 PayNow 電子發票設定開啟。
	 *
	 * @return bool
	 */
	public static function is_minimal_buyer_data(): bool {
		return 'yes' === \get_option( 'wc_settings_tab_paynow_einvoice_minimal_buyer_data', 'no' );
	}

	/**
	 * 套用 `paynow_ei_invoice_data` filter 後轉成 PayNow 上傳格式的一列
	 *
	 * PayNow 的 csvStr 依欄位「位置」解析，所以欄位順序與數量固定為 $row 的 key；
	 * filter 移除的欄位會送空值，多加的欄位會被忽略。逗號與換行會破壞 CSV，一律換成空白。
	 *
	 * @param array<string,mixed> $row        欄位 => 原始值（不含 PayNow 要求的 ' 前綴）
	 * @param \WC_Order           $order      訂單
	 * @param \WC_Order_Item      $order_item 本列對應的訂單項目
	 * @return array<string,string>
	 */
	private function format_invoice_row( array $row, $order, $order_item ): array {
		/**
		 * 送出 PayNow 開立發票前，調整單一明細列的欄位值。
		 *
		 * 例如不想送電話：`$data['buyer_phone'] = '';`。欄位不可增減，只能改值。
		 *
		 * @param array<string,mixed> $data       欄位 => 值
		 * @param \WC_Order           $order      訂單
		 * @param \WC_Order_Item      $order_item 訂單項目
		 */
		$filtered = \apply_filters( 'paynow_ei_invoice_data', $row, $order, $order_item );
		if ( ! is_array( $filtered ) ) {
			$filtered = $row;
		}

		// 只傳必要欄位時，filter 之後再清一次，確保電話、地址不會被送出。
		if ( self::is_minimal_buyer_data() ) {
			$filtered['buyer_phone'] = '';
			$filtered['buyer_add']   = '';
		}

		$formatted = [];
		foreach ( array_keys( $row ) as $key ) {
			$value             = $filtered[ $key ] ?? '';
			$value             = is_scalar( $value ) ? (string) $value : '';
			$formatted[ $key ] = "'" . str_replace( [ ',', "\r", "\n" ], ' ', $value );
		}
		return $formatted;
	}

	public function paynow_einvoice_add_settings() {
		require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/settings/class-paynow-einvoice-settings-tab.php';
		return new WC_Settings_Tab_PayNow_EInvoice();
	}

	public function paynow_unset_credential_wanrning() {
		?>
		<div class="error">
			<p><?php _e( 'Notice: You need to set up Merchant ID and Merchant Password ', 'paynow-einvoice' ); ?> <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=paynow&section=einvoice' ); ?>"><?php _e( 'PayNow E-Invoice Setting', 'paynow-einvoice' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * 發票類型選項
	 *
	 * @return array
	 */
	public static function get_issue_type_options(): array {

		$donate_orgs_options = self::get_donate_orgs_options();
		$has_donate_orgs     = count($donate_orgs_options) > 1;
		$issue_type_options  = [
			'b2c' => __( 'Personal E-Invoice', 'paynow-einvoice' ),
			'b2b' => __( 'Company E-Invoice', 'paynow-einvoice' ),
		];
		if ($has_donate_orgs) {
			$issue_type_options['donate'] = __( 'Donate', 'paynow-einvoice' );
		}
		return $issue_type_options;
	}

	/**
	 * 發票欄位
	 *
	 * @return array
	 */
	public static function get_einvoice_fields() {

		$fields = [
			'paynow_ei_issue_type' => [
				'type'    => 'select',
				'label'   => _x( 'Issue Type', 'checkout', 'paynow-einvoice' ),
				'options' => self::get_issue_type_options(),
			],
			'paynow_ei_carrier_type' => [
				'type'    => 'select',
				'label'   => __( 'Carrier Type', 'paynow-einvoice' ),
				'options' => self::get_carrier_type_options(),
			],
			'paynow_ei_buyer_name' => [
				'type'        => 'text',
				'label'       => __( 'Buyer Name', 'paynow-einvoice' ),
				'placeholder' => __( 'Buyer Name', 'paynow-einvoice' ),
				'required'    => false,
			],
			'paynow_ei_ubn' => [
				'type'        => 'text',
				'label'       => __( 'Unified Business NO', 'paynow-einvoice' ),
				'placeholder' => __( 'Unified Business NO', 'paynow-einvoice' ),
				'required'    => false,
			],
			'paynow_ei_carrier_num' => [
				'type'        => 'text',
				'label'       => __( 'Carrier Number', 'paynow-einvoice' ),
				'placeholder' => __( 'Please input the Carrier Number', 'paynow-einvoice' ),
				'required'    => false,
			],
			'paynow_ei_donate_org' => [
				'type'     => 'select',
				'label'    => __( 'Donate Organization', 'paynow-einvoice' ),
				'required' => false,
				'options'  => self::get_donate_orgs_options(),
			],
		];

		return $fields;
	}



	public static function paynow_einvoice_field( $checkout ) {
		$donate_orgs_options = self::get_donate_orgs_options();
		$has_donate_orgs     = !!$donate_orgs_options;

		echo '<div id="paynow-ei-fields" class="woomp">';
		echo '<h3>發票資訊</h3>';

		echo '<div id="paynow-ei-issue-type" class="paynow-field">';
		\woocommerce_form_field(
		'paynow_ei_issue_type',
		[
			'type'    => 'select',
			'class'   => [ 'form-row-wide !mb-4' ],
			'label'   => _x( 'Issue Type', 'checkout', 'paynow-einvoice' ),
			'options' => self::get_issue_type_options(),
		],
		$checkout->get_value( 'paynow_ei_issue_type' )
		);
		echo '</div>';

		echo '<div id="paynow-ei-carrier-type" class="paynow-field">';
		\woocommerce_form_field(
		'paynow_ei_carrier_type',
		[
			'type'    => 'select',
			'class'   =>[ 'form-row-wide !mb-4' ],
			'label'   => __( 'Carrier Type', 'paynow-einvoice' ),
			'options' => self::get_carrier_type_options(),
		],
		$checkout->get_value( 'paynow_ei_carrier_type' )
		);
		echo '</div>';

		echo '<div id="paynow-ei-buyer-name" class="paynow-field">';
		\woocommerce_form_field(
		'paynow_ei_buyer_name',
		[
			'type'        => 'text',
			'class'       => [ 'form-row-wide !mb-4 tw-hidden' ],
			'label'       => __( 'Buyer Name', 'paynow-einvoice' ),
			'placeholder' => __( 'Buyer Name', 'paynow-einvoice' ),
			'required'    => false,
		],
		$checkout->get_value( 'paynow_ei_buyer_name' )
		);
		echo '</div>';

		echo '<div id="paynow-ei-ubn" class="paynow-field">';
		\woocommerce_form_field(
		'paynow_ei_ubn',
		[
			'type'        => 'text',
			'placeholder' => __( 'Unified Business NO', 'paynow-einvoice' ),
			'required'    => false,
			'default'     => '',
			'class'       => [ 'form-row-wide !mb-4 tw-hidden' ],
			'label'       => __( 'Unified Business NO', 'paynow-einvoice' ),
		],
		$checkout->get_value( 'paynow_ei_ubn' )
		);
		echo '</div>';

		echo '<div id="paynow-ei-carrier-num" class="paynow-field">';
		\woocommerce_form_field(
		'paynow_ei_carrier_num',
		[
			'type'        => 'text',
			'label'       => __( 'Carrier Number', 'paynow-einvoice' ),
			'placeholder' => __( 'Please input the Carrier Number', 'paynow-einvoice' ),
			'required'    => false,
			'default'     => '',
			'class'       => [ 'form-row-wide !mb-4 tw-hidden' ],
		],
		$checkout->get_value( 'paynow_ei_carrier_num' )
		);
		echo '</div>';

		if ($has_donate_orgs) {
			echo '<div id="paynow-ei-org" class="paynow-field">';
			\woocommerce_form_field(
			'paynow_ei_donate_org',
			[
				'type'     => 'select',
				'label'    => __( 'Donate Organization', 'paynow-einvoice' ),
				'required' => false,
				'options'  => $donate_orgs_options,
				'class'    => [ 'form-row-wide !mb-4 tw-hidden' ],
			],
			''
			);
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * 儲存使用者結帳時的 einvoice 資料
	 *
	 * @param string|int $order_id 訂單編號
	 * @return void
	 */
	public function paynow_update_order_einvoice_data( $order_id ): void {
		$fields = [
			'paynow_ei_issue_type',
			'paynow_ei_carrier_type',
			'paynow_ei_buyer_name',
			'paynow_ei_ubn',
			'paynow_ei_carrier_num',
			'paynow_ei_donate_org',
		];

		$order = \wc_get_order( $order_id );
		if (!$order) {
			return;
		}

		// 各發票類型用到的欄位，其他類型的欄位不存；同一張訂單重新結帳時，也清掉上次留下的.
		$issue_type  = \sanitize_text_field( $_POST['paynow_ei_issue_type'] ?? '' ); // phpcs:ignore
		$type_fields = [
			'b2c'    => [ 'paynow_ei_carrier_type', 'paynow_ei_carrier_num' ],
			'b2b'    => [ 'paynow_ei_buyer_name', 'paynow_ei_ubn' ],
			'donate' => [ 'paynow_ei_donate_org' ],
		][ $issue_type ] ?? null;
		if ( $type_fields && empty( $_POST['paynow_ei_carrier_type'] ) ) { // phpcs:ignore
			$type_fields = \array_diff( $type_fields, [ 'paynow_ei_carrier_num' ] ); // 雲端載具沒有號碼
		}

		foreach ( $fields as $field ) {
			$value = \sanitize_text_field( $_POST[ $field ] ?? '' ); // phpcs:ignore
			if ( null !== $type_fields && 'paynow_ei_issue_type' !== $field && ! \in_array( $field, $type_fields, true ) ) {
				$value = '';
				$order->delete_meta_data( "_{$field}" );
			}
			if ( empty( $value ) && 'paynow_ei_carrier_type' !== $field ) {
				continue;
			}
			$order->update_meta_data( "_{$field}", $value );
		}
		$order->save();
	}

	/**
	 * 載具類型 options
	 *
	 * @return array<string, string>
	 */
	public static function get_carrier_type_options(): array {
		$carriers = [];

		if ( \get_option( 'wc_settings_tab_carrier_type_cloud' ) == 'yes' ) {
			$carriers[''] = __( '雲端載具', 'paynow-einvoice' );
		}

		if ( \get_option( 'wc_settings_tab_carrier_type_mobile_code' ) == 'yes' ) {
			$carriers['ei_carrier_type_mobile_code'] = __( 'Mobile Code', 'paynow-einvoice' );
		}

		if ( \get_option( 'wc_settings_tab_carrier_type_cdc_code' ) == 'yes' ) {
			$carriers['ei_carrier_type_cdc_code'] = __( 'Citizen Digital Certificate', 'paynow-einvoice' );
		}

		if ( \get_option( 'wc_settings_tab_carrier_type_easycard_code' ) == 'yes' ) {
			$carriers['ei_carrier_type_easycard_code'] = __( 'Easy Card', 'paynow-einvoice' );
		}

		return $carriers;
	}

	public static function get_donate_orgs_options() {
		$orgs        = [
			'' => __( '請選擇', 'paynow-einvoice' ),
		];
		$org_strings = array_map( 'trim', explode( "\n", get_option( 'wc_settings_tab_donate_org', true ) ) );
		if ($org_strings && is_array($org_strings)) {
			foreach ( $org_strings as $org_string ) {
				$org_in_arr = explode( '|', $org_string ); // 長度為2的 key-value
				if (count($org_in_arr) !== 2) {
					continue;
				}

				list($key, $value) = $org_in_arr;
				$orgs[ $key ]      = $value;
			}
		}
		return $orgs;
	}

	/**
	 * 寫入日誌
	 *
	 * @param mixed $log 日誌
	 * @deprecated
	 */
	public function pn_write_log( $log ) {

		if ( is_array( $log ) || is_object( $log ) ) {
			error_log( print_r( $log, true ) );
		} else {
			error_log( $log );
		}
	}

	public function log( $message, $level = 'info' ) {
		if ( $this->log_enabled ) {
			if ( empty( $this->log ) ) {
				$this->log = new WC_Logger();
			}
			$this->log( $level, $message, [ 'source' => 'paynow-einvoice' ] );
		}
	}

	// private function get_amt( $order, $tax_rate ) {
	// 四捨五入
	// if ( $tax_rate == 5 ) {
	// $amt = round( $order->get_total() / ( 1 + $tax_rate * 0.01 ) );
	// } elseif ( $tax_rate == 0 ) {
	// $amt = $order->get_total();
	// }

	// return $amt;
	// }

	// private function get_carrier_type( $user_carrier_type, $category ) {
	// if ( $category == 'B2B')
	// return '';

	// if ( $user_carrier_type == 'ei_carrier_type_mobile_code' ) {
	// return '0';
	// }

	// if ( $user_carrier_type == 'ei_carrier_type_cdc_code' ) {
	// return '1';
	// }

	// if ( $user_carrier_type == 'ei_carrier_type_paynow_member') {
	// return '2';
	// }

	// }

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Include the following files that make up the plugin:
	 *
	 * - Paynow_Einvoice_Loader. Orchestrates the hooks of the plugin.
	 * - Paynow_Einvoice_i18n. Defines internationalization functionality.
	 * - Paynow_Einvoice_Admin. Defines all hooks for the admin area.
	 * - Paynow_Einvoice_Public. Defines all hooks for the public side of the site.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {

		/**
		 * The class responsible for orchestrating the actions and filters of the
		 * core plugin.
		 */
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-paynow-einvoice-loader.php';

		/**
		 * 防重複開立
		 */
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-paynow-einvoice-issuer.php';

		/**
		 * The class responsible for defining internationalization functionality
		 * of the plugin.
		 */
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-paynow-einvoice-i18n.php';

		/**
		 * The class responsible for defining all actions that occur in the admin area.
		 */
		require_once plugin_dir_path( __DIR__ ) . 'admin/class-paynow-einvoice-admin.php';

		/**
		 * The class responsible for defining all actions that occur in the public-facing
		 * side of the site.
		 */
		require_once plugin_dir_path( __DIR__ ) . 'public/class-paynow-einvoice-public.php';

		require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/class-paynow-einvoice-issue-type.php';

		$this->loader = new Paynow_Einvoice_Loader();
	}

	/**
	 * Define the locale for this plugin for internationalization.
	 *
	 * Uses the Paynow_Einvoice_i18n class in order to set the domain and to register the hook
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function set_locale() {

		$plugin_i18n = new Paynow_Einvoice_i18n();

		$this->loader->add_action( 'init', $plugin_i18n, 'load_plugin_textdomain', 20 );
	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_admin_hooks() {

		$plugin_admin = new Paynow_Einvoice_Admin( $this->get_plugin_name(), $this->get_version() );

		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts' );
	}

	/**
	 * Register all of the hooks related to the public-facing functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_public_hooks() {

		$plugin_public = new Paynow_Einvoice_Public( $this->get_plugin_name(), $this->get_version() );

		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_styles' );
		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_scripts' );
	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    Paynow_Einvoice_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}
}
