<?php
/**
 * 綠界超商取貨到期提醒整合測試（issue #201）
 *
 * 回呼走 check_shipping_callback() 的完整驗證流程，排程走 wmp_cron_every_morning，信件用 WP 測試的假寄信器攔截。
 *
 * @package Woomp\Tests\Integration
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

/**
 * 取貨到期提醒測試
 *
 * @group shipping
 * @group ecpay
 */
class EcpayPickupReminderTest extends WP_UnitTestCase {

	private const MERCHANT_ID = '3999002';
	private const HASH_KEY    = 'ShipHashKey12345';
	private const HASH_IV     = 'ShipHashIV123456';
	private const LID         = '1234567';

	private const REMIND_SUBJECT  = '明天就要到期了';
	private const EXPIRED_SUBJECT = '今天到期了';
	private const OVERDUE_SUBJECT = '已超過取貨期限';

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
		if ( ! class_exists( 'RY_ECPay_Shipping_Pickup_Reminder' ) ) {
			$this->markTestSkipped( '綠界物流模組未載入' );
		}

		$this->original_post         = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->original_testmode     = RY_ECPay_Shipping::$testmode;
		RY_ECPay_Shipping::$testmode = false;

		RY_WT::update_option( 'enabled_ecpay_shipping', 'yes' );
		RY_WT::update_option( 'ecpay_shipping_MerchantID', self::MERCHANT_ID );
		RY_WT::update_option( 'ecpay_shipping_HashKey', self::HASH_KEY );
		RY_WT::update_option( 'ecpay_shipping_HashIV', self::HASH_IV );
		RY_WT::update_option( 'ecpay_shipping_order_prefix', '' );

		RY_ECPay_Shipping_Response::init();
		RY_ECPay_Shipping_Pickup_Reminder::init();

		\Closure::bind(
			static function () {
				self::$do_die = false;
			},
			null,
			'RY_ECPay'
		)();

		add_filter(
			'wc_order_statuses',
			static function ( $statuses ) {
				$statuses['wc-wmp-in-transit'] = $statuses['wc-wmp-in-transit'] ?? '配送中';
				$statuses['wc-ry-at-cvs']      = $statuses['wc-ry-at-cvs'] ?? 'Wait pickup (cvs)';
				$statuses['wc-ry-out-cvs']     = $statuses['wc-ry-out-cvs'] ?? 'Overdue return (cvs)';
				return $statuses;
			}
		);

