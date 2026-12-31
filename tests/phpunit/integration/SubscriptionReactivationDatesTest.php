<?php
/**
 * 已取消的訂閱改回啟用中：補回日期（issue #222）
 *
 * 好用版允許把「已取消」的訂閱直接改回「啟用中」，但 WCS 取消時會清掉下次付款日、
 * 把結束日期改成取消當天，改回後算不出下次付款日，之後不會自動續訂。
 *
 * 本檔需要真正的 WooCommerce Subscriptions，沒有就略過。除了標明的情境，每個測試都跑 HPOS 開與關。
 *
 * @package Woomp\Tests\Integration
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\Woomp\Admin\Resources\ShopSubscription\ReactivationSchedule;

/**
 * 改回啟用中的日期測試
 *
 * @covers \J7\Woomp\Admin\Resources\ShopSubscription\ReactivationSchedule
 * @group subscription
 * @group hpos
 */
final class SubscriptionReactivationDatesTest extends WP_UnitTestCase {

	private const PAYMENT_HOOK = 'woocommerce_scheduled_subscription_payment';

	private const EXPIRE_HOOK = 'woocommerce_scheduled_subscription_expiration';

	/**
	 * 取消前紀錄的 meta key
	 */
	private const SNAPSHOT = '_woomp_dates_before_cancellation';

