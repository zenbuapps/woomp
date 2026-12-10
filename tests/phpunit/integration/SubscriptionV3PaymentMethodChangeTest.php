<?php
/**
 * PayUni V3 定期定額「更換付款方式」付款 meta 整合測試（issue #147）
 *
 * 範圍（第一階段）：T-V1。WCS 後台／換卡流程依賴 `_payuni_token_id` 這個訂閱 meta：
 * - `woocommerce_subscription_payment_meta`：註冊 V3 的付款 meta 欄位，
 *   否則「同時更新所有訂閱」會因為沒有付款 meta 而失敗。
 * - `woocommerce_subscription_validate_payment_meta_payuni-credit-subscription-v3`：
 *   驗證寫入的 token 必須是該訂閱客戶自己的 V3 token。
 *
 * WooCommerce Subscriptions 未載入時，需要真正訂閱物件的案例會 markTestSkipped；
 * 「hook 有沒有註冊」的案例不需要 WCS，仍會執行。
 *
 * 範圍（第二階段，後端換卡流程，紅燈）：T-C1～T-C9、T-N1～T-N5、T-M1。
 * - 換卡請求（WCS order-pay 換付款方式）進 CreditSubscriptionV3::process_payment($subscription_id)
 *   一律交給 PaymentMethodChange::start()：只授權 5 元（UseTokenType=3）、絕不扣整期。
 * - WCS 預設在呼叫 process_payment 之前就改付款方式；V3 必須延後到綁卡成功才改。
 * - 3D 路徑靠背景通知（Bootstrap::handle_notify）完成：先以 MerTradeNo `{訂閱ID}-C{n}` 分流。
 * - 這些測試需要真正的 WooCommerce Subscriptions（WC_Subscription），PayUni 請求用 pre_http_request 攔截，
 *   以 EncryptUtils::decrypt 檢查送出內容，回應用真正的 AES-256-GCM 加密（不手刻假字串）。
 * - T-F*、T-W1 在別的測試檔。
 *
 * issue #149：T-Q*（換卡嘗試建立時排延遲對帳，3D 結果通知漏收時以 trade/query 查到 5 元授權就交給
 * AuthorizationRelease）、T-R8／T-R9（3D 導回的備註來源與「同時更新所有訂閱」）。
 *
 * 執行指令：
 * docker exec <woomp-tests-cli> sh -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit php vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --filter SubscriptionV3PaymentMethodChange'
 *
 * @package Woomp\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/WcsFixture.php';

/**
 * 中止 wp_die()／wp_send_json() 用的例外，把控制權交回測試。
 */
final class PaymentMethodChangeHalt extends \RuntimeException {}

/**
 * V3 定期定額付款 meta 與換卡流程測試類別
 *
 * @group subscription
 * @group payuni
 */
final class SubscriptionV3PaymentMethodChangeTest extends WP_UnitTestCase {

	private const GATEWAY_ID = 'payuni-credit-subscription-v3';
	private const V1_GATEWAY_ID = 'payuni-credit-subscription';
	private const VALIDATE_HOOK = 'woocommerce_subscription_validate_payment_meta_payuni-credit-subscription-v3';
	private const META_FILTER   = 'woocommerce_subscription_payment_meta';
	private const SDK_TOKEN     = 'SDK_TOKEN_T147';
	private const THREE_D_URL   = 'https://sandbox-api.payuni.com.tw/api/credit_3d/T147ABC';
	private const CANCEL_HOOK   = 'payuni_cancel_zero_authorization';
	private const CHANGE_CLASS  = \J7\Payuni\Domains\Subscription\PaymentMethodChange::class;
	private const RECONCILER    = \J7\Payuni\Domains\Subscription\PaymentMethodChangeReconciler::class;
	private const RECONCILE_HOOK = 'woomp_payuni_change_payment_reconcile';

	/**
	 * 測試用客戶 ID
	 *
	 * @var int
	 */
	private int $customer_id;

	/**
	 * 攔截到的 PayUni 請求（含解密後參數）
	 *
	 * @var array<int, array{url: string, args: array, params: array}>
	 */
	private array $requests = [];

	/**
	 * 產生 PayUni 回應內層 payload 的 callable：fn( array $params, string $url ): array|WP_Error
	 *
	 * @var callable
	 */
	private $payuni_handler;

	/**
	 * Woomp_Payment_Callback_Guard::reject() 記下的 [原因, context JSON]
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $rejections = [];

	/**
	 * woomp_payuni_log 的 error 訊息
	 *
	 * @var string[]
	 */
	private array $error_logs = [];

	/**
	 * 測試前的換卡旗標
	 *
	 * @var bool
	 */
	private bool $saved_change_flag = false;

	/**
	 * 是否動過 HPOS 設定（tearDown 還原）
	 *
	 * @var bool
	 */
	private bool $hpos_toggled = false;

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
		update_option( 'payuni_3d_auth', 'no' );
		$this->reset_setting_dto();

		if ( null === WC()->session ) {
			WC()->session = new \WC_Session_Handler();
			WC()->session->init();
		}
		wc_clear_notices();

		$this->customer_id       = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$this->requests          = [];
		$this->rejections        = [];
		$this->error_logs        = [];
		$this->saved_change_flag = class_exists( 'WC_Subscriptions_Change_Payment_Gateway' )
			? (bool) \WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment
			: false;
		$this->payuni_handler    = fn( array $p ) => $this->three_d_payload( $p );

		add_filter( 'pre_http_request', [ $this, 'intercept_http' ], 10, 3 );
		add_action( 'woomp_payment_callback_rejected', [ $this, 'record_rejection' ], 10, 3 );
		add_action( 'woomp_payuni_log', [ $this, 'record_log' ], 10, 3 );
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_action( 'woomp_payment_callback_rejected', [ $this, 'record_rejection' ], 10 );
		remove_action( 'woomp_payuni_log', [ $this, 'record_log' ], 10 );

		if ( class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = $this->saved_change_flag;
		}
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		wp_set_current_user( 0 );
		wc_clear_notices();

		foreach ( \WC_Payment_Tokens::get_customer_tokens( $this->customer_id ) as $token ) {
			\WC_Payment_Tokens::delete( $token->get_id() );
		}

		if ( $this->hpos_toggled ) {
			$this->set_hpos( false );
			$this->hpos_toggled = false;
		}

		update_option( 'payuni_payment_testmode', 'yes' );
		update_option( 'payuni_3d_auth', 'no' );
		$this->reset_setting_dto();

