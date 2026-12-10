<?php
/**
 * PayUni V3「我的帳號 → 新增付款方式」整合測試（issue #157）
 *
 * V3 兩個閘道宣告 tokenization，WooCommerce 會把它們列在 /my-account/add-payment-method/，
 * 但 V3 沒有這頁的綁卡流程：
 * - 卡號欄位出不來（UNi Embed 沒在這頁載入）。
 * - 送出後落到 AbstractGateway::add_payment_method() 的 default 分支：先建一張 5 元訂單，
 *   再 new Request( '' )，build_hash_request() 對字串呼叫 get_mer_id() → fatal。
 *
 * 短期修正（issue 建議 2）：
 * - 這頁不列出 V3（woocommerce_available_payment_gateways）。
 * - 直接 POST：WC 的 add_payment_method_action() 掛在 `wp`，V3 已不在可用閘道，表單送出被略過。
 * - 縱深防禦：直接呼叫 add_payment_method() 時，default 分支回 failure + notice，不建訂單、不 new Request。
 * - V1 閘道行為不變。
 *
 * 執行指令：
 * docker exec <woomp-tests-cli> sh -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit php vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --filter PayuniV3AddPaymentMethodTest'
 *
 * @package Woomp\Tests\Integration
 */

/**
 * V3 新增付款方式測試類別
 *
 * @covers \J7\Payuni\Bootstrap::hide_v3_on_add_payment_method_page
 * @covers \PAYUNI\Gateways\AbstractGateway::add_payment_method
 * @group payuni
 * @group gateway
 */
final class PayuniV3AddPaymentMethodTest extends WP_UnitTestCase {

	private const V3_IDS     = [ 'payuni-credit-v3', 'payuni-credit-subscription-v3' ];
	private const V1_CREDIT  = 'payuni-credit';
	private const V1_SUB     = 'payuni-credit-subscription';

	/**
	 * 改過 enabled 的閘道原值：閘道 ID => 原 enabled
	 *
	 * @var array<string, string>
	 */
	private array $saved_enabled = [];

	/**
	 * 攔截到的 HTTP 請求
	 *
	 * @var array<int, array{url: string, args: array}>
	 */
	private array $requests = [];

	/**
	 * 「我的帳號」頁 ID
	 *
	 * @var int
	 */
	private int $myaccount_id = 0;

	/**
	 * 原本的「我的帳號」頁設定
	 *
	 * @var mixed
	 */
	private $saved_myaccount_option;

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

