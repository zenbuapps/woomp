<?php
/**
 * order-pay 補付訂閱母單：付款成功後把訂閱付款方式切成 V3 定期定額（issue #173）
 *
 * 經 TradeHandler::update_order_status() 走完整付款結果流程：
 * - 有 order-pay 旗標 + 成功 → 訂閱改為 V3、綁 token、取消手動續訂、訂閱與母單各一則備註
 * - 付款失敗 → 訂閱不動
 * - 訂閱原本就是 V3 → 冪等（不改、不寫備註）；同一筆結果重送也不重複處理
 * - 沒有旗標（一般結帳）→ 不動
 *
 * 執行指令：
 * WP_TESTS_DIR=/wordpress-phpunit php vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --filter OrderPaySubscriptionSwitchTest
 *
 * @package Woomp\Tests\Integration
 */

use J7\Payuni\Domains\Subscription\OrderPaySubscriptionSwitch;
use J7\Payuni\Infrastructure\Http\TradeHandler;

/**
 * @covers \J7\Payuni\Domains\Subscription\OrderPaySubscriptionSwitch
 * @group subscription
 * @group payuni
 */
final class OrderPaySubscriptionSwitchTest extends WP_UnitTestCase {

	private const V3_ID = 'payuni-credit-subscription-v3';

