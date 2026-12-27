<?php
/**
 * 電子發票後台操作權限整合測試
 *
 * 發票 nonce 在每個後台頁面都拿得到，能進後台的投稿者、作者也有，所以開立、作廢、更新都要另外檢查訂單編輯權限。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @covers Woomp_Invoice_Permission
 * @group invoice
 */
final class InvoicePermissionTest extends WP_UnitTestCase {

	private const ACTIONS = [
		'gen_invoice',
		'invalid_invoice',
		'update_invoice',
		'gen_invoice_ezpay',
		'invalid_invoice_ezpay',
		'update_invoice_ezpay',
		'paynow_issue_einvoice',
		'paynow_cancel_einvoice',
	];

	/** @var string[] 外掛嘗試連線的網址 */
	private $requests = [];

	/** @var string HPOS 開關 */
	private $hpos = 'no';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', [ $this, 'block_http' ], 1, 3 );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'die_handler' ] );
		add_role(
			'invoice_clerk',
			'發票人員',
			[
				'read'                       => true,
				'edit_shop_orders'           => true,
				'edit_others_shop_orders'    => true,
				'edit_published_shop_orders' => true,
				'edit_private_shop_orders'   => true,
			]
		);
	}

	public function tear_down(): void {
		$_POST = [];
		$_GET  = [];
		unset( $_REQUEST['_wpnonce'] );
		remove_role( 'invoice_clerk' );
		parent::tear_down();
	}

	public function get_hpos() {
		return $this->hpos;
	}

	public function block_http( $pre, $args, $url ) {
		$this->requests[] = $url;
		return new WP_Error( 'blocked', 'blocked' );
	}

	public function die_handler() {
		return static function () {
			throw new WPDieException( 'die' );
		};
	}

	private function make_order( string $hpos ): WC_Order {
		$this->hpos = $hpos;
		$order      = wc_create_order();
		$this->assertSame( 'yes' === $hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ) );
		$order->set_total( '100' );
		$order->update_meta_data( '_ecpay_invoice_data', [ '_invoice_type' => 'company' ] );
		$order->update_meta_data( '_ezpay_invoice_data', [ '_ezpay_invoice_type' => 'company' ] );
		$order->update_meta_data( '_paynow_ei_result_invoice_number', 'AA00000001' );
		$order->save();
		return $order;
	}

	private function login( string $role ): void {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( [ 'role' => $role ] ) );
	}

	private function call( string $action, int $order_id, bool $valid_nonce ): array {
		$is_paynow = 0 === strpos( $action, 'paynow_' );
		$nonce     = $valid_nonce ? wp_create_nonce( $is_paynow ? $action : 'invoice_handler' ) : 'bad';
		$_POST     = $is_paynow ? [] : [ 'orderId' => (string) $order_id, 'nonce' => $nonce ];
		$_GET      = $is_paynow ? [ 'order_id' => (string) $order_id, '_wpnonce' => $nonce ] : [];
		$_REQUEST  = array_merge( $_GET, $_POST );

		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		return (array) json_decode( (string) ob_get_clean(), true );
	}

	private static function message( array $response ): string {
		$data = $response['data'] ?? '';
		return (string) ( is_array( $data ) ? ( $data['message'] ?? '' ) : $data );
	}

	public function denied(): array {
		$cases = [];
		foreach ( [ 'no', 'yes' ] as $hpos ) {
			foreach ( [ 'subscriber', 'contributor', 'author', 'editor', 'customer', '' ] as $role ) {
				$cases[ "HPOS {$hpos}／" . ( $role ? $role : '未登入' ) ] = [ $hpos, $role ];
			}
		}
		return $cases;
	}

	/**
	 * @testdox 沒有訂單權限的人，即使 nonce 正確也不能開立、作廢、更新發票
	 * @dataProvider denied
	 */
	public function test_denied( string $hpos, string $role ) {
		$order = $this->make_order( $hpos );
		$this->login( $role );
		$this->requests = [];
		foreach ( self::ACTIONS as $action ) {
			$response = $this->call( $action, $order->get_id(), true );
			$this->assertFalse( $response['success'], $action );
			$this->assertStringContainsString( '沒有編輯這張訂單的權限', self::message( $response ), $action );
		}
		$this->assertSame( [], $this->requests, '不可連線到發票服務' );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( [ '_invoice_type' => 'company' ], $fresh->get_meta( '_ecpay_invoice_data' ) );
		$this->assertSame( [ '_ezpay_invoice_type' => 'company' ], $fresh->get_meta( '_ezpay_invoice_data' ) );
	}

	public function allowed(): array {
		$cases = [];
		foreach ( [ 'no', 'yes' ] as $hpos ) {
			foreach ( [ 'administrator', 'shop_manager', 'invoice_clerk' ] as $role ) {
				$cases[ "HPOS {$hpos}／{$role}" ] = [ $hpos, $role ];
			}
		}
		return $cases;
	}

	/**
	 * @testdox 管理員、商店經理、有訂單權限的自訂角色照常使用，且 nonce 檢查仍在
	 * @dataProvider allowed
	 */
	public function test_allowed( string $hpos, string $role ) {
		$order = $this->make_order( $hpos );
		$this->login( $role );

		foreach ( self::ACTIONS as $action ) {
			$response = $this->call( $action, $order->get_id(), false );
			$this->assertFalse( $response['success'], "{$action} nonce 錯誤要擋下" );
			$this->assertStringNotContainsString( '權限', self::message( $response ), $action );
		}

		$response = $this->call( 'update_invoice', $order->get_id(), true );
		$this->assertTrue( $response['success'] );
		$response = $this->call( 'update_invoice_ezpay', $order->get_id(), true );
		$this->assertTrue( $response['success'] );
		$this->requests = [];
		$this->call( 'paynow_issue_einvoice', $order->get_id(), true );
		$this->call( 'paynow_cancel_einvoice', $order->get_id(), true );
		$this->assertNotEmpty( $this->requests, '有權限時要真的送出' );
	}

	/**
	 * @testdox 只能編輯自己的訂單的角色，不能處理別人的訂單
	 * @testWith ["no"]
	 *           ["yes"]
	 */
	public function test_own_orders_only( string $hpos ) {
		add_role( 'own_orders', '只管自己', [ 'read' => true, 'edit_shop_orders' => true ] );
		$order = $this->make_order( $hpos );
		$this->login( 'own_orders' );
		$this->assertFalse( Woomp_Invoice_Permission::can_edit_order( $order->get_id() ) );
		remove_role( 'own_orders' );
	}

	/**
	 * @testdox PayNow 批次開立只處理有權限的訂單
	 * @testWith ["no", "handle_bulk_actions-edit-shop_order"]
	 *           ["yes", "handle_bulk_actions-woocommerce_page_wc-orders"]
	 */
	public function test_paynow_bulk( string $hpos, string $hook ) {
		$order = $this->make_order( $hpos );
		$item  = new WC_Order_Item_Product();
		$item->set_props( [ 'name' => 'A', 'quantity' => 1, 'subtotal' => 100, 'total' => 100 ] );
		$order->add_item( $item );
		$order->delete_meta_data( '_paynow_ei_result_invoice_number' ); // 還沒開立
		$order->save();

		$this->requests = [];
		$this->login( 'author' );
		apply_filters( $hook, 'http://example.org/', 'paynow_bulk_issue_einvoice', [ $order->get_id() ] );
		$this->assertSame( [], $this->requests );

		$this->login( 'shop_manager' );
		apply_filters( $hook, 'http://example.org/', 'paynow_bulk_issue_einvoice', [ $order->get_id() ] );
		$this->assertNotEmpty( $this->requests );
	}

	/**
	 * @testdox 綠界舊發票資料轉換（admin_init）只在有訂單權限的人開啟訂單時執行
	 */
	public function test_ecpay_legacy_data_conversion() {
		global $pagenow;
		$order = $this->make_order( 'no' );
		$order->update_meta_data( '_invoice_type', 'personal' );
		$order->save();
		$old_pagenow = $pagenow;
		$pagenow     = 'post.php';
		$_GET        = [ 'post' => (string) $order->get_id() ];
		$admin       = new WOOMPECPAYINVOICE\ShopOrder\Admin();

		$this->login( 'author' );
		$admin->update_invoice_exist_data();
		$this->assertSame( 'personal', wc_get_order( $order->get_id() )->get_meta( '_invoice_type' ) );

		$this->login( 'shop_manager' );
		$admin->update_invoice_exist_data();
		$this->assertSame( [ '_invoice_type' => 'individual' ], wc_get_order( $order->get_id() )->get_meta( '_ecpay_invoice_data' ) );
		$pagenow = $old_pagenow;
	}

	/**
	 * @testdox 沒有登入者時，PayNow 自動開立照常執行
	 */
	public function test_auto_issue_without_user() {
		update_option( 'wc_settings_tab_issue_mode', 'auto' );
		update_option( 'wc_settings_tab_issue_at', 'completed' );
		$order = $this->make_order( 'no' );
		$item  = new WC_Order_Item_Product();
		$item->set_props( [ 'name' => 'A', 'quantity' => 1, 'subtotal' => 100, 'total' => 100 ] );
		$order->add_item( $item );
		$order->delete_meta_data( '_paynow_ei_result_invoice_number' ); // 還沒開立
		$order->save();
		wp_set_current_user( 0 );
		$this->requests = [];
		$order->update_status( 'completed' );
		$this->assertNotEmpty( preg_grep( '/paynow/i', $this->requests ) );
	}
}
