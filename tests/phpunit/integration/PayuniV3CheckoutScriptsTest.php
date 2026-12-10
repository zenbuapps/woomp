<?php
/**
 * PayUni V3 結帳頁腳本載入整合測試（issue #152）
 *
 * 商家停用兩個 V3 閘道、只用 V1 時，結帳頁仍每次呼叫 /api/iframe/token_get，
 * 沒開通 UNi Embed 的商店會一直寫 TOKEN03003 錯誤日誌，還多一個同步 API 請求與 SDK／CSS。
 *
 * 修正：Bootstrap::enqueue_checkout_scripts() 先看兩個 V3 閘道是否有任一在付款設定中啟用（enabled），
 * 都沒有就提早 return。看的是 enabled 而不是「可用閘道」：換卡頁（購物車是空的）、order-pay
 * 可能把 V3 濾出可用閘道，但仍需要 SDK。
 *
 * 執行指令：
 * docker exec <woomp-tests-cli> sh -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit php vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --filter PayuniV3CheckoutScriptsTest'
 *
 * @package Woomp\Tests\Integration
 */

/**
 * V3 結帳頁腳本載入測試類別
 *
 * @covers \J7\Payuni\Bootstrap::enqueue_checkout_scripts
 * @group payuni
 * @group gateway
 */
final class PayuniV3CheckoutScriptsTest extends WP_UnitTestCase {

	private const CREDIT_V3 = 'payuni-credit-v3';
	private const SUB_V3    = 'payuni-credit-subscription-v3';
	private const V1_CREDIT = 'payuni-credit';

	private const SCRIPT_HANDLES = [ 'uni-payment-checkout', 'uni-payment' ];
	private const STYLE_HANDLE   = 'payuni-checkout-v3';

	/**
	 * 改過 enabled 的閘道原值：閘道 ID => 原 enabled
	 *
	 * @var array<string, string>
	 */
	private array $saved_enabled = [];

	/**
	 * 攔截到的 HTTP 請求網址
	 *
	 * @var string[]
	 */
	private array $request_urls = [];

	/**
	 * 進入情境前的狀態
	 *
	 * @var array{get: array, order_pay: mixed, flag: bool}
	 */
	private array $saved_context = [];

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wc_woomp_enabled_payuni_gateway', 'yes' );
		update_option( 'payuni_payment_testmode', 'yes' );
		update_option( 'payuni_payment_merchant_no_test', 'TEST_MERCHANT' );
		update_option( 'payuni_payment_hash_key_test', 'TEST_HASH_KEY_1234567890123456' );
		update_option( 'payuni_payment_hash_iv_test', 'TEST_HASH_IV_123456' );

		$this->saved_context = [
			'get'       => $_GET,
			'order_pay' => $GLOBALS['wp']->query_vars['order-pay'] ?? null,
			'flag'      => class_exists( 'WC_Subscriptions_Change_Payment_Gateway' )
				? (bool) \WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment
				: false,
		];

		// 起始狀態：三個閘道都停用，各案例自行啟用
		$this->set_gateways(
			[
				self::CREDIT_V3 => 'no',
				self::SUB_V3    => 'no',
				self::V1_CREDIT => 'no',
			]
		);

