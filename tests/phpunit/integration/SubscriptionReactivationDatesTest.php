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
	 * 付款日由金流端控制：不自己補，提醒管理員
	 */
	public function test_金流端自行排程_不補付款日並提醒(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ], false );
		add_filter( 'woocommerce_subscription_is_manual', '__return_false' );
		add_filter( 'woocommerce_subscription_payment_gateway_supports', '__return_true' );

		$sub = $this->reactivate( $this->cancel( $sub ) );

		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertSame( 0, $sub->get_date( 'end' ) );
		$this->assertStringContainsString( '金流', $this->edit_screen_notice( $sub ) );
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
	 * 更新前就取消（沒有紀錄）、商品沒有到期設定：用 WCS 的算法補
	 *
	 * @dataProvider hpos_modes
	 *
	 * @param bool $hpos 是否啟用 HPOS
	 */
	public function test_更新前取消_無到期設定的商品_用WCS算法補( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$start = $this->utc( '-20 days' );
		$sub   = $this->create_subscription( $start, [ 'next_payment' => $this->utc( '+10 days' ) ] );

		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );

		$expected = wcs_add_time( 1, 'month', strtotime( $start . ' UTC' ), 'offset_site_time' );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $expected ), $sub->get_date( 'next_payment' ) );
		$this->assertSame( 0, $sub->get_date( 'end' ) );
		$this->assertStringContainsString( '沒有取消前的日期紀錄', $this->notes( $sub ) );
	}

	/**
	 * 更新前就取消、商品有到期設定：不猜，不變成無限期，提醒管理員
	 */
	public function test_更新前取消_有到期設定的商品_不猜並提醒(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ), 'end' => $this->utc( '+200 days' ) ], true, [ '_subscription_length' => 12 ] );
		$sub = $this->forget( $this->cancel( $sub ) );
		$end = $sub->get_date( 'end' );

		$sub = $this->reactivate( $sub );

		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertSame( $end, $sub->get_date( 'end' ), '結束日期保留，不變成無限期' );
		$this->assertSame( 0, $sub->get_date( 'cancelled' ), '清掉取消日期，管理員才能自己改日期' );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );

		// 清掉取消日期後，管理員可以直接填
		$sub->update_dates( [ 'end' => $this->utc( '+90 days' ), 'next_payment' => $this->utc( '+5 days' ) ] );
		$this->assertGreaterThan( time(), $sub->get_time( 'next_payment' ) );
	}

	/**
	 * 更新前就取消、當時經過待取消：用 WCS 自己存的原始到期日
	 */
	public function test_更新前取消_經過待取消_用WCS存的到期日(): void {
		$this->use_hpos( true );
		$end = $this->utc( '+200 days' );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ), 'end' => $end ], true, [ '_subscription_length' => 12 ] );
		$sub->update_status( 'pending-cancel' );
		// 模擬兩天前申請取消、現在才真正取消
		$sub->update_dates( [ 'cancelled' => $this->utc( '-2 days' ) ] );

		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );

		$this->assertSame( $end, $sub->get_date( 'end' ) );
		$this->assertGreaterThan( time() + 2 * HOUR_IN_SECONDS, $sub->get_time( 'next_payment' ) );
	}

	/**
	 * 更新前就取消、同步扣款日的訂閱：不猜，提醒管理員
	 */
	public function test_更新前取消_同步扣款_不猜並提醒(): void {
		$this->use_hpos( true );
		$sub = $this->create_subscription( '-20 days', [ 'next_payment' => $this->utc( '+10 days' ) ] );
		$sub->update_meta_data( '_contains_synced_subscription', 'true' );
		$sub->save();

		$sub = $this->reactivate( $this->forget( $this->cancel( $sub ) ) );

		$this->assertSame( 0, $sub->get_date( 'next_payment' ) );
		$this->assertStringContainsString( '沒有下次付款日', $this->edit_screen_notice( $sub ) );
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
		// WCS 只在後台載入這個檔案，測試環境要自己載入
		require_once WC_Subscriptions_Core_Plugin::instance()->get_subscriptions_core_directory( 'includes/admin/wcs-admin-functions.php' );
		set_current_screen( 'woocommerce_page_wc-orders--shop_subscription' );

		$this->reactivate( $sub );

		// WCS 7.2.0 起依使用者分開存，每則是陣列；更早的版本全站共用，每則是字串
		$notices = get_transient( '_wcs_admin_notices_' . get_current_user_id() ) ?: get_transient( '_wcs_admin_notices' );
		$notice  = $notices['error'][0] ?? '';
		$this->assertStringContainsString( "#{$sub->get_id()}：", $notice['message'] ?? $notice );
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
		return $html;
	}
}
