<?php
/**
 * 立吉富訂閱發票欄位：存檔不會無限迴圈，後台編輯頁送出的值真的存進去
 *
 * HPOS 開啟並與舊訂單表同步時，每次存訂單都會再寫一次舊文章、觸發 save_post；
 * 在 save_post 裡再存同一筆就會無限迴圈（以前光是取消訂閱就會卡住）。
 *
 * @package Woomp\Tests\Integration
 */

use Automattic\WooCommerce\Internal\Admin\Orders\Edit;
use J7\Woomp\Admin\InoviceManagement\InoviceManagement;

/**
 * @covers \J7\Woomp\Admin\InoviceManagement\InoviceManagement
 * @group subscription
 * @group invoice
 * @group hpos
 */
final class PaynowInvoiceSaveLoopTest extends WP_UnitTestCase {

	/** 單一動作最多觸發幾次 save_post；超過就當成迴圈並中止，不要真的跑到記憶體耗盡 */
	private const MAX_SAVES = 40;

	private const BEFORE = [
		'_paynow_ei_issue_type' => 'b2b',
		'_paynow_ei_buyer_name' => '測試公司',
		'_paynow_ei_ubn'        => '12345678',
	];

	/** @var string yes 或 no */
	private $hpos = 'no';

	/** @var string yes 或 no */
	private $sync = 'no';

