<?php
/**
 * 訂單或訂閱的發票載具已被商家停用時，編輯頁仍保留原本的載具
 *
 * 以前下拉選單只列出設定裡的載具，找不到就停在第一項，按開立或更新就換成錯的載具。
 * ezPay 訂單編輯頁見 EzpayCarrierOldNameTest，這裡測綠界的訂單編輯頁與兩家的訂閱編輯頁。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;

/**
 * @covers Woomp_Invoice_Data
 * @group invoice
 */
final class InvoiceDisabledCarrierTest extends WP_UnitTestCase {

	private const NUMBER = 'AB12345678901234';

	/** @var string yes 或 no */
	private $hpos = 'yes';

	public function setUp(): void {
		parent::setUp();
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		update_option( 'wc_woomp_enabled_ecpay_invoice', 'yes' );
		update_option( 'wc_woomp_enabled_ezpay_invoice', 'yes' );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	public function get_hpos(): string {
		return $this->hpos;
	}

	/**
	 * 建立帶有發票資料的訂單或訂閱
	 *
	 * @param string $vendor          ecpay 或 ezpay.
	 * @param bool   $is_subscription 是否為訂閱.
	 * @param string $individual      載具名稱.
	 */
	private function make_order( string $vendor, bool $is_subscription, string $individual ): int {
		$order = wc_create_order( [ 'customer_id' => self::factory()->user->create( [ 'role' => 'customer' ] ) ] );
		$type  = 'shop_order';
		if ( $is_subscription ) {
			if ( ! function_exists( 'wcs_create_subscription' ) ) {
				$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
			}
			$type  = 'shop_subscription';
			$order = wcs_create_subscription( [ 'order_id' => $order->get_id(), 'customer_id' => $order->get_customer_id(), 'billing_period' => 'month', 'billing_interval' => 1 ] );
		}
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_total( '1050' );
		$prefix = 'ecpay' === $vendor ? '_invoice_' : '_ezpay_invoice_';
		$order->update_meta_data( "_{$vendor}_invoice_data", [ "{$prefix}type" => 'individual', "{$prefix}individual" => $individual, "{$prefix}carrier" => self::NUMBER ] );
		$order->save();
		$this->assertSame( 'yes' === $this->hpos ? 'shop_order_placehold' : $type, get_post_type( $order->get_id() ), '儲存方式要和測試情境一致' );
		return $order->get_id();
	}

	/** 編輯頁發票區塊的載具選項，值 => [ 文字, 是否選取 ] */
	private function get_metabox_options( string $vendor, bool $is_subscription, int $id ): array {
		global $wp_meta_boxes;
		$wp_meta_boxes = [];
		remove_all_actions( 'current_screen' );
		remove_all_actions( 'add_meta_boxes' );
		if ( 'yes' === $this->hpos ) {
			$page   = $is_subscription ? 'wc-orders--shop_subscription' : 'wc-orders';
			$screen = "woocommerce_page_{$page}";
			$_GET   = [ 'page' => $page, 'action' => 'edit', 'id' => (string) $id ];
		} else {
			$screen = $is_subscription ? 'shop_subscription' : 'shop_order';
			$_GET   = [ 'post' => (string) $id, 'action' => 'edit' ];
		}
		set_current_screen( $screen );
		$field = 'ecpay' === $vendor ? new \WOOMPECPAYINVOICE\ShopOrder\Field() : new \WOOMPEZPAYINVOICE\ShopOrder\Field();
		$field->set_metabox();
		$object = 'yes' === $this->hpos ? wc_get_order( $id ) : get_post( $id );
		do_action( 'add_meta_boxes', $screen, $object );
		do_action( "add_meta_boxes_{$screen}", $object );
		$box = $wp_meta_boxes[ $screen ]['side']['default'][ "{$vendor}_invoice" ];
		ob_start();
		call_user_func( $box['callback'], $object, $box );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR );
		$options = [];
		$name    = 'ecpay' === $vendor ? '_invoice_individual' : '_ezpay_invoice_individual';
		foreach ( ( new DOMXPath( $dom ) )->query( "//select[@name='{$name}']/option" ) as $option ) {
			$options[ $option->getAttribute( 'value' ) ] = [ trim( $option->textContent ), $option->hasAttribute( 'selected' ) ];
		}
		return $options;
	}

