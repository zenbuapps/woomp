<?php
/**
 * PayNow 發票資料不會被背景儲存清空（統編、抬頭、載具）
 *
 * 以前 InoviceManagement::save_meta_box() 掛在 save_post，沒有檢查表單有沒有送出，
 * 傳統訂單表下改狀態、續訂、排程、REST、批次操作都會把發票資料寫成空值，公司發票就開成個人發票。
 *
 * @package Woomp\Tests\Integration
 */

use J7\Woomp\Admin\InoviceManagement\InoviceManagement;

/**
 * @covers \J7\Woomp\Admin\InoviceManagement\InoviceManagement
 * @group subscription
 * @group invoice
 */
final class PaynowInvoiceDataKeptTest extends WP_UnitTestCase {

	/** 公司發票 */
	private const B2B = [
		'_paynow_ei_issue_type' => 'b2b',
		'_paynow_ei_buyer_name' => '測試公司',
		'_paynow_ei_ubn'        => '12345678',
	];

	/** 個人發票＋手機條碼 */
	private const CARRIER = [
		'_paynow_ei_issue_type'   => 'b2c',
		'_paynow_ei_carrier_type' => 'ei_carrier_type_mobile_code',
		'_paynow_ei_carrier_num'  => '/ABC1234',
	];

	/** @var string yes 或 no */
	private $hpos = 'no';

	/** @var string HPOS 與傳統訂單表同步：yes 或 no */
	private $sync = 'no';