	/**
	 * 客戶 ID
	 *
	 * @var int
	 */
	private int $customer_id = 0;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'WC_Subscription' ) || ! function_exists( 'wcs_create_subscription' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}

		update_option( 'wc_woomp_enabled_payuni_gateway', 'yes' );
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		if ( $this->customer_id ) {
			foreach ( \WC_Payment_Tokens::get_customer_tokens( $this->customer_id ) as $token ) {
				\WC_Payment_Tokens::delete( $token->get_id() );
			}
		}

		parent::tearDown();
	}

	/**
	 * 成功：原本手動續訂的訂閱切成 V3、綁 token、取消手動續訂、雙方留備註
	 *
	 * @testdox order-pay 以 V3 補付母單成功時，手動續訂的訂閱改為 V3 定期定額並綁定 token
	 * @group happy
	 */
	public function test_成功時切換訂閱付款方式(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( '' );
		$this->assertTrue( $subscription->get_requires_manual_renewal(), '前提：訂閱是手動續訂' );

		$order = $this->submit_order_pay( $order, self::V3_ID );
		( new TradeHandler() )->update_order_status( $order, $this->trade_result( 'SUCCESS', 'SW_HASH_1' ) );

		$subscription = wcs_get_subscription( $subscription->get_id() );
		$tokens       = \WC_Payment_Tokens::get_customer_tokens( $this->customer_id, self::V3_ID );
		$this->assertCount( 1, $tokens );
		$token_id = (string) array_key_first( $tokens );

		$this->assertSame( self::V3_ID, $subscription->get_payment_method(), '訂閱付款方式要改為 V3 定期定額' );
		$this->assertFalse( $subscription->get_requires_manual_renewal(), '要取消手動續訂' );
		$this->assertSame( $token_id, (string) $subscription->get_meta( '_payuni_token_id' ), '訂閱要綁這次的 token' );
		$this->assertStringContainsString( '手動續訂', $this->latest_note( $subscription->get_id(), '補付母單' ), '訂閱備註寫明舊付款方式' );
		$this->assertNotSame( '', $this->latest_note( $order->get_id(), '補付母單' ), '母單也要留備註' );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( OrderPaySubscriptionSwitch::META_FLAG ), '旗標處理後清除' );
	}

	/**
	 * 原本是其他付款方式（自動續扣）也切成 V3，備註寫舊付款方式
	 *
	 * @testdox 訂閱原本是其他付款方式時改為 V3，備註寫出舊付款方式
	 */
	public function test_其他付款方式切換並記錄舊方式(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( 'bacs' );
		$subscription->set_payment_method_title( '銀行轉帳' );
		$subscription->save();

		$order = $this->submit_order_pay( $order, self::V3_ID );
		( new TradeHandler() )->update_order_status( $order, $this->trade_result( 'SUCCESS', 'SW_HASH_2' ) );

		$subscription = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V3_ID, $subscription->get_payment_method() );
		$this->assertStringContainsString( '銀行轉帳', $this->latest_note( $subscription->get_id(), '補付母單' ) );
	}

	/**
	 * 失敗：訂閱不動
	 *
	 * @testdox order-pay 付款失敗時訂閱付款方式不變
	 * @group edge
	 */
	public function test_失敗時不動(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( '' );

		$order = $this->submit_order_pay( $order, self::V3_ID );
		( new TradeHandler() )->update_order_status( $order, $this->trade_result( 'CREDIT05002', 'SW_HASH_3' ) );

		$subscription = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( '', $subscription->get_payment_method(), '失敗時不可改付款方式' );
		$this->assertTrue( $subscription->get_requires_manual_renewal() );
		$this->assertSame( '', $this->latest_note( $subscription->get_id(), '補付母單' ) );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * 冪等：訂閱原本就是 V3 → 不呼叫切換、不寫備註；重送同一筆成功通知也不重複處理
	 *
	 * @testdox 訂閱原本就是 V3 時冪等，重送成功通知也不重複寫備註
	 * @group edge
	 */
	public function test_原本就是V3時冪等(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( self::V3_ID );
		$this->assertFalse( $subscription->get_requires_manual_renewal(), '前提：V3 訂閱是自動續扣' );

		$order = $this->submit_order_pay( $order, self::V3_ID );
		$handler = new TradeHandler();
		$handler->update_order_status( $order, $this->trade_result( 'SUCCESS', 'SW_HASH_4' ) );
		$handler->update_order_status( wc_get_order( $order->get_id() ), $this->trade_result( 'SUCCESS', 'SW_HASH_4' ), true );

		$subscription = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V3_ID, $subscription->get_payment_method() );
		$this->assertSame( '', $this->latest_note( $subscription->get_id(), '補付母單' ), '原本就是 V3 不寫切換備註' );
		$this->assertSame( '', $this->latest_note( $order->get_id(), '補付母單' ) );
	}

	/**
	 * 重送：第一次切換後再收到成功通知，不再寫第二則備註
	 *
	 * @testdox 切換後重送成功通知不會重複切換或寫備註
	 * @group edge
	 */
	public function test_切換後重送不重複(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( '' );

		$order = $this->submit_order_pay( $order, self::V3_ID );
		$handler = new TradeHandler();
		$handler->update_order_status( $order, $this->trade_result( 'SUCCESS', 'SW_HASH_5' ) );
		$handler->update_order_status( wc_get_order( $order->get_id() ), $this->trade_result( 'SUCCESS', 'SW_HASH_5' ), true );

		$this->assertCount( 1, $this->notes_containing( $subscription->get_id(), '補付母單' ) );
		$this->assertCount( 1, $this->notes_containing( $order->get_id(), '補付母單' ) );
	}

	/**
	 * 沒有 order-pay 旗標（一般結帳）：不動
	 *
	 * @testdox 一般結帳（沒有 order-pay 旗標）付款成功時不切換訂閱付款方式
	 * @group edge
	 */
	public function test_沒有旗標不動(): void {
		[ $order, $subscription ] = $this->create_parent_with_subscription( '' );
		$order->set_payment_method( self::V3_ID );
		$order->save();

		( new TradeHandler() )->update_order_status( $order, $this->trade_result( 'SUCCESS', 'SW_HASH_6' ) );

		$subscription = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( '', $subscription->get_payment_method() );
		$this->assertTrue( $subscription->get_requires_manual_renewal() );
	}

	/**
	 * mark()：改選其他付款方式時清掉舊旗標；非母單不標記
	 *
	 * @testdox order-pay 改選其他付款方式時清除旗標，非訂閱母單不標記
	 * @group edge
	 */
	public function test_mark旗標條件(): void {
		[ $order ] = $this->create_parent_with_subscription( '' );

		OrderPaySubscriptionSwitch::mark( $order, self::V3_ID );
		$this->assertSame( 'yes', wc_get_order( $order->get_id() )->get_meta( OrderPaySubscriptionSwitch::META_FLAG ) );

		OrderPaySubscriptionSwitch::mark( $order, 'bacs' );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( OrderPaySubscriptionSwitch::META_FLAG ) );

		$plain = wc_create_order( [ 'customer_id' => $this->customer_id ] );
		OrderPaySubscriptionSwitch::mark( $plain, self::V3_ID );
		$this->assertSame( '', (string) wc_get_order( $plain->get_id() )->get_meta( OrderPaySubscriptionSwitch::META_FLAG ), '非訂閱母單不標記' );
	}

	// ──────────────────────────────────────────────
	// 輔助方法
	// ──────────────────────────────────────────────

	/**
	 * 建立待付款母單與其訂閱
	 *
	 * @param string $subscription_payment_method 訂閱原本的付款方式（'' = 手動續訂）
	 *
	 * @return array{0: \WC_Order, 1: \WC_Subscription}
	 */
	private function create_parent_with_subscription( string $subscription_payment_method ): array {
		$order = wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$order->set_billing_email( 'issue173@example.com' );
		$order->set_total( 100 );
		$order->set_status( 'pending' );
		$order->save();

		$subscription = wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'customer_id'      => $this->customer_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => 'pending',
			]
		);
		$this->assertNotWPError( $subscription );

		if ( '' === $subscription_payment_method ) {
			$subscription->set_requires_manual_renewal( true );
		} else {
			$subscription->set_payment_method( $subscription_payment_method );
			$subscription->set_requires_manual_renewal( false );
		}
		$subscription->save();

		return [ $order, wcs_get_subscription( $subscription->get_id() ) ];
	}

	/**
	 * 模擬 WC pay_action：before_pay_action（標記）後把訂單付款方式設為選擇的閘道
	 *
	 * @param \WC_Order $order          訂單
	 * @param string    $payment_method 選擇的付款方式
	 *
	 * @return \WC_Order 重新讀取後的訂單
	 */
	private function submit_order_pay( \WC_Order $order, string $payment_method ): \WC_Order {
		$post_backup = $_POST;
		$_POST       = [
			'payment_method' => $payment_method,
			'sdk_token_tmp'  => 'SDK_TOKEN_ORDER_PAY',
		];
		try {
			do_action( 'woocommerce_before_pay_action', $order );
		} finally {
			$_POST = $post_backup;
		}

		$order = wc_get_order( $order->get_id() );
		$order->set_payment_method( $payment_method );
		$order->save();

		return $order;
	}

	/**
	 * PayUni 交易結果
	 *
	 * @param string $status      Status
	 * @param string $credit_hash CreditHash
	 *
	 * @return array<string, string>
	 */
	private function trade_result( string $status, string $credit_hash ): array {
		return [
			'Status'     => $status,
			'Message'    => 'SUCCESS' === $status ? '授權成功' : '授權失敗',
			'MerID'      => 'TEST_MERCHANT',
			'MerTradeNo' => 'OP173',
			'TradeNo'    => 'TRADE_OP173_' . $credit_hash,
			'TradeAmt'   => '100',
			'Card6No'    => '414763',
			'Card4No'    => '0001',
			'CreditHash' => $credit_hash,
			'CreditLife' => '1228',
		];
	}

	/**
	 * 含關鍵字的備註
	 *
	 * @param int    $order_id 訂單／訂閱 ID
	 * @param string $needle   關鍵字
	 *
	 * @return string[]
	 */
	private function notes_containing( int $order_id, string $needle ): array {
		$contents = array_map(
			static fn( $note ) => (string) $note->content,
			wc_get_order_notes( [ 'order_id' => $order_id ] )
		);

		return array_values( array_filter( $contents, static fn( string $c ) => str_contains( $c, $needle ) ) );
	}

	/**
	 * 最新一則含關鍵字的備註
	 *
	 * @param int    $order_id 訂單／訂閱 ID
	 * @param string $needle   關鍵字
	 *
	 * @return string 沒有時為空字串
	 */
	private function latest_note( int $order_id, string $needle ): string {
		return $this->notes_containing( $order_id, $needle )[0] ?? '';
	}
}