		parent::tearDown();
	}

	// ──────────────────────────────────────────────
	// 不需要 WCS：hook 註冊
	// ──────────────────────────────────────────────

	/**
	 * T-V1：付款 meta 的驗證 hook 與欄位 filter 必須由 PaymentMethodChange 註冊
	 *
	 * @group smoke
	 */
	public function test_T_V1_付款meta相關hook已註冊(): void {
		if ( ! class_exists( \J7\Payuni\Domains\Subscription\PaymentMethodChange::class ) ) {
			$this->fail( '尚未實作: J7\Payuni\Domains\Subscription\PaymentMethodChange（付款 meta hooks 的註冊處）' );
		}

		$this->assertNotFalse(
			has_action( self::VALIDATE_HOOK ),
			'應註冊 ' . self::VALIDATE_HOOK . ' 驗證 token 歸屬'
		);
		$this->assertNotFalse(
			has_filter( self::META_FILTER ),
			'應註冊 ' . self::META_FILTER . '，讓 WCS 知道 V3 需要 _payuni_token_id'
		);
	}

	// ──────────────────────────────────────────────
	// 需要 WCS：付款 meta 驗證與欄位
	// ──────────────────────────────────────────────

	/**
	 * T-V1：付款 meta 的 token 是別人的 → 丟例外
	 *
	 * @group security
	 */
	public function test_T_V1_驗證別人的token丟例外(): void {
		$subscription = $this->create_subscription_or_skip();
		$other        = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$foreign      = $this->create_token( $other, 'foreign_hash', self::GATEWAY_ID );

		$this->expectException( \Exception::class );
		do_action( self::VALIDATE_HOOK, $this->meta_with_token( (string) $foreign->get_id() ), $subscription );
	}

	/**
	 * T-V1：付款 meta 的 token 是 V1 token → 丟例外
	 *
	 * @group edge
	 */
	public function test_T_V1_驗證v1_token丟例外(): void {
		$subscription = $this->create_subscription_or_skip();
		$v1_token     = $this->create_token( $this->customer_id, 'v1_hash', 'payuni-credit-subscription' );

		$this->expectException( \Exception::class );
		do_action( self::VALIDATE_HOOK, $this->meta_with_token( (string) $v1_token->get_id() ), $subscription );
	}

	/**
	 * T-V1：付款 meta 的 token 是客戶自己的 V3 token → 通過
	 *
	 * @group happy
	 */
	public function test_T_V1_驗證自己的v3_token通過(): void {
		$subscription = $this->create_subscription_or_skip();
		$own          = $this->create_token( $this->customer_id, 'own_hash', self::GATEWAY_ID );

		if ( false === has_action( self::VALIDATE_HOOK ) ) {
			$this->fail( '尚未實作: ' . self::VALIDATE_HOOK );
		}

		do_action( self::VALIDATE_HOOK, $this->meta_with_token( (string) $own->get_id() ), $subscription );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * T-V1：空值通過（保留後台手動改成 V3、續扣走 fallback 的做法）
	 *
	 * @group edge
	 */
	public function test_T_V1_驗證空值通過(): void {
		$subscription = $this->create_subscription_or_skip();

		if ( false === has_action( self::VALIDATE_HOOK ) ) {
			$this->fail( '尚未實作: ' . self::VALIDATE_HOOK );
		}

		do_action( self::VALIDATE_HOOK, $this->meta_with_token( '' ), $subscription );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * T-V1：woocommerce_subscription_payment_meta 對 V3 回傳 post_meta._payuni_token_id
	 *
	 * @group happy
	 */
	public function test_T_V1_付款meta欄位包含payuni_token_id(): void {
		$subscription = $this->create_subscription_or_skip();
		$token        = $this->create_token( $this->customer_id, 'bound_hash', self::GATEWAY_ID );
		$subscription->update_meta_data( '_payuni_token_id', (string) $token->get_id() );
		$subscription->save();

		$meta = apply_filters( self::META_FILTER, [], $subscription );

		$this->assertArrayHasKey( self::GATEWAY_ID, $meta, '應為 V3 閘道註冊付款 meta' );
		$this->assertArrayHasKey( '_payuni_token_id', $meta[ self::GATEWAY_ID ]['post_meta'] ?? [], '付款 meta 應含 post_meta._payuni_token_id' );
		$this->assertSame(
			(string) $token->get_id(),
			(string) $meta[ self::GATEWAY_ID ]['post_meta']['_payuni_token_id']['value'],
			'欄位值應為訂閱目前綁定的 token ID'
		);
	}

	// ──────────────────────────────────────────────
	// 第二階段：換卡（同步路徑）T-C*
	// ──────────────────────────────────────────────

	/**
	 * T-C1 補充：is_change_request() 依 WCS 旗標或 $_GET['change_payment_method'] 判斷
	 *
	 * @group smoke
	 */
	public function test_T_C1_is_change_request偵測換卡請求(): void {
		$this->require_change_api();
		$this->require_wcs();

		\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
		unset( $_GET['change_payment_method'] );
		$this->assertFalse( \J7\Payuni\Domains\Subscription\PaymentMethodChange::is_change_request(), '沒有旗標也沒有 GET 參數不是換卡' );

		\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;
		$this->assertTrue( \J7\Payuni\Domains\Subscription\PaymentMethodChange::is_change_request(), 'WCS 旗標為 true 是換卡' );

		\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
		$_GET['change_payment_method'] = '123';
		$this->assertTrue( \J7\Payuni\Domains\Subscription\PaymentMethodChange::is_change_request(), '帶 change_payment_method 是換卡' );
	}

	/**
	 * T-C1：換卡不扣整期。訂閱 total 9,450，送出的只能是 5 元、強制約定、MerTradeNo 為 {ID}-C{n}
	 *
	 * @group happy
	 */
	public function test_T_C1_換卡不扣整期_只授權5元且強制約定(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p );

		$this->submit_change( $subscription );

		$trades = $this->trade_requests();
		$this->assertCount( 1, $trades, '換卡只能送一筆 merchant_trade' );
		$params = $trades[0]['params'];
		$this->assertSame( 5, (int) ( $params['TradeAmt'] ?? 0 ), '換卡只授權 5 元，不可扣訂閱每期金額 9450' );
		$this->assertSame( 3, (int) ( $params['UseTokenType'] ?? 0 ), '換卡必須 UseTokenType=3（強制約定），才拿得到 CreditHash' );
		$this->assertSame( self::SDK_TOKEN, $params['Token'] ?? '', '要帶前端 SDK Token' );
		$this->assertMatchesRegularExpression(
			'/^' . $subscription->get_id() . '-C\d+$/',
			(string) ( $params['MerTradeNo'] ?? '' ),
			'MerTradeNo 格式 {訂閱ID}-C{n}'
		);
	}

	/**
	 * T-C2：客戶有舊 V1 預設 token，仍必須呼叫 PayUni 重新綁卡，不可直接拿 V1 token 當成功
	 *
	 * @group edge
	 */
	public function test_T_C2_有舊v1預設token仍會重新綁卡(): void {
		$v1_token = $this->create_token( $this->customer_id, 'OLD_V1_HASH', self::V1_GATEWAY_ID );
		$v1_token->set_default( true );
		$v1_token->save();
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p, 'NEW_CREDIT_HASH' );

		$this->submit_change( $subscription );

		$this->assertCount( 1, $this->trade_requests(), '有舊 token 也必須打 API 重新綁卡' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertNotSame( (string) $v1_token->get_id(), (string) $fresh->get_meta( '_payuni_token_id' ), '不可綁到舊 V1 token' );
		$new = $this->find_token_by_hash( 'NEW_CREDIT_HASH', self::GATEWAY_ID );
		$this->assertNotNull( $new, '應建立新的 V3 token' );
		$this->assertSame( (string) $new->get_id(), (string) $fresh->get_meta( '_payuni_token_id' ) );
	}

	/**
	 * T-C3：同步成功 → 付款方式 V3、綁新 token、設為預設、排程取消 5 元、訂閱仍 active
	 *
	 * @group happy
	 */
	public function test_T_C3_同步成功後訂閱改為v3並綁新token(): void {
		$this->assert_sync_success_binds_v3();
	}

	/**
	 * T-C3（HPOS 關閉）
	 *
	 * @group hpos
	 */
	public function test_T_C3_同步成功_HPOS關閉(): void {
		$this->set_hpos( false );
		$this->assertFalse( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), '前提：HPOS 關閉' );
		$this->assert_sync_success_binds_v3();
	}

	/**
	 * T-C3（HPOS 開啟）
	 *
	 * @group hpos
	 */
	public function test_T_C3_同步成功_HPOS開啟(): void {
		$this->set_hpos( true );
		$this->assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), '前提：HPOS 開啟' );
		$this->assert_sync_success_binds_v3();
	}

	/**
	 * T-C4：同步成功時，訂閱有 pending 續訂單 → 續訂單仍 pending（不可被 5 元標成已付款）
	 *
	 * @group edge
	 */
	public function test_T_C4_同步成功時pending續訂單維持pending(): void {
		$subscription         = $this->create_v1_subscription();
		$renewal              = \Woomp_Test_Wcs_Fixture::create_renewal_order( $subscription, $this->customer_id, 'pending' );
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p );

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'success', $result['result'] ?? '', '前提：換卡成功' );
		$fresh = wc_get_order( $renewal->get_id() );
		$this->assertSame( 'pending', $fresh->get_status(), '續訂單必須維持 pending' );
		$this->assertFalse( $fresh->is_paid() );
	}

	/**
	 * T-C5：3D 路徑 → 回傳 PayUni URL、付款方式仍 V1、有 pending、本次請求放行 payuni 網域
	 *
	 * @group happy
	 */
	public function test_T_C5_3d路徑導向payuni且付款方式不變(): void {
		update_option( 'payuni_3d_auth', 'yes' );
		$this->reset_setting_dto();
		$subscription = $this->create_v1_subscription();

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'success', $result['result'] ?? '' );
		$this->assertSame( self::THREE_D_URL, $result['redirect'] ?? '', '要導向 PayUni 的 3D 網址' );

		$params = $this->trade_requests()[0]['params'];
		$this->assertSame( 1, (int) ( $params['API3D'] ?? 0 ), '3D 開啟時要帶 API3D=1' );
		$this->assertSame( $this->return_url_for( $subscription ), $params['ReturnURL'] ?? '', 'ReturnURL 指向換卡導回端點（不需登入），由端點再導向訂閱檢視頁' );

		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '3D 完成前付款方式不可改' );
		$pending = $fresh->get_meta( '_payuni_change_pending' );
		$this->assertNotEmpty( $pending, '要留下 pending 供 webhook 對應' );
		$mer = (string) $params['MerTradeNo'];
		$this->assertStringContainsString( $mer, (string) wp_json_encode( $pending ), 'pending 要記本次 MerTradeNo' );
		$this->assertStringContainsString( $mer, (string) wp_json_encode( $fresh->get_meta( '_payuni_change_attempts' ) ), 'attempts 要記本次 MerTradeNo' );

		$this->assertSame( self::THREE_D_URL, wp_validate_redirect( self::THREE_D_URL, 'https://fallback.invalid/' ), 'payuni 網域要被 wp_safe_redirect 放行' );
		$this->assertSame( 'https://fallback.invalid/', wp_validate_redirect( 'https://evil.example.com/x', 'https://fallback.invalid/' ), '其他外部網域不可放行' );
	}

	/**
	 * T-C5：V3 閘道 supports 延後換卡，WCS 才會顯示「同時更新所有訂閱」
	 *
	 * @group smoke
	 */
	public function test_T_C5_閘道支援延後換付款方式(): void {
		$gateway = $this->get_v3_gateway();
		$this->assertTrue( $gateway->supports( 'subscription_payment_method_delayed_change' ) );
	}

	/**
	 * T-C5：WCS 的 update_payment_via_pay_shortcode filter 對 V3 回 false（延後更新），其他閘道不受影響
	 *
	 * @group edge
	 */
	public function test_T_C5_filter對v3回false延後更新(): void {
		$this->require_change_api();
		$subscription = $this->create_v1_subscription();

		$this->assertFalse(
			apply_filters( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', true, self::GATEWAY_ID, $subscription ),
			'V3 必須延後更新，否則 3D 失敗時訂閱會停在 V3 卻沒有 token'
		);
		$this->assertTrue(
			apply_filters( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', true, 'bacs', $subscription ),
			'其他閘道維持 WCS 預設'
		);
	}

	/**
	 * T-C6：沒有 sdk_token → failure + notice，沒有發出 HTTP
	 *
	 * @group error
	 */
	public function test_T_C6_沒有sdk_token失敗且不發請求(): void {
		$subscription = $this->create_v1_subscription();

		$result = $this->submit_change( $subscription, '' );

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertGreaterThan( 0, wc_notice_count( 'error' ), '要提示客戶重新輸入卡片' );
		$this->assertCount( 0, $this->trade_requests(), '沒有 SDK token 不可呼叫 PayUni' );
		$this->assertSame( self::V1_GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );
	}

	/**
	 * T-C6：PayUni HTTP 逾時 → failure + notice，付款方式不變，attempt 標 failed
	 *
	 * @group error
	 */
	public function test_T_C6_http錯誤失敗且付款方式不變(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn() => new \WP_Error( 'http_request_failed', 'cURL error 28: timeout' );

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertGreaterThan( 0, wc_notice_count( 'error' ) );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method() );
		$this->assertStringContainsString( 'failed', (string) wp_json_encode( $fresh->get_meta( '_payuni_change_attempts' ) ), 'attempt 要標記 failed' );
	}

	/**
	 * T-C6：PayUni 回拒絕（無 TradeNo 也無 URL）→ failure，notice 含狀態碼
	 *
	 * @group error
	 */
	public function test_T_C6_授權被拒顯示狀態碼(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->decline_payload( $p );

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$messages = wp_json_encode( wc_get_notices( 'error' ), JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'CREDIT04001', (string) $messages, 'notice 要含狀態碼' );
	}

	/**
	 * T-C7：授權成功但沒有 CreditHash（PROD）→ 付款方式不變、有「綁卡未完成」備註、沒有 token
	 *
	 * @group error
	 */
	public function test_T_C7_無credit_hash時不改付款方式(): void {
		update_option( 'payuni_payment_testmode', 'no' );
		update_option( 'payuni_payment_merchant_no', 'PROD_MERCHANT' );
		update_option( 'payuni_payment_hash_key', 'PROD_HASH_KEY_1234567890123456' );
		update_option( 'payuni_payment_hash_iv', 'PROD_HASH_IV_1234567' );
		$this->reset_setting_dto();
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p, '' );

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'failure', $result['result'] ?? '', '沒有 CreditHash 不算綁卡成功' );
		$this->assertGreaterThan( 0, wc_notice_count( 'error' ), '同步路徑要顯示 notice' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '付款方式不可改' );
		$this->assertCount( 0, \WC_Payment_Tokens::get_customer_tokens( $this->customer_id ), '不可存假 token' );
		$this->assertStringContainsString( '綁卡未完成', implode( "\n", $this->note_contents( $fresh ) ), '要有「綁卡未完成」備註' );
	}

	/**
	 * T-C8：連續送出（含失敗那次）每次 MerTradeNo 都不同，同編號重送 PayUni 會回 IFTRADE01006
	 *
	 * @group edge
	 */
	public function test_T_C8_連續送出MerTradeNo各不相同(): void {
		$subscription         = $this->create_v1_subscription();
		$call                 = 0;
		$this->payuni_handler = function ( array $p ) use ( &$call ) {
			++$call;
			return 2 === $call ? $this->decline_payload( $p ) : $this->three_d_payload( $p );
		};

		$this->submit_change( $subscription );
		$this->submit_change( $subscription );
		$this->submit_change( $subscription );

		$numbers = array_map( static fn( $r ) => (string) ( $r['params']['MerTradeNo'] ?? '' ), $this->trade_requests() );
		$this->assertCount( 3, $numbers );
		$this->assertCount( 3, array_unique( $numbers ), '每次嘗試（含失敗）都要用新的 MerTradeNo：' . implode( ',', $numbers ) );
		foreach ( $numbers as $number ) {
			$this->assertMatchesRegularExpression( '/^' . $subscription->get_id() . '-C\d+$/', $number );
		}
	}

	/**
	 * T-C9：訪客或 customer_id 0 → failure，不發請求
	 *
	 * @group security
	 */
	public function test_T_C9_訪客或customer_id為0時失敗(): void {
		$subscription = $this->create_v1_subscription();
		$subscription->set_customer_id( 0 );
		$subscription->save();

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertCount( 0, $this->trade_requests(), '沒有客戶不可綁卡' );
		$this->assertSame( self::V1_GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );
	}

	// ──────────────────────────────────────────────
	// 第二階段：換卡背景通知 T-N*
	// ──────────────────────────────────────────────

	/**
	 * T-N1：3D 之後 webhook 回 SUCCESS → 完成綁定；有 _delayed_update_payment_method_all 時同客戶另一筆 active 訂閱也被切換
	 *
	 * @group happy
	 */
	public function test_T_N1_webhook成功完成綁定並更新全部訂閱(): void {
		$this->assert_notify_updates_all_subscriptions();
	}

	/**
	 * T-N1（HPOS 關閉）
	 *
	 * @group hpos
	 */
	public function test_T_N1_webhook成功_HPOS關閉(): void {
		$this->set_hpos( false );
		$this->assertFalse( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), '前提：HPOS 關閉' );
		$this->assert_notify_updates_all_subscriptions();
	}

	/**
	 * T-N1（HPOS 開啟）
	 *
	 * @group hpos
	 */
	public function test_T_N1_webhook成功_HPOS開啟(): void {
		$this->set_hpos( true );
		$this->assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), '前提：HPOS 開啟' );
		$this->assert_notify_updates_all_subscriptions();
	}

	/**
	 * T-N2：webhook 回失敗 → 付款方式不變、pending 清掉、attempt failed、訂閱有備註
	 *
	 * @group error
	 */
	public function test_T_N2_webhook失敗不改付款方式並清pending(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$notes_before = count( $this->note_contents( wcs_get_subscription( $subscription->get_id() ) ) );

		$this->deliver_notify(
			$mer,
			[
				'Status'     => 'CREDIT04001',
				'Message'    => '授權失敗',
				'CreditHash' => '',
			]
		);

		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '失敗不可改付款方式' );
		$this->assertEmpty( $fresh->get_meta( '_payuni_change_pending' ), 'pending 要清掉' );
		$this->assertStringContainsString( 'failed', (string) wp_json_encode( $fresh->get_meta( '_payuni_change_attempts' ) ), 'attempt 要標 failed' );
		$this->assertCount( 0, \WC_Payment_Tokens::get_customer_tokens( $this->customer_id ), '失敗不可建 token' );
		$this->assertGreaterThan( $notes_before, count( $this->note_contents( $fresh ) ), '訂閱要留下失敗備註' );
	}

	/**
	 * T-N3：偽造 — MerTradeNo 不在 attempts → 拒絕且沒有任何變更
	 *
	 * @group security
	 */
	public function test_T_N3_偽造_MerTradeNo不在attempts(): void {
		$this->assert_forgery_rejected( static fn( string $real ) => preg_replace( '/-C\d+$/', '-C99', $real ), [], [] );
	}

	/**
	 * T-N3：偽造 — TradeAmt 不是 5 → 拒絕且沒有任何變更
	 *
	 * @group security
	 */
	public function test_T_N3_偽造_金額不是5(): void {
		$this->assert_forgery_rejected( static fn( string $real ) => $real, [ 'TradeAmt' => '9450' ], [] );
	}

	/**
	 * T-N3：偽造 — 內層 MerID 不符 → 拒絕且沒有任何變更
	 *
	 * @group security
	 */
	public function test_T_N3_偽造_MerID不符(): void {
		$this->assert_forgery_rejected( static fn( string $real ) => $real, [ 'MerID' => 'EVIL_MERCHANT' ], [] );
	}

	/**
	 * T-N3：偽造 — {訂單ID}-C1 指到一般訂單（不是訂閱）→ 拒絕，訂單不被碰
	 *
	 * @group security
	 */
	public function test_T_N3_偽造_指到非訂閱訂單(): void {
		$order = wc_create_order();
		$order->set_customer_id( $this->customer_id );
		$order->set_payment_method( self::GATEWAY_ID );
		$order->set_total( 5 );
		$order->set_status( 'pending' );
		$order->save();

		$this->assert_forgery_rejected( static fn( string $real ) => $order->get_id() . '-C1', [], [] );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $fresh->get_status(), '一般訂單不可被換卡通知改狀態' );
		$this->assertFalse( $fresh->is_paid() );
	}

	/**
	 * T-N4：webhook 收到訂閱物件時絕不呼叫 payment_complete，pending 的續訂單維持 pending
	 *
	 * @group security
	 */
	public function test_T_N4_webhook不會把續訂單標成已付款(): void {
		$subscription = $this->create_v1_subscription();
		$renewal      = \Woomp_Test_Wcs_Fixture::create_renewal_order( $subscription, $this->customer_id, 'pending' );
		$mer          = $this->start_3d_attempt( $subscription );

		$completions = 0;
		$counter     = static function () use ( &$completions ) {
			++$completions;
		};
		add_action( 'woocommerce_payment_complete', $counter );
		add_action( 'woocommerce_subscription_payment_complete', $counter );

		$response = $this->deliver_notify( $mer );

		$this->assertTrue( (bool) ( $response['success'] ?? false ), '前提：換卡通知處理成功' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::GATEWAY_ID, $fresh->get_payment_method(), '前提：換卡流程確實跑完' );
		$this->assertSame( 0, $completions, '訂閱物件絕不可呼叫 payment_complete' );
		$this->assertSame( 'active', $fresh->get_status(), '訂閱維持 active' );
		$renewal_fresh = wc_get_order( $renewal->get_id() );
		$this->assertSame( 'pending', $renewal_fresh->get_status(), '續訂單必須維持 pending' );
		$this->assertFalse( $renewal_fresh->is_paid() );
	}

	/**
	 * T-N5：舊 attempt 回 SUCCESS → 只排程取消 5 元，不覆蓋最新一次的綁定
	 *
	 * @group edge
	 */
	public function test_T_N5_舊attempt成功只取消5元不綁定(): void {
		$subscription = $this->create_v1_subscription();
		$old          = $this->start_3d_attempt( $subscription );
		$new          = $this->start_3d_attempt( $subscription );
		$this->assertNotSame( $old, $new, '前提：兩次嘗試編號不同' );

		$response = $this->deliver_notify(
			$old,
			[
				'TradeNo'    => 'TN_OLD_ATTEMPT',
				'CreditHash' => 'OLD_HASH',
			]
		);

		$this->assertTrue( (bool) ( $response['success'] ?? false ), '舊 attempt 的合法成功通知要回 success 讓 PayUni 停止重送' );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_OLD_ATTEMPT' ), '舊 attempt 的 5 元仍要排程取消' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '不可被舊 attempt 綁定' );
		$this->assertNull( $this->find_token_by_hash( 'OLD_HASH', self::GATEWAY_ID ), '不可存舊 attempt 的 token' );
		$this->assertStringContainsString( $new, (string) wp_json_encode( $fresh->get_meta( '_payuni_change_pending' ) ), '最新一次的 pending 要保留' );
	}

	/**
	 * T-N5：重複通知 → 只有一張 token、只排一次取消
	 *
	 * @group edge
	 */
	public function test_T_N5_重複通知只有一張token且只排一次取消(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$inner        = [
			'TradeNo'    => 'TN_DUP_NOTIFY',
			'CreditHash' => 'DUP_HASH',
		];

		$first  = $this->deliver_notify( $mer, $inner );
		$second = $this->deliver_notify( $mer, $inner );

		$this->assertTrue( (bool) ( $first['success'] ?? false ) );
		$this->assertTrue( (bool) ( $second['success'] ?? false ), '重複通知回 success' );
		$this->assertCount( 1, \WC_Payment_Tokens::get_customer_tokens( $this->customer_id, self::GATEWAY_ID ), '只能有一張 token' );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_DUP_NOTIFY' ), '取消只排一次' );
		$this->assertSame( self::GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );
	}

	// ──────────────────────────────────────────────
	// 第二階段：續訂單複製 meta T-M1
	// ──────────────────────────────────────────────

	/**
	 * T-M1：建立續訂單時，換卡暫存 meta 不可被複製，_payuni_token_id 要保留
	 *
	 * @group edge
	 */
	public function test_T_M1_續訂單不含換卡暫存meta但保留token_id(): void {
		$subscription = $this->create_v1_subscription();
		$token        = $this->create_token( $this->customer_id, 'M1_HASH', self::GATEWAY_ID );
		$subscription->update_meta_data( '_payuni_token_id', (string) $token->get_id() );
		$subscription->update_meta_data( '_payuni_change_seq', '3' );
		$subscription->update_meta_data( '_payuni_change_attempts', [ $subscription->get_id() . '-C1' => 'failed' ] );
		$subscription->update_meta_data( '_payuni_change_pending', [ 'mer_trade_no' => $subscription->get_id() . '-C3' ] );
		$subscription->update_meta_data( '_payuni_mer_trade_no', 'OLD_MER_TRADE_NO' );
		$subscription->save();

		$renewal = wcs_create_renewal_order( wcs_get_subscription( $subscription->get_id() ) );
		$this->assertNotWPError( $renewal );
		$renewal = wc_get_order( $renewal->get_id() );

		$leaked = [];
		foreach ( $renewal->get_meta_data() as $meta ) {
			$key = $meta->key;
			if ( 0 === strpos( $key, '_payuni_change_' ) || '_payuni_mer_trade_no' === $key ) {
				$leaked[] = $key;
			}
		}
		$this->assertSame( [], array_values( array_unique( $leaked ) ), '續訂單不可帶到換卡暫存 meta' );
		$this->assertSame( (string) $token->get_id(), (string) $renewal->get_meta( '_payuni_token_id' ), '_payuni_token_id 要保留（續扣取卡用）' );
	}

	// ──────────────────────────────────────────────
	// 後續修正：3D 導回（ReturnURL）T-R*
	// ──────────────────────────────────────────────

	/**
	 * T-R1：3D 設定關閉時仍要送 ReturnURL（PayUni 商店可能強制 3D，沒帶就停在 PayUni 結果頁），且不送 API3D
	 *
	 * @group error
	 */
	public function test_T_R1_3d設定關閉時仍送ReturnURL且不送API3D(): void {
		$subscription = $this->create_v1_subscription();

		$this->submit_change( $subscription );

		$params = $this->trade_requests()[0]['params'];
		$this->assertArrayNotHasKey( 'API3D', $params, '3D 設定關閉時不可強制 3D' );
		$this->assertSame( $this->return_url_for( $subscription ), $params['ReturnURL'] ?? '', '一律要送 ReturnURL' );
	}

	/**
	 * T-R2：ReturnURL 指向不需登入、可收 POST 的 wc-api 端點（不是 my-account），且端點已註冊
	 *
	 * @group security
	 */
	public function test_T_R2_ReturnURL指向不需登入的wc_api端點(): void {
		update_option( 'payuni_3d_auth', 'yes' );
		$this->reset_setting_dto();
		$subscription = $this->create_v1_subscription();

		$this->submit_change( $subscription );

		$url = (string) ( $this->trade_requests()[0]['params']['ReturnURL'] ?? '' );
		$this->assertStringContainsString( 'payuni_change_payment_return', $url );
		$this->assertStringNotContainsString( 'view-subscription', $url, '跨站 POST 不帶 Lax cookie，不可直接回 my-account' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( (string) $subscription->get_id(), (string) ( $query['subscription_id'] ?? '' ) );
		$this->assertNotFalse( has_action( 'woocommerce_api_payuni_change_payment_return' ), '導回端點要註冊' );
	}

	/**
	 * T-R3：導回端點沒有 POST 內容 → 303 導向訂閱檢視頁，不改任何資料
	 *
	 * @group happy
	 */
	public function test_T_R3_導回端點303導向訂閱檢視頁且不改資料(): void {
		$subscription = $this->create_v1_subscription();
		$this->start_3d_attempt( $subscription );
		$before = wcs_get_subscription( $subscription->get_id() );

		[ $location, $status ] = $this->call_return( (string) $subscription->get_id(), [] );

		$this->assertSame( 303, $status, 'POST 導回要用 303，瀏覽器改用 GET 頂層導覽才會帶 Lax cookie' );
		$this->assertStringStartsWith( $subscription->get_view_order_url(), $location );
		$this->assertStringContainsString( 'payuni_change=', $location, '帶旗標讓檢視頁顯示換卡結果' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method() );
		$this->assertEquals( $before->get_meta( '_payuni_change_pending' ), $fresh->get_meta( '_payuni_change_pending' ) );
		$this->assertEquals( $before->get_meta( '_payuni_change_attempts' ), $fresh->get_meta( '_payuni_change_attempts' ) );
	}

	/**
	 * T-R4：導回端點收到簽章錯誤的 POST → 不改任何資料，仍導回
	 *
	 * @group security
	 */
	public function test_T_R4_導回端點偽造POST不改資料(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$before       = wcs_get_subscription( $subscription->get_id() );
		$post         = $this->signed_post( $mer, [ 'CreditHash' => 'FORGED_HASH' ] );
		$post['HashInfo'] = str_repeat( 'A', 64 );

		[ $location ] = $this->call_return( (string) $subscription->get_id(), $post );

		$this->assertStringStartsWith( $subscription->get_view_order_url(), $location );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '未驗證的 POST 不可改付款方式' );
		$this->assertNull( $this->find_token_by_hash( 'FORGED_HASH', self::GATEWAY_ID ) );
		$this->assertEquals( $before->get_meta( '_payuni_change_attempts' ), $fresh->get_meta( '_payuni_change_attempts' ) );
	}

	/**
	 * T-R5：導回端點收到合法簽章的成功結果 → 與背景通知相同的驗證後完成綁定（webhook 漏收也能完成）
	 *
	 * @group happy
	 */
	public function test_T_R5_導回端點合法結果完成綁定(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->call_return( (string) $subscription->get_id(), $this->signed_post( $mer, [ 'CreditHash' => 'RETURN_HASH' ] ) );

		$fresh = wcs_get_subscription( $subscription->get_id() );
		$token = $this->find_token_by_hash( 'RETURN_HASH', self::GATEWAY_ID );
		$this->assertNotNull( $token );
		$this->assertSame( self::GATEWAY_ID, $fresh->get_payment_method() );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ), '要排程釋放 5 元' );

		// 之後背景通知到達 → 冪等
		$response = $this->deliver_notify( $mer, [ 'CreditHash' => 'RETURN_HASH' ] );
		$this->assertTrue( (bool) ( $response['success'] ?? false ) );
		$this->assertCount( 1, \WC_Payment_Tokens::get_customer_tokens( $this->customer_id, self::GATEWAY_ID ) );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ) );
	}

	/**
	 * T-R5：導回內容的金額不是 5（與背景通知同一套驗證）→ 不綁定
	 *
	 * @group security
	 */
	public function test_T_R5_導回端點金額不符不綁定(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->call_return( (string) $subscription->get_id(), $this->signed_post( $mer, [ 'TradeAmt' => '9450', 'CreditHash' => 'AMT_HASH' ] ) );

		$this->assertSame( self::V1_GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );
		$this->assertNull( $this->find_token_by_hash( 'AMT_HASH', self::GATEWAY_ID ) );
	}

	/**
	 * T-R6：POST 的 MerTradeNo 屬於別的訂閱 → 不處理
	 *
	 * @group security
	 */
	public function test_T_R6_導回內容屬於別的訂閱時不處理(): void {
		$subscription_a = $this->create_v1_subscription();
		$subscription_b = $this->create_v1_subscription();
		$mer_b          = $this->start_3d_attempt( $subscription_b );

		[ $location ] = $this->call_return( (string) $subscription_a->get_id(), $this->signed_post( $mer_b, [ 'CreditHash' => 'B_HASH' ] ) );

		$this->assertStringStartsWith( $subscription_a->get_view_order_url(), $location, '導向目標由網址上的訂閱決定' );
		$this->assertSame( self::V1_GATEWAY_ID, wcs_get_subscription( $subscription_b->get_id() )->get_payment_method(), '不屬於此訂閱的結果不處理' );
		$this->assertNull( $this->find_token_by_hash( 'B_HASH', self::GATEWAY_ID ) );
	}

	/**
	 * T-R7：訂閱不存在、或夾帶外部網址 → 導到「我的帳號」，不接受任意 URL（open redirect）
	 *
	 * @group security
	 */
	public function test_T_R7_導回目標不接受任意網址(): void {
		$_GET['redirect_to'] = 'https://evil.example.com/';
		$_GET['return']      = 'https://evil.example.com/';

		[ $location ] = $this->call_return( '999999999', [] );

		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $location );
	}

	// ──────────────────────────────────────────────
	// 後續修正：3D 結果提示 T-S*
	// ──────────────────────────────────────────────

	/**
	 * T-S1：3D 等待中，WCS 接著加的「付款方式已變更」要被擋下（只擋這一則）
	 *
	 * @group error
	 */
	public function test_T_S1_3d等待中不顯示付款方式已變更(): void {
		update_option( 'payuni_3d_auth', 'yes' );
		$this->reset_setting_dto();
		$subscription = $this->create_v1_subscription();
		$this->start_3d_attempt( $subscription );

		// WCS change_payment_method_via_pay_shortcode() 在 process_payment 回 success 後的行為
		wc_add_notice( __( 'Payment method updated.', 'woocommerce-subscriptions' ) );

		$this->assertSame( 0, wc_notice_count( 'success' ), '3D 尚未完成不可說已變更' );

		wc_add_notice( '之後的其他成功訊息' );
		$this->assertSame( 1, wc_notice_count( 'success' ), '只擋 WCS 那一則，不可影響之後的訊息' );
	}

	/**
	 * T-S2：同步授權成功時 WCS 的「付款方式已變更」照常顯示
	 *
	 * @group happy
	 */
	public function test_T_S2_同步成功仍顯示付款方式已變更(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p );
		$this->submit_change( $subscription );

		wc_add_notice( __( 'Payment method updated.', 'woocommerce-subscriptions' ) );

		$this->assertSame( 1, wc_notice_count( 'success' ) );
	}

	/**
	 * T-S3：導回後依結果提示：處理中 → notice；失敗 → error；完成 → success
	 *
	 * @group happy
	 */
	public function test_T_S3_導回後依結果提示(): void {
		$this->require_status_notice_api();

		// 處理中
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		wc_clear_notices();
		\J7\Payuni\Domains\Subscription\PaymentMethodChange::add_status_notice( wcs_get_subscription( $subscription->get_id() ), true );
		$this->assertSame( 1, wc_notice_count( 'notice' ), '處理中要提示' );
		$this->assertSame( 0, wc_notice_count( 'success' ) );

		// 失敗
		$this->deliver_notify( $mer, [ 'Status' => 'CREDIT04001', 'Message' => '3D 驗證失敗', 'CreditHash' => '' ] );
		wc_clear_notices();
		\J7\Payuni\Domains\Subscription\PaymentMethodChange::add_status_notice( wcs_get_subscription( $subscription->get_id() ), true );
		$this->assertSame( 1, wc_notice_count( 'error' ), '失敗要提示' );
		$this->assertSame( 0, wc_notice_count( 'success' ), '失敗不可說已變更' );
		$errors = wc_get_notices( 'error' );
		$this->assertStringContainsString( '未變更', (string) ( $errors[0]['notice'] ?? '' ) );

		// 完成
		$other = $this->create_v1_subscription();
		$mer2  = $this->start_3d_attempt( $other );
		$this->deliver_notify( $mer2, [ 'CreditHash' => 'S3_HASH' ] );
		wc_clear_notices();
		\J7\Payuni\Domains\Subscription\PaymentMethodChange::add_status_notice( wcs_get_subscription( $other->get_id() ), true );
		$this->assertSame( 1, wc_notice_count( 'success' ), '完成要提示' );

		// 不是剛導回（一般瀏覽）→ 不重複提示完成／失敗
		wc_clear_notices();
		\J7\Payuni\Domains\Subscription\PaymentMethodChange::add_status_notice( wcs_get_subscription( $other->get_id() ), false );
		$this->assertSame( 0, wc_notice_count( 'success' ) + wc_notice_count( 'error' ) );
	}

	// ──────────────────────────────────────────────
	// issue #149：換卡 5 元授權對帳 T-Q*
	// ──────────────────────────────────────────────

	/**
	 * T-Q1：每次換卡嘗試送出前就排一次延遲對帳（預設 30 分鐘，參數為訂閱 ID、MerTradeNo、第 1 次）
	 *
	 * @group happy
	 */
	public function test_T_Q1_換卡嘗試建立時排延遲對帳(): void {
		$subscription = $this->create_v1_subscription();
		$before       = time();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->assertSame( 1, $this->count_reconcile_actions( $subscription->get_id(), $mer, 1 ), '要排一次對帳' );
		$next = as_next_scheduled_action( self::RECONCILE_HOOK, [ $subscription->get_id(), $mer, 1 ] );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( $before + 1800, $next, '預設延遲 30 分鐘' );
	}

	/**
	 * T-Q1：延遲秒數可用 filter 調整
	 *
	 * @group happy
	 */
	public function test_T_Q1_延遲可由filter調整(): void {
		add_filter( 'woomp_payuni_change_payment_reconcile_delay', static fn() => 600 );
		$subscription = $this->create_v1_subscription();
		$before       = time();
		$mer          = $this->start_3d_attempt( $subscription );
		remove_all_filters( 'woomp_payuni_change_payment_reconcile_delay' );

		$next = as_next_scheduled_action( self::RECONCILE_HOOK, [ $subscription->get_id(), $mer, 1 ] );
		$this->assertIsInt( $next );
		$this->assertLessThan( $before + 1800, $next );
		$this->assertGreaterThanOrEqual( $before + 600, $next );
	}

	/**
	 * T-Q1：對帳 callback 已註冊
	 *
	 * @group smoke
	 */
	public function test_T_Q1_對帳hook已註冊(): void {
		$this->assertNotFalse( has_action( self::RECONCILE_HOOK, [ self::RECONCILER, 'reconcile' ] ) );
	}

	/**
	 * T-Q2：同步授權成功時已排過 5 元釋放 → 對帳不呼叫 PayUni
	 *
	 * @group happy
	 */
	public function test_T_Q2_已排過釋放時對帳不查詢(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p );
		$this->submit_change( $subscription );
		$mer = $this->last_mer_trade_no();

		$this->requests = [];
		$outcome        = $this->run_reconcile( $subscription->get_id(), $mer, 1 );

		$this->assertSame( 'skipped', $outcome );
		$this->assertCount( 0, $this->requests, '已排過釋放就不需要查詢' );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ), '釋放排程維持一筆' );
	}

	/**
	 * T-Q3：3D 結果通知漏收、顧客也沒回來 → 對帳以 MerTradeNo 查到 5 元授權成功，交給 AuthorizationRelease
	 *
	 * 不綁卡、不改付款方式、不清 pending（背景通知之後才到時仍要能完成綁定）。
	 *
	 * @group happy
	 */
	public function test_T_Q3_通知漏收時查到授權就排程釋放(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->requests       = [];
		$this->payuni_handler = fn( array $p, string $url ) => $this->query_payload( $p, [ 'TradeStatus' => '1' ] );
		$outcome              = $this->run_reconcile( $subscription->get_id(), $mer, 1 );

		$this->assertSame( 'released', $outcome );
		$queries = $this->requests_to( 'trade/query' );
		$this->assertCount( 1, $queries );
		$this->assertSame( $mer, $queries[0]['params']['MerTradeNo'] ?? '', '以 MerTradeNo 查詢' );
		$this->assertArrayNotHasKey( 'TradeNo', $queries[0]['params'], '3D 漏收時沒有 TradeNo 可查' );

		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ), '要交給 AuthorizationRelease 釋放 5 元' );
		$this->assertSame( 0, $this->count_reconcile_actions( $subscription->get_id(), $mer, 2 ), '已有結果不再重查' );

		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '查詢結果沒有 CreditHash，付款方式不變' );
		$this->assertSame( $mer, (string) ( $fresh->get_meta( '_payuni_change_pending' )['mer_trade_no'] ?? '' ), 'pending 不動，晚到的通知仍可完成綁定' );

		$notes = implode( "\n", $this->note_contents( $fresh ) );
		$this->assertStringContainsString( '換卡對帳', $notes );
		$this->assertStringContainsString( 'TN_' . $mer, $notes );
	}

	/**
	 * T-Q4：對帳排過釋放後背景通知才到 → 仍完成綁定，5 元只取消一次（AuthorizationRelease 冪等）
	 *
	 * @group happy
	 */
	public function test_T_Q4_對帳後通知才到仍綁定且只取消一次(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->payuni_handler = fn( array $p, string $url ) => $this->query_payload( $p, [ 'TradeStatus' => '1' ] );
		$this->assertSame( 'released', $this->run_reconcile( $subscription->get_id(), $mer, 1 ) );

		$response = $this->deliver_notify( $mer, [ 'CreditHash' => 'Q4_HASH' ] );
		$this->assertTrue( (bool) ( $response['success'] ?? false ) );
		$this->assertNotNull( $this->find_token_by_hash( 'Q4_HASH', self::GATEWAY_ID ), '晚到的通知仍要綁定' );
		$this->assertSame( self::GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );

		// 執行所有等待中的釋放排程
		$this->requests       = [];
		$this->payuni_handler = function ( array $p, string $url ) {
			if ( false !== strpos( $url, 'trade/cancel' ) ) {
				return [
					'Status'  => 'SUCCESS',
					'Message' => '取消授權成功',
					'MerID'   => $this->merchant_id(),
					'TradeNo' => (string) ( $p['TradeNo'] ?? '' ),
				];
			}
			return $this->query_payload( $p, [ 'CloseStatus' => '9' ] );
		};
		$pending = $this->count_cancel_actions( 'TN_' . $mer );
		$this->assertGreaterThanOrEqual( 1, $pending );
		for ( $i = 0; $i < $pending; $i++ ) {
			do_action( self::CANCEL_HOOK, 'TN_' . $mer );
		}

		$this->assertCount( 1, $this->requests_to( 'trade/cancel' ), '同一筆 5 元只能取消一次' );
	}

	/**
	 * T-Q5：PayUni 查無此次換卡的交易（QUERY03001）→ 不釋放、不重查
	 *
	 * @group error
	 */
	public function test_T_Q5_查無交易時不釋放也不重查(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->payuni_handler = fn( array $p ) => [
			'__outer_status' => 'QUERY03001',
			'Status'         => 'QUERY03001',
			'Message'        => '查無符合訂單資料',
			'MerID'          => $this->merchant_id(),
		];

		$this->assertSame( 'none', $this->run_reconcile( $subscription->get_id(), $mer, 1 ) );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_' . $mer ) );
		$this->assertSame( 0, $this->count_reconcile_actions( $subscription->get_id(), $mer, 2 ) );
	}

	/**
	 * T-Q5：授權失敗／取消／逾期 → 授權沒有成立，不釋放、不重查
	 *
	 * @dataProvider provide_failed_trade_status
	 * @group error
	 *
	 * @param string $trade_status TradeStatus
	 */
	public function test_T_Q5_授權未成立時不釋放( string $trade_status ): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->payuni_handler = fn( array $p ) => $this->query_payload( $p, [ 'TradeStatus' => $trade_status ] );

		$this->assertSame( 'none', $this->run_reconcile( $subscription->get_id(), $mer, 1 ) );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_' . $mer ) );
		$this->assertSame( 0, $this->count_reconcile_actions( $subscription->get_id(), $mer, 2 ) );
	}

	/**
	 * 授權沒有成立的 TradeStatus
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_failed_trade_status(): array {
		return [
			'付款失敗' => [ '2' ],
			'付款取消' => [ '3' ],
			'交易逾期' => [ '4' ],
		];
	}

	/**
	 * T-Q6：交易待確認（TradeStatus=8）或資料處理中（DataSource=B）→ 重查；最後一次仍未確定轉人工
	 *
	 * @dataProvider provide_uncertain_row
	 * @group error
	 *
	 * @param array $row 查詢結果欄位
	 */
	public function test_T_Q6_待確認時重查最後轉人工( array $row ): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$id           = $subscription->get_id();

		$this->payuni_handler = fn( array $p ) => $this->query_payload( $p, $row );

		$this->assertSame( 'retry', $this->run_reconcile( $id, $mer, 1 ) );
		$this->assertSame( 1, $this->count_reconcile_actions( $id, $mer, 2 ), '要排第 2 次查詢' );
		$this->assertSame( 'retry', $this->run_reconcile( $id, $mer, 2 ) );
		$this->assertSame( 1, $this->count_reconcile_actions( $id, $mer, 3 ), '要排第 3 次查詢' );

		$this->error_logs = [];
		$this->assertSame( 'manual', $this->run_reconcile( $id, $mer, 3 ) );
		$this->assertSame( 0, $this->count_reconcile_actions( $id, $mer, 4 ), '次數用完不再排程' );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_' . $mer ), '未確定不可釋放' );
		$this->assertNotEmpty( $this->error_logs, '轉人工要寫 error log' );

		$notes = implode( "\n", $this->note_contents( wcs_get_subscription( $id ) ) );
		$this->assertStringContainsString( 'PayUni 後台', $notes, '要請商家到 PayUni 後台確認' );
	}

	/**
	 * 尚未確定的查詢結果
	 *
	 * @return array<string, array{0: array}>
	 */
	public function provide_uncertain_row(): array {
		return [
			'訂單待確認'   => [ [ 'TradeStatus' => '8' ] ],
			'資料處理中 B' => [
				[
					'TradeStatus' => '1',
					'DataSource'  => 'B',
				],
			],
		];
	}

	/**
	 * T-Q6：3D 沒完成（TradeStatus=0／9）→ 重查，最後仍未付款視為授權未成立，不轉人工
	 *
	 * @group error
	 */
	public function test_T_Q6_未付款到最後視為未授權(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$id           = $subscription->get_id();

		$this->payuni_handler = fn( array $p ) => $this->query_payload( $p, [ 'TradeStatus' => '0' ] );

		$this->assertSame( 'retry', $this->run_reconcile( $id, $mer, 1 ) );
		$this->error_logs = [];
		$this->assertSame( 'none', $this->run_reconcile( $id, $mer, 3 ) );
		$this->assertSame( [], $this->error_logs, '3D 沒完成是常態，不寫 error' );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_' . $mer ) );
	}

	/**
	 * T-Q7：查詢連線失敗 → 重查；最後一次仍失敗轉人工
	 *
	 * @group error
	 */
	public function test_T_Q7_查詢失敗時重查最後轉人工(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );
		$id           = $subscription->get_id();

		$this->payuni_handler = static fn() => new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		$this->assertSame( 'retry', $this->run_reconcile( $id, $mer, 1 ) );
		$this->assertSame( 1, $this->count_reconcile_actions( $id, $mer, 2 ) );
		$this->assertSame( 'manual', $this->run_reconcile( $id, $mer, 3 ) );
		$this->assertSame( 0, $this->count_reconcile_actions( $id, $mer, 4 ) );
	}

	/**
	 * T-Q8：查到成功但金額不是 5 元 → 不釋放、寫 error
	 *
	 * @group security
	 */
	public function test_T_Q8_金額不是5元不釋放(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->payuni_handler = fn( array $p ) => $this->query_payload(
			$p,
			[
				'TradeStatus' => '1',
				'TradeAmt'    => '9450',
			]
		);

		$this->error_logs = [];
		$this->assertSame( 'manual', $this->run_reconcile( $subscription->get_id(), $mer, 1 ) );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_' . $mer ) );
		$this->assertNotEmpty( $this->error_logs );
	}

	/**
	 * T-Q9：參數不正確（MerTradeNo 不屬於該訂閱、格式不對）→ 不查詢
	 *
	 * @group security
	 */
	public function test_T_Q9_參數不正確時不查詢(): void {
		$subscription = $this->create_v1_subscription();
		$mer          = $this->start_3d_attempt( $subscription );

		$this->requests = [];
		$this->assertSame( 'invalid', $this->run_reconcile( $subscription->get_id() + 1, $mer, 1 ) );
		$this->assertSame( 'invalid', $this->run_reconcile( $subscription->get_id(), 'ORDER-123', 1 ) );
		$this->assertSame( 'invalid', $this->run_reconcile( 0, $mer, 1 ) );
		$this->assertCount( 0, $this->requests );
	}

	/**
	 * T-Q10：同步請求逾時（PayUni 端其實已授權）→ 換卡失敗，但對帳仍會查到並釋放 5 元
	 *
	 * @group error
	 */
	public function test_T_Q10_同步請求逾時仍由對帳釋放(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = static fn() => new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$result               = $this->submit_change( $subscription );
		$this->assertSame( 'failure', $result['result'] ?? '' );
		$mer = $this->last_mer_trade_no();
		$this->assertSame( 1, $this->count_reconcile_actions( $subscription->get_id(), $mer, 1 ), '請求失敗也要排對帳' );

		$this->payuni_handler = fn( array $p ) => $this->query_payload( $p, [ 'TradeStatus' => '1' ] );
		$this->assertSame( 'released', $this->run_reconcile( $subscription->get_id(), $mer, 1 ) );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ) );
		$this->assertSame( self::V1_GATEWAY_ID, wcs_get_subscription( $subscription->get_id() )->get_payment_method() );
	}

	// ──────────────────────────────────────────────
	// issue #149：3D 導回的備註來源 T-R8、同時更新所有訂閱 T-R9
	// ──────────────────────────────────────────────

	/**
	 * T-R8：3D 導回完成／失敗的備註標示「3D 導回」，背景通知仍標示「背景通知」
	 *
	 * @group happy
	 */
	public function test_T_R8_導回的備註來源標示3D導回(): void {
		$returned = $this->create_v1_subscription();
		$mer      = $this->start_3d_attempt( $returned );
		$this->call_return( (string) $returned->get_id(), $this->signed_post( $mer, [ 'CreditHash' => 'R8_HASH' ] ) );

		$notes = implode( "\n", $this->note_contents( wcs_get_subscription( $returned->get_id() ) ) );
		$this->assertStringContainsString( '換卡完成（3D 導回）', $notes );
		$this->assertStringNotContainsString( '背景通知', $notes );

		$failed = $this->create_v1_subscription();
		$mer2   = $this->start_3d_attempt( $failed );
		$this->call_return(
			(string) $failed->get_id(),
			$this->signed_post(
				$mer2,
				[
					'Status'     => 'CREDIT04001',
					'Message'    => '3D 驗證失敗',
					'CreditHash' => '',
				]
			)
		);
		$notes = implode( "\n", $this->note_contents( wcs_get_subscription( $failed->get_id() ) ) );
		$this->assertStringContainsString( '換卡失敗（3D 導回）', $notes );

		$notified = $this->create_v1_subscription();
		$mer3     = $this->start_3d_attempt( $notified );
		$this->deliver_notify( $mer3, [ 'CreditHash' => 'R8_NOTIFY_HASH' ] );
		$notes = implode( "\n", $this->note_contents( wcs_get_subscription( $notified->get_id() ) ) );
		$this->assertStringContainsString( '換卡完成（背景通知）', $notes );
	}

	/**
	 * T-R9：3D 導回完成時，客戶勾「同時更新所有訂閱」也要補做（與背景通知相同）
	 *
	 * @group happy
	 */
	public function test_T_R9_導回完成也更新全部訂閱(): void {
		$subscription_a = $this->create_v1_subscription();
		$subscription_b = $this->create_v1_subscription();
		$mer            = $this->start_3d_attempt( $subscription_a );

		$a = wcs_get_subscription( $subscription_a->get_id() );
		$a->update_meta_data( '_delayed_update_payment_method_all', self::GATEWAY_ID );
		$a->save();

		$this->call_return( (string) $subscription_a->get_id(), $this->signed_post( $mer, [ 'CreditHash' => 'R9_HASH' ] ) );

		$token = $this->find_token_by_hash( 'R9_HASH', self::GATEWAY_ID );
		$this->assertNotNull( $token );
		$b = wcs_get_subscription( $subscription_b->get_id() );
		$this->assertSame( self::GATEWAY_ID, $b->get_payment_method(), '同客戶另一筆 active 訂閱也要切到 V3' );
		$this->assertSame( (string) $token->get_id(), (string) $b->get_meta( '_payuni_token_id' ) );
	}

	// ──────────────────────────────────────────────
	// Helper：換卡情境
	// ──────────────────────────────────────────────

	/**
	 * 攔截所有外送 HTTP；PayUni 請求解密後交給 $this->payuni_handler 產生加密回應
	 *
	 * @param mixed  $pre  預設回應
	 * @param array  $args 請求參數
	 * @param string $url  網址
	 *
	 * @return mixed
	 */
	public function intercept_http( $pre, $args, $url ) {
		$params = [];
		$enc    = is_array( $args['body'] ?? null ) ? ( $args['body']['EncryptInfo'] ?? '' ) : '';
		if ( is_string( $enc ) && '' !== $enc ) {
			$params = \J7\Payuni\Shared\Utils\EncryptUtils::decrypt( $enc );
		}

		$this->requests[] = [
			'url'    => (string) $url,
			'args'   => $args,
			'params' => $params,
		];

		if ( [] === $params ) {
			return [
				'headers'  => [],
				'body'     => '{}',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		}

		$payload = ( $this->payuni_handler )( $params, (string) $url );
		if ( $payload instanceof \WP_Error ) {
			return $payload;
		}

		return $this->encrypted_response( $payload );
	}

	/**
	 * 把內層 payload 包成 PayUni 回應（真正的 AES-256-GCM + HashInfo）
	 *
	 * @param array $payload 內層欄位
	 *
	 * @return array wp_remote_post 回應
	 */
	private function encrypted_response( array $payload ): array {
		// `__outer_status` 模擬 PayUni 外層錯誤碼（例如 QUERY03001），內層照常加密
		$outer_status = (string) ( $payload['__outer_status'] ?? 'SUCCESS' );
		unset( $payload['__outer_status'] );
		$encrypt_info = \J7\Payuni\Shared\Utils\EncryptUtils::encrypt( $payload );

		return [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'Status'      => $outer_status,
					'MerID'       => $this->merchant_id(),
					'Version'     => '1.0',
					'EncryptInfo' => $encrypt_info,
					'HashInfo'    => \J7\Payuni\Shared\Utils\EncryptUtils::hash_info( $encrypt_info ),
				]
			),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * 目前設定的商店代號
	 *
	 * @return string
	 */
	private function merchant_id(): string {
		return \J7\Payuni\Contracts\DTOs\SettingDTO::instance()->merchant_id;
	}

	/**
	 * PayUni 要求建立 3D 驗證的回應（沒有 TradeNo、只有 URL）
	 *
	 * @param array $params 請求參數
	 *
	 * @return array
	 */
	private function three_d_payload( array $params ): array {
		return [
			'Status'     => 'SUCCESS',
			'Message'    => '建立幕後3D成功',
			'MerID'      => $this->merchant_id(),
			'MerTradeNo' => (string) ( $params['MerTradeNo'] ?? '' ),
			'URL'        => self::THREE_D_URL,
		];
	}

	/**
	 * PayUni 授權成功的回應（無 3D）
	 *
	 * @param array  $params      請求參數
	 * @param string $credit_hash CreditHash；空字串表示不回傳
	 *
	 * @return array
	 */
	private function success_payload( array $params, string $credit_hash = 'NEW_CREDIT_HASH' ): array {
		$mer     = (string) ( $params['MerTradeNo'] ?? '' );
		$payload = [
			'Status'     => 'SUCCESS',
			'Message'    => '授權成功',
			'MerID'      => $this->merchant_id(),
			'MerTradeNo' => $mer,
			'TradeNo'    => 'TN_' . $mer,
			'TradeAmt'   => '5',
			'Card6No'    => '411111',
			'Card4No'    => '4242',
			'CreditLife' => '1230',
		];
		if ( '' !== $credit_hash ) {
			$payload['CreditHash'] = $credit_hash;
		}

		return $payload;
	}

	/**
	 * PayUni 拒絕授權的回應（沒有 TradeNo 也沒有 URL）
	 *
	 * @param array $params 請求參數
	 *
	 * @return array
	 */
	private function decline_payload( array $params ): array {
		return [
			'Status'     => 'CREDIT04001',
			'Message'    => '授權失敗',
			'MerID'      => $this->merchant_id(),
			'MerTradeNo' => (string) ( $params['MerTradeNo'] ?? '' ),
		];
	}

	/**
	 * 攔截到的 merchant_trade 請求
	 *
	 * @return array<int, array{url: string, args: array, params: array}>
	 */
	private function trade_requests(): array {
		return array_values(
			array_filter(
				$this->requests,
				static fn( $r ) => false !== strpos( $r['url'], 'merchant_trade' )
			)
		);
	}

	/**
	 * 記錄被 Woomp_Payment_Callback_Guard::reject() 拒絕的原因
	 *
	 * @param string $provider 金流代號
	 * @param string $reason   原因
	 * @param array  $context  context
	 *
	 * @return void
	 */
	public function record_rejection( $provider, $reason, $context = [] ): void {
		$this->rejections[] = [ (string) $reason, $provider . ' ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE ) ];
	}

	/**
	 * 記錄 woomp_payuni_log 的 error
	 *
	 * @param string $level   等級
	 * @param string $message 訊息
	 * @param mixed  $context context
	 *
	 * @return void
	 */
	public function record_log( $level, $message, $context = [] ): void {
		if ( 'error' === $level ) {
			$this->error_logs[] = (string) $message;
		}
	}

	/**
	 * 是否有「來自換卡分支」的拒絕紀錄（rejection／error log 含 payment_method_change 或「換卡」）
	 *
	 * 現行 handle_notify 對 `{ID}-C{n}` 只會丟「找不到訂單或 MerTradeNo 不符」，不算換卡分支。
	 *
	 * @return bool
	 */
	private function rejected_by_change_branch(): bool {
		$haystacks = $this->error_logs;
		foreach ( $this->rejections as $rejection ) {
			$haystacks[] = $rejection[0] . ' ' . $rejection[1];
		}
		foreach ( $haystacks as $text ) {
			if ( false !== strpos( $text, 'payment_method_change' ) || false !== strpos( $text, '換卡' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 重置 SettingDTO 單例（改 option 後必須重讀）
	 *
	 * @return void
	 */
	private function reset_setting_dto(): void {
		$ref  = new \ReflectionClass( \J7\Payuni\Contracts\DTOs\SettingDTO::class );
		$prop = $ref->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * 換卡 API 尚未實作就 fail，避免誤走舊的扣款路徑
	 *
	 * @return void
	 */
	private function require_change_api(): void {
		if ( ! class_exists( self::CHANGE_CLASS ) ) {
			$this->fail( '尚未實作: ' . self::CHANGE_CLASS );
		}
		foreach ( [ 'is_change_request', 'start', 'complete', 'fail', 'match_notify', 'handle_notify' ] as $method ) {
			if ( ! method_exists( self::CHANGE_CLASS, $method ) ) {
				$this->fail( '尚未實作: ' . self::CHANGE_CLASS . '::' . $method . '()' );
			}
		}
	}

	/**
	 * WCS 未載入就跳過
	 *
	 * @return void
	 */
	private function require_wcs(): void {
		if ( ! class_exists( 'WC_Subscription' ) || ! function_exists( 'wcs_create_subscription' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}
	}

	/**
	 * 建立付款方式為 V1 的 active 訂閱（total 9450、有下次扣款日）
	 *
	 * @return \WC_Subscription
	 */
	private function create_v1_subscription(): \WC_Subscription {
		$this->require_wcs();

		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->customer_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => 'active',
			]
		);
		$this->assertNotWPError( $subscription );
		$subscription->set_payment_method( self::V1_GATEWAY_ID );
		$subscription->set_total( 9450 );
		$subscription->set_billing_email( 'test@example.com' );
		$subscription->save();
		$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ) ] );

		return wcs_get_subscription( $subscription->get_id() );
	}

	/**
	 * 取得 V3 定期定額閘道（走 WC 的閘道註冊，而非 new）
	 *
	 * @return \WC_Payment_Gateway
	 */
	private function get_v3_gateway() {
		$previous = error_reporting( E_ALL & ~E_DEPRECATED );
		$gateways = WC()->payment_gateways()->payment_gateways();
		error_reporting( $previous );

		if ( ! isset( $gateways[ self::GATEWAY_ID ] ) ) {
			$this->fail( 'V3 定期定額閘道沒有註冊到 WC' );
		}

		return $gateways[ self::GATEWAY_ID ];
	}

	/**
	 * 模擬 WCS 換卡頁的 POST（nonce 已由 WCS 驗過，這裡不重做）
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $sdk_token    前端 SDK token；空字串表示沒送
	 *
	 * @return void
	 */
	private function prepare_change_request( \WC_Subscription $subscription, string $sdk_token ): void {
		wp_set_current_user( (int) $subscription->get_customer_id() );
		\WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;

		$_GET['change_payment_method']     = (string) $subscription->get_id();
		$_GET['key']                       = $subscription->get_order_key();
		$_POST['payment_method']           = self::GATEWAY_ID;
		$_POST['woocommerce_change_payment'] = (string) $subscription->get_id();
		if ( '' !== $sdk_token ) {
			$_POST['sdk_token_tmp'] = $sdk_token;
		} else {
			unset( $_POST['sdk_token_tmp'] );
		}
		$_REQUEST = array_merge( $_GET, $_POST );
	}

	/**
	 * 走真實入口 CreditSubscriptionV3::process_payment( 訂閱ID )
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $sdk_token    SDK token
	 *
	 * @return array process_payment 回傳
	 */
	private function submit_change( \WC_Subscription $subscription, string $sdk_token = self::SDK_TOKEN ): array {
		$this->require_change_api();
		$this->prepare_change_request( $subscription, $sdk_token );

		$previous = error_reporting( E_ALL & ~E_DEPRECATED );
		try {
			return (array) $this->get_v3_gateway()->process_payment( $subscription->get_id() );
		} finally {
			error_reporting( $previous );
		}
	}

	/**
	 * 啟動一次 3D 換卡嘗試，回傳這次的 MerTradeNo
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 *
	 * @return string
	 */
	private function start_3d_attempt( \WC_Subscription $subscription ): string {
		$this->payuni_handler = fn( array $p ) => $this->three_d_payload( $p );
		$result               = $this->submit_change( $subscription );
		$this->assertSame( 'success', $result['result'] ?? '', '前提：3D 換卡啟動成功' );

		$trades = $this->trade_requests();
		$last   = end( $trades );

		return (string) ( $last['params']['MerTradeNo'] ?? '' );
	}

	/**
	 * 組加密的背景通知送進 Bootstrap::handle_notify()，回傳 JSON 回應
	 *
	 * @param string $mer_trade_no MerTradeNo
	 * @param array  $inner        覆蓋內層欄位
	 * @param array  $outer        覆蓋外層欄位
	 *
	 * @return array{success?: bool}
	 */
	private function deliver_notify( string $mer_trade_no, array $inner = [], array $outer = [] ): array {
		$payload      = array_merge(
			[
				'Status'      => 'SUCCESS',
				'Message'     => '授權成功',
				'MerID'       => $this->merchant_id(),
				'MerTradeNo'  => $mer_trade_no,
				'Gateway'     => '1',
				'TradeNo'     => 'TN_' . $mer_trade_no,
				'TradeAmt'    => '5',
				'TradeStatus' => '1',
				'PaymentType' => '1',
				'Card6No'     => '411111',
				'Card4No'     => '4242',
				'CreditHash'  => 'NOTIFY_HASH',
				'CreditLife'  => '1230',
				'AuthType'    => '1',
			],
			$inner
		);
		$encrypt_info = \J7\Payuni\Shared\Utils\EncryptUtils::encrypt( $payload );
		$_POST        = array_merge(
			[
				'Status'      => 'SUCCESS',
				'MerID'       => $this->merchant_id(),
				'Version'     => '1.0',
				'EncryptInfo' => $encrypt_info,
				'HashInfo'    => \J7\Payuni\Shared\Utils\EncryptUtils::hash_info( $encrypt_info ),
			],
			$outer
		);
		$_REQUEST     = $_POST;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new PaymentMethodChangeHalt( 'wp_die' );
				};
			}
		);

		ob_start();
		try {
			\J7\Payuni\Bootstrap::handle_notify();
		} catch ( PaymentMethodChangeHalt $halt ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// 預期中止。
		} finally {
			$output = (string) ob_get_clean();
		}

		$decoded = json_decode( $output, true );

		return is_array( $decoded ) ? $decoded : [ 'raw' => $output ];
	}

	/**
	 * 預期的換卡導回網址（wc-api 端點 + subscription_id）
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 *
	 * @return string
	 */
	private function return_url_for( \WC_Subscription $subscription ): string {
		return add_query_arg( 'subscription_id', $subscription->get_id(), WC()->api_request_url( 'payuni_change_payment_return' ) );
	}

	/**
	 * 組 PayUni 前景導回的 POST（真正的 AES-256-GCM + HashInfo）
	 *
	 * @param string $mer_trade_no MerTradeNo
	 * @param array  $inner        覆蓋內層欄位
	 *
	 * @return array
	 */
	private function signed_post( string $mer_trade_no, array $inner = [] ): array {
		$payload      = array_merge(
			[
				'Status'      => 'SUCCESS',
				'Message'     => '授權成功',
				'MerID'       => $this->merchant_id(),
				'MerTradeNo'  => $mer_trade_no,
				'TradeNo'     => 'TN_' . $mer_trade_no,
				'TradeAmt'    => '5',
				'TradeStatus' => '1',
				'Card6No'     => '411111',
				'Card4No'     => '4242',
				'CreditHash'  => 'RETURN_HASH',
				'CreditLife'  => '1230',
			],
			$inner
		);
		$encrypt_info = \J7\Payuni\Shared\Utils\EncryptUtils::encrypt( $payload );

		return [
			'Status'      => 'SUCCESS',
			'MerID'       => $this->merchant_id(),
			'Version'     => '1.0',
			'EncryptInfo' => $encrypt_info,
			'HashInfo'    => \J7\Payuni\Shared\Utils\EncryptUtils::hash_info( $encrypt_info ),
		];
	}

	/**
	 * 模擬 PayUni 跨站 POST 到換卡導回端點（未登入），回傳 [ Location, HTTP 狀態碼 ]
	 *
	 * @param string $subscription_id 網址上的 subscription_id
	 * @param array  $post            POST 內容
	 *
	 * @return array{0: string, 1: int}
	 */
	private function call_return( string $subscription_id, array $post ): array {
		wp_set_current_user( 0 );
		$_GET['subscription_id'] = $subscription_id;
		$_POST                   = $post;
		$_REQUEST                = array_merge( $_GET, $_POST );

		$location = '';
		$status   = 0;
		add_filter( 'woomp_payuni_change_return_exit', '__return_false' );
		add_filter(
			'wp_redirect',
			static function ( $url, $code ) use ( &$location, &$status ) {
				$location = (string) $url;
				$status   = (int) $code;
				return false; // 不送 header.
			},
			PHP_INT_MAX,
			2
		);

		do_action( 'woocommerce_api_payuni_change_payment_return' );

		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'woomp_payuni_change_return_exit' );
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];

		$this->assertNotSame( '', $location, '導回端點必須導向（不可停在 wc-api 回 200/-1）' );

		return [ $location, $status ];
	}

	/**
	 * 提示 API 尚未實作就 fail
	 *
	 * @return void
	 */
	private function require_status_notice_api(): void {
		if ( ! method_exists( self::CHANGE_CLASS, 'add_status_notice' ) ) {
			$this->fail( '尚未實作: ' . self::CHANGE_CLASS . '::add_status_notice()' );
		}
	}

	/**
	 * 依 hash 與閘道找客戶的 token
	 *
	 * @param string $hash       token 值
	 * @param string $gateway_id 閘道
	 *
	 * @return \WC_Payment_Token|null
	 */
	private function find_token_by_hash( string $hash, string $gateway_id ): ?\WC_Payment_Token {
		foreach ( \WC_Payment_Tokens::get_customer_tokens( $this->customer_id, $gateway_id ) as $token ) {
			if ( $hash === $token->get_token() ) {
				return $token;
			}
		}

		return null;
	}

	/**
	 * 執行一次換卡對帳
	 *
	 * @param int    $subscription_id 訂閱 ID
	 * @param string $mer_trade_no    MerTradeNo
	 * @param int    $tries           第幾次查詢
	 *
	 * @return string
	 */
	private function run_reconcile( int $subscription_id, string $mer_trade_no, int $tries ): string {
		if ( ! class_exists( self::RECONCILER ) ) {
			$this->fail( '尚未實作: ' . self::RECONCILER );
		}

		return \J7\Payuni\Domains\Subscription\PaymentMethodChangeReconciler::reconcile( $subscription_id, $mer_trade_no, $tries );
	}

	/**
	 * 等待中的換卡對帳排程數量
	 *
	 * @param int    $subscription_id 訂閱 ID
	 * @param string $mer_trade_no    MerTradeNo
	 * @param int    $tries           第幾次查詢
	 *
	 * @return int
	 */
	private function count_reconcile_actions( int $subscription_id, string $mer_trade_no, int $tries ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler 未載入' );
		}

		return count(
			as_get_scheduled_actions(
				[
					'hook'     => self::RECONCILE_HOOK,
					'args'     => [ $subscription_id, $mer_trade_no, $tries ],
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				],
				'ids'
			)
		);
	}

	/**
	 * trade/query 回應（Result 陣列，一筆 5 元交易）
	 *
	 * @param array $params 請求參數（以 MerTradeNo 或 TradeNo 查詢）
	 * @param array $fields 覆蓋欄位
	 *
	 * @return array
	 */
	private function query_payload( array $params, array $fields ): array {
		$mer = (string) ( $params['MerTradeNo'] ?? '' );
		if ( '' === $mer && 0 === strpos( (string) ( $params['TradeNo'] ?? '' ), 'TN_' ) ) {
			$mer = substr( (string) $params['TradeNo'], 3 );
		}

		return [
			'Status'  => 'SUCCESS',
			'Message' => '查詢成功',
			'MerID'   => $this->merchant_id(),
			'Result'  => [
				array_merge(
					[
						'MerTradeNo'  => $mer,
						'TradeNo'     => 'TN_' . $mer,
						'TradeAmt'    => '5',
						'TradeStatus' => '1',
						'PaymentType' => '1',
						'CloseStatus' => '9',
						'DataSource'  => 'A',
					],
					$fields
				),
			],
		];
	}

	/**
	 * 打到指定端點的請求
	 *
	 * @param string $endpoint 端點片段（例如 trade/query）
	 *
	 * @return array<int, array{url: string, args: array, params: array}>
	 */
	private function requests_to( string $endpoint ): array {
		return array_values(
			array_filter(
				$this->requests,
				static fn( $r ) => false !== strpos( $r['url'], $endpoint )
			)
		);
	}

	/**
	 * 最後一次換卡請求的 MerTradeNo
	 *
	 * @return string
	 */
	private function last_mer_trade_no(): string {
		$trades = $this->trade_requests();
		$last   = end( $trades );

		return (string) ( $last['params']['MerTradeNo'] ?? '' );
	}

	/**
	 * 訂閱備註內容
	 *
	 * @param \WC_Order $order 訂閱
	 *
	 * @return string[]
	 */
	private function note_contents( \WC_Order $order ): array {
		return array_map(
			static fn( $note ) => (string) $note->content,
			(array) wc_get_order_notes( [ 'order_id' => $order->get_id() ] )
		);
	}

	/**
	 * 等待中的「取消 5 元授權」排程數量
	 *
	 * @param string $trade_no PayUni 交易編號
	 *
	 * @return int
	 */
	private function count_cancel_actions( string $trade_no ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler 未載入' );
		}

		return count(
			as_get_scheduled_actions(
				[
					'hook'     => self::CANCEL_HOOK,
					'args'     => [ $trade_no ],
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				],
				'ids'
			)
		);
	}

	/**
	 * 切換 HPOS（訂閱存在 wc_orders 或 posts）
	 *
	 * @param bool $enabled 是否啟用
	 *
	 * @return void
	 */
	private function set_hpos( bool $enabled ): void {
		// 狀態相同就不要動：WC 在 option 更新前會檢查「有沒有未同步的訂單」，已有訂單時改值會丟例外
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === $enabled ) {
			return;
		}

		$option             = \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION;
		$this->hpos_toggled = true;
		if ( $enabled ) {
			// 開啟必須在建立任何訂單之前呼叫（此時沒有未同步的訂單）
			update_option( $option, 'yes' );
			// WCS 的「客戶訂閱 ID 快取」在開機時依 HPOS 狀態選定監聽的資料表，測試中途切 HPOS 不會跟著換，
			// 會一直回空陣列。正式站開機即為 HPOS 不受影響；此處改走直接查詢。
			add_filter( 'wcs_get_cached_users_subscription_ids', '__return_empty_string' );
		} else {
			// delete_option 不會觸發 WC 的「未同步訂單」檢查，tearDown 也靠它還原
			delete_option( $option );
		}
	}

	/**
	 * T-C3 的共用斷言：同步成功後的完整狀態
	 *
	 * @return void
	 */
	private function assert_sync_success_binds_v3(): void {
		$subscription         = $this->create_v1_subscription();
		$this->payuni_handler = fn( array $p ) => $this->success_payload( $p, 'SYNC_HASH' );

		$result = $this->submit_change( $subscription );

		$this->assertSame( 'success', $result['result'] ?? '' );
		$this->assertSame( $subscription->get_view_order_url(), $result['redirect'] ?? '', '成功後導回訂閱檢視頁' );

		$mer      = (string) $this->trade_requests()[0]['params']['MerTradeNo'];
		$trade_no = 'TN_' . $mer;
		$fresh    = wcs_get_subscription( $subscription->get_id() );
		$token    = $this->find_token_by_hash( 'SYNC_HASH', self::GATEWAY_ID );

		$this->assertSame( self::GATEWAY_ID, $fresh->get_payment_method(), '付款方式要改成 V3' );
		$this->assertNotNull( $token, '要建立新的 V3 token' );
		$this->assertSame( (string) $token->get_id(), (string) $fresh->get_meta( '_payuni_token_id' ), '_payuni_token_id 指向新 token' );
		$default = \WC_Payment_Tokens::get_customer_default_token( $this->customer_id );
		$this->assertNotNull( $default, '新 token 要設為預設' );
		$this->assertSame( $token->get_id(), $default->get_id() );
		$this->assertSame( 1, $this->count_cancel_actions( $trade_no ), '要排程取消 5 元授權' );
		$this->assertSame( 'active', $fresh->get_status(), '訂閱維持 active' );
	}

	/**
	 * T-N1 的共用斷言：3D 完成後 webhook 綁定，並同步更新同客戶另一筆訂閱
	 *
	 * @return void
	 */
	private function assert_notify_updates_all_subscriptions(): void {
		$subscription_a = $this->create_v1_subscription();
		$subscription_b = $this->create_v1_subscription();
		$mer            = $this->start_3d_attempt( $subscription_a );

		// WCS 在客戶勾「同時更新所有訂閱」且閘道延後更新時，會寫下這個旗標
		$a = wcs_get_subscription( $subscription_a->get_id() );
		$a->update_meta_data( '_delayed_update_payment_method_all', self::GATEWAY_ID );
		$a->save();

		$response = $this->deliver_notify( $mer, [ 'CreditHash' => 'N1_HASH' ] );

		$this->assertTrue( (bool) ( $response['success'] ?? false ), 'webhook 應回 success：' . wp_json_encode( $response ) );
		$token = $this->find_token_by_hash( 'N1_HASH', self::GATEWAY_ID );
		$this->assertNotNull( $token, '要建立新的 V3 token' );

		$a = wcs_get_subscription( $subscription_a->get_id() );
		$b = wcs_get_subscription( $subscription_b->get_id() );
		$this->assertSame( self::GATEWAY_ID, $a->get_payment_method(), '換卡的訂閱要改成 V3' );
		$this->assertSame( (string) $token->get_id(), (string) $a->get_meta( '_payuni_token_id' ) );
		$this->assertEmpty( $a->get_meta( '_payuni_change_pending' ), 'pending 要清掉' );
		$this->assertEmpty( $a->get_meta( '_delayed_update_payment_method_all' ), '延後旗標要被 WCS 清掉' );
		$this->assertSame( self::GATEWAY_ID, $b->get_payment_method(), '同客戶另一筆 active 訂閱也要切到 V3' );
		$this->assertSame( (string) $token->get_id(), (string) $b->get_meta( '_payuni_token_id' ), '另一筆訂閱要帶上同一張 token' );
		$this->assertSame( 1, $this->count_cancel_actions( 'TN_' . $mer ), '要排程取消 5 元授權' );
	}

	/**
	 * T-N3 的共用斷言：偽造通知被換卡分支拒絕，且沒有任何變更
	 *
	 * @param callable $pick  fn( string $real_mer_trade_no ): string，決定實際送出的 MerTradeNo
	 * @param array    $inner 覆蓋內層欄位
	 * @param array    $outer 覆蓋外層欄位
	 *
	 * @return void
	 */
	private function assert_forgery_rejected( callable $pick, array $inner, array $outer ): void {
		$subscription = $this->create_v1_subscription();
		$real         = $this->start_3d_attempt( $subscription );
		$before       = wcs_get_subscription( $subscription->get_id() );
		$pending      = $before->get_meta( '_payuni_change_pending' );
		$attempts     = $before->get_meta( '_payuni_change_attempts' );
		$this->assertNotEmpty( $pending, '前提：真正的 3D 嘗試留下了 pending' );
		$this->rejections = [];
		$this->error_logs = [];

		$response = $this->deliver_notify( $pick( $real ), array_merge( [ 'TradeNo' => 'TN_FORGED' ], $inner ), $outer );

		$this->assertNotTrue( $response['success'] ?? null, '偽造通知不可回 success' );
		$fresh = wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( self::V1_GATEWAY_ID, $fresh->get_payment_method(), '付款方式不可變' );
		$this->assertCount( 0, \WC_Payment_Tokens::get_customer_tokens( $this->customer_id ), '不可建立 token' );
		$this->assertSame( 0, $this->count_cancel_actions( 'TN_FORGED' ), '不可排任何取消' );
		$this->assertEquals( $pending, $fresh->get_meta( '_payuni_change_pending' ), 'pending 不可動' );
		$this->assertEquals( $attempts, $fresh->get_meta( '_payuni_change_attempts' ), 'attempts 不可動' );
		$this->assertTrue(
			$this->rejected_by_change_branch(),
			'拒絕必須來自換卡分支（rejection／error log 要含 payment_method_change 或「換卡」）；目前紀錄：'
			. wp_json_encode( [ $this->rejections, $this->error_logs ], JSON_UNESCAPED_UNICODE )
		);
	}

	// ──────────────────────────────────────────────
	// Helper
	// ──────────────────────────────────────────────

	/**
	 * 建立真正的 WC_Subscription；WCS 未載入就跳過
	 *
	 * @return \WC_Subscription
	 */
	private function create_subscription_or_skip() {
		if ( ! class_exists( 'WC_Subscription' ) || ! function_exists( 'wcs_create_subscription' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入（tests/phpunit/bootstrap.php 目前不載入 WCS）' );
		}

		$subscription = wcs_create_subscription(
			[
				'customer_id'      => $this->customer_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => 'active',
			]
		);
		$this->assertNotWPError( $subscription );
		$subscription->set_payment_method( self::GATEWAY_ID );
		$subscription->save();

		return $subscription;
	}

	/**
	 * 組出 WCS 傳給 validate hook 的 payment_meta（單一閘道那一段）
	 *
	 * @param string $token_id 要寫入的 _payuni_token_id
	 *
	 * @return array
	 */
	private function meta_with_token( string $token_id ): array {
		return [
			'post_meta' => [
				'_payuni_token_id' => [ 'value' => $token_id ],
			],
		];
	}

	/**
	 * 建立測試用 Payment Token
	 *
	 * @param int    $user_id    使用者 ID
	 * @param string $value      Token 值
	 * @param string $gateway_id 閘道 ID
	 *
	 * @return \WC_Payment_Token_CC
	 */
	private function create_token( int $user_id, string $value, string $gateway_id ): \WC_Payment_Token_CC {
		$token = new \WC_Payment_Token_CC();
		$token->set_token( $value );
		$token->set_gateway_id( $gateway_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( $user_id );
		$token->save();

		return $token;
	}
}