	/** @var string[] 送給 PayNow 的每列資料 */
	private $sent = [];

	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Subscription' ) || ! class_exists( InoviceManagement::class ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}
		require_once WC()->plugin_path() . '/includes/admin/wc-meta-box-functions.php';
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => $this->hpos );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => $this->sync );
		add_filter( 'pre_option_wc_settings_tab_issue_mode', static fn() => 'auto' );
		add_filter( 'pre_option_wc_settings_tab_issue_at', static fn() => 'completed' );
		add_filter( 'pre_http_request', [ $this, 'fake_paynow' ], 10, 3 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	/** 攔下所有對外連線；開立請求記下明細 */
	public function fake_paynow( $pre, $args, $url ) {
		$body = is_string( $args['body'] ?? null ) ? $args['body'] : '';
		if ( ! preg_match( '#<csvStr>(.*?)</csvStr>#s', $body, $m ) ) {
			return new WP_Error( 'blocked', 'blocked' );
		}
		$rows       = explode( PHP_EOL, base64_decode( urldecode( html_entity_decode( $m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) ) ) ); // phpcs:ignore
		$this->sent = array_merge( $this->sent, array_filter( $rows ) );
		return new WP_Error( 'blocked', 'blocked' );
	}

	/** 訂單表：傳統、HPOS、HPOS 加上同步 */
	public function modes(): array {
		return [
			'HPOS 關'   => [ 'no', 'no' ],
			'HPOS 開'   => [ 'yes', 'no' ],
			'HPOS 開＋同步' => [ 'yes', 'yes' ],
		];
	}

	private function use_mode( string $hpos, string $sync ): void {
		$this->hpos = $hpos;
		$this->sync = $sync;
	}

	private function make_order( array $data ): WC_Order {
		$order = wc_create_order( [ 'customer_id' => self::factory()->user->create( [ 'role' => 'customer' ] ) ] );
		$item  = new WC_Order_Item_Product();
		$item->set_props(
			[
				'name'     => '測試商品',
				'quantity' => 1,
				'subtotal' => 1050,
				'total'    => 1050,
			]
		);
		$order->add_item( $item );
		$order->set_total( '1050' );
		$order->save();
		return $this->put( $order, $data );
	}

	private function make_subscription( WC_Order $parent, array $data ): WC_Subscription {
		$subscription = wcs_create_subscription(
			[
				'order_id'         => $parent->get_id(),
				'customer_id'      => $parent->get_customer_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => 'active',
			]
		);
		$this->assertNotWPError( $subscription );
		$item = new WC_Order_Item_Product();
		$item->set_props(
			[
				'name'     => '訂閱商品',
				'quantity' => 1,
				'subtotal' => 1050,
				'total'    => 1050,
			]
		);
		$subscription->add_item( $item );
		$subscription->set_total( '1050' );
		$subscription->save();
		return $this->put( $subscription, $data );
	}

	/** 寫入發票資料；只存 meta，不會觸發 save_post */
	private function put( WC_Order $order, array $data ): WC_Order {
		foreach ( $data as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save_meta_data();
		$order = wcs_is_subscription( $order ) ? wcs_get_subscription( $order->get_id() ) : wc_get_order( $order->get_id() );
		$this->assert_data( $data, $order->get_id(), '前提：發票資料已寫入' );
		return $order;
	}

	/** 訂單上有值的發票欄位 */
	private function invoice_data( int $id ): array {
		$order = wc_get_order( $id );
		$data  = [];
		foreach ( array_keys( Paynow_Einvoice::get_einvoice_fields() ) as $field ) {
			$data[ "_$field" ] = $order->get_meta( "_$field" );
		}
		return array_filter( $data );
	}

	private function assert_data( array $expected, int $id, string $message = '' ): void {
		ksort( $expected );
		$actual = $this->invoice_data( $id );
		ksort( $actual );
		$this->assertSame( $expected, $actual, $message );
	}

	/**
	 * @testdox 改狀態、REST、批次編輯、背景更新後，發票資料不變
	 * @dataProvider modes
	 */
	public function test_order_saves_keep_data( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$actions = [
			'改狀態'       => static fn( $id ) => wc_get_order( $id )->update_status( 'processing' ),
			'REST 改狀態'  => function ( $id ) {
				$request = new WP_REST_Request( 'PUT', "/wc/v3/orders/$id" );
				$request->set_body_params( [ 'status' => 'processing' ] );
				$this->assertSame( 200, rest_do_request( $request )->get_status() );
			},
			'REST 批次更新' => function ( $id ) {
				$request = new WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
				$request->set_body_params(
					[
						'update' => [
							[
								'id'     => $id,
								'status' => 'on-hold',
							],
						],
					]
				);
				$this->assertSame( 200, rest_do_request( $request )->get_status() );
			},
			'其他外掛更新文章' => static fn( $id ) => wp_update_post(
				[
					'ID'           => $id,
					'post_excerpt' => '備註',
				]
			),
		];
		if ( 'no' === $hpos ) {
			$actions['WP 批次編輯'] = static fn( $id ) => bulk_edit_posts(
				[
					'post_type' => 'shop_order',
					'post'      => [ $id ],
					'_status'   => 'wc-on-hold',
				]
			);
		}
		foreach ( [ self::B2B, self::CARRIER ] as $data ) {
			foreach ( $actions as $name => $action ) {
				$id = $this->make_order( $data )->get_id();
				$action( $id );
				$this->assert_data( $data, $id, $name );
			}
		}
	}

	/**
	 * @testdox REST 建立、匯入的訂單帶發票資料，之後更新也保留
	 * @dataProvider modes
	 */
	public function test_created_and_imported_orders_keep_data( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			[
				'status'    => 'processing',
				'meta_data' => array_map(
					static fn( $key, $value ) => [
						'key'   => $key,
						'value' => $value,
					],
					array_keys( self::B2B ),
					self::B2B
				),
			]
		);
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );
		$id = $response->get_data()['id'];
		$this->assert_data( self::B2B, $id, 'REST 建立' );
		wc_get_order( $id )->update_status( 'completed' );
		$this->assert_data( self::B2B, $id, 'REST 建立後改狀態' );

		if ( 'no' === $hpos ) {
			// WordPress 匯入工具：先建文章再加 meta，之後訂單被更新
			$id = wp_insert_post(
				[
					'post_type'   => 'shop_order',
					'post_status' => 'wc-processing',
					'post_title'  => 'Order',
				]
			);
			foreach ( self::B2B as $key => $value ) {
				add_post_meta( $id, $key, $value );
			}
			wc_get_order( $id )->update_status( 'completed' );
			$this->assert_data( self::B2B, $id, '匯入後改狀態' );
		}
	}

	/**
	 * @testdox 自動開立時，送給 PayNow 的統編、抬頭正確
	 * @dataProvider modes
	 */
	public function test_auto_issue_sends_company_data( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$this->make_order( self::B2B )->update_status( 'completed' );
		$this->assertCount( 1, $this->sent );
		$row = explode( ',', $this->sent[0] );
		$this->assertSame( "'12345678", $row[1], '統編' );
		$this->assertSame( "'測試公司", $row[2], '抬頭' );
	}

	/**
	 * @testdox 續訂單拿到訂閱的發票資料，訂閱、母單的資料都還在
	 * @dataProvider modes
	 */
	public function test_renewal_gets_subscription_data( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		foreach ( [ self::B2B, self::CARRIER ] as $data ) {
			$parent       = $this->make_order( self::B2B );
			$subscription = $this->make_subscription( $parent, $data );
			$id           = $subscription->get_id();

			$subscription->update_status( 'on-hold' );
			$subscription->update_status( 'active' );
			$this->assert_data( $data, $id, '訂閱改狀態' );

			$renewal = wcs_create_renewal_order( wcs_get_subscription( $id ) );
			$this->assertNotWPError( $renewal );
			$this->assert_data( $data, $renewal->get_id(), '手動建立續訂單' );
			$renewal->payment_complete();
			$this->assert_data( $data, $renewal->get_id(), '續訂單付款完成' );
			$this->assert_data( $data, $id, '續訂後的訂閱' );
			$this->assert_data( self::B2B, $parent->get_id(), '續訂後的母單' );
			// 訂閱改用新的發票資料後，下一期跟著改
			$next = $this->put( wcs_get_subscription( $id ), [ '_paynow_ei_buyer_name' => '新公司' ] + $data );
			$this->assert_data( $this->invoice_data( $next->get_id() ), wcs_create_renewal_order( $next )->get_id(), '下一期' );
		}
	}

	/**
	 * @testdox 排程續訂（Action Scheduler）產生的續訂單發票資料正確
	 * @dataProvider modes
	 */
	public function test_scheduled_renewal( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		wp_set_current_user( 0 );
		$subscription = $this->make_subscription( $this->make_order( self::B2B ), self::B2B );
		$subscription->set_requires_manual_renewal( true );
		$subscription->save();
		do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() ); // phpcs:ignore

		$renewals = wcs_get_subscription( $subscription->get_id() )->get_related_orders( 'ids', 'renewal' );
		$this->assertCount( 1, $renewals );
		$this->assert_data( self::B2B, (int) current( $renewals ), '續訂單' );
		$this->assert_data( self::B2B, $subscription->get_id(), '訂閱' );
	}

	/** 後台編輯頁送出：存文章之後，WC 觸發 woocommerce_process_shop_order_meta */
	private function submit_form( int $id ): void {
		wp_update_post( [ 'ID' => $id ] );
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		new InoviceManagement();
		do_action( 'woocommerce_process_shop_order_meta', $id, get_post( $id ) ); // phpcs:ignore
	}

	/** 渲染訂閱的發票表單，回傳表單 nonce */
	private function form_nonce( int $id ): string {
		ob_start();
		( new InoviceManagement() )->render_meta_box_content( get_post( $id ) );
		$this->assertSame( 1, preg_match( '/name="' . InoviceManagement::NONCE_NAME . '" value="(\w+)"/', ob_get_clean(), $m ) );
		return $m[1];
	}

	/**
	 * @testdox 後台送出發票表單：更新有送的欄位、清空送空值的欄位、沒送的欄位保留，連帶儲存的其他訂單不受影響
	 */
	public function test_form_submission(): void {
		$parent       = $this->make_order( self::B2B );
		$subscription = $this->make_subscription( $parent, self::B2B );
		$id           = $subscription->get_id();

		$_POST = [
			InoviceManagement::NONCE_NAME => $this->form_nonce( $id ),
			'paynow_ei_buyer_name'        => wp_slash( "O'Neil 公司" ),
			'paynow_ei_ubn'               => '',
		];
		$this->submit_form( $id );
		$parent->update_status( 'processing' );

		$this->assert_data(
			[
				'_paynow_ei_issue_type' => 'b2b',
				'_paynow_ei_buyer_name' => "O'Neil 公司",
			],
			$id,
			'訂閱'
		);
		$this->assert_data( self::B2B, $parent->get_id(), '同一次請求儲存的母單' );
	}

	/**
	 * @testdox 沒有 nonce、別張訂單的 nonce、沒有編輯權限時不寫入
	 */
	public function test_form_submission_is_verified(): void {
		$subscription = $this->make_subscription( $this->make_order( self::B2B ), self::B2B );
		$other        = $this->make_subscription( $this->make_order( self::B2B ), self::B2B );
		$id           = $subscription->get_id();
		$submit       = function ( string $nonce, string $message ) use ( $id ): void {
			$_POST = [
				InoviceManagement::NONCE_NAME => $nonce,
				'paynow_ei_ubn'               => '87654321',
			];
			$this->submit_form( $id );
			$this->assert_data( self::B2B, $id, $message );
		};
		$submit( '', '沒有 nonce' );
		$submit( $this->form_nonce( $other->get_id() ), '別張訂單的 nonce' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$submit( $this->form_nonce( $id ), '沒有編輯權限' );
	}
}