	/** @var int */
	private $saves = 0;

	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Subscription' ) || ! class_exists( InoviceManagement::class ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}
		$admin = WC()->plugin_path() . '/includes/admin/';
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once $admin . 'wc-admin-functions.php';
		require_once $admin . 'wc-meta-box-functions.php';
		require_once $admin . 'class-wc-admin-meta-boxes.php';
		require_once dirname( ( new ReflectionClass( 'WC_Subscription' ) )->getFileName() ) . '/admin/wcs-admin-functions.php';
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => $this->hpos );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => $this->sync );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_action( 'save_post', [ $this, 'count_save' ], 0 );
		// 舊版 WCS（5.9.1）把已取消的訂閱改回啟用中，另有一個和發票無關的迴圈，由 PR #223 修正；還沒合併前先避開
		if ( ! class_exists( 'J7\Woomp\Admin\Resources\ShopSubscription\ReactivationSchedule' ) && version_compare( WC_Subscriptions::$version, '7.2.1', '<' ) ) {
			remove_action( 'woocommerce_subscription_status_updated', [ 'J7\Woomp\Admin\Resources\ShopSubscription\ShopSubscription', 'remove_cancelled_timestamp_when_reactive' ] );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		$_POST    = [];
		$_REQUEST = [];
		unset( $GLOBALS['wp_meta_boxes'], $GLOBALS['theorder'] );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	/** 丟 Error 而不是 Exception：WC_Order::save() 會吃掉 Exception */
	public function count_save(): void {
		if ( ++$this->saves > self::MAX_SAVES ) {
			throw new Error( '無限迴圈：save_post 超過 ' . self::MAX_SAVES . ' 次' );
		}
	}

	/** 訂單表：傳統、HPOS、HPOS 加上同步 */
	public function modes(): array {
		return [
			'HPOS 關'    => [ 'no', 'no' ],
			'HPOS 開'    => [ 'yes', 'no' ],
			'HPOS 開＋同步' => [ 'yes', 'yes' ],
		];
	}

	private function use_mode( string $hpos, string $sync ): void {
		$this->hpos = $hpos;
		$this->sync = $sync;
	}

	private function make_subscription( string $status = 'active' ): int {
		$customer     = self::factory()->user->create( [ 'role' => 'customer' ] );
		$parent       = wc_create_order( [ 'customer_id' => $customer ] );
		$subscription = wcs_create_subscription(
			[
				'order_id'         => $parent->get_id(),
				'customer_id'      => $customer,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => $status,
			]
		);
		$this->assertNotWPError( $subscription );
		$id = $subscription->get_id();
		foreach ( self::BEFORE as $key => $value ) {
			$subscription->update_meta_data( $key, $value );
		}
		$subscription->save_meta_data();
		$expected = 'no' === $this->hpos || 'yes' === $this->sync ? 'shop_subscription' : 'shop_order_placehold';
		$this->assertSame( $expected, get_post_type( $id ), '前提：訂單表模式正確' );
		$this->assert_data( self::BEFORE, $id, '前提：發票資料已寫入' );
		$this->saves = 0;
		return $id;
	}

	/** 清掉快取後重新讀出 */
	private function assert_data( array $expected, int $id, string $message = '' ): void {
		wp_cache_flush();
		$subscription = wcs_get_subscription( $id );
		$actual       = [];
		foreach ( array_keys( Paynow_Einvoice::get_einvoice_fields() ) as $field ) {
			$actual[ "_$field" ] = $subscription->get_meta( "_$field" );
			// 同步開啟時，舊訂單表的那一份也要一致
			if ( 'yes' === $this->sync ) {
				$this->assertSame( $actual[ "_$field" ], get_post_meta( $id, "_$field", true ), "{$message}（舊訂單表 {$field}）" );
			}
		}
		$actual = array_filter( $actual );
		ksort( $expected );
		ksort( $actual );
		$this->assertSame( $expected, $actual, $message );
	}

	/** 編輯頁上的發票區塊；沒有顯示時回傳空字串 */
	private function invoice_box( int $id ): string {
		unset( $GLOBALS['wp_meta_boxes'] );
		$screen = 'yes' === $this->hpos ? wcs_get_page_screen_id( 'shop_subscription' ) : 'shop_subscription';
		$object = 'yes' === $this->hpos ? wcs_get_subscription( $id ) : get_post( $id );
		set_current_screen( $screen );
		$box = new InoviceManagement();
		remove_all_actions( 'add_meta_boxes' );
		add_action( 'add_meta_boxes', [ $box, 'add_meta_box' ] );
		do_action( 'add_meta_boxes', $screen, $object ); // phpcs:ignore
		ob_start();
		do_meta_boxes( $screen, 'normal', $object );
		return (string) ob_get_clean();
	}

	/**
	 * 走 WooCommerce 真正的編輯頁存檔流程
	 *
	 * @param int   $id     訂閱 ID
	 * @param array $fields 送出的欄位
	 */
	private function submit_edit_page( int $id, array $fields ): void {
		$html = $this->invoice_box( $id );
		$this->assertStringContainsString( 'name="paynow_ei_ubn"', $html, '編輯頁有顯示發票欄位' );
		$this->assertSame( 1, preg_match( '/name="woomp_invoice_management_nonce" value="(\w+)"/', $html, $m ) );
		$this->post_edit_page( $id, [ 'woomp_invoice_management_nonce' => $m[1] ] + $fields );
	}

	private function post_edit_page( int $id, array $fields ): void {
		$start    = wcs_get_subscription( $id )->get_time( 'start' );
		$_POST    = wp_slash(
			$fields + [
				'start_timestamp_utc'        => (string) $start,
				'date_created_timestamp_utc' => (string) $start,
				'post_ID'                => (string) $id,
				'post_type'              => 'shop_subscription',
				'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
				'action'                 => 'edit_order',
				'_wpnonce'               => wp_create_nonce( "update-order_$id" ),
				'order_status'           => wcs_get_subscription( $id )->get_status(),
				'customer_user'          => (string) wcs_get_subscription( $id )->get_customer_id(),
				'_billing_first_name'    => '小明',
			]
		);
		$_REQUEST = $_POST;
		// 每次送出都是新的請求：重設 WC「這次請求已存過」的旗標
		$saved = new ReflectionProperty( WC_Admin_Meta_Boxes::class, 'saved_meta_boxes' );
		$saved->setAccessible( true );
		$saved->setValue( null, false );
		new WCS_Admin_Meta_Boxes();
		if ( 'yes' === $this->hpos ) {
			$redirected = new class() extends Exception {};
			$stop       = static function () use ( $redirected ) {
				throw $redirected;
			};
			add_filter( 'woocommerce_redirect_order_location', $stop );
			add_action( 'save_post', [ new WC_Admin_Meta_Boxes(), 'save_meta_boxes' ], 1, 2 );
			set_current_screen( wcs_get_page_screen_id( 'shop_subscription' ) );
			try {
				( new Edit() )->setup( wcs_get_subscription( $id ) );
				$this->fail( '編輯頁沒有執行存檔' );
			} catch ( Exception $e ) {
				$this->assertSame( $redirected, $e, $e->getMessage() );
			}
			remove_filter( 'woocommerce_redirect_order_location', $stop );
		} else {
			new WC_Admin_Meta_Boxes();
			edit_post();
		}
		$_POST    = [];
		$_REQUEST = [];
	}

	/**
	 * @testdox 取消、恢復訂閱不會無限迴圈，發票資料不變
	 * @dataProvider modes
	 */
	public function test_cancel_and_reactivate( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		foreach ( [ 'cancelled', 'on-hold' ] as $stopped ) {
			$id = $this->make_subscription();
			foreach ( [ $stopped, 'active' ] as $status ) {
				$this->saves = 0;
				wcs_get_subscription( $id )->update_status( $status );
				$this->assertSame( $status, wcs_get_subscription( $id )->get_status() );
				$this->assert_data( self::BEFORE, $id, "$stopped → $status" );
			}
		}
	}

	/**
	 * @testdox 一般訂單改狀態不會無限迴圈
	 * @dataProvider modes
	 */
	public function test_order_status( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$order       = wc_create_order();
		$this->saves = 0;
		$order->update_status( 'on-hold' );
		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * @testdox 後台編輯頁送出發票欄位：值真的存進去，沒送的保留、送空值的清空，連存兩次也正確
	 * @dataProvider modes
	 */
	public function test_edit_page_saves_fields( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$id = $this->make_subscription();
		$this->submit_edit_page(
			$id,
			[
				'paynow_ei_buyer_name' => "O'Neil 公司",
				'paynow_ei_ubn'        => '87654321',
			]
		);
		$expected = [
			'_paynow_ei_issue_type' => 'b2b',
			'_paynow_ei_buyer_name' => "O'Neil 公司",
			'_paynow_ei_ubn'        => '87654321',
		];
		$this->assert_data( $expected, $id, '第一次送出' );
		$this->assertSame( '小明', wcs_get_subscription( $id )->get_billing_first_name(), '同一頁的其他欄位' );

		$this->saves = 0;
		$this->submit_edit_page( $id, [ 'paynow_ei_ubn' => '' ] );
		unset( $expected['_paynow_ei_ubn'] );
		$this->assert_data( $expected, $id, '第二次送出' );
	}

	/**
	 * @testdox 後台編輯頁同時取消訂閱並改發票欄位，之後恢復訂閱，值都還在
	 * @dataProvider modes
	 */
	public function test_edit_page_cancels_and_saves( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id = $this->make_subscription();
		$this->submit_edit_page(
			$id,
			[
				'order_status'  => 'cancelled',
				'paynow_ei_ubn' => '87654321',
			]
		);
		$this->assertSame( 'cancelled', wcs_get_subscription( $id )->get_status() );
		$expected = [ '_paynow_ei_ubn' => '87654321' ] + self::BEFORE;
		$this->assert_data( $expected, $id, '取消' );
		$this->saves = 0;
		wcs_get_subscription( $id )->update_status( 'active' );
		$this->assert_data( $expected, $id, '恢復' );
	}

	/**
	 * @testdox 同一次送出改發票欄位並建立續訂單，續訂單帶到新的值
	 * @dataProvider modes
	 */
	public function test_edit_page_renewal_gets_new_fields( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id = $this->make_subscription();
		$this->submit_edit_page(
			$id,
			[
				'wc_order_action' => 'wcs_create_pending_renewal',
				'paynow_ei_ubn'   => '87654321',
			]
		);
		$renewals = wcs_get_subscription( $id )->get_related_orders( 'ids', 'renewal' );
		$this->assertCount( 1, $renewals );
		$this->assertSame( '87654321', wc_get_order( current( $renewals ) )->get_meta( '_paynow_ei_ubn' ) );
		$this->assert_data( [ '_paynow_ei_ubn' => '87654321' ] + self::BEFORE, $id );
	}

	/**
	 * @testdox 帶著有效 nonce 存檔，其他外掛在存檔事件裡再存同一筆，也只寫入一次
	 * @dataProvider modes
	 */
	public function test_nested_save_does_not_loop( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id     = $this->make_subscription();
		$nested = 0;
		add_action(
			'woocommerce_update_order',
			static function ( $order_id ) use ( $id, &$nested ) {
				if ( $order_id === $id && ++$nested < 5 ) {
					do_action( 'woocommerce_process_shop_order_meta', $id, wcs_get_subscription( $id ) ); // phpcs:ignore
				}
			}
		);
		$_POST = [
			'woomp_invoice_management_nonce' => wp_create_nonce( "woomp_invoice_management_nonce_$id" ),
			'paynow_ei_ubn'                  => '87654321',
		];
		// 只留發票的 callback，避免 WC 其他區塊干擾次數
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		new InoviceManagement();
		do_action( 'woocommerce_process_shop_order_meta', $id, wcs_get_subscription( $id ) ); // phpcs:ignore
		wp_update_post( [ 'ID' => $id ] );
		$this->assertLessThan( 5, $nested, '存檔次數' );
		$this->assert_data( [ '_paynow_ei_ubn' => '87654321' ] + self::BEFORE, $id );
	}

	/**
	 * @testdox 存檔中途出錯後防護會解除；同一次請求處理多筆訂閱互不影響
	 * @dataProvider modes
	 */
	public function test_error_and_multiple_subscriptions( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		new InoviceManagement();
		$first  = $this->make_subscription();
		$second = $this->make_subscription();
		$submit = static function ( int $id, string $ubn ): void {
			$_POST = [
				'woomp_invoice_management_nonce' => wp_create_nonce( "woomp_invoice_management_nonce_$id" ),
				'paynow_ei_ubn'                  => $ubn,
			];
			do_action( 'woocommerce_process_shop_order_meta', $id, wcs_get_subscription( $id ) ); // phpcs:ignore
		};
		$fail   = static function (): void {
			throw new Error( '存檔失敗' );
		};
		add_action( 'woocommerce_before_subscription_object_save', $fail );
		try {
			$submit( $first, '11111111' );
			$this->fail( '應該丟出錯誤' );
		} catch ( Error $e ) {
			$this->assertSame( '存檔失敗', $e->getMessage() );
		}
		remove_action( 'woocommerce_before_subscription_object_save', $fail );
		$this->assert_data( self::BEFORE, $first, '出錯時沒有寫入' );

		// 存第一筆的途中存第二筆
		$done = false;
		add_action(
			'woocommerce_update_order',
			static function ( $id ) use ( $first, $second, $submit, &$done ) {
				if ( $id === $first && ! $done ) {
					$done = true;
					$submit( $second, '22222222' );
				}
			}
		);
		$submit( $first, '33333333' );
		$this->assertTrue( $done );
		$this->assert_data( [ '_paynow_ei_ubn' => '33333333' ] + self::BEFORE, $first, '第一筆' );
		$this->assert_data( [ '_paynow_ei_ubn' => '22222222' ] + self::BEFORE, $second, '第二筆' );
	}
}