		$this->saved_myaccount_option = get_option( 'woocommerce_myaccount_page_id' );
		$this->myaccount_id           = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'My account',
			]
		);
		update_option( 'woocommerce_myaccount_page_id', $this->myaccount_id );

		$this->requests = [];
		add_filter( 'pre_http_request', [ $this, 'intercept_http' ], 10, 3 );

		if ( null === WC()->session ) {
			WC()->session = new \WC_Session_Handler();
			WC()->session->init();
		}
		wc_clear_notices();
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'intercept_http' ], 10 );

		$gateways = $this->registered_gateways();
		foreach ( $this->saved_enabled as $id => $enabled ) {
			if ( isset( $gateways[ $id ] ) ) {
				$gateways[ $id ]->enabled = $enabled;
			}
		}
		$this->saved_enabled = [];

		update_option( 'woocommerce_myaccount_page_id', $this->saved_myaccount_option );
		update_option( 'payuni_3d_auth', 'no' );
		$_POST    = [];
		$_REQUEST = [];
		wp_set_current_user( 0 );
		wc_clear_notices();

		parent::tearDown();
	}

	// ──────────────────────────────────────────────
	// 1. 新增付款方式頁不列出 V3
	// ──────────────────────────────────────────────

	/**
	 * 新增付款方式頁：V3 不在可用閘道，V1 照常列出
	 *
	 * @group happy
	 */
	public function test_新增付款方式頁不列出V3閘道(): void {
		$this->enable_gateways( array_merge( self::V3_IDS, [ self::V1_CREDIT ] ) );
		$this->go_to_account_endpoint( 'add-payment-method' );
		$this->assertTrue( is_add_payment_method_page(), '前提：目前是新增付款方式頁' );

		$available = WC()->payment_gateways()->get_available_payment_gateways();

		foreach ( self::V3_IDS as $id ) {
			$this->assertArrayNotHasKey( $id, $available, "{$id} 在這頁沒有綁卡流程，不可列出" );
		}
		$this->assertArrayHasKey( self::V1_CREDIT, $available, 'V1 閘道行為不變' );
	}

	/**
	 * 付款方式列表頁（is_add_payment_method_page() 也涵蓋）：V3 不列出，但已存的 V3 卡片照常顯示
	 *
	 * @group happy
	 */
	public function test_付款方式列表頁不列出V3但已存卡片照常顯示(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$token = new \WC_Payment_Token_CC();
		$token->set_token( 'SAVED_V3_HASH' );
		$token->set_gateway_id( 'payuni-credit-subscription-v3' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( $user_id );
		$token->save();

		$this->enable_gateways( self::V3_IDS );
		$this->go_to_account_endpoint( 'payment-methods' );
		$this->assertTrue( is_add_payment_method_page(), '前提：WC 把付款方式列表頁也算進 is_add_payment_method_page()' );

		$available = WC()->payment_gateways()->get_available_payment_gateways();
		foreach ( self::V3_IDS as $id ) {
			$this->assertArrayNotHasKey( $id, $available );
		}

		$saved = wc_get_customer_saved_methods_list( $user_id );
		$this->assertCount( 1, $saved['cc'] ?? [], '已存的 V3 卡片仍要列在「付款方式」頁（可刪除、設預設）' );
		$this->assertSame( 'payuni-credit-subscription-v3', $saved['cc'][0]['method']['gateway'] ?? '' );
	}

	/**
	 * 其他頁面不受影響：V3 照常列出
	 *
	 * @group happy
	 */
	public function test_其他頁面V3照常列出(): void {
		$this->enable_gateways( self::V3_IDS );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( is_add_payment_method_page() );

		$available = WC()->payment_gateways()->get_available_payment_gateways();

		foreach ( self::V3_IDS as $id ) {
			$this->assertArrayHasKey( $id, $available );
		}
	}

	/**
	 * filter 收到非陣列時原樣回傳（其他外掛可能傳錯型別），不可產生 PHP 警告
	 *
	 * @group error
	 */
	public function test_filter收到非陣列原樣回傳(): void {
		$this->go_to_account_endpoint( 'add-payment-method' );

		$this->assertNull( \J7\Payuni\Bootstrap::hide_v3_on_add_payment_method_page( null ) );
		$this->assertSame( 'x', \J7\Payuni\Bootstrap::hide_v3_on_add_payment_method_page( 'x' ) );
	}

	// ──────────────────────────────────────────────
	// 2. 直接 POST：V3 回 failure，不建訂單、不送請求、不 fatal
	// ──────────────────────────────────────────────

	/**
	 * V3 直接呼叫 add_payment_method()：失敗並提示，不建 5 元訂單、不呼叫 PayUni
	 *
	 * 正常送出已由頁面過濾擋下（見下一個測試）；這裡是縱深防禦，涵蓋其他直接呼叫 add_payment_method() 的路徑。
	 * 修正前在這裡 fatal（get_mer_id() on string）。
	 *
	 * @dataProvider provide_v3_ids
	 * @group security
	 *
	 * @param string $gateway_id V3 閘道 ID
	 */
	public function test_V3新增付款方式直接失敗且不建訂單( string $gateway_id ): void {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$_POST['payment_method'] = $gateway_id;
		$_REQUEST                = $_POST;

		$gateway       = $this->registered_gateways()[ $gateway_id ] ?? null;
		$this->assertNotNull( $gateway, "前提：{$gateway_id} 已註冊到 WC" );
		$orders_before = $this->count_orders();

		$result = $gateway->add_payment_method();

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertStringContainsString( 'payment-methods', (string) ( $result['redirect'] ?? '' ), '導回付款方式頁' );
		$this->assertSame( $orders_before, $this->count_orders(), '不可建立「取得 card hash 用」的 5 元訂單' );
		$this->assertCount( 0, $this->requests, '不可呼叫 PayUni' );

		$errors = wc_get_notices( 'error' );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( '更改付款', (string) ( $errors[0]['notice'] ?? '' ), '提示客戶改到訂閱的「更改付款」' );
	}

	/**
	 * 走 WC 真正的表單處理（WC_Form_Handler::add_payment_method_action，掛在 `wp`）送出 V3：被略過
	 *
	 * 這時已判斷得出是新增付款方式頁，V3 不在可用閘道，WC 不會呼叫 add_payment_method()：
	 * 不建訂單、不呼叫 PayUni、不導向。
	 *
	 * @dataProvider provide_v3_ids
	 * @group security
	 *
	 * @param string $gateway_id V3 閘道 ID
	 */
	public function test_表單送出V3被WC略過( string $gateway_id ): void {
		$this->assertSame( 20, has_action( 'wp', [ 'WC_Form_Handler', 'add_payment_method_action' ] ), '前提：WC 在 wp 處理新增付款方式表單' );

		$this->enable_gateways( self::V3_IDS );
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$this->go_to_account_endpoint( 'add-payment-method' );
		$this->assertTrue( is_add_payment_method_page(), '前提：目前是新增付款方式頁' );

		$_POST    = [
			'woocommerce_add_payment_method'      => '1',
			'payment_method'                      => $gateway_id,
			'woocommerce-add-payment-method-nonce' => wp_create_nonce( 'woocommerce-add-payment-method' ),
		];
		$_REQUEST = $_POST;

		// WC 收到 redirect 後會 exit()，先在 wp_redirect 攔下，避免中斷 PHPUnit
		$redirect = static function ( $location ) {
			throw new \RuntimeException( 'redirect: ' . $location );
		};
		add_filter( 'wp_redirect', $redirect );
		$orders_before = $this->count_orders();

		try {
			\WC_Form_Handler::add_payment_method_action();
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			while ( ob_get_level() > 1 ) {
				ob_end_clean();
			}
		}

		$this->assertSame( $orders_before, $this->count_orders(), '不可建立訂單' );
		$this->assertCount( 0, $this->requests, '不可呼叫 PayUni' );
	}

	/**
	 * V3 閘道 ID
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_v3_ids(): array {
		return [
			'一般信用卡 V3'   => [ 'payuni-credit-v3' ],
			'定期定額 V3' => [ 'payuni-credit-subscription-v3' ],
		];
	}

	// ──────────────────────────────────────────────
	// 3. V1 行為不變
	// ──────────────────────────────────────────────

	/**
	 * V1 仍走原本流程：建立暫時訂單、送 5 元授權到 PayUni 信用卡幕後 API
	 *
	 * @group happy
	 */
	public function test_V1仍走原本的綁卡流程(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );

		$gateway = $this->registered_gateways()[ self::V1_CREDIT ] ?? null;
		$this->assertNotNull( $gateway, '前提：V1 信用卡閘道已註冊到 WC' );

		$_POST = [
			'payment_method'                    => self::V1_CREDIT,
			self::V1_CREDIT . '-card-number'    => '4147 6310 0000 0001',
			self::V1_CREDIT . '-card-expiry'    => '12 / 30',
			self::V1_CREDIT . '-card-cvc'       => '123',
		];
		$_REQUEST = $_POST;

		$created = [];
		$capture = static function ( $order_id ) use ( &$created ) {
			$created[] = (int) $order_id;
		};
		add_action( 'woocommerce_new_order', $capture );

		$result = $gateway->add_payment_method();

		remove_action( 'woocommerce_new_order', $capture );

		$this->assertCount( 1, $created, 'V1 仍建立「取得 card hash 用」的暫時訂單' );
		$this->assertCount( 1, $this->requests, 'V1 仍送出 5 元授權請求' );
		$this->assertStringContainsString( 'api/credit', $this->requests[0]['url'] );
		$this->assertSame( 'failure', $result['result'] ?? '', '假回應是授權失敗' );
	}

	/**
	 * V1 卡片資料不完整：維持原本的錯誤訊息
	 *
	 * @group error
	 */
	public function test_V1卡片資料不完整維持原本錯誤(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$_POST    = [ 'payment_method' => self::V1_SUB ];
		$_REQUEST = $_POST;

		$gateway = $this->registered_gateways()[ self::V1_SUB ] ?? null;
		$this->assertNotNull( $gateway, '前提：V1 定期定額閘道已註冊到 WC' );

		$result = $gateway->add_payment_method();

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertCount( 0, $this->requests );
		$notices = implode( "\n", array_column( wc_get_notices( 'error' ), 'notice' ) );
		$this->assertStringContainsString( '請輸入正確的卡片資訊', $notices );
	}

	// ──────────────────────────────────────────────
	// Helper
	// ──────────────────────────────────────────────

	/**
	 * 攔截所有外送 HTTP；回傳 V1 格式的授權失敗回應
	 *
	 * @param mixed  $pre  預設回應
	 * @param array  $args 請求參數
	 * @param string $url  網址
	 *
	 * @return array
	 */
	public function intercept_http( $pre, $args, $url ) {
		$this->requests[] = [
			'url'  => (string) $url,
			'args' => $args,
		];

		$encrypt_info = \PAYUNI\APIs\Payment::encrypt(
			[
				'Status'     => 'CREDIT04001',
				'Message'    => '授權失敗',
				'MerID'      => 'TEST_MERCHANT',
				'MerTradeNo' => '0',
			]
		);

		return [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'Status'      => 'SUCCESS',
					'MerID'       => 'TEST_MERCHANT',
					'EncryptInfo' => $encrypt_info,
					'HashInfo'    => \PAYUNI\APIs\Payment::hash_info( $encrypt_info ),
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
	 * WC 已註冊的閘道（不重新 init，避免重複註冊 hook）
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
	 * 啟用指定閘道（直接改已註冊的實例，tearDown 還原）
	 *
	 * @param string[] $ids 閘道 ID
	 *
	 * @return void
	 */
	private function enable_gateways( array $ids ): void {
		$gateways = $this->registered_gateways();
		foreach ( $ids as $id ) {
			$this->assertArrayHasKey( $id, $gateways, "前提：{$id} 已註冊到 WC" );
			if ( ! array_key_exists( $id, $this->saved_enabled ) ) {
				$this->saved_enabled[ $id ] = (string) $gateways[ $id ]->enabled;
			}
			$gateways[ $id ]->enabled = 'yes';
		}
	}

	/**
	 * 前往「我的帳號」的指定 endpoint（以 query string 帶 endpoint，不依賴 rewrite）
	 *
	 * @param string $endpoint endpoint 名稱
	 *
	 * @return void
	 */
	private function go_to_account_endpoint( string $endpoint ): void {
		$this->go_to(
			add_query_arg(
				[
					'page_id' => $this->myaccount_id,
					$endpoint => '1',
				],
				home_url( '/' )
			)
		);
	}

	/**
	 * 目前訂單數（含所有狀態）
	 *
	 * @return int
	 */
	private function count_orders(): int {
		return count(
			wc_get_orders(
				[
					'limit'  => -1,
					'status' => 'any',
					'return' => 'ids',
					'type'   => 'shop_order',
				]
			)
		);
	}
}
