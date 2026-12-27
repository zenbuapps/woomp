<?php
/**
 * ezPay、綠界電子發票後台操作整合測試：HPOS 列表按鈕、訂單編輯頁區塊、列表開立保留客人資料
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @covers Woomp_Invoice_Data
 * @group invoice
 */
final class InvoiceAdminHposTest extends WP_UnitTestCase {

	/** @var string yes 或 no */
	private $hpos = 'yes';

	public function setUp(): void {
		parent::setUp();
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		add_filter( 'pre_option_wc_woomp_enabled_ezpay_invoice', static fn() => 'yes' );
		add_filter( 'pre_option_wc_woomp_enabled_ecpay_invoice', static fn() => 'yes' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		$_POST = [];
		$_GET  = [];
		set_current_screen( 'front' );
		parent::tearDown();
	}

	public function get_hpos() {
		return $this->hpos;
	}

	/** 兩家 × HPOS 開關 */
	public function cases(): array {
		return [
			'ezPay HPOS 開' => [ 'ezpay', 'yes' ],
			'ezPay HPOS 關' => [ 'ezpay', 'no' ],
			'綠界 HPOS 開'  => [ 'ecpay', 'yes' ],
			'綠界 HPOS 關'  => [ 'ecpay', 'no' ],
		];
	}

	private static function prefix( string $provider ): string {
		return 'ezpay' === $provider ? '_ezpay_invoice_' : '_invoice_';
	}

	private static function admin( string $provider ) {
		return 'ezpay' === $provider ? new WOOMPEZPAYINVOICE\ShopOrder\Admin() : new WOOMPECPAYINVOICE\ShopOrder\Admin();
	}

	private static function ajax( string $provider ) {
		return 'ezpay' === $provider ? new WOOMPEZPAYINVOICE\ShopOrder\Ajax() : new WOOMPECPAYINVOICE\ShopOrder\Ajax();
	}

	private function make_order( string $provider, string $hpos, array $data ): WC_Order {
		$this->hpos = $hpos;
		$order      = wc_create_order();
		$order->set_total( '1050' );
		if ( $data ) {
			$order->update_meta_data( "_{$provider}_invoice_data", self::data( $provider, $data ) );
		}
		$order->save();
		$this->assertSame( 'yes' === $hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ) );
		return wc_get_order( $order->get_id() );
	}

	/** 加上各家的欄位前綴 */
	private static function data( string $provider, array $data ): array {
		$prefixed = [];
		foreach ( $data as $key => $value ) {
			$prefixed[ self::prefix( $provider ) . $key ] = $value;
		}
		return $prefixed;
	}

	/** 送出 AJAX 更新，回傳更新後有值的欄位 */
	private function post( string $provider, WC_Order $order, array $data ): array {
		$_POST = [ 'orderId' => (string) $order->get_id() ] + self::data( $provider, $data );
		$this->assertTrue( self::ajax( $provider )->update_invoice_data() );
		return array_filter( (array) wc_get_order( $order->get_id() )->get_meta( "_{$provider}_invoice_data" ) );
	}

	/**
	 * @testdox 列表按鈕的值是訂單 ID（HPOS 傳入訂單物件、傳統傳入 ID）
	 * @dataProvider cases
	 */
	public function test_list_button_value( string $provider, string $hpos ) {
		$order = $this->make_order( $provider, $hpos, [] );
		$arg   = 'yes' === $hpos ? $order : $order->get_id();
		$html  = static function () use ( $provider, $arg ) {
			ob_start();
			self::admin( $provider )->shop_order_column( 'wmp_invoice_no', $arg );
			return ob_get_clean();
		};
		$this->assertStringContainsString( 'value="' . $order->get_id() . '"', $html() );
		$this->assertStringContainsString( 'btnGenerateInvoice', $html() );

		$order->update_meta_data( "_{$provider}_invoice_number", 'AB00000001' );
		$order->save();
		$this->assertStringContainsString( 'value="' . $order->get_id() . '"', $html() );
		$this->assertStringContainsString( 'btnInvalidInvoice', $html() );
	}