		reset_phpmailer_instance();
	}

	/**
	 * 清理測試環境
	 */
	public function tearDown(): void {
		$_POST                       = $this->original_post;
		RY_ECPay_Shipping::$testmode = $this->original_testmode;
		$this->use_hpos( true );
		parent::tearDown();
	}

	// ------------------------------------------------------------------
	// 共用工具
	// ------------------------------------------------------------------

	/**
	 * 店家開啟提醒並填天數（開啟時間設為 30 天前，讓測試可以用過去的到店日）
	 *
	 * @param array $days 超商 => 天數
	 */
	private function enable( array $days = [ '711' => '7' ] ): void {
		RY_WT::update_option( 'ecpay_shipping_pickup_reminder', 'yes' );
		RY_WT::update_option( 'ecpay_shipping_pickup_reminder_since', time() - 30 * DAY_IN_SECONDS );
		foreach ( $days as $carrier => $value ) {
			RY_WT::update_option( 'ecpay_shipping_pickup_days_' . $carrier, $value );
		}
	}

	/**
	 * 切換訂單儲存方式
	 *
	 * @param bool $enabled 是否使用 HPOS
	 */
	private function use_hpos( bool $enabled ): void {
		$callback = static fn() => $enabled ? 'yes' : 'no';
		remove_all_filters( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION );
		add_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $callback );
	}

	/**
	 * 台灣日期
	 *
	 * @param int    $offset 相對今天的天數
	 * @param string $format 格式
	 */
	private function tw( int $offset, string $format = 'Y/m/d 08:30:00' ): string {
		return ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Taipei' ) ) )->modify( "{$offset} days" )->format( $format );
	}

	/**
	 * 建立有綠界物流單的訂單
	 *
	 * @param string $status 訂單狀態
	 * @param array  $lids   物流單號
	 */
	private function create_order( string $status = 'wmp-in-transit', array $lids = [ self::LID ] ): WC_Order {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_billing_email( 'customer' . $order->get_id() . '@example.test' );
		$order->set_status( $status );
		$info = [];
		foreach ( $lids as $lid ) {
			$info[ $lid ] = [
				'ID'               => (string) $lid,
				'LogisticsSubType' => 'UNIMARTC2C',
				'status'           => 300,
				'status_msg'       => '訂單處理中',
			];
		}
		$order->update_meta_data( '_ecpay_shipping_info', $info );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * 綠界 CheckMacValue（MD5）
	 *
	 * @param array $params 參數
	 */
	private function check_mac( array $params ): string {
		ksort( $params, SORT_STRING | SORT_FLAG_CASE );
		$pairs = [];
		foreach ( $params as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}
		$raw = urlencode( 'HashKey=' . self::HASH_KEY . '&' . implode( '&', $pairs ) . '&HashIV=' . self::HASH_IV ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode
		$raw = str_replace( [ '%2D', '%5F', '%2E', '%21', '%2A', '%28', '%29' ], [ '-', '_', '.', '!', '*', '(', ')' ], $raw );
		return strtoupper( md5( strtolower( $raw ) ) );
	}

	/**
	 * 送出綠界貨態通知
	 *
	 * @param WC_Order $order    訂單
	 * @param string   $rtn_code 貨態碼
	 * @param string   $date     UpdateStatusDate
	 * @param string   $sub_type LogisticsSubType
	 * @param string   $lid      物流單號
	 */
	private function notify( WC_Order $order, string $rtn_code, string $date, string $sub_type = 'UNIMARTC2C', string $lid = self::LID ): WC_Order {
		$params                  = [
			'MerchantID'        => self::MERCHANT_ID,
			'MerchantTradeNo'   => $order->get_id() . 'TS71234567890',
			'RtnCode'           => $rtn_code,
			'RtnMsg'            => '貨態 ' . $rtn_code,
			'AllPayLogisticsID' => $lid,
			'LogisticsType'     => 'CVS',
			'LogisticsSubType'  => $sub_type,
			'GoodsAmount'       => '1000',
			'UpdateStatusDate'  => $date,
			'ReceiverName'      => '王小明',
		];
		$params['CheckMacValue'] = $this->check_mac( $params );
		$_POST                   = wp_slash( $params );
		RY_ECPay_Shipping_Response::check_shipping_callback();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * 執行每日排程，回傳這次寄出的信
	 */
	private function run_cron(): array {
		reset_phpmailer_instance();
		do_action( 'wmp_cron_every_morning' );
		return $this->mails();
	}

	/**
	 * 目前攔截到的信件
	 */
	private function mails(): array {
		return array_map(
			static fn( $mail ) => [
				'to'      => $mail['to'][0][0],
				'subject' => $mail['subject'],
				'body'    => quoted_printable_decode( $mail['body'] ),
			],
			tests_retrieve_phpmailer_instance()->mock_sent
		);
	}

	/**
	 * 訂單儲存方式
	 */
	public function provide_storage(): array {
		return [
			'HPOS'     => [ true ],
			'傳統訂單' => [ false ],
		];
	}

	// ------------------------------------------------------------------
	// 到期日與寄信
	// ------------------------------------------------------------------

	/**
	 * @testdox 到店通知寫入到期日，前一天和當天各寄一封，重跑不重複
	 * @dataProvider provide_storage
	 *
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_full_flow( bool $hpos ) {
		$this->use_hpos( $hpos );
		$this->assertSame( $hpos, \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->enable();

		// 5 天前到店、7 天 → 明天到期；6 天前到店 → 今天到期；4 天前 → 後天到期
		$tomorrow = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$today    = $this->notify( $this->create_order(), '2073', $this->tw( -6 ) );
		$later    = $this->notify( $this->create_order(), '2073', $this->tw( -4 ) );

		$this->assertSame( 'ry-at-cvs', $tomorrow->get_status() );
		$this->assertSame( $this->tw( 1, 'Y-m-d' ), $tomorrow->get_meta( 'ecpay_cvs_at_store_expired' ) );
		$this->assertSame( $this->tw( 0, 'Y-m-d' ), $today->get_meta( 'ecpay_cvs_at_store_expired' ) );
		$this->assertSame( $this->tw( 2, 'Y-m-d' ), $later->get_meta( 'ecpay_cvs_at_store_expired' ) );

		$mails = $this->run_cron();
		$this->assertCount( 2, $mails );
		$this->assertSame( $tomorrow->get_billing_email(), $mails[0]['to'] );
		$this->assertStringContainsString( self::REMIND_SUBJECT, $mails[0]['subject'] );
		$this->assertStringContainsString( '明天（' . $this->tw( 1, 'Y-m-d' ) . '）', $mails[0]['body'] );
		$this->assertSame( $today->get_billing_email(), $mails[1]['to'] );
		$this->assertStringContainsString( self::EXPIRED_SUBJECT, $mails[1]['subject'] );
		$this->assertStringContainsString( '今天（' . $this->tw( 0, 'Y-m-d' ) . '）', $mails[1]['body'] );

		$this->assertCount( 0, $this->run_cron(), '同一天重跑不可重複寄' );
	}

	/**
	 * @testdox 官方範例：8/1 到店填 7 天，最後取貨日 8/7；8/3 重新配達改為 8/9；重送與晚到通知結果相同
	 */
	public function test_official_example_and_resend() {
		$this->enable();
		RY_WT::update_option( 'ecpay_shipping_pickup_reminder_since', 1 );

		$order = $this->notify( $this->create_order(), '2063', '2026/08/01 23:59:59', 'UNIMART' );
		$this->assertSame( '2026-08-07', $order->get_meta( 'ecpay_cvs_at_store_expired' ) );

		// 重送：即使店家改了天數，同一筆通知結果仍相同
		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '5' );
		$order = $this->notify( $order, '2063', '2026/08/01 23:59:59', 'UNIMART' );
		$this->assertSame( '2026-08-07', $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '7' );

		$order = $this->notify( $order, '2098', '2026/08/03 00:00:00', 'UNIMART' );
		$this->assertSame( '2026-08-09', $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
		$this->assertSame( 'ry-at-cvs', $order->get_status() );

		$order = $this->notify( $order, '2063', '2026/08/01 23:59:59', 'UNIMART' );
		$this->assertSame( '2026-08-09', $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
	}

	/**
	 * @testdox 到期日不受網站時區影響
	 * @dataProvider provide_timezones
	 *
	 * @param string $timezone 網站時區
	 */
	public function test_site_timezone_does_not_matter( string $timezone ) {
		update_option( 'timezone_string', $timezone );
		$this->enable( [ '711' => '1' ] );

		$order = $this->notify( $this->create_order(), '2073', $this->tw( 0, 'Y/m/d 00:00:01' ) );

		$this->assertSame( $this->tw( 0, 'Y-m-d' ), $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
		$mails = $this->run_cron();
		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( self::EXPIRED_SUBJECT, $mails[0]['subject'] );
	}

	/**
	 * 網站時區
	 */
	public function provide_timezones(): array {
		return [ [ 'Asia/Taipei' ], [ 'UTC' ], [ 'America/Los_Angeles' ], [ 'Pacific/Auckland' ] ];
	}

	/**
	 * @testdox 各超商用自己的天數
	 * @dataProvider provide_carriers
	 *
	 * @param string $sub_type LogisticsSubType
	 * @param string $rtn_code 到店貨態
	 * @param int    $days     該超商天數
	 */
	public function test_each_carrier_uses_own_days( string $sub_type, string $rtn_code, int $days ) {
		$this->enable(
			[
				'711'        => '3',
				'711_freeze' => '4',
				'family'     => '5',
				'hilife'     => '6',
				'okmart'     => '7',
			]
		);
		$order = $this->notify( $this->create_order(), $rtn_code, $this->tw( 0 ), $sub_type );
		$this->assertSame( $this->tw( $days - 1, 'Y-m-d' ), $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
	}

	/**
	 * 超商
	 */
	public function provide_carriers(): array {
		return [
			[ 'UNIMART', '2063', 3 ],
			[ 'UNIMARTC2C', '2073', 3 ],
			[ 'UNIMARTFREEZE', '2063', 4 ],
			[ 'FAMI', '3018', 5 ],
			[ 'FAMIC2C', '3018', 5 ],
			[ 'HILIFE', '3018', 6 ],
			[ 'HILIFEC2C', '3018', 6 ],
			[ 'OKMARTC2C', '3018', 7 ],
		];
	}

	/**
	 * @testdox 一次超過 10 筆全部寄出
	 * @dataProvider provide_storage
	 *
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_more_than_ten_orders( bool $hpos ) {
		$this->use_hpos( $hpos );
		$this->enable();
		for ( $i = 0; $i < 13; $i++ ) {
			$this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		}
		$mails = $this->run_cron();
		$this->assertCount( 13, $mails );
		$this->assertCount( 13, array_unique( array_column( $mails, 'to' ) ) );
	}

	// ------------------------------------------------------------------
	// 不可以寄的情況
	// ------------------------------------------------------------------

	/**
	 * @testdox 既有網站升級：信件開關原本是開的，但沒開新開關就不寫到期日也不寄
	 */
	public function test_upgraded_site_sends_nothing() {
		foreach ( [ 'remind', 'expired' ] as $type ) {
			update_option( "woocommerce_ry_ecpay_shipping_customer_cvs_get_{$type}_settings", [ 'enabled' => 'yes' ] );
		}
		$new = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$this->assertSame( 'ry-at-cvs', $new->get_status() );
		$this->assertSame( '', $new->get_meta( 'ecpay_cvs_at_store_expired' ) );

		// 只填天數、沒開總開關也不寄；自行寫過 meta 的舊訂單也不寄
		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '7' );
		$this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$old = $this->create_order( 'ry-at-cvs' );
		$old->update_meta_data( 'ecpay_cvs_at_store_expired', $this->tw( 1, 'Y-m-d' ) );
		$old->save();

		$this->assertCount( 0, $this->run_cron() );
	}

	/**
	 * @testdox 開啟後不補寄舊訂單：開啟前到店的重送通知、已有 meta 的舊訂單都不處理
	 */
	public function test_enabling_does_not_backfill() {
		$old = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );

		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '7' );
		RY_WT::update_option( 'ecpay_shipping_pickup_reminder', 'yes' );
		$this->assertEqualsWithDelta( time(), (int) RY_WT::get_option( 'ecpay_shipping_pickup_reminder_since' ), 5 );

		$old = $this->notify( $old, '2073', $this->tw( -5 ) );
		$this->assertSame( '', $old->get_meta( 'ecpay_cvs_at_store_expired' ) );

		$manual = $this->create_order( 'ry-at-cvs' );
		$manual->update_meta_data( 'ecpay_cvs_at_store_expired', $this->tw( 1, 'Y-m-d' ) );
		$manual->save();

		$this->assertCount( 0, $this->run_cron() );
	}

	/**
	 * @testdox 天數沒填的超商不寫到期日、不寄；填好後又清空也不寄
	 */
	public function test_empty_days_sends_nothing() {
		$this->enable( [ '711' => '7' ] );
		$family = $this->notify( $this->create_order(), '3018', $this->tw( -5 ), 'FAMIC2C' );
		$this->assertSame( '', $family->get_meta( 'ecpay_cvs_at_store_expired' ) );

		$this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '' );
		$this->assertCount( 0, $this->run_cron() );
	}

	/**
	 * @testdox 已完成、逾期未取、取消、退款、失敗的訂單不寄
	 * @dataProvider provide_finished_statuses
	 *
	 * @param string $status 訂單狀態
	 */
	public function test_finished_orders_not_mailed( string $status ) {
		$this->enable();
		$order = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$order->update_status( $status );
		$this->assertCount( 0, $this->run_cron() );
	}

	/**
	 * 結束的狀態
	 */
	public function provide_finished_statuses(): array {
		return [ [ 'completed' ], [ 'ry-out-cvs' ], [ 'cancelled' ], [ 'refunded' ], [ 'failed' ] ];
	}

	/**
	 * @testdox 關閉「自動完成訂單」時，訂單停在已到店，取貨或退回後也不寄
	 * @dataProvider provide_left_codes
	 *
	 * @param string $rtn_code 離開門市的貨態
	 */
	public function test_picked_up_without_auto_complete_not_mailed( string $rtn_code ) {
		$this->enable();
		remove_all_actions( 'ry_ecpay_shipping_response_status_2067' );
		$order = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$order = $this->notify( $order, $rtn_code, $this->tw( -1 ) );
		// 到店通知晚到／重送也不可恢復提醒
		$order = $this->notify( $order, '2073', $this->tw( -5 ) );

		$this->assertSame( 'ry-at-cvs', $order->get_status() );
		$this->assertCount( 0, $this->run_cron() );
	}

	/**
	 * 離開門市的貨態（2067 取貨、2072 退回原寄件門市）
	 */
	public function provide_left_codes(): array {
		return [ [ '2067' ], [ '2072' ] ];
	}

	/**
	 * @testdox 晚到的配送中通知不會取消提醒
	 */
	public function test_late_transit_notification_keeps_reminder() {
		$this->enable();
		$order = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$this->notify( $order, '2030', $this->tw( -7 ) );
		$this->assertCount( 1, $this->run_cron() );
	}

	/**
	 * @testdox 重新配達後期限延後，提醒重新計算並可再寄一次
	 */
	public function test_redelivery_reschedules_reminder() {
		$this->enable();
		$order = $this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$this->assertCount( 1, $this->run_cron() );

		// 改填 3 天，今天重新配達 → 後天到期
		RY_WT::update_option( 'ecpay_shipping_pickup_days_711', '3' );
		$order = $this->notify( $order, '2098', $this->tw( 0, 'Y/m/d 00:00:01' ) );
		$this->assertSame( $this->tw( 2, 'Y-m-d' ), $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
		$this->assertCount( 0, $this->run_cron(), '新期限是後天，今天不寄' );

		// 到了新期限的前一天，要再寄一次
		$sent = RY_ECPay_Shipping_Pickup_Reminder::send( 'remind', 'RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind', $this->tw( 2, 'Y-m-d' ) );
		$this->assertSame( 1, $sent );
	}

	/**
	 * @testdox 同一訂單兩個包裹：以還在門市、最早到期的為準
	 */
	public function test_two_parcels() {
		$this->enable();
		$order = $this->create_order( 'wmp-in-transit', [ self::LID, '7654321' ] );
		$order = $this->notify( $order, '2073', $this->tw( -5 ) );
		$order = $this->notify( $order, '2073', $this->tw( -3 ), 'UNIMARTC2C', '7654321' );
		$this->assertSame( $this->tw( 1, 'Y-m-d' ), $order->get_meta( 'ecpay_cvs_at_store_expired' ) );

		$order = $this->notify( $order, '2072', $this->tw( -1 ) );
		$this->assertSame( $this->tw( 3, 'Y-m-d' ), $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
	}

	/**
	 * @testdox 個別信件停用時不寄
	 */
	public function test_disabled_email_not_sent() {
		$this->enable();
		$this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		$email          = WC()->mailer()->get_emails()['RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind'];
		$email->enabled = 'no';
		$mails          = $this->run_cron();
		$email->enabled = 'yes';
		$this->assertCount( 0, $mails );
	}

	/**
	 * @testdox 寄送失敗不記為已寄，重跑會再試
	 */
	public function test_failed_mail_can_retry() {
		$this->enable();
		$this->notify( $this->create_order(), '2073', $this->tw( -5 ) );
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertCount( 0, $this->run_cron() );
		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertCount( 1, $this->run_cron() );
	}

	/**
	 * @testdox 貨態時間格式不正確時不寫到期日
	 */
	public function test_invalid_date_ignored() {
		$this->enable();
		$order = $this->notify( $this->create_order(), '2073', '2026/02/31 08:00:00' );
		$this->assertSame( 'ry-at-cvs', $order->get_status() );
		$this->assertSame( '', $order->get_meta( 'ecpay_cvs_at_store_expired' ) );
	}

	// ------------------------------------------------------------------
	// 逾期未取的文案
	// ------------------------------------------------------------------

	/**
	 * @testdox 逾期未取通知不再叫顧客去取貨
	 */
	public function test_overdue_mail_text() {
		$order = $this->create_order( 'ry-at-cvs' );
		reset_phpmailer_instance();
		$order = $this->notify( $order, '2074', $this->tw( 0 ) );

		$this->assertSame( 'ry-out-cvs', $order->get_status() );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( self::OVERDUE_SUBJECT, $mails[0]['subject'] );
		$this->assertStringContainsString( '請不要再前往門市取貨', $mails[0]['body'] );
		$this->assertStringNotContainsString( '請儘速前往取貨', $mails[0]['subject'] . $mails[0]['body'] );
	}

	/**
	 * @testdox 店家以前自訂的主旨繼續用在逾期未取通知，之後可分開設定
	 */
	public function test_overdue_keeps_legacy_custom_subject() {
		$option = 'woocommerce_ry_ecpay_shipping_customer_cvs_get_expired_settings';
		$order  = $this->create_order( 'ry-out-cvs' );

		update_option( $option, [ 'enabled' => 'yes', 'subject' => '包裹已退回', 'heading' => '' ] );
		$email         = new RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired();
		$email->object = $order;
		$this->assertSame( '包裹已退回', $email->get_subject() );
		$this->assertSame( '超商取貨逾期通知', $email->get_heading() );

		update_option( $option, [ 'enabled' => 'yes', 'subject' => '今天最後一天', 'heading' => '', 'overdue_subject' => '', 'overdue_heading' => '' ] );
		$email         = new RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired();
		$email->object = $order;
		$this->assertStringContainsString( self::OVERDUE_SUBJECT, $email->get_subject() );
		$email->object = $this->create_order( 'ry-at-cvs' );
		$this->assertSame( '今天最後一天', $email->get_subject() );
	}

	// ------------------------------------------------------------------
	// 信件內容：訂單編號與取貨門市
	// ------------------------------------------------------------------

	/**
	 * 產生三種信的內容
	 *
	 * @param string   $kind  remind／expired／overdue
	 * @param string   $type  html／plain
	 * @param WC_Order $order 訂單
	 */
	private function render( string $kind, string $type, WC_Order $order ): string {
		WC()->mailer();
		if ( 'overdue' === $kind ) {
			$order->set_status( 'ry-out-cvs' );
		}
		$email             = 'remind' === $kind ? new RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind() : new RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired();
		$email->object     = $order;
		$email->email_type = $type;
		return $email->get_content();
	}

	/**
	 * 設定訂單的取貨門市
	 *
	 * @param WC_Order $order   訂單
	 * @param string   $name    門市名稱
	 * @param string   $address 門市地址
	 */
	private function set_store( WC_Order $order, string $name, string $address ): WC_Order {
		$order->update_meta_data( '_shipping_cvs_store_name', $name );
		$order->update_meta_data( '_shipping_cvs_store_address', $address );
		$order->save();
		return $order;
	}

	/**
	 * 三種信 × 兩種格式
	 */
	public function provide_mail_kinds(): array {
		$cases = [];
		foreach ( [ 'remind', 'expired', 'overdue' ] as $kind ) {
			foreach ( [ 'html', 'plain' ] as $type ) {
				$cases[ "$kind $type" ] = [ $kind, $type ];
			}
		}
		return $cases;
	}

	/**
	 * @testdox 三種信都有訂單編號、取貨門市與門市地址
	 * @dataProvider provide_mail_kinds
	 *
	 * @param string $kind 信件
	 * @param string $type 格式
	 */
	public function test_mail_shows_order_and_store( string $kind, string $type ) {
		add_filter( 'woocommerce_order_number', static fn( $number ) => 'TW-' . $number );
		$order = $this->set_store( $this->create_order( 'ry-at-cvs' ), '建盛門市', '台北市中正區重慶南路一段122號' );
		$text  = wp_strip_all_tags( $this->render( $kind, $type, $order ) );

		$this->assertStringContainsString( '訂單編號：TW-' . $order->get_id(), $text );
		$this->assertStringContainsString( '取貨門市：建盛門市', $text );
		$this->assertStringContainsString( '門市地址：台北市中正區重慶南路一段122號', $text );
	}

	/**
	 * @testdox 沒有門市資料時整行不顯示
	 * @dataProvider provide_mail_kinds
	 *
	 * @param string $kind 信件
	 * @param string $type 格式
	 */
	public function test_mail_omits_empty_lines( string $kind, string $type ) {
		$order   = $this->create_order( 'ry-at-cvs' );
		$content = $this->render( $kind, $type, $order );
		$this->assertStringContainsString( '訂單編號：', $content );
		$this->assertStringNotContainsString( '取貨門市：', $content );
		$this->assertStringNotContainsString( '門市地址：', $content );

		// 只有名稱、沒有地址
		$content = $this->render( $kind, $type, $this->set_store( $order, '建盛門市', ' ' ) );
		$this->assertStringContainsString( '取貨門市：', $content );
		$this->assertStringNotContainsString( '門市地址：', $content );
	}

	/**
	 * @testdox 門市資料會跳脫，不會變成 HTML
	 * @dataProvider provide_mail_kinds
	 *
	 * @param string $kind 信件
	 * @param string $type 格式
	 */
	public function test_mail_escapes_store( string $kind, string $type ) {
		$order   = $this->set_store( $this->create_order( 'ry-at-cvs' ), '<script>alert(1)</script>門市', '<img src=x onerror=alert(2)>路1號' );
		$content = $this->render( $kind, $type, $order );
		$this->assertStringNotContainsString( '<script>alert(1)', $content );
		$this->assertStringNotContainsString( '<img src=x', $content );
		$this->assertStringContainsString( '路1號', $content );
	}

	/**
	 * @testdox 佈景主題覆寫舊的到店通知樣板時，三種信內容正常，到店通知仍用覆寫版
	 * @dataProvider provide_mail_kinds
	 *
	 * @param string $kind 信件
	 * @param string $type 格式
	 */
	public function test_theme_override_of_old_template( string $kind, string $type ) {
		// 模擬佈景主題的 woocommerce/emails/(plain/)customer-cvs-store.php；舊版樣板不認得新參數
		$file = wp_tempnam( 'customer-cvs-store' );
		file_put_contents( $file, '<?php echo "THEME-OVERRIDE " . $email_heading . $order->get_id();' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter(
			'woocommerce_locate_template',
			static fn( $template, $name ) => in_array( $name, [ 'emails/customer-cvs-store.php', 'emails/plain/customer-cvs-store.php' ], true ) ? $file : $template,
			10,
			2
		);
		$order   = $this->set_store( $this->create_order( 'ry-at-cvs' ), '建盛門市', '台北市' );
		$content = $this->render( $kind, $type, $order );
		$this->assertStringNotContainsString( 'THEME-OVERRIDE', $content );
		$this->assertStringContainsString( '取貨門市：', $content );

		$store             = new RY_ECPay_Shipping_Email_Customer_CVS_Store();
		$store->object     = $order;
		$store->email_type = $type;
		$this->assertStringContainsString( 'THEME-OVERRIDE', $store->get_content() );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * @testdox 商品明細比照到店通知：有商品的訂單也不列明細
	 */
	public function test_no_order_table_same_as_arrival_mail() {
		$product = new WC_Product_Simple();
		$product->set_name( '測試保溫杯' );
		$product->set_regular_price( '500' );
		$product->save();
		$order = $this->create_order( 'ry-at-cvs' );
		$order->add_product( $product, 2 );
		$order->save();

		$store             = new RY_ECPay_Shipping_Email_Customer_CVS_Store();
		$store->object     = $order;
		$store->email_type = 'html';
		$this->assertStringNotContainsString( '測試保溫杯', $store->get_content() );
		$this->assertStringNotContainsString( '測試保溫杯', $this->render( 'remind', 'html', $order ) );
	}

	// ------------------------------------------------------------------
	// 設定
	// ------------------------------------------------------------------

	/**
	 * @testdox 取貨天數只接受 1 到 30 的整數，空白照存
	 * @dataProvider provide_days_input
	 *
	 * @param string $input    輸入
	 * @param string $expected 儲存值
	 */
	public function test_days_setting_validation( string $input, string $expected ) {
		$this->assertSame( $expected, RY_ECPay_Shipping_Pickup_Reminder::sanitize_days_setting( $input, [ 'title' => '全家 取貨天數' ], $input ) );
	}

	/**
	 * 天數輸入
	 */
	public function provide_days_input(): array {
		return [ [ '', '' ], [ ' 7 ', '7' ], [ '07', '7' ], [ '1', '1' ], [ '30', '30' ], [ '0', '' ], [ '31', '' ], [ '-3', '' ], [ '6.5', '' ], [ 'abc', '' ] ];
	}

	/**
	 * @testdox 設定欄位預設關閉、天數預設空白
	 */
	public function test_settings_defaults() {
		$settings = array_column( RY_ECPay_Shipping_Pickup_Reminder::get_settings(), null, 'id' );
		$this->assertSame( 'no', $settings['RY_WT_ecpay_shipping_pickup_reminder']['default'] );
		foreach ( [ '711', '711_freeze', 'family', 'hilife', 'okmart' ] as $carrier ) {
			$this->assertSame( '', $settings[ 'RY_WT_ecpay_shipping_pickup_days_' . $carrier ]['default'] );
		}
	}
}
