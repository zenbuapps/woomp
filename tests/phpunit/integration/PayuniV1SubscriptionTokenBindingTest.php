<?php
/**
 * PayUni V1 定期定額：付款成功後綁卡、續扣找卡回歸測試（issue #196）
 *
 * 背景：客人用 order-pay 付續約單後，這次付款的卡沒有綁到訂閱（V1 沒有 bind_token_to_subscriptions()），
 * 續扣只能靠 Request::get_card_hash() 去猜。第一層用 get_customer_default_token()，不分閘道，
 * 客人有舊閘道（cwtpfw，外掛已停用、閘道未註冊）的預設卡時永遠不成立，一律落到「最新一筆 V1 卡」。
 *
 * 本檔鎖住：
 * 1. 付款後訂閱的 `_payuni_v1_bound_token_id` 是這次付款的卡；V1 閘道內只剩這張預設卡。
 *    訂閱上既有的 `_payuni_token_id` 不讀也不改（舊訂閱可能早就有，V3 也用它）。
 * 2. 其他閘道的預設卡標記一律不動（未註冊的 cwtpfw、已註冊的其他閘道都一樣）。
 * 3. 續扣找卡：訂閱綁定的卡（新 key）→ V1 閘道內預設卡 → 最新一筆 V1 卡；
 *    沒綁卡的舊訂閱和以前一樣（先 V1 預設卡，沒有才最新一筆）。
 * 4. 卡片不屬於訂單客人時不綁、不改預設。
 *
 * @package Woomp\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/WcsFixture.php';

use PAYUNI\Gateways\Request;
use PAYUNI\Gateways\Response;

/**
 * V1 定期定額綁卡測試
 *
 * @covers \PAYUNI\Gateways\Response::complete_paid_order
 * @covers \PAYUNI\Gateways\Response::adopt_subscription_token
 * @covers \PAYUNI\Gateways\Response::set_gateway_default_token
 * @covers \PAYUNI\Gateways\Response::save_card_token
 * @covers \PAYUNI\Gateways\Request::find_renewal_card_token
 * @group subscription
 * @group payuni
 */
final class PayuniV1SubscriptionTokenBindingTest extends WP_UnitTestCase {

	private const GATEWAY = 'payuni-credit-subscription';

	private const BOUND_META = '_payuni_v1_bound_token_id';