	/**
	 * 是否啟用 HPOS
	 *
	 * @var bool
	 */
	private bool $hpos = false;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Subscriptions' ) || ! function_exists( 'wcs_create_subscription' ) || defined( 'WOOMP_TEST_WCS_STUBS' ) ) {
			$this->markTestSkipped( '需要 WooCommerce Subscriptions' );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * 還原環境
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION );
		remove_all_filters( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled' );
		unset( $_GET['post'], $_GET['id'] );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	/**
	 * HPOS 關與開
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function hpos_modes(): array {
		return [
			'HPOS 關' => [ false ],
			'HPOS 開' => [ true ],
		];
	}

	/**
	 * 沒有到期日、期間內取消：沿用原本的下次付款日
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_沒有到期日_沿用原本的下次付款日( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$next = $this->utc( '+10 days' );
		$sub  = $this->create_subscription( '-20 days', [ 'next_payment' => $next ] );

		$sub = $this->cancel( $sub );
		$this->assertSame( 0, $sub->get_date( 'next_payment' ), '前提：取消後沒有下次付款日' );
		$sub = $this->reactivate( $sub );

		$this->assertSame( 'active', $sub->get_status() );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( 0, $sub->get_date( 'cancelled' ) );
		$this->assertSame( 0, $sub->get_date( 'end' ) );
		$this->assertSame( [ strtotime( $next . ' UTC' ) ], $this->scheduled( self::PAYMENT_HOOK, $sub ) );
		$this->assertSame( [], $this->scheduled( self::EXPIRE_HOOK, $sub ) );
		$this->assertNoCharge( $sub );
		$this->assertStringContainsString( '改回啟用中', $this->notes( $sub ) );
		$this->assertStringContainsString( $sub->get_date( 'next_payment', 'site' ), $this->notes( $sub ) );
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
		$this->assertNoteMatchesDatabase( $sub, 'next_payment', $next );
	}

	/**
	 * 日期沒存進去：備註不可寫成已補回，並記下原因
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_日期沒存成功_不寫進備註( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$end = $this->utc( '+200 days' );
		$sub = $this->cancel( $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ), 'end' => $end ] ) );
		$old = $sub->get_date( 'end', 'site' );
		// 模擬結束日期寫不進去：物件裡是新日期，資料庫一直是舊日期
		$stale = $sub->get_date( 'end' );
		add_filter( 'query', static fn( $sql ) => preg_match( '/^\s*(UPDATE|INSERT)/i', $sql ) ? str_replace( $end, $stale, $sql ) : $sql );

		$sub = $this->reactivate( $sub );

		$this->assertSame( $stale, $this->raw_date( $sub, 'end' ), '前提：資料庫是舊日期' );
		$this->assertStringNotContainsString( get_date_from_gmt( $end ), $this->notes( $sub ) );
		$this->assertStringNotContainsString( "結束日期：{$old}", $this->notes( $sub ) );
		$this->assertStringContainsString( '沒有全部補回成功', $this->notes( $sub ) );
	}

	/**
	 * 取消期間跨過付款日：照原本的扣款週期往後推，不補扣、不立刻扣款
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_取消期間跨過付款日_順延到下一個週期( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$start = $this->utc( '-75 days' );
		$sub   = $this->create_subscription( $start, [ 'next_payment' => $this->utc( '-14 days' ) ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$expected = strtotime( $start . ' UTC' );
		do {
			$expected = (int) wcs_add_time( 1, 'month', $expected, 'offset_site_time' );
		} while ( $expected < time() + 2 * HOUR_IN_SECONDS );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $expected ), $sub->get_date( 'next_payment' ) );
		$this->assertSame( [ $expected ], $this->scheduled( self::PAYMENT_HOOK, $sub ) );
		$this->assertNoCharge( $sub );
	}

	/**
	 * 付款日就在兩小時內：不照用，順延一期，避免一啟用就扣款
	 */
	public function test_付款日在兩小時內_順延一期(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-29 days', [ 'next_payment' => $this->utc( '+30 minutes' ) ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertGreaterThan( time() + 2 * HOUR_IN_SECONDS, $sub->get_time( 'next_payment' ) );
		$this->assertNoCharge( $sub );
	}

	/**
	 * 有到期日：保留原本的到期日
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_有到期日_保留原本的到期日( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$next = $this->utc( '+10 days' );
		$end  = $this->utc( '+200 days' );
		$sub  = $this->create_subscription( '-20 days', [ 'next_payment' => $next, 'end' => $end ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $end, $sub->get_date( 'end' ) );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( [ strtotime( $end . ' UTC' ) ], $this->scheduled( self::EXPIRE_HOOK, $sub ) );
	}

	/**
	 * 到期日已過：不可變成無限期，也不補付款日，並提醒管理員
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_到期日已過_不變成無限期並提醒( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$end = $this->utc( '-1 day' );
		$sub = $this->create_subscription( '-60 days', [ 'next_payment' => $this->utc( '-5 days' ), 'end' => $end ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $end, $sub->get_date( 'end' ) );
		$this->assertSame( 0, $sub->get_date( 'cancelled' ) );
		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertSame( [], $this->scheduled( self::PAYMENT_HOOK, $sub ) );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );
		$this->assertStringContainsString( '到期日', $this->notes( $sub ) );
		$this->assertNoteMatchesDatabase( $sub, 'end', $end );

		// 管理員自己填好日期後就不再提醒
		$sub->update_dates( [ 'end' => 0, 'next_payment' => $this->utc( '+5 days' ) ] );
		$sub->save(); // 和 WCS 的編輯頁一樣，改完日期會再存一次
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 到期日前已沒有下一期：保留到期日，不補付款日，並提醒
	 */
	public function test_到期日前沒有下一期_不補付款日並提醒(): void {
		$this->use_hpos( true );
		$end = $this->utc( '+5 days' );
		$sub = $this->create_subscription( '-25 days', [ 'end' => $end ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $end, $sub->get_date( 'end' ) );
		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 試用中取消：試用結束日與付款日都補回
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_試用中取消_付款日為試用結束日( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$trial = $this->utc( '+9 days' );
		$sub   = $this->create_subscription( '-5 days', [ 'trial_end' => $trial, 'next_payment' => $trial ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $trial, $sub->get_date( 'trial_end' ) );
		$this->assertSame( $trial, $sub->get_date( 'next_payment' ) );
		$this->assertNoCharge( $sub );
	}

	/**
	 * 取消期間試用結束：從試用結束日往後推一期，不立刻扣款
	 */
	public function test_取消期間試用結束_從試用結束日往後推(): void {
		$this->use_hpos( true );
		$trial = $this->utc( '-3 days' );
		$sub   = $this->create_subscription( '-10 days', [ 'trial_end' => $trial, 'next_payment' => $trial ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$expected = wcs_add_time( 1, 'month', strtotime( $trial . ' UTC' ), 'offset_site_time' );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $expected ), $sub->get_date( 'next_payment' ) );
	}

	/**
	 * 自動付款：同樣補回日期與排程
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_自動付款_補回排程且不立刻扣款( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$next = $this->utc( '+10 days' );
		$sub  = $this->create_subscription( '-20 days', [ 'next_payment' => $next ], false );
		add_filter( 'woocommerce_subscription_is_manual', '__return_false' );
		$this->assertFalse( $sub->is_manual(), '前提：自動付款' );
		add_filter( 'woocommerce_subscription_payment_gateway_supports', static fn( $ok, $feature ) => 'gateway_scheduled_payments' !== $feature, 10, 2 );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertFalse( $sub->get_requires_manual_renewal() );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( [ strtotime( $next . ' UTC' ) ], $this->scheduled( self::PAYMENT_HOOK, $sub ) );
		$this->assertNoCharge( $sub );
	}

	/**
	 * 付款日由金流端控制：不自己補。客人自己恢復時，編輯頁提醒一次就好
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_金流端自行排程_不補付款日_編輯頁提醒一次( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->create_gateway_scheduled_subscription();
		wp_set_current_user( $sub->get_customer_id() );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertDates( $sub, 0, 0 );
		$this->assertStringContainsString( '金流後台確認', $this->notes( $sub ) );
		$this->assertStringContainsString( '金流後台確認', $this->edit_screen_notice( $sub ) );
		$this->assertSame( '', $this->edit_screen_notice( wcs_get_subscription( $sub->get_id() ) ), '本來就不會有付款日，不可一直提醒' );
	}

	/**
	 * 付款日由金流端控制、又沒有取消前的紀錄：同樣提醒一次，並寫明結束日期是取消時留下的
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_金流端自行排程_沒有紀錄_編輯頁提醒一次( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->forget( $this->cancel( $this->create_gateway_scheduled_subscription() ) );
		$end = $sub->get_date( 'end' );

		$sub = $this->reactivate( $sub );

		$this->assertDates( $sub, 0, $end );
		$notice = $this->edit_screen_notice( $sub );
		$this->assertStringContainsString( '金流後台確認', $notice );
		$this->assertStringContainsString( '取消時留下的', $notice );
		$this->assertSame( '', $this->edit_screen_notice( wcs_get_subscription( $sub->get_id() ) ) );
	}

	/**
	 * 付款日由金流端控制、管理員在列表恢復：列表已經提醒過，編輯頁不再提醒
	 */
	public function test_金流端自行排程_列表提醒過_編輯頁不再提醒(): void {
		$this->use_hpos( true );
		$sub = $this->cancel( $this->create_gateway_scheduled_subscription() );

		$notice = $this->reactivate_from_list( $sub );

		$this->assertStringContainsString( '金流後台確認', $notice );
		$this->assertSame( '', $this->edit_screen_notice( wcs_get_subscription( $sub->get_id() ) ) );
	}

	/**
	 * 啟用中 → 待取消 → 已取消 → 啟用中：用待取消之前的日期，不是預付期結束日
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_經過待取消_用待取消之前的日期( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$next = $this->utc( '+10 days' );
		$end  = $this->utc( '+200 days' );
		$sub  = $this->create_subscription( '-20 days', [ 'next_payment' => $next, 'end' => $end ] );
		$sub->update_status( 'pending-cancel' );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $end, $sub->get_date( 'end' ) );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
	}

	/**
	 * 保留中取消再啟用
	 */
	public function test_保留中取消_也會補回日期(): void {
		$this->use_hpos( true );
		$next = $this->utc( '+10 days' );
		$sub  = $this->create_subscription( '-20 days', [ 'next_payment' => $next ] );
		$sub->update_status( 'on-hold' );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
	}

	/**
	 * 取消、啟用重複兩次：第二次用最新的日期
	 */
	public function test_重複取消與啟用_用最新的日期(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ), 'end' => $this->utc( '+200 days' ) ] );
		$sub = $this->reactivate( $this->cancel( $sub ) );
		$this->assertFalse( $sub->meta_exists( self::SNAPSHOT ), '用完就刪' );
		$next = $this->utc( '+15 days' );
		$sub->update_dates( [ 'next_payment' => $next, 'end' => 0 ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( 0, $sub->get_date( 'end' ) );
	}

	/**
	 * 恢復前用 update_dates() 指定了日期：照指定的，不用取消前的紀錄
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_恢復前已指定日期_不被紀錄蓋掉( bool $hpos ): void {
		$this->use_hpos( $hpos );
		[ $next, $end ] = [ $this->utc( '+60 days' ), $this->utc( '+400 days' ) ];
		$sub            = $this->cancel( $this->create_subscription( '-10 days', self::original() ) );
		$sub->update_dates( [ 'cancelled' => 0, 'end' => $end, 'next_payment' => $next ] );

		$sub = $this->reactivate( $sub );

		$this->assertDates( $sub, $next, $end );
		$this->assertStringNotContainsString( '改回啟用中', $this->notes( $sub ), '日期沒有變動就不寫備註' );
		$this->assertFalse( $sub->meta_exists( self::SNAPSHOT ) );
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * REST API 同時送狀態與日期：照指定的
	 *
	 * @dataProvider rest_modes
	 *
	 * @param bool   $hpos  是否啟用 HPOS
	 * @param string $field 狀態欄位（status 走 set_status()，transition_status 走 update_status()）
	 */
	public function test_REST指定日期_不被紀錄蓋掉( bool $hpos, string $field ): void {
		$this->use_hpos( $hpos );
		[ $next, $end ] = [ $this->utc( '+60 days' ), $this->utc( '+400 days' ) ];
		$sub            = $this->cancel( $this->create_subscription( '-10 days', self::original() ) );

		$sub = $this->rest( $sub, [ $field => 'active', 'cancelled_date' => '', 'end_date' => $end, 'next_payment_date' => $next ] );

		$this->assertDates( $sub, $next, $end );
		$this->assertStringNotContainsString( '日期調整', $this->notes( $sub ) );
	}

	/**
	 * HPOS 模式 × REST 狀態欄位
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public function rest_modes(): array {
		return [
			'HPOS 關 status'            => [ false, 'status' ],
			'HPOS 關 transition_status' => [ false, 'transition_status' ],
			'HPOS 開 status'            => [ true, 'status' ],
			'HPOS 開 transition_status' => [ true, 'transition_status' ],
		];
	}

	/**
	 * 其他程式在 cancelled_to_active 事件裡指定日期：照指定的，不論用事件的物件或自己重新讀取的物件
	 *
	 * @dataProvider hook_modes
	 *
	 * @param bool $hpos   是否啟用 HPOS
	 * @param bool $reload 是否用另外讀取的物件
	 */
	public function test_恢復事件中指定日期_不被紀錄蓋掉( bool $hpos, bool $reload ): void {
		$this->use_hpos( $hpos );
		$next = $this->utc( '+45 days' );
		$sub  = $this->cancel( $this->create_subscription( '-10 days', self::original() ) );
		add_action(
			'woocommerce_subscription_status_cancelled_to_active',
			static fn( $s ) => ( $reload ? wcs_get_subscription( $s->get_id() ) : $s )->update_dates( [ 'cancelled' => 0, 'end' => 0, 'next_payment' => $next ] )
		);

		$sub->update_status( 'active' );
		$this->assertDates( wcs_get_subscription( $sub->get_id() ), $next, 0 );
		$sub->save(); // 呼叫端手上的物件再存一次，日期也不變
		$this->assertDates( wcs_get_subscription( $sub->get_id() ), $next, 0 );
	}

	/**
	 * HPOS 模式 × 是否重新讀取物件
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public function hook_modes(): array {
		return [
			'HPOS 關 同一物件' => [ false, false ],
			'HPOS 關 重新讀取' => [ false, true ],
			'HPOS 開 同一物件' => [ true, false ],
			'HPOS 開 重新讀取' => [ true, true ],
		];
	}

	/**
	 * 取消後只改了結束日期（沒清取消日期）：結束日期照指定的，付款日用紀錄補
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_取消後只改結束日期_結束日期照指定的( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$dates = self::original();
		$end   = $this->utc( '+400 days' );
		$sub   = $this->cancel( $this->create_subscription( '-10 days', $dates ) );

		$sub = $this->rest( $sub, [ 'status' => 'active', 'end_date' => $end ] );

		$this->assertDates( $sub, $dates['next_payment'], $end );
	}

	/**
	 * 只清掉取消日期、沒有指定其他日期：仍用紀錄補回
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_只清掉取消日期_仍用紀錄補回( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$dates = self::original();
		$sub   = $this->cancel( $this->create_subscription( '-10 days', $dates ) );
		$sub->delete_date( 'cancelled' );

		$this->assertDates( $this->reactivate( $sub ), $dates['next_payment'], $dates['end'] );
	}

	/**
	 * 待取消用 WCS 原本的功能恢復後紀錄要清掉；店家改日期後用 REST 取消、恢復，維持店家改的日期
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_待取消恢復後_清掉紀錄_之後不會用到舊日期( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->create_subscription( '-10 days', self::original() );
		$sub->update_status( 'pending-cancel' );
		$this->assertTrue( wcs_get_subscription( $sub->get_id() )->meta_exists( self::SNAPSHOT ), '前提：待取消時有紀錄' );
		$sub->update_status( 'active' );
		$this->assertSame( [], $this->raw_meta( $sub, self::SNAPSHOT ) );

		[ $next, $end ] = [ $this->utc( '+80 days' ), $this->utc( '+300 days' ) ];
		$sub            = wcs_get_subscription( $sub->get_id() );
		$sub->update_dates( [ 'next_payment' => $next, 'end' => $end ] );
		$sub = $this->rest( $this->rest( $sub, [ 'status' => 'cancelled' ] ), [ 'status' => 'active' ] );

		$this->assertDates( $sub, $next, $end );
	}

	/**
	 * 同一個物件：待取消 → 啟用中 → 改日期 → 取消 → 啟用中，用最新的日期
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_同一物件待取消恢復後再取消_用最新的日期( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->create_subscription( '-10 days', self::original() );
		$sub->update_status( 'pending-cancel' );
		$sub->update_status( 'active' );
		[ $next, $end ] = [ $this->utc( '+80 days' ), $this->utc( '+300 days' ) ];
		$sub->update_dates( [ 'next_payment' => $next, 'end' => $end ] );
		$sub->update_status( 'cancelled' );
		$this->assertCount( 1, $this->raw_meta( $sub, self::SNAPSHOT ) );
		$sub->update_status( 'active' );

		$this->assertDates( wcs_get_subscription( $sub->get_id() ), $next, $end );
		$this->assertSame( [], $this->raw_meta( $sub, self::SNAPSHOT ) );
	}

	/**
	 * 未付款時取消，之後款項才入帳（WCS 會從已取消改成待取消並重算付款日），再取消、恢復：
	 * 用付款後的付款日；WCS 重算時清掉的到期日仍用原本的
	 *
	 * @dataProvider late_payment_modes
	 *
	 * @param bool   $hpos 是否啟用 HPOS
	 * @param string $end  到期日，空字串為沒有
	 */
	public function test_取消後才付款_用付款後的日期( bool $hpos, string $end ): void {
		$this->use_hpos( $hpos );
		$end = $end ? $this->utc( $end ) : 0;
		$sub = $this->cancel( $this->unpaid( $this->create_subscription( '-10 days', [ 'next_payment' => $this->utc( '+20 days' ), 'end' => $end ] ) ) );

		$sub = $this->pay( $sub );
		$this->assertSame( 'pending-cancel', $sub->get_status(), '前提：WCS 改成待取消' );
		$paid_until = $sub->get_date( 'end' );
		$this->assertGreaterThan( strtotime( '+25 days' ), wcs_date_to_time( $paid_until ), '前提：已付到一個月後' );

		$this->assertDates( $this->reactivate( $this->cancel( $sub ) ), $paid_until, $end );
	}

	/**
	 * HPOS 模式 × 有無到期日
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public function late_payment_modes(): array {
		return [
			'HPOS 關 沒有到期日' => [ false, '' ],
			'HPOS 關 有到期日'  => [ false, '+200 days' ],
			'HPOS 開 沒有到期日' => [ true, '' ],
			'HPOS 開 有到期日'  => [ true, '+200 days' ],
		];
	}

	/**
	 * 試用中、未付款時取消，之後款項才入帳：WCS 重算的付款日沒算到試用，會提早扣款。
	 * 無法確定正確的首次扣款日，不填並提醒；試用結束日與到期日照原本的補回
	 *
	 * @dataProvider late_payment_modes
	 *
	 * @param bool   $hpos 是否啟用 HPOS
	 * @param string $end  到期日，空字串為沒有
	 */
	public function test_試用中取消後才付款_不填付款日並提醒( bool $hpos, string $end ): void {
		$this->use_hpos( $hpos );
		$end   = $end ? $this->utc( $end ) : 0;
		$trial = $this->utc( '+50 days' );
		$sub   = $this->create_subscription( '-10 days', [ 'trial_end' => $trial, 'next_payment' => $trial, 'end' => $end ] );
		$sub   = $this->pay( $this->cancel( $this->unpaid( $sub ) ) );
		$this->assertSame( 'pending-cancel', $sub->get_status(), '前提：WCS 改成待取消' );
		$this->assertLessThan( strtotime( '+40 days' ), $sub->get_time( 'end' ), '前提：WCS 算出的日期早於試用結束' );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertDates( $sub, 0, $end );
		$this->assertSame( $trial, $sub->get_date( 'trial_end' ) );
		foreach ( [ $this->notes( $sub ), $this->edit_screen_notice( $sub ) ] as $text ) {
			$this->assertStringContainsString( '試用期間取消', $text );
		}

		// 還沒填就再取消、恢復：仍然不填
		$sub = $this->reactivate( $this->cancel( $sub ) );
		$this->assertDates( $sub, 0, $end );
		$this->assertStringContainsString( '試用期間取消', $this->edit_screen_notice( $sub ) );

		// 管理員填好後照填的，之後再取消、恢復也一樣
		$sub->update_dates( [ 'next_payment' => $trial ] );
		$this->assertSame( '', $this->edit_screen_notice( wcs_get_subscription( $sub->get_id() ) ) );
		$this->assertDates( $this->reactivate( $this->cancel( wcs_get_subscription( $sub->get_id() ) ) ), $trial, $end );
	}

	/**
	 * 試用結束後才取消、款項再入帳：付款日用付款後的，試用結束日也保留
	 */
	public function test_試用結束後取消_之後才付款_用付款後的日期(): void {
		$this->use_hpos( true );
		$trial = $this->utc( '-3 days' );
		$sub   = $this->create_subscription( '-10 days', [ 'trial_end' => $trial, 'next_payment' => $this->utc( '+27 days' ) ] );
		$sub   = $this->pay( $this->cancel( $this->unpaid( $sub ) ) );
		$until = $sub->get_date( 'end' );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertDates( $sub, $until, 0 );
		$this->assertSame( $trial, $sub->get_date( 'trial_end' ) );
	}

	/**
	 * 沒有紀錄、還沒填付款日就再取消、恢復：仍然不推算
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_沒有紀錄_沒填付款日又取消再恢復_仍不推算( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->create_subscription( '-10 days', [ 'next_payment' => $this->utc( '+20 days' ) ] );
		$sub->update_status( 'pending-cancel' );
		$sub->update_dates( [ 'cancelled' => $this->utc( '-2 days' ) ] ); // 兩天前申請取消、現在才真正取消
		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );
		$this->assertDates( $sub, 0, 0 );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertDates( $sub, 0, 0 );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 更新前就取消（沒有紀錄）：不推算、不排扣款、結束日期不動，編輯頁提醒到管理員填好為止
	 *
	 * @dataProvider legacy_cases
	 *
	 * @param bool   $hpos 是否啟用 HPOS
	 * @param string $case 取消前的狀況
	 */
	public function test_更新前取消_不推算並提醒( bool $hpos, string $case ): void {
		$this->use_hpos( $hpos );
		$dates = [ 'next_payment' => $this->utc( '延後付款日' === $case ? '+90 days' : '+20 days' ) ];
		if ( '購買時有期限' === $case ) {
			$dates['end'] = $this->utc( '+350 days' );
		}
		$sub = $this->create_subscription( '-10 days', $dates, false, [ '_subscription_length' => isset( $dates['end'] ) ? 12 : 0 ] );
		if ( '提前續訂' === $case ) {
			$renewal = wcs_create_renewal_order( $sub );
			$renewal->update_meta_data( '_subscription_renewal_early', $sub->get_id() );
			$renewal->set_date_paid( time() );
			$renewal->set_status( 'completed' );
			$renewal->save();
			wcs_update_dates_after_early_renewal( wcs_get_subscription( $sub->get_id() ), $renewal );
			$sub = wcs_get_subscription( $sub->get_id() );
		}
		foreach ( $sub->get_items() as $item ) { // 商品後來改成無期限
			$product = $item->get_product();
			$product->update_meta_data( '_subscription_length', 0 );
			$product->save();
		}
		$sub = $this->forget( $this->cancel( wcs_get_subscription( $sub->get_id() ) ) );
		$end = $sub->get_date( 'end' );

		$sub = $this->reactivate( $sub );

		$this->assertDates( $sub, 0, $end );
		$this->assertSame( 0, $sub->get_date( 'cancelled' ), '清掉取消日期，管理員才能自己改日期' );
		foreach ( [ $this->notes( $sub ), $this->edit_screen_notice( $sub ) ] as $text ) {
			$this->assertStringContainsString( '沒有下次付款日', $text );
			$this->assertStringContainsString( '無法確定原本的到期日', $text );
		}

		// 管理員填好就不再提醒
		$sub->update_dates( [ 'end' => $this->utc( '+90 days' ), 'next_payment' => $this->utc( '+5 days' ) ] );
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * HPOS 模式 × 更新前取消的狀況
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public function legacy_cases(): array {
		$cases = [];
		foreach ( [ '一般', '提前續訂', '延後付款日', '購買時有期限' ] as $case ) {
			$cases[ "HPOS 關 {$case}" ] = [ false, $case ];
			$cases[ "HPOS 開 {$case}" ] = [ true, $case ];
		}
		return $cases;
	}

	/**
	 * 更新前就取消、當時經過待取消：只補 WCS 自己存的到期日（含「沒有到期日」），付款日仍由管理員填
	 *
	 * @dataProvider legacy_pending_cancel_cases
	 *
	 * @param bool   $hpos 是否啟用 HPOS
	 * @param string $end  原本的到期日，空字串為沒有
	 * @param string $text 提醒要寫明的內容
	 */
	public function test_更新前取消_經過待取消_只補WCS存的到期日( bool $hpos, string $end, string $text ): void {
		$this->use_hpos( $hpos );
		$end = $end ? $this->utc( $end ) : 0;
		$sub = $this->create_subscription( '-10 days', [ 'next_payment' => $this->utc( '+90 days' ), 'end' => $end ] );
		$sub->update_status( 'pending-cancel' );
		// 模擬兩天前申請取消、現在才真正取消
		$sub->update_dates( [ 'cancelled' => $this->utc( '-2 days' ) ] );

		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );

		$this->assertDates( $sub, 0, $end );
		$this->assertStringContainsString( $text, $this->notes( $sub ) );
		$this->assertStringContainsString( $text, $this->edit_screen_notice( $sub ) );
	}

	/**
	 * HPOS 模式 × WCS 存的到期日
	 *
	 * @return array<string, array{0: bool, 1: string, 2: string}>
	 */
	public function legacy_pending_cancel_cases(): array {
		return [
			'HPOS 關 有到期日'  => [ false, '+200 days', '到期日已補回' ],
			'HPOS 關 沒有到期日' => [ false, '', '原本沒有到期日' ],
			'HPOS 開 有到期日'  => [ true, '+200 days', '到期日已補回' ],
			'HPOS 開 沒有到期日' => [ true, '', '原本沒有到期日' ],
		];
	}

	/**
	 * 更新前「取消後才付款」的訂閱：WCS 存的到期日是它自己清空後的 0，不可信，不可變成無限期
	 */
	public function test_更新前取消後才付款_不可變成無限期(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-10 days', self::original() );
		$sub = $this->cancel( $this->unpaid( $sub ) );
		$sub->update_dates( [ 'cancelled' => $this->utc( '-2 days' ) ] );
		$sub = $this->forget( $this->pay( $this->forget( $sub ) ) );
		$this->assertSame( 'pending-cancel', $sub->get_status() );
		$this->assertEmpty( $sub->get_meta( 'end_date_pre_cancellation' ), '前提：WCS 存成沒有到期日' );

		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );

		$this->assertNotSame( 0, $sub->get_date( 'end' ) );
		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertStringContainsString( '無法確定原本的到期日', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 付款日填好就清掉提醒標記：之後扣完最後一期、付款日被 WCS 清空時不可再提醒
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_填好付款日後_不再提醒( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub = $this->cancel( $this->create_subscription( '-60 days', [ 'next_payment' => $this->utc( '-5 days' ), 'end' => $this->utc( '-1 day' ) ] ) );
		$sub = $this->reactivate( $sub );
		$sub->update_meta_data( '_third_party', 'v' ); // 呼叫端還沒存檔的 meta 不可遺失
		$sub->update_dates( [ 'end' => $this->utc( '+40 days' ), 'next_payment' => $this->utc( '+5 days' ) ] );
		$this->assertSame( [], $this->raw_meta( $sub, ReactivationSchedule::MISSING_META ) );
		$sub->save();
		$sub = wcs_get_subscription( $sub->get_id() );
		$this->assertSame( 'v', $sub->get_meta( '_third_party' ) );
		$this->assertDates( $sub, $sub->get_date( 'next_payment' ), $sub->get_date( 'end' ) );

		$sub->delete_date( 'next_payment' );

		$this->assertSame( '', $this->edit_screen_notice( wcs_get_subscription( $sub->get_id() ) ) );
	}

	/**
	 * 已有重新訂購的訂閱：備註與提醒寫明兩筆都可能扣款；那筆取消後就不再提醒
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_已有重新訂購的訂閱_提醒可能重複扣款( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$dates = self::original();
		$sub   = $this->cancel( $this->create_subscription( '-10 days', $dates ) );
		$order = wcs_create_resubscribe_order( $sub );
		$new   = wcs_create_subscription( [ 'order_id' => $order->get_id(), 'customer_id' => $sub->get_customer_id(), 'billing_period' => 'month', 'billing_interval' => 1 ] );
		$new->update_status( 'active' );

		$sub = $this->reactivate( wcs_get_subscription( $sub->get_id() ) );

		$this->assertDates( $sub, $dates['next_payment'], $dates['end'] );
		foreach ( [ $this->notes( $sub ), $this->edit_screen_notice( $sub ) ] as $text ) {
			$this->assertStringContainsString( "#{$new->get_id()}", $text );
			$this->assertStringContainsString( '兩筆都可能扣款', $text );
		}

		$new->update_status( 'cancelled' );
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 新訂閱先取消、原訂閱恢復，之後新訂閱也恢復：從新訂閱這邊也要提醒
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_恢復重新訂購的訂閱_原訂閱仍啟用時也提醒( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$old = $this->cancel( $this->create_subscription( '-10 days', self::original() ) );
		$new = $this->create_subscription( '-5 days', self::original() );
		WCS_Related_Order_Store::instance()->add_relation( $new->get_parent(), $old, 'resubscribe' );
		WCS_Related_Order_Store::instance()->add_relation( $new, $old, 'resubscribe' ); // 與 WCS 結帳時相同
		$new = $this->cancel( wcs_get_subscription( $new->get_id() ) );
		$old = $this->reactivate( wcs_get_subscription( $old->get_id() ) );
		$this->assertSame( '', $this->edit_screen_notice( $old ), '前提：新訂閱已取消，不提醒' );

		$new = $this->reactivate( $new );

		foreach ( [ $this->notes( $new ), $this->edit_screen_notice( $new ) ] as $text ) {
			$this->assertStringContainsString( "#{$old->get_id()}", $text );
			$this->assertStringContainsString( '兩筆都可能扣款', $text );
		}
		$old->update_status( 'cancelled' );
		$this->assertSame( '', $this->edit_screen_notice( $new ) );
	}

	/**
	 * 傳統訂單表開同步：恢復後兩邊的資料表都不留紀錄
	 */
	public function test_同步模式_兩邊都不留紀錄(): void {
		global $wpdb;
		$this->use_hpos( false );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', static fn() => 'yes' );
		$dates = self::original();
		$sub   = $this->cancel( $this->create_subscription( '-10 days', $dates ) );
		$count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s", $sub->get_id(), self::SNAPSHOT ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, $count(), '前提：紀錄有同步到 HPOS' );

		$sub = $this->reactivate( $sub );

		$this->assertSame( 0, $count() );
		$this->assertSame( [], $this->raw_meta( $sub, self::SNAPSHOT ) );
		$this->assertDates( $sub, $dates['next_payment'], $dates['end'] );
	}

	/**
	 * 試用在兩小時內結束：不填，避免一啟用就扣款，並提醒管理員
	 */
	public function test_試用兩小時內結束_不填付款日並提醒(): void {
		$this->use_hpos( true );
		$trial = $this->utc( '+30 minutes' );
		$sub   = $this->create_subscription( '-7 days', [ 'trial_end' => $trial, 'next_payment' => $trial ] );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertSame( [], $this->scheduled( self::PAYMENT_HOOK, $sub ) );
		$this->assertStringContainsString( '兩小時內', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 從列表批次改回啟用中：算不出付款日時，列表上也要提醒
	 */
	public function test_列表批次操作_算不出付款日時提醒(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-60 days', [ 'end' => $this->utc( '-1 day' ) ] );
		$sub = $this->cancel( $sub );

		$this->assertStringContainsString( "#{$sub->get_id()}：", $this->reactivate_from_list( $sub ) );
	}

	/**
	 * 其他狀態轉換與其他訂閱都不動
	 */
	public function test_其他轉換與其他訂閱不受影響(): void {
		$this->use_hpos( true );
		$other = $this->create_subscription( '-20 days', [ 'end' => $this->utc( '+5 days' ) ] );
		$sub   = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] );
		$next  = $sub->get_date( 'next_payment' );

		$sub->update_status( 'on-hold' );
		$sub->update_status( 'active' );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertStringNotContainsString( '改回啟用中', $this->notes( $sub ) );

		$sub->update_status( 'pending-cancel' );
		$sub->update_status( 'active' );
		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertStringNotContainsString( '改回啟用中', $this->notes( $sub ) );

		$this->reactivate( $this->cancel( $sub ) );
		$other = wcs_get_subscription( $other->get_id() );
		$this->assertSame( 0, $other->get_date( 'next_payment' ), '已是啟用中的訂閱不自動補日期' );
		$this->assertSame( '', $this->edit_screen_notice( $other ) );
	}

	/**
	 * 過去的日期：編輯頁在 WCS 的日期選擇器之後，用實際儲存的值顯示
	 */
	public function test_編輯頁_載入顯示過去日期的腳本(): void {
		$handle = 'wcs-admin-meta-boxes-subscription';
		wp_register_script( $handle, 'https://example.com/a.js', [], '1', true );
		ReactivationSchedule::show_stored_past_dates();
		$this->assertFalse( wp_scripts()->get_data( $handle, 'after' ), '不是訂閱編輯頁就不加' );

		wp_enqueue_script( $handle );
		ReactivationSchedule::show_stored_past_dates();
		$this->assertStringContainsString( '_timestamp_utc', implode( '', wp_scripts()->get_data( $handle, 'after' ) ) );
		wp_deregister_script( $handle );
	}

	/**
	 * 一次恢復只觸發一輪狀態事件（WCS 5.9.1 在事件中存訂閱會讓整個事件重跑）：
	 * 備註只有一則，其他外掛在事件裡寄的信也只有一封
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_恢復只觸發一次事件_備註與信件不重複( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub    = $this->cancel( $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] ) );
		$events = $this->record_events();
		$mails  = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mails ) {
				++$mails;
				return true;
			}
		);
		foreach ( [ 'woocommerce_subscription_status_active', 'woocommerce_subscription_status_updated' ] as $hook ) {
			add_action( $hook, static fn() => wp_mail( 'customer@example.com', $hook, '' ), 20 );
		}

		$sub = $this->reactivate( $sub );

		$this->assertSame( [ 'cancelled>active' ], $events->getArrayCopy() );
		$this->assertSame( 2, $mails, '兩個事件各寄一封' );
		$this->assertSame( 1, substr_count( $this->notes( $sub ), '日期調整' ) );
		$this->assertSame( 1, substr_count( $this->notes( $sub ), 'Status changed from Cancelled to Active' ) );
	}

	/**
	 * 算不出付款日（要另外記原因）時，也只觸發一輪
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_算不出付款日_也只觸發一次事件( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub    = $this->cancel( $this->create_subscription( '-60 days', [ 'end' => $this->utc( '-1 day' ) ] ) );
		$events = $this->record_events();

		$sub = $this->reactivate( $sub );

		$this->assertSame( [ 'cancelled>active' ], $events->getArrayCopy() );
		$this->assertSame( 1, substr_count( $this->notes( $sub ), '日期調整' ) );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 其他外掛在同一個事件裡存訂閱，造成事件重跑：仍只補一次日期、寫一則備註
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_其他外掛在事件裡存檔_仍只處理一次( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub   = $this->cancel( $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] ) );
		$saved = [];
		foreach ( [ 5, 20 ] as $priority ) {
			add_action(
				'woocommerce_subscription_status_updated',
				static function ( $subscription ) use ( &$saved, $priority ) {
					if ( ! isset( $saved[ $priority ] ) ) {
						$saved[ $priority ] = true;
						$subscription->save();
					}
				},
				$priority
			);
		}
		$this->record_events();

		$sub = $this->reactivate( $sub );

		$this->assertCount( 2, $saved, '好用版處理之前與之後各存一次' );
		$this->assertSame( 1, substr_count( $this->notes( $sub ), '日期調整' ) );
		$this->assertGreaterThan( time(), $sub->get_time( 'next_payment' ) );
	}

	/**
	 * 同一個請求裡用同一個物件取消、啟用兩次：兩次都要處理
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_同一請求再恢復一次_仍會處理( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub    = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ), 'end' => $this->utc( '+200 days' ) ] );
		$events = $this->record_events();

		$sub->update_status( 'cancelled' );
		$sub->update_status( 'active' );
		$next = $this->utc( '+15 days' );
		$end  = $this->utc( '+90 days' );
		$sub->update_dates( [ 'next_payment' => $next, 'end' => $end ] );
		$sub->update_status( 'cancelled' );
		$sub->update_status( 'active' );

		$this->assertSame( [ 'active>cancelled', 'cancelled>active', 'active>cancelled', 'cancelled>active' ], $events->getArrayCopy() );
		$this->assertSame( $next, $this->raw_date( $sub, 'next_payment' ) );
		$this->assertSame( $end, $this->raw_date( $sub, 'end' ) );
		$this->assertSame( 2, substr_count( $this->notes( $sub ), '日期調整' ) );
		$this->assertFalse( wcs_get_subscription( $sub->get_id() )->meta_exists( self::SNAPSHOT ), '用完就刪' );
	}

	/**
	 * 計算日期時丟例外：記成補回失敗，仍清掉取消日期讓管理員自己改；下一次恢復正常
	 *
	 * @dataProvider throwables
	 *
	 * @param bool   $hpos  是否啟用 HPOS
	 * @param string $class 例外類別
	 */
	public function test_計算日期丟例外_下一次仍正常( bool $hpos, string $class ): void {
		$this->use_hpos( $hpos );
		$next  = $this->utc( '+10 days' );
		$sub   = $this->cancel( $this->create_subscription( '-20 days', [ 'next_payment' => $next ] ) );
		$throw = static function () use ( $class ) {
			throw new $class( '測試用例外' );
		};
		$events = $this->record_events();
		// WCS 存檔前自己也會呼叫這個 filter，等事件開始才掛上，只讓好用版的處理丟例外
		$arm = static fn() => add_filter( 'woocommerce_subscription_activation_next_payment_date_threshold', $throw, 10, 0 );
		add_action( 'woocommerce_subscription_status_active', $arm );

		$sub = $this->reactivate( $sub );

		$this->assertSame( [ 'cancelled>active' ], $events->getArrayCopy() );
		$this->assertSame( 0, $sub->get_date( 'cancelled' ) );
		$this->assertStringContainsString( '沒有全部補回成功', $this->notes( $sub ) );

		remove_action( 'woocommerce_subscription_status_active', $arm );
		remove_filter( 'woocommerce_subscription_activation_next_payment_date_threshold', $throw, 10 );
		$sub->update_dates( [ 'end' => 0, 'next_payment' => $next ] );
		$sub->save();

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( '', $this->edit_screen_notice( $sub ) );
	}

	/**
	 * 寫備註時丟例外（日期已補回）：不會卡住，處理標記有解除，同一次變更重跑時可再處理，下一次也正常
	 *
	 * @dataProvider throwables
	 *
	 * @param bool   $hpos  是否啟用 HPOS
	 * @param string $class 例外類別
	 */
	public function test_寫備註丟例外_下一次仍正常( bool $hpos, string $class ): void {
		$this->use_hpos( $hpos );
		$next   = $this->utc( '+10 days' );
		$sub    = $this->cancel( $this->create_subscription( '-20 days', [ 'next_payment' => $next ] ) );
		$events = $this->record_events();
		$thrown = false;
		add_action(
			'woocommerce_order_note_added',
			static function ( $note_id ) use ( &$thrown, $class ) {
				if ( ! $thrown && str_contains( get_comment( $note_id )->comment_content, '日期調整' ) ) {
					$thrown = true;
					throw new $class( '測試用例外' );
				}
			}
		);

		try {
			$sub->update_status( 'active' );
		} catch ( \Throwable $e ) {
			$this->assertSame( '測試用例外', $e->getMessage() );
		}
		$this->assertTrue( $thrown );
		$this->assertCount( 1, $events );
		$handled = new \ReflectionProperty( ReactivationSchedule::class, 'handled' );
		$handled->setAccessible( true );
		$this->assertArrayNotHasKey( $sub->get_id(), $handled->getValue(), '出錯要解除標記' );
		$this->assertSame( $next, $this->raw_date( $sub, 'next_payment' ) );

		$sub = $this->reactivate( $this->cancel( wcs_get_subscription( $sub->get_id() ) ) );

		$this->assertSame( $next, $sub->get_date( 'next_payment' ) );
		$this->assertSame( [ 'cancelled>active', 'active>cancelled', 'cancelled>active' ], $events->getArrayCopy() );
		$this->assertSame( 2, substr_count( $this->notes( $sub ), '日期調整' ) );
	}

	/**
	 * HPOS 模式 × 例外類別（WCS 只攔 Exception，不攔 Error）
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public function throwables(): array {
		return [
			'HPOS 關 Exception' => [ false, \Exception::class ],
			'HPOS 關 Error'     => [ false, \Error::class ],
			'HPOS 開 Exception' => [ true, \Exception::class ],
			'HPOS 開 Error'     => [ true, \Error::class ],
		];
	}

	/**
	 * 其他狀態轉換、排程續訂與付款：每次都只觸發一輪
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_其他狀態轉換_每次只觸發一次( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$sub    = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] );
		$id     = $sub->get_id();
		$events = $this->record_events();

		foreach ( [ 'on-hold', 'active', 'pending-cancel', 'active', 'pending-cancel', 'cancelled', 'active' ] as $status ) {
			wcs_get_subscription( $id )->update_status( $status );
		}
		// 排程到期扣款 → 保留中 → 續訂單付款完成 → 啟用中
		do_action( self::PAYMENT_HOOK, $id );
		$renewals = wcs_get_subscription( $id )->get_related_orders( 'all', 'renewal' );
		$this->assertCount( 1, $renewals );
		reset( $renewals )->payment_complete();
		do_action( self::EXPIRE_HOOK, $id );

		$this->assertSame(
			[
				'active>on-hold',
				'on-hold>active',
				'active>pending-cancel',
				'pending-cancel>active',
				'active>pending-cancel',
				'pending-cancel>cancelled',
				'cancelled>active',
				'active>on-hold',
				'on-hold>active',
				'active>expired',
			],
			$events->getArrayCopy()
		);
	}

	/**
	 * 取消前紀錄不複製到續訂單
	 */
	public function test_紀錄不複製到續訂單(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] );
		$sub = $this->cancel( $sub );
		$this->assertTrue( $sub->meta_exists( self::SNAPSHOT ) );

		$renewal = wcs_create_renewal_order( $sub );

		$this->assertFalse( wc_get_order( $renewal->get_id() )->meta_exists( self::SNAPSHOT ) );
	}

	/**
	 * 審查報告用的原始日期
	 *
	 * @return array{next_payment: string, end: string}
	 */
	private static function original(): array {
		return [
			'next_payment' => gmdate( 'Y-m-d H:i:s', strtotime( '+20 days' ) ),
			'end'          => gmdate( 'Y-m-d H:i:s', strtotime( '+200 days' ) ),
		];
	}

	/**
	 * 日期與付款排程都正確
	 *
	 * @param \WC_Subscription $sub  訂閱
	 * @param string|int       $next 下次付款日
	 * @param string|int       $end  結束日期
	 */
	private function assertDates( \WC_Subscription $sub, $next, $end ): void {
		$this->assertSame( 'active', $sub->get_status() );
		$this->assertSame( [ $next, $end ], [ $sub->get_date( 'next_payment' ), $sub->get_date( 'end' ) ], '下次付款日、結束日期' );
		$this->assertSame( $next ? [ wcs_date_to_time( $next ) ] : [], $this->scheduled( self::PAYMENT_HOOK, $sub ), '付款排程' );
	}

	/**
	 * 透過 REST API 更新並重新讀取
	 *
	 * @param \WC_Subscription $sub    訂閱
	 * @param array            $params 參數
	 */
	private function rest( \WC_Subscription $sub, array $params ): \WC_Subscription {
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/subscriptions/' . $sub->get_id() );
		$request->set_body_params( $params );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 改成還沒付款的訂閱（例如等 ATM 轉帳）
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function unpaid( \WC_Subscription $sub ): \WC_Subscription {
		$parent = $sub->get_parent();
		$parent->set_status( 'pending' );
		$parent->set_date_paid( null );
		$parent->save();
		$sub = wcs_get_subscription( $sub->get_id() );
		$sub->set_status( 'pending' );
		$sub->save();
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 母單付款完成
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function pay( \WC_Subscription $sub ): \WC_Subscription {
		wc_get_order( $sub->get_parent_id() )->payment_complete( 'x' );
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 直接讀資料庫的 meta
	 *
	 * @param \WC_Subscription $sub 訂閱
	 * @param string           $key meta key
	 *
	 * @return string[]
	 */
	private function raw_meta( \WC_Subscription $sub, string $key ): array {
		global $wpdb;
		[ $table, $column ] = $this->meta_table();
		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s", $sub->get_id(), $key ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * 切換 HPOS
	 *
	 * @param bool $enabled 是否啟用
	 */
	private function use_hpos( bool $enabled ): void {
		add_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, static fn() => $enabled ? 'yes' : 'no' );
		$this->hpos = $enabled;
		$this->assertSame( $enabled, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * 相對現在的 UTC 時間
	 *
	 * @param string $offset 相對時間
	 */
	private function utc( string $offset ): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( $offset ) );
	}

	/**
	 * 建立啟用中的月繳訂閱，母單已付款
	 *
	 * @param string $start  開始時間（相對時間或 UTC 日期）
	 * @param array  $dates  其他日期
	 * @param bool   $manual 是否手動付款
	 * @param array  $meta   商品訂閱設定
	 */
	private function create_subscription( string $start, array $dates, bool $manual = true, array $meta = [] ): \WC_Subscription {
		$start   = gmdate( 'Y-m-d H:i:s', strtotime( $start . ( preg_match( '/^\d/', $start ) ? ' UTC' : '' ) ) );
		$product = new \WC_Product_Subscription();
		$product->set_name( '月繳方案' );
		$product->set_regular_price( '300' );
		foreach ( $meta + [
			'_subscription_price'           => '300',
			'_subscription_period'          => 'month',
			'_subscription_period_interval' => 1,
			'_subscription_length'          => 0,
			'_subscription_trial_length'    => 0,
		] as $key => $value ) {
			$product->update_meta_data( $key, $value );
		}
		$product->save();

		$customer = self::factory()->user->create( [ 'role' => 'customer' ] );
		$parent   = wc_create_order( [ 'customer_id' => $customer ] );
		$parent->add_product( $product );
		$parent->set_date_created( strtotime( $start . ' UTC' ) );
		$parent->set_date_paid( strtotime( $start . ' UTC' ) );
		$parent->set_status( 'completed' );
		$parent->calculate_totals();
		$parent->save();

		$sub = wcs_create_subscription(
			[
				'order_id'         => $parent->get_id(),
				'customer_id'      => $customer,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'start_date'       => $start,
			]
		);
		$sub->add_product( $product );
		$sub->set_payment_method( 'payuni-credit-subscription' );
		$sub->set_requires_manual_renewal( $manual );
		$sub->calculate_totals();
		$sub->update_status( 'active' );
		$sub->update_dates( $dates + [ 'next_payment' => 0 ] );
		$sub->save();
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 取消並重新讀取
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function cancel( \WC_Subscription $sub ): \WC_Subscription {
		$sub->update_status( 'cancelled' );
		$this->assertSame( 'cancelled', $sub->get_status() );
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 移除取消前的紀錄，模擬更新前就取消的訂閱
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function forget( \WC_Subscription $sub ): \WC_Subscription {
		$sub->delete_meta_data( self::SNAPSHOT );
		$sub->save();
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 改回啟用中並重新讀取
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function reactivate( \WC_Subscription $sub ): \WC_Subscription {
		$sub->update_status( 'active' );
		$this->assertSame( 'active', $sub->get_status() );
		return wcs_get_subscription( $sub->get_id() );
	}

	/**
	 * 在後台訂閱列表改回啟用中，回傳列表上的提醒
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function reactivate_from_list( \WC_Subscription $sub ): string {
		// WCS 只在後台載入這個檔案，測試環境要自己載入
		require_once WC_Subscriptions_Core_Plugin::instance()->get_subscriptions_core_directory( 'includes/admin/wcs-admin-functions.php' );
		set_current_screen( 'woocommerce_page_wc-orders--shop_subscription' );
		$this->reactivate( $sub );

		// WCS 7.2.0 起依使用者分開存，每則是陣列；更早的版本全站共用，每則是字串
		$notices = get_transient( '_wcs_admin_notices_' . get_current_user_id() ) ?: get_transient( '_wcs_admin_notices' );
		$notice  = $notices['error'][0] ?? '';
		return $notice['message'] ?? $notice;
	}

	/**
	 * 建立付款日由金流端控制的訂閱
	 */
	private function create_gateway_scheduled_subscription(): \WC_Subscription {
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ], false );
		add_filter( 'woocommerce_subscription_is_manual', '__return_false' );
		add_filter( 'woocommerce_subscription_payment_gateway_supports', '__return_true' );
		return $sub;
	}

	/**
	 * 等待中的排程時間
	 *
	 * @param string           $hook 排程名稱
	 * @param \WC_Subscription $sub  訂閱
	 *
	 * @return int[]
	 */
	private function scheduled( string $hook, \WC_Subscription $sub ): array {
		$actions = as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => [ 'subscription_id' => $sub->get_id() ],
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			]
		);
		return array_values( array_map( static fn( $action ) => $action->get_schedule()->get_date()->getTimestamp(), $actions ) );
	}

	/**
	 * 沒有立刻扣款：沒有新的續訂單，也沒有兩小時內的付款排程
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function assertNoCharge( \WC_Subscription $sub ): void {
		$this->assertSame( [], array_values( $sub->get_related_orders( 'ids', 'renewal' ) ) );
		foreach ( $this->scheduled( self::PAYMENT_HOOK, $sub ) as $time ) {
			$this->assertGreaterThan( time() + HOUR_IN_SECONDS, $time );
		}
	}

	/**
	 * 直接讀資料庫的日期，不經過任何物件或快取
	 *
	 * @param \WC_Subscription $sub  訂閱
	 * @param string           $type 日期類型
	 */
	private function raw_date( \WC_Subscription $sub, string $type ): string {
		global $wpdb;
		[ $table, $column ] = $this->meta_table();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s", $sub->get_id(), "_schedule_{$type}" ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * 訂閱 meta 的資料表與 ID 欄位
	 *
	 * @return array{0: string, 1: string}
	 */
	private function meta_table(): array {
		global $wpdb;
		return $this->hpos ? [ "{$wpdb->prefix}wc_orders_meta", 'order_id' ] : [ $wpdb->postmeta, 'post_id' ];
	}

	/**
	 * 資料庫的值正確，而且備註寫的就是資料庫的值
	 *
	 * @param \WC_Subscription $sub      訂閱
	 * @param string           $type     日期類型
	 * @param string           $expected UTC 日期
	 */
	private function assertNoteMatchesDatabase( \WC_Subscription $sub, string $type, string $expected ): void {
		$this->assertSame( $expected, $this->raw_date( $sub, $type ) );
		$this->assertStringContainsString( '→ ' . get_date_from_gmt( $expected ), $this->notes( $sub ) );
	}

	/**
	 * 記錄狀態變更事件；重複太多次就中斷，不讓測試卡住
	 *
	 * @return \ArrayObject<int, string>
	 */
	private function record_events(): \ArrayObject {
		$events = new \ArrayObject();
		add_action(
			'woocommerce_subscription_status_updated',
			static function ( $subscription, $to, $from ) use ( $events ) {
				$events->append( "{$from}>{$to}" );
				if ( count( $events ) > 15 ) {
					throw new \Error( '狀態事件重複觸發，已中斷：' . implode( ' ', $events->getArrayCopy() ) );
				}
			},
			1,
			3
		);
		return $events;
	}

	/**
	 * 訂閱備註合併成一段文字
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function notes( \WC_Subscription $sub ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $sub->get_id() ] ), 'content' ) );
	}

	/**
	 * 訂閱編輯頁顯示的提醒
	 *
	 * @param \WC_Subscription $sub 訂閱
	 */
	private function edit_screen_notice( \WC_Subscription $sub ): string {
		$_GET[ $this->hpos ? 'id' : 'post' ] = (string) $sub->get_id();
		set_current_screen( $this->hpos ? 'woocommerce_page_wc-orders--shop_subscription' : 'shop_subscription' );
		ob_start();
		ReactivationSchedule::render_edit_screen_notice();
		$html = (string) ob_get_clean();
		unset( $_GET['post'], $_GET['id'] );
		set_current_screen( 'front' );
		remove_all_actions( 'save_post' ); // wp-metabox 在模擬過後台畫面後存傳統訂單會觸發無關的權限提示
		return $html;
	}
}
