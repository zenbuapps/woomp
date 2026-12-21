<?php
/**
 * 綠界電子發票背景開立整合測試（issue #190）
 *
 * 訂閱續扣在 Action Scheduler 動作裡跑，訂單轉狀態時同步連綠界開票，
 * 加上同一個動作裡的其他工作，容易超過 300 秒被標成「失敗」。
 * 驗證：
 * - 前台（非排程、非續訂）照舊當下開票
 * - 續訂訂單、WP-Cron、Action Scheduler 動作中改排 `woomp_ecpay_issue_invoice_async`（群組 woomp）
 * - 同一張訂單不重複排程；已有發票號碼不重複開票
 * - 找不到訂單不會出錯
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\ShopOrder\Admin;

require_once dirname( __DIR__ ) . '/support/WcsFixture.php';

/**
 * 綠界電子發票背景開立測試類別
 *
 * @covers \WOOMPECPAYINVOICE\ShopOrder\Admin::issue_invoice
 * @covers \WOOMPECPAYINVOICE\ShopOrder\Admin::issue_invoice_now
 * @group invoice
 * @group ecpay
 */
class EcpayInvoiceAsyncIssueTest extends WP_UnitTestCase {

	/**
	 * 記錄 issue_invoice_now() 被呼叫的 Admin 替身
	 *
	 * @var Admin
	 */
	private $admin;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( Admin::class ) ) {
			$this->markTestSkipped( '綠界電子發票模組未載入' );
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler 未載入' );
		}

		$this->admin = new class() extends Admin {
			/**
			 * 呼叫紀錄
			 *
			 * @var array<int, int>
			 */
			public $issued_now = [];

			public function issue_invoice_now( $order_id ) {
				$this->issued_now[] = (int) $order_id;
			}
		};
	}

	/**
	 * 清除排程與狀態
	 */
	public function tearDown(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Admin::ASYNC_ISSUE_HOOK );
		}
		Admin::mark_scheduled_action_end();
		parent::tearDown();
	}

	/**
	 * 建立測試訂單
	 */
	private function create_order(): WC_Order {
		$order = wc_create_order();
		$order->set_billing_email( 'test@example.com' );
		$order->set_total( 100 );
		$order->save();
		return $order;
	}

	/**
	 * 取得某訂單待執行的背景開票動作
	 *
	 * @param int $order_id 訂單 ID.
	 * @return array<int, int>
	 */
	private function pending_actions( int $order_id ): array {
		return as_get_scheduled_actions(
			[
				'hook'     => Admin::ASYNC_ISSUE_HOOK,
				'args'     => [ $order_id ],
				'group'    => Admin::ASYNC_GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			],
			'ids'
		);
	}

	/**
	 * 背景工作 hook 不論開立模式都有掛上 issue_invoice_now
	 */
	public function test_async_hook_registered(): void {
		$this->assertSame( 'woomp_ecpay_issue_invoice_async', Admin::ASYNC_ISSUE_HOOK );
		$this->assertTrue( (bool) has_action( Admin::ASYNC_ISSUE_HOOK ), '背景開票 hook 沒有 callback，Action Scheduler 會把動作標成失敗' );
	}

	/**
	 * 前台結帳（非排程、非續訂）照舊當下開票，不排背景工作
	 */
	public function test_frontend_issues_immediately(): void {
		$order = $this->create_order();

		$this->admin->issue_invoice( $order->get_id() );

		$this->assertSame( [ $order->get_id() ], $this->admin->issued_now );
		$this->assertCount( 0, $this->pending_actions( $order->get_id() ) );
	}

	/**
	 * WP-Cron 中觸發改排背景工作，重複觸發只排一次
	 */
	public function test_cron_enqueues_once(): void {
		$order = $this->create_order();
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->admin->issue_invoice( $order->get_id() );
		$this->admin->issue_invoice( $order->get_id() );

		remove_filter( 'wp_doing_cron', '__return_true' );

		$this->assertSame( [], $this->admin->issued_now, '排程中不可同步開票' );
		$this->assertCount( 1, $this->pending_actions( $order->get_id() ), '同一張訂單只能有一筆待執行的背景開票' );
	}

	/**
	 * Action Scheduler 以非 WP-Cron 方式（admin-ajax 非同步請求、WP-CLI）執行動作時也改排背景工作
	 */
	public function test_action_scheduler_context_enqueues(): void {
		$order = $this->create_order();

		do_action( 'action_scheduler_begin_execute', 1, 'WP CLI' );
		$this->admin->issue_invoice( $order->get_id() );
		do_action( 'action_scheduler_after_execute', 1, null, 'WP CLI' );

		$this->assertSame( [], $this->admin->issued_now );
		$this->assertCount( 1, $this->pending_actions( $order->get_id() ) );

		// 動作結束後恢復當下開票
		$other = $this->create_order();
		$this->admin->issue_invoice( $other->get_id() );
		$this->assertSame( [ $other->get_id() ], $this->admin->issued_now );
	}

	/**
	 * Action Scheduler 動作失敗後也要清掉旗標
	 */
	public function test_failed_execution_resets_context(): void {
		$order = $this->create_order();

		do_action( 'action_scheduler_begin_execute', 1, 'WP Cron' );
		do_action( 'action_scheduler_failed_execution', 1, new Exception( 'x' ), 'WP Cron' );
		$this->admin->issue_invoice( $order->get_id() );

		$this->assertSame( [ $order->get_id() ], $this->admin->issued_now );
	}

	/**
	 * 續訂訂單改排背景工作（需要真正的 WooCommerce Subscriptions）
	 */
	public function test_renewal_order_enqueues(): void {
		if ( ! Woomp_Test_Wcs_Fixture::is_real() || ! function_exists( 'wcs_order_contains_renewal' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}

		$customer_id  = self::factory()->user->create();
		$parent       = $this->create_order();
		$subscription = Woomp_Test_Wcs_Fixture::create_subscription( $parent, $customer_id );
		$renewal      = Woomp_Test_Wcs_Fixture::create_renewal_order( $subscription, $customer_id );

		$this->admin->issue_invoice( $renewal->get_id() );

		$this->assertSame( [], $this->admin->issued_now );
		$this->assertCount( 1, $this->pending_actions( $renewal->get_id() ) );
	}

	/**
	 * woomp_ecpay_invoice_issue_in_background filter 可強制當下開票
	 */
	public function test_filter_can_force_immediate(): void {
		$order = $this->create_order();
		add_filter( 'wp_doing_cron', '__return_true' );
		add_filter( 'woomp_ecpay_invoice_issue_in_background', '__return_false' );

		$this->admin->issue_invoice( $order->get_id() );

		remove_filter( 'wp_doing_cron', '__return_true' );
		remove_filter( 'woomp_ecpay_invoice_issue_in_background', '__return_false' );

		$this->assertSame( [ $order->get_id() ], $this->admin->issued_now );
		$this->assertCount( 0, $this->pending_actions( $order->get_id() ) );
	}

	/**
	 * 執行排入的背景工作會呼叫 issue_invoice_now()
	 */
	public function test_scheduled_action_runs_issue_invoice_now(): void {
		$order = $this->create_order();
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->admin->issue_invoice( $order->get_id() );
		remove_filter( 'wp_doing_cron', '__return_true' );

		$ids = $this->pending_actions( $order->get_id() );
		$this->assertCount( 1, $ids );

		// 用替身接手這個 hook，確認 Action Scheduler 執行時帶的是訂單 ID
		$spy = $this->admin;
		add_action( Admin::ASYNC_ISSUE_HOOK, [ $spy, 'issue_invoice_now' ], 5, 1 );
		ActionScheduler::runner()->process_action( reset( $ids ), 'PHPUnit' );
		remove_action( Admin::ASYNC_ISSUE_HOOK, [ $spy, 'issue_invoice_now' ], 5 );

		$this->assertSame( [ $order->get_id() ], $spy->issued_now );
		$this->assertCount( 0, $this->pending_actions( $order->get_id() ) );
	}

	/**
	 * 找不到訂單時不會出錯
	 */
	public function test_issue_invoice_now_missing_order(): void {
		$admin = new Admin();
		$admin->issue_invoice_now( 999999999 );
		$this->assertTrue( true );
	}

	/**
	 * 已有發票號碼不會重複開票（不會呼叫綠界、不會改動發票資料）
	 */
	public function test_issue_invoice_now_skips_issued_order(): void {
		$order = $this->create_order();
		$order->update_meta_data( '_ecpay_invoice_status', '1' );
		$order->update_meta_data( '_ecpay_invoice_number', 'AB12345678' );
		$order->save();

		$notes_before = count( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );

		( new Admin() )->issue_invoice_now( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'AB12345678', $order->get_meta( '_ecpay_invoice_number' ) );
		$this->assertSame( '1', $order->get_meta( '_ecpay_invoice_status' ) );
		$this->assertCount( $notes_before, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}
}