	/**
	 * 測試用客戶 ID
	 *
	 * @var int
	 */
	private int $customer_id;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( Response::class ) || ! class_exists( Request::class ) ) {
			$this->markTestSkipped( 'PayUni V1 模組未載入' );
		}

		update_option( 'payuni_payment_testmode', 'yes' );
		update_option( 'payuni_payment_merchant_no_test', 'TEST_MERCHANT' );
		update_option( 'payuni_payment_hash_key_test', 'TEST_HASH_KEY_1234567890123456' );
		update_option( 'payuni_payment_hash_iv_test', 'TEST_HASH_IV_123456' );

		Woomp_Test_Wcs_Fixture::install();

		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		global $wpdb;
		if ( isset( $this->customer_id ) ) {
			// 未註冊閘道（cwtpfw）的 token 不會出現在 get_customer_tokens()，直接刪資料表。
			$wpdb->delete( $wpdb->prefix . 'woocommerce_payment_tokens', [ 'user_id' => $this->customer_id ] );
		}
		parent::tearDown();
	}

	// ──────────────────────────────────────────────
	// Fixtures
	// ──────────────────────────────────────────────

	/**
	 * 建立信用卡 token（預設旗標直接寫 DB，模擬正式站「兩張預設卡」的狀態）
	 *
	 * @param string $gateway_id 閘道 ID。
	 * @param string $hash       CreditHash。
	 * @param bool   $is_default 是否標記為預設。
	 * @param int    $user_id    使用者，預設為測試客戶。
	 *
	 * @return \WC_Payment_Token_CC
	 */
	private function make_token( string $gateway_id, string $hash, bool $is_default = false, int $user_id = 0 ): \WC_Payment_Token_CC {
		$token = new \WC_Payment_Token_CC();
		$token->set_token( $hash );
		$token->set_gateway_id( $gateway_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( substr( $hash, -4 ) );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( $user_id ?: $this->customer_id );
		$token->save();

		\WC_Data_Store::load( 'payment-token' )->set_default_status( $token->get_id(), $is_default );

		return $token;
	}

	/**
	 * 讀 DB 上的 is_default
	 *
	 * @param int $token_id Token ID。
	 *
	 * @return bool
	 */
	private function is_default_in_db( int $token_id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT is_default FROM {$wpdb->prefix}woocommerce_payment_tokens WHERE token_id = %d", $token_id )
		);
	}

	/**
	 * 建立「訂閱 + 待付款續約單」
	 *
	 * @return array{0: \WC_Order, 1: \WC_Order, 2: \WC_Order} [母單, 訂閱, 續約單]
	 */
	private function make_subscription_with_renewal(): array {
		$parent = wc_create_order();
		$parent->set_customer_id( $this->customer_id );
		$parent->set_payment_method( self::GATEWAY );
		$parent->set_total( 500 );
		$parent->set_status( 'completed' );
		$parent->save();

		$subscription = Woomp_Test_Wcs_Fixture::create_subscription( $parent, $this->customer_id, self::GATEWAY );
		$renewal      = Woomp_Test_Wcs_Fixture::create_renewal_order( $subscription, $this->customer_id, 'pending' );
		$renewal->set_payment_method( self::GATEWAY );
		$renewal->save();

		return [ $parent, $subscription, $renewal ];
	}

	/**
	 * get_formatted_decrypted_data() 形狀的成功回應
	 *
	 * @param \WC_Order $order 訂單。
	 * @param array     $extra 覆蓋欄位。
	 *
	 * @return array
	 */
	private function formatted( \WC_Order $order, array $extra = [] ): array {
		return array_merge(
			[
				'status'            => 'SUCCESS',
				'order_id'          => $order->get_id(),
				'user_id'           => $this->customer_id,
				'message'           => '交易成功',
				'trade_no'          => 'PAYUNI_TN_' . $order->get_id(),
				'card_bank'         => '822',
				'card_bank_name'    => '中國信託',
				'card_4no'          => '1111',
				'card_hash'         => '',
				'card_expiry_month' => '12',
				'card_expiry_year'  => '2030',
				'card_inst'         => '',
				'each_amt'          => '',
				'first_amt'         => '',
				'is_3d_auth'        => false,
			],
			$extra
		);
	}

	/**
	 * 續扣實際送出的 CreditHash（呼叫 Request::get_card_hash()）
	 *
	 * 用 private 的 get_card_hash() 而非新的 find_renewal_card_token()：
	 * 這樣「舊訂閱行為不變」的測試也能直接套在修改前的程式碼上比對。
	 *
	 * @param \WC_Order $order 續約單。
	 *
	 * @return string
	 */
	private function card_hash( \WC_Order $order ): string {
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			$this->markTestSkipped( 'get_card_hash() 需要 WooCommerce Subscriptions' );
		}
		$request = new Request( (object) [ 'id' => self::GATEWAY ] );
		$method  = new \ReflectionMethod( Request::class, 'get_card_hash' );
		$method->setAccessible( true );

		return (string) $method->invoke( $request, $order );
	}

	// ──────────────────────────────────────────────
	// 驗收 1：order-pay 用較舊的 V1 卡付續約單
	// ──────────────────────────────────────────────

	/**
	 * 付續約單後，訂閱綁上這次付款的卡；V1 閘道內只剩這張預設；cwtpfw 預設卡不動
	 */
	public function test_用較舊的_v1_卡付續約單_綁到訂閱且閘道內唯一預設(): void {
		$cwtpfw = $this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$old_v1 = $this->make_token( self::GATEWAY, 'V1_HASH_OLD_0002', false );
		$new_v1 = $this->make_token( self::GATEWAY, 'V1_HASH_NEW_0003', true );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', (string) $old_v1->get_id() );
		$renewal->save();

		$done = Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );
		$this->assertTrue( $done );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( (string) $old_v1->get_id(), (string) $subscription->get_meta( self::BOUND_META ), '訂閱應綁上這次付款的卡' );

		$this->assertTrue( $this->is_default_in_db( $old_v1->get_id() ), '付款用的卡應為 V1 閘道預設卡' );
		$this->assertFalse( $this->is_default_in_db( $new_v1->get_id() ), 'V1 閘道內其他卡的預設標記應拿掉' );
		$this->assertTrue( $this->is_default_in_db( $cwtpfw->get_id() ), 'cwtpfw 的預設卡標記應保留' );
	}

	/**
	 * 付款綁卡只寫新 key，訂閱上既有的 `_payuni_token_id` 原樣保留
	 */
	public function test_付款綁卡不改訂閱上既有的_payuni_token_id(): void {
		$legacy = $this->make_token( self::GATEWAY, 'V1_HASH_LEGACY_01', false );
		$paid   = $this->make_token( self::GATEWAY, 'V1_HASH_PAID_0002', false );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$subscription->update_meta_data( '_payuni_token_id', (string) $legacy->get_id() );
		$subscription->save();
		$renewal->update_meta_data( '_payuni_token_id', (string) $paid->get_id() );
		$renewal->save();

		Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( (string) $legacy->get_id(), (string) $subscription->get_meta( '_payuni_token_id' ), '既有的 _payuni_token_id 不可被改' );
		$this->assertSame( (string) $paid->get_id(), (string) $subscription->get_meta( self::BOUND_META ) );
	}

	/**
	 * 已註冊的其他閘道（例如 bacs）的預設卡標記也不動
	 *
	 * 舊寫法 set_default(true)+save() 會觸發 WC_Payment_Tokens::set_users_default()，清掉已註冊閘道的預設卡。
	 */
	public function test_已註冊的其他閘道預設卡也保留(): void {
		$this->assertContains( 'bacs', WC()->payment_gateways()->get_payment_gateway_ids(), '前提：bacs 為已註冊閘道' );

		$other = $this->make_token( 'bacs', 'OTHER_GATEWAY_0001', true );
		$v1    = $this->make_token( self::GATEWAY, 'V1_HASH_0002', false );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', (string) $v1->get_id() );
		$renewal->save();

		Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );

		$this->assertTrue( $this->is_default_in_db( $v1->get_id() ) );
		$this->assertTrue( $this->is_default_in_db( $other->get_id() ), '其他閘道的預設卡標記應保留' );
	}

	/**
	 * 母單付款成功同樣綁到訂閱
	 */
	public function test_母單付款也綁到訂閱(): void {
		$v1 = $this->make_token( self::GATEWAY, 'V1_HASH_PARENT_01', false );

		$parent = wc_create_order();
		$parent->set_customer_id( $this->customer_id );
		$parent->set_payment_method( self::GATEWAY );
		$parent->set_total( 500 );
		$parent->set_status( 'pending' );
		$parent->update_meta_data( '_payuni_token_id', (string) $v1->get_id() );
		$parent->save();
		$subscription = Woomp_Test_Wcs_Fixture::create_subscription( $parent, $this->customer_id, self::GATEWAY );

		Response::complete_paid_order( $parent, $this->formatted( $parent ), 'test' );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( (string) $v1->get_id(), (string) $subscription->get_meta( self::BOUND_META ) );
	}

	/**
	 * 輸入新卡並儲存：新 token 綁到訂閱，閘道內唯一預設，cwtpfw 保留
	 */
	public function test_新卡付款_新_token_綁到訂閱(): void {
		$cwtpfw = $this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$old_v1 = $this->make_token( self::GATEWAY, 'V1_HASH_OLD_0002', true );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', 'new' );
		$renewal->update_meta_data( '_payuni_token_maybe_save', 'yes' );
		$renewal->save();

		Response::complete_paid_order( $renewal, $this->formatted( $renewal, [ 'card_hash' => 'V1_HASH_BRAND_NEW', 'card_4no' => '9999' ] ), 'test' );

		$new_tokens = array_values(
			array_filter(
				\WC_Payment_Tokens::get_customer_tokens( $this->customer_id, self::GATEWAY ),
				static fn( $t ) => 'V1_HASH_BRAND_NEW' === $t->get_token()
			)
		);
		$this->assertCount( 1, $new_tokens, '新卡應存成 token' );
		$new_id = $new_tokens[0]->get_id();

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( (string) $new_id, (string) $subscription->get_meta( self::BOUND_META ) );
		$this->assertTrue( $this->is_default_in_db( $new_id ) );
		$this->assertFalse( $this->is_default_in_db( $old_v1->get_id() ) );
		$this->assertTrue( $this->is_default_in_db( $cwtpfw->get_id() ), 'cwtpfw 的預設卡標記應保留' );
	}

	/**
	 * 卡片不屬於訂單客人：不綁訂閱、不改預設
	 */
	public function test_別人的卡不綁定也不改預設(): void {
		$stranger = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$foreign  = $this->make_token( self::GATEWAY, 'FOREIGN_HASH_0001', false, $stranger );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', (string) $foreign->get_id() );
		$renewal->save();

		Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( '', (string) $subscription->get_meta( self::BOUND_META ) );
		$this->assertFalse( $this->is_default_in_db( $foreign->get_id() ) );

		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'woocommerce_payment_tokens', [ 'user_id' => $stranger ] );
	}

	/**
	 * 其他閘道的 token（非 V1 定期定額）維持原本的 set_default(true)，不綁訂閱
	 */
	public function test_非定期定額閘道的卡維持舊行為(): void {
		$credit = $this->make_token( 'payuni-credit', 'V1_CREDIT_0001', false );

		$order = wc_create_order();
		$order->set_customer_id( $this->customer_id );
		$order->set_payment_method( 'payuni-credit' );
		$order->set_total( 100 );
		$order->set_status( 'pending' );
		$order->update_meta_data( '_payuni_token_id', (string) $credit->get_id() );
		$order->save();

		Response::complete_paid_order( $order, $this->formatted( $order ), 'test' );

		$this->assertTrue( $this->is_default_in_db( $credit->get_id() ) );
	}

	// ──────────────────────────────────────────────
	// 驗收 2、3：續扣找卡
	// ──────────────────────────────────────────────

	/**
	 * 續扣優先用訂閱綁定的卡，即使它不是預設、也不是最新
	 */
	public function test_續扣優先用訂閱綁定的卡(): void {
		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$bound = $this->make_token( self::GATEWAY, 'V1_HASH_BOUND_01', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_DEFAULT_2', true );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_03', false );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$subscription->update_meta_data( self::BOUND_META, (string) $bound->get_id() );
		$subscription->save();

		$this->assertSame( 'V1_HASH_BOUND_01', $this->card_hash( $renewal ) );
	}

	/**
	 * 付續約單後的下一張續約單：續扣送出的就是付款那張卡（驗收 2 端到端）
	 */
	public function test_付款後下一期續扣用付款那張卡(): void {
		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$old_v1 = $this->make_token( self::GATEWAY, 'V1_HASH_OLD_0002', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_NEW_0003', true );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', (string) $old_v1->get_id() );
		$renewal->save();
		Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );

		$next = Woomp_Test_Wcs_Fixture::create_renewal_order( wc_get_order( $subscription->get_id() ), $this->customer_id, 'pending' );

		$this->assertSame( 'V1_HASH_OLD_0002', $this->card_hash( $next ) );
	}

	/**
	 * 端對端：WCS 排程續扣 hook 實際送出的 CreditHash 就是付款那張卡
	 *
	 * 觸發 `woocommerce_scheduled_subscription_payment_payuni-credit-subscription`（WCS 排程續扣用的 hook），
	 * 攔下送往 PayUni 的請求、解密 EncryptInfo 比對 CreditHash。攔到後丟例外中止，不處理回應。
	 */
	public function test_排程續扣送出的_credit_hash_是付款那張卡(): void {
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			$this->markTestSkipped( '續扣需要 WooCommerce Subscriptions' );
		}

		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$old_v1 = $this->make_token( self::GATEWAY, 'V1_HASH_OLD_0002', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_NEW_0003', true );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$renewal->update_meta_data( '_payuni_token_id', (string) $old_v1->get_id() );
		$renewal->save();
		Response::complete_paid_order( $renewal, $this->formatted( $renewal ), 'test' );

		$next = Woomp_Test_Wcs_Fixture::create_renewal_order( wc_get_order( $subscription->get_id() ), $this->customer_id, 'pending' );
		$next->set_payment_method( self::GATEWAY );
		$next->save();

		$captured = null;
		$capture  = static function ( $pre, $args, $url ) use ( &$captured ) {
			$captured = [
				'url'  => $url,
				'body' => $args['body'] ?? [],
			];
			throw new \RuntimeException( 'captured' );
		};
		add_filter( 'pre_http_request', $capture, 10, 3 );

		try {
			do_action( 'woocommerce_scheduled_subscription_payment_' . self::GATEWAY, 500, $next );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'captured', $e->getMessage() );
		} finally {
			remove_filter( 'pre_http_request', $capture, 10 );
		}

		$this->assertNotNull( $captured, '應送出續扣請求' );
		$params = \Payuni\APIs\Payment::decrypt( (string) ( $captured['body']['EncryptInfo'] ?? '' ) );
		$this->assertSame( 'V1_HASH_OLD_0002', $params['CreditHash'] ?? null, '續扣應用付款那張卡，不是最新／預設的另一張' );
		$this->assertSame( '500', (string) ( $params['TradeAmt'] ?? '' ) );
	}

	/**
	 * 綁定的卡屬於別人、或不是 V1 閘道 → 忽略，往下一層
	 */
	public function test_綁定的卡不合格時往下一層(): void {
		$stranger = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$foreign  = $this->make_token( self::GATEWAY, 'FOREIGN_HASH_0001', true, $stranger );
		$v3       = $this->make_token( 'payuni-credit-subscription-v3', 'V3_HASH_0001', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_01', false );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();

		$subscription->update_meta_data( self::BOUND_META, (string) $foreign->get_id() );
		$subscription->save();
		$this->assertSame( 'V1_HASH_LATEST_01', $this->card_hash( $renewal ) );

		$subscription->update_meta_data( self::BOUND_META, (string) $v3->get_id() );
		$subscription->save();
		$this->assertSame( 'V1_HASH_LATEST_01', $this->card_hash( $renewal ) );

		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'woocommerce_payment_tokens', [ 'user_id' => $stranger ] );
	}

	/**
	 * 舊訂閱已有 `_payuni_token_id`（V1 卡、同一客人）但沒有新 key：續扣結果與 master 相同，不用那張卡
	 *
	 * staging #32832 就是這種情況：訂閱帶 `_payuni_token_id = 14`，預設卡是 15，master 續扣用 15。
	 */
	public function test_舊訂閱只有舊_payuni_token_id_時續扣結果與_master_相同(): void {
		$legacy  = $this->make_token( self::GATEWAY, 'V1_HASH_LEGACY_14', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_DEFAULT_15', true );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$subscription->update_meta_data( '_payuni_token_id', (string) $legacy->get_id() );
		$subscription->save();

		$this->assertSame( 'V1_HASH_DEFAULT_15', $this->card_hash( $renewal ), '不可讀訂閱上既有的 _payuni_token_id' );
	}

	/**
	 * 同上，客人沒有 V1 預設卡時：與 master 一樣用最新一筆，不用舊 key 指的那張
	 */
	public function test_舊訂閱只有舊_payuni_token_id_且無預設卡時用最新一筆(): void {
		$legacy = $this->make_token( self::GATEWAY, 'V1_HASH_LEGACY_01', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_02', false );

		[ , $subscription, $renewal ] = $this->make_subscription_with_renewal();
		$subscription->update_meta_data( '_payuni_token_id', (string) $legacy->get_id() );
		$subscription->save();

		$this->assertSame( 'V1_HASH_LATEST_02', $this->card_hash( $renewal ) );
	}

	/**
	 * 沒綁卡的舊訂閱：V1 預設卡就是全域預設卡時，和以前一樣用它（不是最新那張）
	 */
	public function test_舊訂閱_v1_預設卡優先於最新卡(): void {
		$default = $this->make_token( self::GATEWAY, 'V1_HASH_DEFAULT_1', true );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_02', false );

		[ , , $renewal ] = $this->make_subscription_with_renewal();

		$this->assertSame( $default->get_id(), \WC_Payment_Tokens::get_customer_default_token( $this->customer_id )->get_id(), '前提：舊邏輯第一層會拿到這張' );
		$this->assertSame( 'V1_HASH_DEFAULT_1', $this->card_hash( $renewal ) );
	}

	/**
	 * 沒綁卡的舊訂閱、沒有任何 V1 預設卡：和以前一樣用最新一筆 V1 卡
	 */
	public function test_舊訂閱_沒有_v1_預設卡時用最新一筆(): void {
		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$this->make_token( self::GATEWAY, 'V1_HASH_OLD_0002', false );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_03', false );

		[ , , $renewal ] = $this->make_subscription_with_renewal();

		$this->assertSame( 'V1_HASH_LATEST_03', $this->card_hash( $renewal ) );
	}

	/**
	 * 沒綁卡的舊訂閱、客人有 cwtpfw 預設卡與 V1 預設卡（正式站狀態）：改用 V1 預設卡
	 *
	 * 舊邏輯在這裡會因 cwtpfw 搶先而落到最新一筆；正式站兩位客人的 V1 預設卡剛好就是最新一筆，結果相同。
	 */
	public function test_舊訂閱_cwtpfw_與_v1_都是預設時用_v1_預設卡(): void {
		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		$this->make_token( self::GATEWAY, 'V1_HASH_DEFAULT_2', true );
		$this->make_token( self::GATEWAY, 'V1_HASH_LATEST_03', false );

		[ , , $renewal ] = $this->make_subscription_with_renewal();

		$this->assertSame( 'V1_HASH_DEFAULT_2', $this->card_hash( $renewal ) );
	}

	/**
	 * 沒有任何 V1 卡：回空字串，與以前相同
	 */
	public function test_沒有_v1_卡時回空字串(): void {
		$this->make_token( 'cwtpfw', 'CWTPFW_HASH_0001', true );
		[ , , $renewal ] = $this->make_subscription_with_renewal();

		$this->assertSame( '', $this->card_hash( $renewal ) );
	}
}
