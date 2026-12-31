<?php
/**
 * 訂單只保存並送出目前發票類型的欄位
 *
 * 結帳頁切換發票類型後，隱藏欄位的內容仍會送出。綠界只要有統編就開成公司發票，
 * 所以客人填過統編再改回「個人」或改選「捐贈」，以前會開成公司發票。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;

/**
 * @covers Woomp_Invoice_Data
 * @group invoice
 */
final class InvoiceTypeFieldsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'wc_woomp_enabled_ecpay_invoice', 'yes' );
		update_option( 'wc_woomp_enabled_ezpay_invoice', 'yes' );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		$_POST = [];
		parent::tear_down();
	}

	private static function make_order( array $meta = [] ): int {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '105' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product );
		$order->set_billing_last_name( '王' );
		$order->set_billing_first_name( '小明' );
		$order->calculate_totals();
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		return $order->get_id();
	}

	/** 綠界要送出的 [ 統編, 買受人, 捐贈, 捐贈碼, 載具類別, 載具號碼, 列印 ] */
	private static function get_ecpay_request( int $id ): array {
		$send = ( new EcpayInvoiceHandler() )->build_issue_request( wc_get_order( $id ), 'T1' )->Send;
		return [ $send['CustomerIdentifier'], $send['CustomerName'], $send['Donation'], $send['LoveCode'], $send['CarruerType'], $send['CarruerNum'], $send['Print'] ];
	}

	/** 發票類型 => [ 要存的欄位, 綠界要送出的內容 ]，每一種都送出全部欄位 */
	public function invoice_types(): array {
		return [
			'個人' => [ 'individual', [ 'individual' => '手機條碼', 'carrier' => '/ABC1234' ], [ '', '王小明', 0, '', 3, '/ABC1234', 0 ] ],
			'公司' => [ 'company', [ 'company_name' => '甲公司', 'tax_id' => '12345678' ], [ '12345678', '甲公司', 0, '', '', '', 1 ] ],
			'捐贈' => [ 'donate', [ 'donate' => '25885' ], [ '', '王小明', 1, '25885', '', '', 0 ] ],
		];
	}

	/**
	 * @testdox 結帳時送出全部欄位，綠界與 ezPay 只保存目前類型的欄位，綠界照目前類型開立
	 * @dataProvider invoice_types
	 */
	public function test_checkout_keeps_only_current_type( string $type, array $fields, array $request ) {
		$posted = [ 'invoice-type' => $type, 'individual-invoice' => '手機條碼', 'carrier-number' => '/ABC1234', 'company-name' => '甲公司', 'taxid-number' => '12345678', 'donate-number' => '25885' ];
		$_POST  = $posted;
		foreach ( $posted as $key => $value ) {
			$_POST[ "ezpay-{$key}" ] = $value;
		}
		$id = self::make_order();
		( new \WOOMPECPAYINVOICE\Templates\Checkout() )->set_invoice_meta( $id );
		// ezPay 的公司與捐贈發票有既有的未定義索引警告，與這裡無關。
		@( new \WOOMPEZPAYINVOICE\Templates\Checkout() )->set_invoice_meta( $id ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ecpay_fields = $fields;
		if ( 'company' === $type ) { // 綠界的公司發票可以搭配載具，客人選了就保留。
			$ecpay_fields += [ 'individual' => '手機條碼', 'carrier' => '/ABC1234' ];
			$request       = [ '12345678', '甲公司', 0, '', 3, '/ABC1234', 0 ];
		}
		$this->assertEquals( self::add_prefix( '_invoice_', $type, $ecpay_fields ), wc_get_order( $id )->get_meta( '_ecpay_invoice_data' ) );
		$this->assertEquals( self::add_prefix( '_ezpay_invoice_', $type, $fields ), wc_get_order( $id )->get_meta( '_ezpay_invoice_data' ) );
		$this->assertSame( $request, self::get_ecpay_request( $id ) );
	}

	private static function add_prefix( string $prefix, string $type, array $fields ): array {
		$data = [ "{$prefix}type" => $type ];
		foreach ( $fields as $key => $value ) {
			$data[ $prefix . $key ] = $value;
		}
		return $data;
	}

	/**
	 * @testdox 綠界公司發票沒有選載具（JS 已清空，瀏覽器不送出）時，不會帶上留下的載具號碼
	 */
	public function test_checkout_company_without_carrier() {
		$_POST = [ 'invoice-type' => 'company', 'carrier-number' => '/ABC1234', 'company-name' => '甲公司', 'taxid-number' => '12345678', 'donate-number' => '25885' ];
		$id    = self::make_order();
		( new \WOOMPECPAYINVOICE\Templates\Checkout() )->set_invoice_meta( $id );
		$this->assertArrayNotHasKey( '_invoice_carrier', wc_get_order( $id )->get_meta( '_ecpay_invoice_data' ) );
		$this->assertSame( [ '12345678', '甲公司', 0, '', '', '', 1 ], self::get_ecpay_request( $id ) );
	}

	/**
	 * @testdox 綠界公司發票帶載具的訂單，編輯頁只按「更新」不會改變開立結果
	 */
	public function test_edit_page_keeps_company_carrier() {
		$fields = [ 'individual' => '手機條碼', 'carrier' => '/ABC1234', 'company_name' => '甲公司', 'tax_id' => '12345678' ];
		$id     = self::make_order( [ '_ecpay_invoice_data' => self::add_prefix( '_invoice_', 'company', $fields ) ] );
		$before = self::get_ecpay_request( $id );
		self::save_edit_page( \WOOMPECPAYINVOICE\ShopOrder\Admin::class, '_invoice_', $id, [ 'type' => 'company', 'donate' => '' ] + $fields );
		$this->assertSame( [ '12345678', '甲公司', 0, '', 3, '/ABC1234', 0 ], $before );
		$this->assertSame( $before, self::get_ecpay_request( $id ) );
	}

	/**
	 * @testdox 訂單有統編、沒有發票類型時，編輯頁只按「更新」保留統編；真的改了類型才清掉
	 * @dataProvider vendors
	 */
	public function test_edit_page_keeps_fields_without_type( string $vendor, string $prefix, string $class ) {
		$fields = [ 'company_name' => '甲公司', 'tax_id' => '12345678' ];
		$stored = [];
		foreach ( $fields as $key => $value ) {
			$stored[ $prefix . $key ] = $value;
		}
		$id = self::make_order( [ "_{$vendor}_invoice_data" => $stored ] );
		// 沒有類型時，瀏覽器會停在並送出第一個選項「個人」。
		self::save_edit_page( $class, $prefix, $id, [ 'type' => 'individual', 'carrier' => '', 'donate' => '' ] + $fields );
		$this->assertSame( $stored, array_intersect_key( wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" ), $stored ) );
		if ( 'ecpay' === $vendor ) {
			$this->assertSame( [ '12345678', '甲公司' ], array_slice( self::get_ecpay_request( $id ), 0, 2 ) );
		}

		// 在畫面上改類型時，JS 會清空其他欄位。
		$id = self::make_order( [ "_{$vendor}_invoice_data" => $stored ] );
		self::save_edit_page( $class, $prefix, $id, [ 'type' => 'donate', 'carrier' => '', 'company_name' => '', 'tax_id' => '', 'donate' => '25885' ] );
		$this->assertEquals( self::add_prefix( $prefix, 'donate', [ 'donate' => '25885' ] ), wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" ) );
	}

	/**
	 * @testdox 結帳沒有送出發票類型（自訂結帳頁）時，綠界照舊保存送出的欄位
	 */
	public function test_checkout_without_type_is_unchanged() {
		$_POST = [ 'company-name' => '甲公司', 'taxid-number' => '12345678' ];
		$id    = self::make_order();
		( new \WOOMPECPAYINVOICE\Templates\Checkout() )->set_invoice_meta( $id );
		$this->assertSame( '12345678', self::get_ecpay_request( $id )[0] );
	}

	/**
	 * @testdox 立吉富只保存目前類型的欄位；同一張訂單改類型重新結帳時清掉上次的欄位
	 */
	public function test_paynow_checkout_keeps_only_current_type() {
		$paynow = ( new ReflectionClass( 'Paynow_Einvoice' ) )->newInstanceWithoutConstructor();
		$id     = self::make_order();
		$all    = [ 'carrier_type' => 'ei_carrier_type_mobile_code', 'carrier_num' => '/ABC1234', 'buyer_name' => '甲公司', 'ubn' => '12345678', 'donate_org' => '25885' ];
		$used   = [
			'b2b'    => [ 'buyer_name', 'ubn' ],
			'b2c'    => [ 'carrier_type', 'carrier_num' ],
			'donate' => [ 'donate_org' ],
		];
		foreach ( [ 'b2b', 'b2c', 'donate', 'b2b' ] as $type ) {
			$_POST = [ 'paynow_ei_issue_type' => $type ];
			foreach ( $all as $key => $value ) {
				$_POST[ "paynow_ei_{$key}" ] = $value;
			}
			$paynow->paynow_update_order_einvoice_data( $id );
			$order = wc_get_order( $id );
			$this->assertSame( $type, $order->get_meta( '_paynow_ei_issue_type' ) );
			foreach ( $all as $key => $value ) {
				$this->assertSame( in_array( $key, $used[ $type ], true ) ? $value : '', $order->get_meta( "_paynow_ei_{$key}" ), "{$type} {$key}" );
			}
		}

		// 改用雲端載具時不留號碼。
		$_POST = [ 'paynow_ei_issue_type' => 'b2c', 'paynow_ei_carrier_type' => '', 'paynow_ei_carrier_num' => '/ABC1234' ];
		$paynow->paynow_update_order_einvoice_data( $id );
		$this->assertSame( '', wc_get_order( $id )->get_meta( '_paynow_ei_carrier_num' ) );
	}

	/** 綠界與 ezPay */
	public function vendors(): array {
		return [
			'綠界'  => [ 'ecpay', '_invoice_', \WOOMPECPAYINVOICE\ShopOrder\Admin::class ],
			'ezPay' => [ 'ezpay', '_ezpay_invoice_', \WOOMPEZPAYINVOICE\ShopOrder\Admin::class ],
		];
	}

	private static function save_edit_page( string $class, string $prefix, int $id, array $posted ): void {
		$_POST = [];
		foreach ( $posted as $key => $value ) {
			$_POST[ $prefix . $key ] = $value;
		}
		( new ReflectionClass( $class ) )->newInstanceWithoutConstructor()->update_invoice_data( $id, null, true );
	}

	/**
	 * @testdox 編輯頁改了發票類型再按「更新」，只保存新類型的欄位
	 * @dataProvider vendors
	 */
	public function test_edit_page_type_change( string $vendor, string $prefix, string $class ) {
		$all   = [ 'individual' => '手機條碼', 'carrier' => '/ABC1234', 'company_name' => '甲公司', 'tax_id' => '12345678', 'donate' => '25885' ];
		$types = $this->invoice_types();
		$id    = self::make_order( [ "_{$vendor}_invoice_data" => self::add_prefix( $prefix, 'company', $all ) ] );
		foreach ( [ '個人', '捐贈', '公司' ] as $name ) {
			[ $type, $fields, $request ] = $types[ $name ];
			self::save_edit_page( $class, $prefix, $id, [ 'type' => $type ] + $all );
			$this->assertEquals( self::add_prefix( $prefix, $type, $fields ), wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" ), $name );
			if ( 'ecpay' === $vendor ) {
				$this->assertSame( $request, self::get_ecpay_request( $id ), $name );
			}
		}
	}

	/**
	 * @testdox 公司訂單只按「更新」，不會存進隱藏的載具選單（以前綠界會變成帶載具、不列印）
	 * @dataProvider vendors
	 */
	public function test_edit_page_does_not_add_hidden_carrier( string $vendor, string $prefix, string $class ) {
		$company = [ 'company_name' => '甲公司', 'tax_id' => '12345678' ];
		$id      = self::make_order( [ "_{$vendor}_invoice_data" => self::add_prefix( $prefix, 'company', $company ) ] );
		self::save_edit_page( $class, $prefix, $id, [ 'type' => 'company', 'individual' => '雲端發票', 'carrier' => '', 'donate' => '' ] + $company );
		$this->assertEquals( self::add_prefix( $prefix, 'company', $company ), wc_get_order( $id )->get_meta( "_{$vendor}_invoice_data" ) );
		if ( 'ecpay' === $vendor ) {
			$this->assertSame( [ '12345678', '甲公司', 0, '', '', '', 1 ], self::get_ecpay_request( $id ) );
		}
	}

	/** 修正前成立、同時有「個人」與統編的綠界訂單 */
	private static function make_old_order(): int {
		return self::make_order( [ '_ecpay_invoice_data' => self::add_prefix( '_invoice_', 'individual', [ 'individual' => '雲端發票', 'company_name' => '甲公司', 'tax_id' => '12345678', 'donate' => '' ] ) ] );
	}

	/**
	 * @testdox 舊訂單（個人＋統編）：開立、列表按開立、編輯頁按「更新」都維持開成公司發票
	 */
	public function test_old_order_result_is_unchanged() {
		$expected = [ '12345678', '甲公司', 0, '', 1, '', 0 ];
		$id       = self::make_old_order();
		$this->assertSame( $expected, self::get_ecpay_request( $id ), '自動開立' );

		$_POST = [ 'orderId' => (string) $id ];
		( new \WOOMPECPAYINVOICE\ShopOrder\Ajax() )->update_invoice_data();
		$this->assertSame( $expected, self::get_ecpay_request( $id ), '訂單列表按開立' );

		self::save_edit_page( \WOOMPECPAYINVOICE\ShopOrder\Admin::class, '_invoice_', $id, [ 'type' => 'individual', 'individual' => '雲端發票', 'carrier' => '', 'company_name' => '甲公司', 'tax_id' => '12345678', 'donate' => '' ] );
		$this->assertSame( $expected, self::get_ecpay_request( $id ), '編輯頁只按更新' );
	}

	/**
	 * @testdox 舊訂單（個人＋統編）：編輯頁按「開立發票」照畫面開個人發票，和以前相同
	 */
	public function test_old_order_issued_from_edit_page_is_individual() {
		$id    = self::make_old_order();
		$_POST = [ 'orderId' => (string) $id, '_invoice_type' => 'individual', '_invoice_individual' => '雲端發票', '_invoice_carrier' => '' ];
		( new \WOOMPECPAYINVOICE\ShopOrder\Ajax() )->update_invoice_data();
		$this->assertSame( [ '', '王小明', 0, '', 1, '', 0 ], self::get_ecpay_request( $id ) );
	}

	/** 發票類型與載具 => 編輯頁有沒有載具選單 */
	public function metabox_cases(): array {
		return [
			'公司'               => [ 'company', '', true ],
			'捐贈'               => [ 'donate', '', true ],
			'個人，沒有載具資料' => [ 'individual', '', false ],
		];
	}

	/**
	 * @testdox 綠界公司與捐贈訂單的編輯頁有載具選單，改成個人時才選得到載具
	 * @dataProvider metabox_cases
	 */
	public function test_ecpay_carrier_select_exists( string $type, string $individual, bool $has_select ) {
		global $wp_meta_boxes;
		$wp_meta_boxes = [];
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		$id   = self::make_order( [ '_ecpay_invoice_data' => self::add_prefix( '_invoice_', $type, [ 'individual' => $individual ] ) ] );
		$_GET = [ 'page' => 'wc-orders', 'action' => 'edit', 'id' => (string) $id ];
		remove_all_actions( 'current_screen' );
		set_current_screen( 'woocommerce_page_wc-orders' );
		( new \WOOMPECPAYINVOICE\ShopOrder\Field() )->set_metabox();
		do_action( 'add_meta_boxes_woocommerce_page_wc-orders', wc_get_order( $id ) );
		ob_start();
		call_user_func( $wp_meta_boxes['woocommerce_page_wc-orders']['side']['default']['ecpay_invoice']['callback'] );
		$html = ob_get_clean();
		$_GET = [];
		set_current_screen( 'front' );
		$this->assertSame( $has_select, str_contains( $html, 'name="_invoice_individual"' ) );
	}
}