	/** 在編輯頁不改內容直接按「更新」，送出畫面上選取的載具，回傳存下來的發票資料 */
	private function update_from_edit_page( string $vendor, int $id, array $options ): array {
		$chosen = array_keys( array_filter( $options, static fn( $option ) => $option[1] ) );
		$prefix = 'ecpay' === $vendor ? '_invoice_' : '_ezpay_invoice_';
		$_POST  = wp_slash(
			[
				'nonce'               => wp_create_nonce( 'invoice_handler' ),
				'orderId'             => (string) $id,
				"{$prefix}type"       => 'individual',
				"{$prefix}individual" => $chosen[0] ?? array_key_first( $options ), // 都沒選取時瀏覽器會停在第一項
				"{$prefix}carrier"    => self::NUMBER,
			]
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new WPDieException( 'die' );
				};
			}
		);
		ob_start();
		try {
			$ajax = 'ecpay' === $vendor ? new \WOOMPECPAYINVOICE\ShopOrder\Ajax() : new \WOOMPEZPAYINVOICE\ShopOrder\Ajax();
			$ajax->update_invoice();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$this->assertTrue( json_decode( ob_get_clean(), true )['success'] );
		return wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" );
	}

	/** 編輯頁 × 訂單儲存方式 */
	public function edit_pages(): array {
		$cases = [];
		foreach ( [ 'HPOS' => 'yes', '傳統訂單表' => 'no' ] as $storage => $hpos ) {
			$cases[ "綠界訂單，{$storage}" ]   = [ 'ecpay', false, $hpos ];
			$cases[ "綠界訂閱，{$storage}" ]   = [ 'ecpay', true, $hpos ];
			$cases[ "ezPay 訂閱，{$storage}" ] = [ 'ezpay', true, $hpos ];
		}
		return $cases;
	}

	/**
	 * @testdox 載具已停用時編輯頁仍選取原本的載具，直接按更新不會換掉
	 * @dataProvider edit_pages
	 */
	public function test_disabled_carrier_is_kept( string $vendor, bool $is_subscription, string $hpos ) {
		$this->hpos = $hpos;
		update_option( "wc_woomp_{$vendor}_invoice_carrier_type", [ '手機條碼', '雲端發票' ] );
		$id      = $this->make_order( $vendor, $is_subscription, '自然人憑證' );
		$options = $this->get_metabox_options( $vendor, $is_subscription, $id );
		$this->assertSame(
			[ '手機條碼' => [ '手機條碼', false ], '雲端發票' => [ '雲端發票', false ], '自然人憑證' => [ '自然人憑證（已停用）', true ] ],
			$options
		);

		$before = wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" );
		$this->assertSame( $before, array_filter( $this->update_from_edit_page( $vendor, $id, $options ) ) );

		if ( 'ecpay' === $vendor ) {
			$send = ( new EcpayInvoiceHandler() )->build_issue_request( wc_get_order( $id ), 'T1' )->Send;
			$this->assertSame( [ 2, self::NUMBER, 0 ], [ $send['CarruerType'], $send['CarruerNum'], $send['Print'] ], '送給綠界的仍是自然人憑證' );
		}
	}

	/**
	 * @testdox 載具仍在設定裡或沒有載具資料時，編輯頁的選項不變
	 * @dataProvider edit_pages
	 */
	public function test_options_unchanged_when_not_needed( string $vendor, bool $is_subscription, string $hpos ) {
		$this->hpos = $hpos;
		update_option( "wc_woomp_{$vendor}_invoice_carrier_type", [ '手機條碼', '自然人憑證' ] );
		$expected = [ '手機條碼' => [ '手機條碼', false ], '自然人憑證' => [ '自然人憑證', true ] ];
		$id       = $this->make_order( $vendor, $is_subscription, '自然人憑證' );
		$empty_id = $this->make_order( $vendor, $is_subscription, '' );
		$this->assertSame( $expected, $this->get_metabox_options( $vendor, $is_subscription, $id ) );

		// 綠界沒有載具資料時本來就不顯示載具選單。
		$expected['自然人憑證'][1] = false;
		$this->assertSame( 'ecpay' === $vendor ? [] : $expected, $this->get_metabox_options( $vendor, $is_subscription, $empty_id ) );
	}

	/** 英文載具名稱 => 綠界的載具名稱、CarruerType、Print */
	public function english_names(): array {
		return [
			[ 'Mobile Code', '手機條碼', 3, 0 ],
			[ 'Citizen Digital Certificate', '自然人憑證', 2, 0 ],
			[ 'Cloud Invoice', '雲端發票', 1, 0 ],
			[ 'Paper Invoice', '紙本發票', '', 1 ],
		];
	}

	/**
	 * @testdox 綠界訂單的載具名稱是英文時，編輯頁選取對應的中文名稱並正確開立
	 * @dataProvider english_names
	 */
	public function test_ecpay_english_name( string $english, string $name, $type, int $print ) {
		update_option( 'wc_woomp_ecpay_invoice_carrier_type', array_values( array_diff( Woomp_Invoice_Data::ECPAY_CARRIERS, [ $name ] ) ) );
		$id      = $this->make_order( 'ecpay', false, $english );
		$options = $this->get_metabox_options( 'ecpay', false, $id );
		$this->assertSame( [ $name => [ "{$name}（已停用）", true ] ], array_filter( $options, static fn( $option ) => $option[1] ) );
		$this->update_from_edit_page( 'ecpay', $id, $options );
		$send = ( new EcpayInvoiceHandler() )->build_issue_request( wc_get_order( $id ), 'T1' )->Send;
		$this->assertSame( [ $type, $print ], [ $send['CarruerType'], $send['Print'] ] );
	}

	/**
	 * @testdox 綠界不認得的載具名稱不補選項，和以前一樣停在第一項
	 */
	public function test_ecpay_unknown_name_unchanged() {
		update_option( 'wc_woomp_ecpay_invoice_carrier_type', [ '手機條碼', '雲端發票' ] );
		$id = $this->make_order( 'ecpay', false, 'モバイルコード' );
		$this->assertSame( [ '手機條碼' => [ '手機條碼', false ], '雲端發票' => [ '雲端發票', false ] ], $this->get_metabox_options( 'ecpay', false, $id ) );
	}

	/**
	 * @testdox 商家沒有存過載具設定時，編輯頁仍列出訂單原本的載具
	 */
	public function test_carrier_is_kept_without_setting() {
		delete_option( 'wc_woomp_ecpay_invoice_carrier_type' );
		$id = $this->make_order( 'ecpay', false, '雲端發票' );
		$this->assertSame( [ '雲端發票' => [ '雲端發票（已停用）', true ] ], $this->get_metabox_options( 'ecpay', false, $id ) );
	}
}
