<?php
/**
 * 綠界物流貨態 → 訂單狀態轉換整合測試（issue #192）
 *
 * - 7-ELEVEN 店到店 2068「賣家已到門市寄件」改成配送中
 * - 延遲／重送的貨態通知不讓訂單狀態倒退（已到店、已離店、已完成、已取消、已退款不改回配送中；
 *   已離店、已完成不改回已到店）
 * - 已是配送中時不重複 update_status（不重複寫備註、不重複寄信）
 * - 全家、黑貓、郵局既有轉換不變（回歸）
 *
 * 回呼走 check_shipping_callback() 的完整驗證流程，CheckMacValue 在測試端依官方演算法獨立產生。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 綠界物流貨態轉換測試
 *
 * @group shipping
 * @group ecpay
 * @group callback-verification
 */
class EcpayShippingStatusTransitionTest extends WP_UnitTestCase {

	private const MERCHANT_ID = '3999002';
	private const HASH_KEY    = 'ShipHashKey12345';
	private const HASH_IV     = 'ShipHashIV123456';
	private const LOGISTICS   = '1234567';

	/**
	 * 原本的 $_POST
	 *
	 * @var array
	 */
	private $original_post = [];

	/**
	 * 原本的物流測試模式
	 *
	 * @var mixed
	 */
	private $original_testmode;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'RY_ECPay_Shipping_Response' ) || ! class_exists( 'RY_ECPay_Shipping' ) || ! class_exists( 'Woomp_Payment_Callback_Guard' ) ) {
			$this->markTestSkipped( '綠界物流模組未載入' );
		}

		$this->original_post     = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->original_testmode = RY_ECPay_Shipping::$testmode;
		RY_ECPay_Shipping::$testmode = false;

		RY_WT::update_option( 'ecpay_shipping_MerchantID', self::MERCHANT_ID );
		RY_WT::update_option( 'ecpay_shipping_HashKey', self::HASH_KEY );
		RY_WT::update_option( 'ecpay_shipping_HashIV', self::HASH_IV );
		RY_WT::update_option( 'ecpay_shipping_order_prefix', '' );
		RY_WT::update_option( 'ecpay_shipping_log_status_change', 'yes' );

		// 確保回呼 hook 已註冊（重複呼叫不會重複註冊同一 callback）
		RY_ECPay_Shipping_Response::init();

		// 先前若有測試觸發 woocommerce_api_request，die_success()/die_error() 會真的 die()
		\Closure::bind(
			static function () {
				self::$do_die = false;
			},
			null,
			'RY_ECPay'
		)();

		// 測試環境可能沒跑後台 init，確保自訂狀態存在，否則 set_status() 會退回 pending
		add_filter(
			'wc_order_statuses',
			static function ( $statuses ) {
				$statuses['wc-wmp-in-transit'] = $statuses['wc-wmp-in-transit'] ?? '配送中';
				$statuses['wc-ry-at-cvs']      = $statuses['wc-ry-at-cvs'] ?? 'Wait pickup (cvs)';
				$statuses['wc-ry-out-cvs']     = $statuses['wc-ry-out-cvs'] ?? 'Overdue return (cvs)';
				return $statuses;
			}
		);
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		$_POST = $this->original_post;
		if ( class_exists( 'RY_ECPay_Shipping' ) ) {
			RY_ECPay_Shipping::$testmode = $this->original_testmode;
		}
		foreach ( [ 'ecpay_shipping_MerchantID', 'ecpay_shipping_HashKey', 'ecpay_shipping_HashIV', 'ecpay_shipping_order_prefix', 'ecpay_shipping_log_status_change' ] as $option ) {
			if ( class_exists( 'RY_WT' ) ) {
				RY_WT::delete_option( $option );
			}
		}
		parent::tearDown();
	}

	// ------------------------------------------------------------------
	// 共用工具
	// ------------------------------------------------------------------

	/**
	 * 綠界 URL encode（同 RY_ECPay::urlencode）
	 *
	 * @param string $string 字串
	 */
	private function ecpay_urlencode( string $string ): string {
		$string = str_replace(
			[ '%2D', '%2d', '%5F', '%5f', '%2E', '%2e', '%21', '%2A', '%2a', '%28', '%29' ],
			[ '-', '-', '_', '_', '.', '.', '!', '*', '*', '(', ')' ],
			urlencode( $string ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode
		);
		return strtolower( $string );
	}

	/**
	 * 依官方演算法產生 CheckMacValue（MD5）
	 *
	 * @param array $params 參數
	 */
	private function check_mac( array $params ): string {
		unset( $params['CheckMacValue'] );
		ksort( $params, SORT_STRING | SORT_FLAG_CASE );
		$pairs = [];
		foreach ( $params as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}
		$raw = 'HashKey=' . self::HASH_KEY . '&' . implode( '&', $pairs ) . '&HashIV=' . self::HASH_IV;
		return strtoupper( md5( $this->ecpay_urlencode( $raw ) ) );
	}

	/**
	 * 建立有綠界物流單的訂單
	 *
	 * @param string $status     訂單狀態
	 * @param int    $shipstatus 物流單目前貨態
	 * @param string $sub_type   物流子類型
	 */
	private function create_order( string $status, int $shipstatus = 300, string $sub_type = 'UNIMARTC2C' ): WC_Order {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_status( $status );
		$order->update_meta_data(
			'_ecpay_shipping_info',
			[
				self::LOGISTICS => [
					'ID'                => self::LOGISTICS,
					'LogisticsSubType'  => $sub_type,
					'status'            => $shipstatus,
					'status_msg'        => '訂單處理中',
				],
			]
		);
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * 送出綠界物流貨態回呼
	 *
	 * @param WC_Order $order    訂單
	 * @param string   $rtn_code 貨態碼
	 * @param string   $type     LogisticsType
	 * @param string   $sub_type LogisticsSubType
	 */
	private function send( WC_Order $order, string $rtn_code, string $type = 'CVS', string $sub_type = 'UNIMARTC2C' ): WC_Order {
		$params                  = [
			'MerchantID'        => self::MERCHANT_ID,
			'MerchantTradeNo'   => $order->get_id() . 'TS71234567890',
			'RtnCode'           => $rtn_code,
			'RtnMsg'            => '貨態 ' . $rtn_code,
			'AllPayLogisticsID' => self::LOGISTICS,
			'LogisticsType'     => $type,
			'LogisticsSubType'  => $sub_type,
			'GoodsAmount'       => '1000',
			'UpdateStatusDate'  => '2026/12/22 12:00:00',
			'ReceiverName'      => '王 小明',
			'ReceiverPhone'     => '',
			'ReceiverCellPhone' => '0912345678',
			'ReceiverEmail'     => 'a+b@example.com',
			'ReceiverAddress'   => '',
			'CVSPaymentNo'      => 'C1234567',
			'CVSValidationNo'   => '1234',
			'BookingNote'       => '',
		];
		$params['CheckMacValue'] = $this->check_mac( $params );
		$_POST                   = wp_slash( $params );
		RY_ECPay_Shipping_Response::check_shipping_callback();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * 訂單狀態變更備註數量
	 *
	 * @param WC_Order $order 訂單
	 */
	private function status_change_notes( WC_Order $order ): array {
		$notes = array_map(
			static fn( $note ) => (string) $note->content,
			wc_get_order_notes( [ 'order_id' => $order->get_id() ] )
		);
		// WC 狀態變更備註：「訂單狀態由 X 改為 Y」／"Order status changed from X to Y"
		return array_values(
			array_filter(
				$notes,
				static fn( $content ) => false !== strpos( $content, 'Order status changed' ) || false !== strpos( $content, '訂單狀態' )
			)
		);
	}

	/**
	 * 狀態改成 $to 時寄出的「狀態轉換」次數
	 *
	 * @param string $to 目標狀態
	 */
	private function count_transitions( string $to ): callable {
		$counter = new ArrayObject( [ 'n' => 0 ] );
		add_action(
			'woocommerce_order_status_' . $to,
			static function () use ( $counter ) {
				++$counter['n'];
			}
		);
		return static fn() => $counter['n'];
	}

	// ------------------------------------------------------------------
	// issue #192
	// ------------------------------------------------------------------

	/**
	 * @testdox 7-ELEVEN 店到店：處理中收到 2068（賣家已到門市寄件）改成配送中
	 */
	public function test_processing_2068_becomes_in_transit() {
		$order = $this->create_order( 'processing' );
		$count = $this->count_transitions( 'wmp-in-transit' );

		$order = $this->send( $order, '2068' );

		$this->assertSame( 'wmp-in-transit', $order->get_status() );
		$this->assertSame( 1, $count() );
		$this->assertSame( 2068, (int) $order->get_meta( '_ecpay_shipping_info' )[ self::LOGISTICS ]['status'] );
	}

	/**
	 * @testdox 配送中再收到 2030 維持配送中，不重複改狀態、不重複寫狀態備註
	 */
	public function test_in_transit_2030_not_updated_again() {
		$order = $this->create_order( 'processing' );
		$order = $this->send( $order, '2068' );
		$notes = count( $this->status_change_notes( $order ) );
		$count = $this->count_transitions( 'wmp-in-transit' );

		$order = $this->send( $order, '2030' );

		$this->assertSame( 'wmp-in-transit', $order->get_status() );
		$this->assertSame( 0, $count() );
		$this->assertCount( $notes, $this->status_change_notes( $order ) );
		// 貨態本身仍更新
		$this->assertSame( 2030, (int) $order->get_meta( '_ecpay_shipping_info' )[ self::LOGISTICS ]['status'] );
	}

	/**
	 * @testdox 晚到的配送中貨態不會讓後段狀態倒退回配送中
	 * @dataProvider provide_later_statuses
	 *
	 * @param string $status   目前訂單狀態
	 * @param string $rtn_code 晚到的貨態碼
	 */
	public function test_late_transporting_does_not_regress( string $status, string $rtn_code ) {
		$order = $this->create_order( $status, 2063 );
		$count = $this->count_transitions( 'wmp-in-transit' );

		$order = $this->send( $order, $rtn_code );

		$this->assertSame( $status, $order->get_status() );
		$this->assertSame( 0, $count() );
	}

	/**
	 * 後段狀態 × 配送中觸發碼
	 */
	public function provide_later_statuses(): array {
		return [
			'已到店 + 晚到 2068'   => [ 'ry-at-cvs', '2068' ],
			'已到店 + 晚到 2030'   => [ 'ry-at-cvs', '2030' ],
			'已離店 + 晚到 2068'   => [ 'ry-out-cvs', '2068' ],
			'已完成 + 晚到 2030'   => [ 'completed', '2030' ],
			'已完成 + 晚到 2068'   => [ 'completed', '2068' ],
			'已完成 + 晚到 3032'   => [ 'completed', '3032' ],
			'已取消 + 晚到 2068'   => [ 'cancelled', '2068' ],
			'已退款 + 晚到 3024'   => [ 'refunded', '3024' ],
			'失敗 + 晚到 2030'     => [ 'failed', '2030' ],
		];
	}

	/**
	 * @testdox 已完成／已離店收到晚到的到店貨態不改回已到店
	 * @dataProvider provide_late_at_cvs
	 *
	 * @param string $status 目前訂單狀態
	 */
	public function test_late_at_cvs_does_not_regress( string $status ) {
		$order = $this->create_order( $status, 2067 );

		$order = $this->send( $order, '2063' );

		$this->assertSame( $status, $order->get_status() );
	}

	/**
	 * 到店之後的狀態
	 */
	public function provide_late_at_cvs(): array {
		return [
			'已完成' => [ 'completed' ],
			'已離店' => [ 'ry-out-cvs' ],
		];
	}

	/**
	 * @testdox 配送中收到 2063 仍改成已到店，已到店收到 2067 仍改成已完成（回歸）
	 */
	public function test_forward_transitions_unchanged() {
		$order = $this->create_order( 'processing' );
		$order = $this->send( $order, '2068' );
		$this->assertSame( 'wmp-in-transit', $order->get_status() );

		$order = $this->send( $order, '2063' );
		$this->assertSame( 'ry-at-cvs', $order->get_status() );

		$order = $this->send( $order, '2067' );
		$this->assertSame( 'completed', $order->get_status() );
	}

	/**
	 * @testdox 既有轉換不變（全家 3024／3032、黑貓 3001／3006／3003、郵局 3113／3308、未取 2074）
	 * @dataProvider provide_existing_transitions
	 *
	 * @param string $from     目前訂單狀態
	 * @param string $rtn_code 貨態碼
	 * @param string $type     LogisticsType
	 * @param string $sub_type LogisticsSubType
	 * @param string $expected 預期狀態
	 */
	public function test_existing_transitions( string $from, string $rtn_code, string $type, string $sub_type, string $expected ) {
		$order = $this->create_order( $from, 300, $sub_type );

		$order = $this->send( $order, $rtn_code, $type, $sub_type );

		$this->assertSame( $expected, $order->get_status() );
	}

	/**
	 * 既有轉換
	 */
	public function provide_existing_transitions(): array {
		return [
			'全家 3024 → 配送中'   => [ 'processing', '3024', 'CVS', 'FAMIC2C', 'wmp-in-transit' ],
			'全家 3032 → 配送中'   => [ 'processing', '3032', 'CVS', 'FAMIC2C', 'wmp-in-transit' ],
			'全家 3018 → 已到店'   => [ 'wmp-in-transit', '3018', 'CVS', 'FAMIC2C', 'ry-at-cvs' ],
			'全家 3022 → 已完成'   => [ 'ry-at-cvs', '3022', 'CVS', 'FAMIC2C', 'completed' ],
			'7-11 2030 → 配送中'   => [ 'processing', '2030', 'CVS', 'UNIMARTC2C', 'wmp-in-transit' ],
			'7-11 2074 → 已離店'   => [ 'ry-at-cvs', '2074', 'CVS', 'UNIMARTC2C', 'ry-out-cvs' ],
			'黑貓 3001 → 配送中'   => [ 'processing', '3001', 'HOME', 'TCAT', 'wmp-in-transit' ],
			'黑貓 3006 → 配送中'   => [ 'processing', '3006', 'HOME', 'TCAT', 'wmp-in-transit' ],
			'黑貓 3003 → 已完成'   => [ 'wmp-in-transit', '3003', 'HOME', 'TCAT', 'completed' ],
			'郵局 3113 → 配送中'   => [ 'processing', '3113', 'HOME', 'POST', 'wmp-in-transit' ],
			'郵局 3308 → 已完成'   => [ 'wmp-in-transit', '3308', 'HOME', 'POST', 'completed' ],
			'已出貨 2068 → 配送中' => [ 'wmp-shipped', '2068', 'CVS', 'UNIMARTC2C', 'wmp-in-transit' ],
			'保留中 2068 → 配送中' => [ 'on-hold', '2068', 'CVS', 'UNIMARTC2C', 'wmp-in-transit' ],
		];
	}

	/**
	 * @testdox woomp_ecpay_shipping_status_blocked_from filter 可放寬防護
	 */
	public function test_filter_can_override_guard() {
		$order    = $this->create_order( 'ry-at-cvs', 2063 );
		$callback = static fn( $blocked, $new_status ) => 'wmp-in-transit' === $new_status ? [] : $blocked;
		add_filter( 'woomp_ecpay_shipping_status_blocked_from', $callback, 10, 2 );

		$order = $this->send( $order, '2068' );

		remove_filter( 'woomp_ecpay_shipping_status_blocked_from', $callback, 10 );
		$this->assertSame( 'wmp-in-transit', $order->get_status() );
	}

	/**
	 * @testdox 公開 callback 方法簽名不變，可直接呼叫
	 */
	public function test_public_callbacks_still_callable() {
		$order = $this->create_order( 'processing' );

		RY_ECPay_Shipping_Response::shipping_transporting( [ 'RtnCode' => '2068' ], $order );
		$this->assertSame( 'wmp-in-transit', wc_get_order( $order->get_id() )->get_status() );

		$this->assertNotFalse( has_action( 'ry_ecpay_shipping_response_status_2068', [ 'RY_ECPay_Shipping_Response', 'shipping_transporting' ] ) );
	}
}
