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

	/** 載具設定：列出的啟用，其餘停用 */
	private function enable_carriers( array $enabled ): void {
		foreach ( [ 'cloud', 'mobile_code', 'cdc_code', 'easycard_code' ] as $carrier ) {
			add_filter( "pre_option_wc_settings_tab_carrier_type_$carrier", static fn() => in_array( $carrier, $enabled, true ) ? 'yes' : 'no' );
		}
	}

	/** 發票區塊的 DOM */
	private function invoice_dom( int $id ): DOMXPath {
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $this->invoice_box( $id ), LIBXML_NOERROR );
		return new DOMXPath( $dom );
	}

	/** 像瀏覽器一樣取出發票區塊會送出的欄位：下拉沒有選中項目時送出第一個選項 */
	private function browser_fields( int $id ): array {
		$xpath  = $this->invoice_dom( $id );
		$fields = [];
		foreach ( $xpath->query( '//input[@name]' ) as $input ) {
			$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		foreach ( $xpath->query( '//select[@name]' ) as $select ) {
			$option = $xpath->query( './/option[@selected]', $select )->item( 0 ) ?? $xpath->query( './/option', $select )->item( 0 );
			if ( $option ) {
				$fields[ $select->getAttribute( 'name' ) ] = $option->getAttribute( 'value' );
			}
		}
		return $fields;
	}

	private function option_label( int $id, string $field, string $value ): string {
		$option = $this->invoice_dom( $id )->query( "//select[@name='$field']//option[@value='$value']" )->item( 0 );
		return $option ? trim( $option->textContent ) : '';
	}

	/** 換掉訂閱的發票資料 */
	private function replace_data( int $id, array $data ): void {
		$subscription = wcs_get_subscription( $id );
		foreach ( array_keys( Paynow_Einvoice::get_einvoice_fields() ) as $field ) {
			$subscription->delete_meta_data( "_$field" );
		}
		foreach ( $data as $key => $value ) {
			$subscription->update_meta_data( $key, $value );
		}
		$subscription->save();
		$this->assert_data( $data, $id, '前提：換掉發票資料' );
		$this->saves = 0;
	}

	/** 三種訂單表 × 目前的值已不在選項裡 */
	public function disabled_values(): array {
		$cases = [
			'手機載具停用'   => [ [ '_paynow_ei_issue_type' => 'b2c', '_paynow_ei_carrier_type' => 'ei_carrier_type_mobile_code', '_paynow_ei_carrier_num' => '/ABC1234' ], [ 'cloud', 'cdc_code' ], 'paynow_ei_carrier_type' ],
			'雲端載具停用'   => [ [ '_paynow_ei_issue_type' => 'b2c' ], [ 'mobile_code' ], 'paynow_ei_carrier_type' ],
			'載具全部停用'   => [ [ '_paynow_ei_issue_type' => 'b2c', '_paynow_ei_carrier_type' => 'ei_carrier_type_cdc_code', '_paynow_ei_carrier_num' => 'AB12345678901234' ], [], 'paynow_ei_carrier_type' ],
			'捐贈類型停用'   => [ [ '_paynow_ei_issue_type' => 'donate', '_paynow_ei_donate_org' => '919' ], [ 'cloud' ], 'paynow_ei_issue_type' ],
			'捐贈單位已移除' => [ [ '_paynow_ei_issue_type' => 'donate', '_paynow_ei_donate_org' => '919' ], [ 'cloud' ], 'paynow_ei_donate_org' ],
		];
		$rows  = [];
		foreach ( $this->modes() as $mode => $args ) {
			foreach ( $cases as $name => $case ) {
				$rows[ "{$mode}：{$name}" ] = array_merge( $args, $case );
			}
		}
		return $rows;
	}

	/**
	 * @testdox 目前的值已停用：標示「已停用」，不改欄位存檔時保留原值，主動改選時寫入新值
	 * @dataProvider disabled_values
	 */
	public function test_disabled_value_is_kept( string $hpos, string $sync, array $data, array $carriers, string $field ): void {
		$this->use_mode( $hpos, $sync );
		$this->enable_carriers( $carriers );
		add_filter( 'pre_option_wc_settings_tab_donate_org', static fn() => '' );
		$id = $this->make_subscription();
		$this->replace_data( $id, $data );

		$this->assertStringEndsWith( '（已停用）', $this->option_label( $id, $field, $data[ "_$field" ] ?? '' ) );
		$this->submit_edit_page( $id, $this->browser_fields( $id ) );
		$this->assert_data( $data, $id, '不改欄位存檔' );

		$this->saves = 0;
		$this->submit_edit_page( $id, [ 'paynow_ei_issue_type' => 'b2b', 'paynow_ei_ubn' => '87654321' ] + $this->browser_fields( $id ) );
		$this->assertSame( 'b2b', wcs_get_subscription( $id )->get_meta( '_paynow_ei_issue_type' ) );
		$this->assertSame( '87654321', wcs_get_subscription( $id )->get_meta( '_paynow_ei_ubn' ) );
	}

	/**
	 * @testdox 沒有發票資料的訂閱：不改欄位存檔不會寫進任何值，主動改選時照常寫入
	 * @dataProvider modes
	 */
	public function test_empty_subscription_stays_empty( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id = $this->make_subscription();
		$this->replace_data( $id, [] );
		foreach ( [ [ 'mobile_code', 'cdc_code' ], [ 'cloud', 'mobile_code' ], [] ] as $carriers ) {
			$this->enable_carriers( $carriers );
			$this->saves = 0;
			$this->submit_edit_page( $id, $this->browser_fields( $id ) );
			$this->assert_data( [], $id, '啟用：' . implode( '、', $carriers ) );
		}
		$this->enable_carriers( [ 'mobile_code' ] );
		$this->assertSame( '未設定', $this->option_label( $id, 'paynow_ei_issue_type', '' ) );
		$this->assertSame( '未設定', $this->option_label( $id, 'paynow_ei_carrier_type', '' ) );
		$this->saves = 0;
		$chosen      = [
			'paynow_ei_issue_type'   => 'b2c',
			'paynow_ei_carrier_type' => 'ei_carrier_type_mobile_code',
			'paynow_ei_carrier_num'  => '/ABC1234',
		];
		$this->submit_edit_page( $id, $chosen + $this->browser_fields( $id ) );
		$this->assert_data( array_combine( array_map( static fn( $key ) => "_$key", array_keys( $chosen ) ), $chosen ), $id, '主動改選' );
	}

	/**
	 * @testdox 目前的值在選項裡時，不會多出選項
	 */
	public function test_enabled_value_adds_no_option(): void {
		$this->enable_carriers( [ 'cloud', 'mobile_code' ] );
		$id    = $this->make_subscription();
		$xpath = $this->invoice_dom( $id );
		foreach ( [ 'paynow_ei_issue_type', 'paynow_ei_carrier_type', 'paynow_ei_donate_org' ] as $field ) {
			$this->assertSame( count( Paynow_Einvoice::get_einvoice_fields()[ $field ]['options'] ), $xpath->query( "//select[@name='$field']//option" )->length, $field );
		}
	}

	/** 建立自訂角色的使用者並登入 */
	private function login_with_caps( array $caps ): void {
		$user = self::factory()->user->create_and_get( [ 'role' => 'subscriber' ] );
		foreach ( $caps as $cap ) {
			$user->add_cap( $cap );
		}
		wp_set_current_user( $user->ID );
	}

	private const ORDER_CAPS = [ 'edit_shop_orders', 'edit_others_shop_orders', 'publish_shop_orders', 'read_private_shop_orders', 'edit_private_shop_orders', 'edit_published_shop_orders' ];

	/**
	 * @testdox 有 manage_woocommerce 與訂單權限、沒有文章權限的角色，編輯頁能存發票欄位
	 * @dataProvider modes
	 */
	public function test_order_manager_can_save( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id = $this->make_subscription();
		$this->login_with_caps( array_merge( self::ORDER_CAPS, [ 'manage_woocommerce' ] ) );
		$this->submit_edit_page( $id, [ 'paynow_ei_ubn' => '87654321' ] );
		$this->assert_data( [ '_paynow_ei_ubn' => '87654321' ] + self::BEFORE, $id );
	}

	/**
	 * @testdox 直接觸發存檔事件：權限不足或表單驗證碼不對一律不寫入
	 * @dataProvider modes
	 */
	public function test_unauthorized_users_cannot_save( string $hpos, string $sync ): void {
		$this->use_mode( $hpos, $sync );
		$id     = $this->make_subscription();
		$submit = static function ( string $nonce ) use ( $id ): void {
			$_POST = [
				'woomp_invoice_management_nonce' => $nonce,
				'paynow_ei_ubn'                  => '99999999',
			];
			do_action( 'woocommerce_process_shop_order_meta', $id, wcs_get_subscription( $id ) ); // phpcs:ignore
			$_POST = [];
		};
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		new InoviceManagement();
		$action = "woomp_invoice_management_nonce_$id";

		foreach ( [ 'editor', 'author', 'contributor', 'subscriber', 'customer' ] as $role ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			$submit( wp_create_nonce( $action ) );
			$this->assert_data( self::BEFORE, $id, $role );
		}
		// 有 manage_woocommerce 但沒有訂單權限：WC 的訂單頁打不開
		$this->login_with_caps( [ 'manage_woocommerce' ] );
		$submit( wp_create_nonce( $action ) );
		$this->assert_data( self::BEFORE, $id, '只有 manage_woocommerce' );
		// 只能編輯自己的訂單
		$this->login_with_caps( [ 'edit_shop_orders' ] );
		$submit( wp_create_nonce( $action ) );
		$this->assert_data( self::BEFORE, $id, '只有 edit_shop_orders' );
		// 只有訂單權限：HPOS 沒開同步時，WC 編輯頁不開放
		if ( 'yes' === $hpos && 'no' === $sync ) {
			$this->login_with_caps( self::ORDER_CAPS );
			$submit( wp_create_nonce( $action ) );
			$this->assert_data( self::BEFORE, $id, '只有訂單權限' );
		}
		$this->login_with_caps( array_merge( self::ORDER_CAPS, [ 'manage_woocommerce' ] ) );
		foreach ( [ '', 'wrong', wp_create_nonce( 'woomp_invoice_management_nonce_' . ( $id + 1 ) ) ] as $nonce ) {
			$submit( $nonce );
			$this->assert_data( self::BEFORE, $id, "驗證碼：$nonce" );
		}
	}
}