		$this->reset_assets();
		$this->request_urls = [];
		add_filter( 'pre_http_request', [ $this, 'block_http' ], 10, 3 );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'block_http' ], 10 );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		remove_all_filters( 'woomp_payuni_v3_enqueue_checkout_scripts' );

		$gateways = $this->registered_gateways();
		foreach ( $this->saved_enabled as $id => $enabled ) {
			if ( isset( $gateways[ $id ] ) ) {
				$gateways[ $id ]->enabled = $enabled;
			}
		}
		$this->saved_enabled = [];

		$_GET = $this->saved_context['get'];
		if ( null === $this->saved_context['order_pay'] ) {
			unset( $GLOBALS['wp']->query_vars['order-pay'] );
		} else {
			$GLOBALS['wp']->query_vars['order-pay'] = $this->saved_context['order_pay'];
		}
		if ( class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = $this->saved_context['flag'];
		}

		$this->reset_assets();

		parent::tearDown();
	}

	/**
	 * 兩個 V3 都停用（只用 V1）：不呼叫 token_get、不載入 SDK／CSS
	 *
	 * @group happy
	 */
	public function test_V3都停用時不呼叫token_get也不載入SDK(): void {
		$this->set_gateways( [ self::V1_CREDIT => 'yes' ] );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assertSame( [], $this->token_get_requests(), '不可呼叫 /api/iframe/token_get' );
		foreach ( self::SCRIPT_HANDLES as $handle ) {
			$this->assertFalse( wp_script_is( $handle, 'enqueued' ), "不可載入 {$handle}" );
		}
		$this->assertFalse( wp_style_is( self::STYLE_HANDLE, 'enqueued' ), '不可載入 V3 checkout.css' );
	}

	/**
	 * 只啟用一般信用卡 V3：照常載入並取 SDK token
	 *
	 * @group happy
	 */
	public function test_啟用信用卡V3時照常載入(): void {
		$this->set_gateways( [ self::CREDIT_V3 => 'yes' ] );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assert_loaded();
	}

	/**
	 * 只啟用 V3 定期定額、一般結帳（購物車沒有訂閱商品，V3 定期定額不在可用閘道）：仍載入
	 *
	 * 判斷看 enabled 而不是可用閘道，避免購物車內容影響 SDK 載入。
	 *
	 * @group edge
	 */
	public function test_只啟用V3定期定額時照常載入(): void {
		$this->set_gateways( [ self::SUB_V3 => 'yes' ] );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assert_loaded();
	}

	/**
	 * 換卡頁（order-pay + 換卡請求、購物車是空的）只啟用 V3 定期定額：照常載入且走 order-pay 前端流程
	 *
	 * @group happy
	 */
	public function test_換卡頁只啟用V3定期定額時照常載入(): void {
		if ( ! class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}

		$this->set_gateways( [ self::SUB_V3 => 'yes' ] );
		$GLOBALS['wp']->query_vars['order-pay']                                 = '123';
		$_GET['change_payment_method']                                          = '123';
		\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;
		$this->assertTrue( \J7\Payuni\Domains\Subscription\PaymentMethodChange::is_change_payment_page(), '前提：目前是換卡頁' );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assert_loaded();
		$data = (string) wp_scripts()->get_data( 'uni-payment-checkout', 'data' );
		$this->assertStringContainsString( '"PAGE_CONTEXT":"order-pay"', $data );
	}

	/**
	 * order-pay 補付含訂閱的待付款訂單（issue #173）：走 order-pay 前端流程、強制約定信用卡
	 *
	 * @group happy
	 */
	public function test_order_pay訂閱訂單走order_pay流程(): void {
		$this->set_gateways( [ self::SUB_V3 => 'yes' ] );
		$order = $this->create_order_with_product_type( 'subscription' );
		$this->enter_plain_order_pay( $order );
		$this->assertTrue( is_wc_endpoint_url( 'order-pay' ), '前提：order-pay endpoint' );
		$this->assertSame(
			$order->get_id(),
			\J7\Payuni\Domains\Subscription\SubscriptionBootstrap::get_order_pay_subscription_order()?->get_id(),
			'前提：order-pay 的訂單含訂閱'
		);

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assert_loaded();
		$data = (string) wp_scripts()->get_data( 'uni-payment-checkout', 'data' );
		$this->assertStringContainsString( '"PAGE_CONTEXT":"order-pay"', $data );
		$this->assertStringContainsString( '"USE_TOKEN_TYPE":"3"', $data, '訂閱續扣需要 CreditHash，必須強制約定信用卡' );
	}

	/**
	 * order-pay 付一般訂單：維持一般結帳參數（不改變既有行為）
	 *
	 * @group edge
	 */
	public function test_order_pay一般訂單維持checkout參數(): void {
		$this->set_gateways( [ self::CREDIT_V3 => 'yes', self::SUB_V3 => 'yes' ] );
		$order = $this->create_order_with_product_type( 'simple' );
		$this->enter_plain_order_pay( $order );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$data = (string) wp_scripts()->get_data( 'uni-payment-checkout', 'data' );
		$this->assertStringContainsString( '"PAGE_CONTEXT":"checkout"', $data );
		$this->assertStringContainsString( '"USE_TOKEN_TYPE":"2"', $data );
	}

	/**
	 * 進入 order-pay（非換卡）情境；tearDown 會還原 query var、$_GET 與換卡旗標
	 *
	 * @param \WC_Order $order 付款的訂單
	 *
	 * @return void
	 */
	private function enter_plain_order_pay( \WC_Order $order ): void {
		$GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
		unset( $_GET['change_payment_method'] );
		if ( class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
		}
	}

	/**
	 * 建立含指定商品類型品項的待付款訂單
	 *
	 * @param string $type 'simple' 或 'subscription'（以 product_type 分類設定，不依賴 WCS 的商品類別）
	 *
	 * @return \WC_Order
	 */
	private function create_order_with_product_type( string $type ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'issue-173-' . $type );
		$product->set_regular_price( '100' );
		$product->save();
		if ( 'simple' !== $type ) {
			wp_set_object_terms( $product->get_id(), $type, 'product_type' );
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product->get_id() );
			wp_cache_delete( 'woocommerce_product_type_' . $product->get_id(), 'products' );
		}
		$this->assertSame( $type, \WC_Product_Factory::get_product_type( $product->get_id() ), "前提：商品類型為 {$type}" );

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product_id( $product->get_id() );
		$item->set_name( 'issue-173' );
		$item->set_quantity( 1 );
		$item->set_total( '100' );
		$order->add_item( $item );
		$order->set_total( 100 );
		$order->set_status( 'pending' );
		$order->save();

		return $order;
	}

	/**
	 * 不是結帳頁：維持原本不載入
	 *
	 * @group edge
	 */
	public function test_非結帳頁不載入(): void {
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		$this->set_gateways( [ self::CREDIT_V3 => 'yes' ] );

		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();

		$this->assertSame( [], $this->token_get_requests() );
		$this->assertFalse( wp_script_is( 'uni-payment', 'enqueued' ) );
	}

	/**
	 * filter woomp_payuni_v3_enqueue_checkout_scripts 可強制載入或不載入
	 *
	 * @group edge
	 */
	public function test_filter可覆寫判斷(): void {
		add_filter( 'woomp_payuni_v3_enqueue_checkout_scripts', '__return_true' );
		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();
		$this->assert_loaded();

		$this->reset_assets();
		$this->request_urls = [];
		remove_all_filters( 'woomp_payuni_v3_enqueue_checkout_scripts' );
		$this->set_gateways( [ self::CREDIT_V3 => 'yes' ] );
		add_filter( 'woomp_payuni_v3_enqueue_checkout_scripts', '__return_false' );
		\J7\Payuni\Bootstrap::enqueue_checkout_scripts();
		$this->assertSame( [], $this->token_get_requests() );
		$this->assertFalse( wp_script_is( 'uni-payment', 'enqueued' ) );
	}

	// ──────────────────────────────────────────────
	// Helper
	// ──────────────────────────────────────────────

	/**
	 * 擋下所有外送 HTTP 並記錄網址
	 *
	 * @param mixed  $pre  預設回應
	 * @param array  $args 請求參數
	 * @param string $url  網址
	 *
	 * @return \WP_Error
	 */
	public function block_http( $pre, $args, $url ) {
		$this->request_urls[] = (string) $url;

		return new \WP_Error( 'blocked', '測試不打外部 API' );
	}

	/**
	 * token_get 請求
	 *
	 * @return string[]
	 */
	private function token_get_requests(): array {
		return array_values(
			array_filter(
				$this->request_urls,
				static fn( $url ) => false !== strpos( $url, 'iframe/token_get' )
			)
		);
	}

	/**
	 * 斷言 SDK、前端腳本、CSS 都有載入，且呼叫了一次 token_get
	 *
	 * @return void
	 */
	private function assert_loaded(): void {
		$this->assertCount( 1, $this->token_get_requests(), '要呼叫一次 token_get' );
		foreach ( self::SCRIPT_HANDLES as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'enqueued' ), "要載入 {$handle}" );
		}
		$this->assertTrue( wp_style_is( self::STYLE_HANDLE, 'enqueued' ) );
	}

	/**
	 * WC 已註冊的閘道（不重新 init）
	 *
	 * @return array<string, \WC_Payment_Gateway>
	 */
	private function registered_gateways(): array {
		$previous = error_reporting( E_ALL & ~E_DEPRECATED );
		$gateways = WC()->payment_gateways()->payment_gateways();
		error_reporting( $previous );

		return $gateways;
	}

	/**
	 * 設定閘道 enabled（直接改已註冊的實例，tearDown 還原）
	 *
	 * @param array<string, string> $states 閘道 ID => 'yes'／'no'
	 *
	 * @return void
	 */
	private function set_gateways( array $states ): void {
		$gateways = $this->registered_gateways();
		foreach ( $states as $id => $enabled ) {
			$this->assertArrayHasKey( $id, $gateways, "前提：{$id} 已註冊到 WC" );
			if ( ! array_key_exists( $id, $this->saved_enabled ) ) {
				$this->saved_enabled[ $id ] = (string) $gateways[ $id ]->enabled;
			}
			$gateways[ $id ]->enabled = $enabled;
		}
	}

	/**
	 * 移除 V3 腳本與樣式
	 *
	 * @return void
	 */
	private function reset_assets(): void {
		foreach ( self::SCRIPT_HANDLES as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		wp_dequeue_style( self::STYLE_HANDLE );
		wp_deregister_style( self::STYLE_HANDLE );
	}
}