	/**
	 * @testdox 列表開立（沒有送發票欄位）保留客人結帳填的資料
	 * @dataProvider cases
	 */
	public function test_list_keeps_customer_data( string $provider, string $hpos ) {
		$samples = [
			[ 'type' => 'company', 'company_name' => '測試公司', 'tax_id' => '12345678' ],
			[ 'type' => 'individual', 'individual' => '手機條碼', 'carrier' => '/ABC1234' ],
			[ 'type' => 'donate', 'donate' => '168001' ],
		];
		foreach ( $samples as $data ) {
			$order = $this->make_order( $provider, $hpos, $data );
			$this->assertSame( self::data( $provider, $data ), $this->post( $provider, $order, [] ) );
			// 升級前載入、還開著的列表頁，綠界只會送出類型。
			$this->assertEqualsCanonicalizing( self::data( $provider, $data ), $this->post( $provider, $order, [ 'type' => $data['type'] ] ) );
		}
	}

	/**
	 * @testdox 沒有發票資料的舊訂單，從列表開立時沿用原本的預設值
	 * @dataProvider cases
	 */
	public function test_list_default_for_empty_order( string $provider, string $hpos ) {
		$order = $this->make_order( $provider, $hpos, [] );
		$this->post( $provider, $order, [] );
		$expected = self::data( $provider, [ 'type' => 'ecpay' === $provider ? 'individual' : '', 'individual' => '', 'carrier' => '', 'company_name' => '', 'tax_id' => '', 'donate' => '' ] );
		$this->assertSame( $expected, wc_get_order( $order->get_id() )->get_meta( "_{$provider}_invoice_data" ) );
	}

	/**
	 * @testdox 編輯頁換發票類型時清空其他類型的欄位；清空欄位也會存
	 * @dataProvider cases
	 */
	public function test_edit_page_replaces_data( string $provider, string $hpos ) {
		$order = $this->make_order( $provider, $hpos, [ 'type' => 'company', 'company_name' => '測試公司', 'tax_id' => '12345678' ] );
		$this->assertSame( self::data( $provider, [ 'type' => 'company', 'company_name' => "O'Brien" ] ), $this->post( $provider, $order, [ 'type' => 'company', 'company_name' => "O\\'Brien", 'tax_id' => '' ] ) );
		$this->assertSame( self::data( $provider, [ 'type' => 'donate', 'donate' => '168001' ] ), $this->post( $provider, $order, [ 'type' => 'donate', 'donate' => '168001' ] ) );
	}

	/**
	 * @testdox 舊版綠界外掛的訂單，從列表開立時先轉換資料再開立
	 */
	public function test_ecpay_legacy_order_from_list() {
		$order = $this->make_order( 'ecpay', 'yes', [] );
		$order->update_meta_data( '_invoice_type', 'company' );
		$order->update_meta_data( '_invoice_no', '12345678' );
		$order->save();
		$data = $this->post( 'ecpay', $order, [] );
		$this->assertSame( 'company', $data['_invoice_type'] );
		$this->assertSame( '12345678', $data['_invoice_tax_id'] );
	}

	/**
	 * @testdox HPOS 訂單編輯頁有發票區塊與按鈕，客人填的內容有跳脫；沒有訂單權限時不顯示
	 * @testWith ["ezpay"]
	 *           ["ecpay"]
	 */
	public function test_hpos_edit_page_has_metabox( string $provider ) {
		global $wp_meta_boxes;
		$order  = $this->make_order( $provider, 'yes', [ 'type' => 'company', 'company_name' => '"><b>x', 'tax_id' => '12345678' ] );
		$screen = 'woocommerce_page_wc-orders';
		$_GET   = [ 'page' => 'wc-orders', 'action' => 'edit', 'id' => (string) $order->get_id() ];
		$class  = 'ezpay' === $provider ? 'WOOMPEZPAYINVOICE\ShopOrder\Field' : 'WOOMPECPAYINVOICE\ShopOrder\Field';
		remove_all_actions( 'current_screen' );
		set_current_screen( $screen );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		( new $class() )->set_metabox();
		$this->assertFalse( has_action( "add_meta_boxes_{$screen}" ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		( new $class() )->set_metabox();
		do_action( "add_meta_boxes_{$screen}", $order );
		$box = $wp_meta_boxes[ $screen ]['side']['default'][ "{$provider}_invoice" ];
		ob_start();
		call_user_func( $box['callback'], $order, $box );
		$html = ob_get_clean();
		$this->assertStringContainsString( '12345678', $html );
		$this->assertStringContainsString( 'value="' . $order->get_id() . '">開立發票', preg_replace( '/\s+/', ' ', $html ) );
		$this->assertStringContainsString( '更新發票資料', $html );
		$this->assertStringNotContainsString( '"><b>x', $html );
	}
}
