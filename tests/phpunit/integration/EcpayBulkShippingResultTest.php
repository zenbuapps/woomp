<?php
/**
 * 綠界批次取號結果整合測試（issue #204）
 *
 * 全程以 pre_http_request 攔截送往綠界的請求。查無訂單的假回應依綠界測試環境實測：
 * HTTP 500，內容為「0|找不到訂單」。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @group shipping
 * @group ecpay
 */
class EcpayBulkShippingResultTest extends WP_UnitTestCase {

	/** @var WC_Order[] */
	private $orders = [];

	/** @var array 送往建單 API 的請求 */
	private $creates = [];

	/** @var array 送往查詢 API 的請求 */
	private $queries = [];

	/** @var callable 建單 API 的假回應 */
	private $on_create;

	/** @var callable 查詢 API 的假回應 */
	private $on_query;

	/** @var int */
	private $logistics_id = 7000;

	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'RY_ECPay_Shipping_Api' ) ) {
			$this->markTestSkipped( '綠界物流模組未載入' );
		}
		require_once RY_WT_PLUGIN_DIR . 'woocommerce/shipping/ecpay/includes/ecpay-shipping-admin.php';
		// WP_UnitTestCase 每個測試後會還原 hook，所以每次重新註冊。
		RY_ECPay_Shipping_admin::init();
		add_action( 'wmp_get_ecpay_cvs_code', [ 'RY_ECPay_Shipping_Api', 'get_code' ], 10, 2 );

		$this->on_create = fn( $body ) => $this->created( $body );
		$this->on_query  = fn() => $this->http( 500, '0|找不到訂單' );
		add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 3 );
		wp_set_current_user( $this->create_manager() );
		set_current_screen( 'edit-shop_order' );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10 );
		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}
		$this->orders = [];
		unset( $_GET['action'], $_POST['job'], $_POST['do'], $_POST['nonce'], $_REQUEST['nonce'] );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	// ---------------------------------------------------------------- 輔助

	private function create_manager(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user_id )->add_cap( 'edit_shop_orders' );
		return $user_id;
	}

	public function fake_ecpay( $preempt, $args, $url ) {
		if ( false === strpos( $url, 'ecpay.com.tw' ) ) {
			return $preempt;
		}
		$body = $args['body'];
		if ( is_string( $body ) ) {
			$pairs = [];
			foreach ( explode( '&', $body ) as $pair ) {
				[ $key, $value ] = explode( '=', $pair, 2 );
				$pairs[ $key ]   = $value;
			}
			$body = $pairs;
		}
		if ( false !== strpos( $url, 'QueryLogisticsTradeInfo' ) ) {
			$this->queries[] = $body;
			return ( $this->on_query )( $body );
		}
		$this->creates[] = $body;
		return ( $this->on_create )( $body );
	}

	private function http( int $code, string $body ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	private function timeout(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	private function created( array $body ): array {
		$id = ++$this->logistics_id;
		return $this->http( 200, "1|AllPayLogisticsID={$id}&BookingNote=&CheckMacValue=X&CVSPaymentNo=P{$id}&CVSValidationNo=1234&GoodsAmount={$body['GoodsAmount']}&LogisticsSubType=UNIMARTC2C&LogisticsType=CVS&MerchantID=2000933&MerchantTradeNo={$body['MerchantTradeNo']}&RtnCode=300&RtnMsg=訂單處理中(綠界已收到訂單資料)" );
	}

	/** 查詢 API 的成功回應，欄位依綠界測試環境實測；品名含 + 以確認沒有被 urldecode */
	private function found( array $body, string $trade_no = '' ): array {
		[ $merchant_id, $key, $iv ] = RY_ECPay_Shipping::get_ecpay_api_info();
		$id   = ++$this->logistics_id;
		$info = [
			'ActualWeight'      => 'null',
			'AllPayLogisticsID' => (string) $id,
			'BookingNote'       => '',
			'CollectionAmount'  => '0',
			'CVSPaymentNo'      => 'Q' . $id,
			'CVSValidationNo'   => '5678',
			'GoodsAmount'       => '100',
			'GoodsName'         => '測試+商品 50%25',
			'LogisticsStatus'   => '300',
			'LogisticsType'     => 'CVS_UNIMARTC2C',
			'MerchantID'        => $merchant_id,
			'MerchantTradeNo'   => $trade_no ?: $body['MerchantTradeNo'],
			'TradeDate'         => '2026/12/27 10:18:17',
		];
		$method = new ReflectionMethod( RY_ECPay_Shipping_Api::class, 'generate_check_value' );
		$method->setAccessible( true );
		$info['CheckMacValue'] = $method->invoke( null, $info, $key, $iv, 'md5' );
		$pairs                 = [];
		foreach ( $info as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		return $this->http( 200, implode( '&', $pairs ) );
	}

	private function create_order( string $method_id = 'ry_ecpay_shipping_cvs_711', int $no_count = 0, bool $has_no = false ): WC_Order {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Shipping();
		$item->set_method_id( $method_id );
		$item->set_method_title( '物流' );
		if ( $no_count ) {
			$item->add_meta_data( 'no_count', $no_count );
		}
		$order->add_item( $item );
		$order->set_total( 100 );
		if ( $has_no ) {
			$order->update_meta_data( '_ecpay_shipping_info', [ '99' => [ 'ID' => '99' ] ] );
		}
		$order->save();
		$this->orders[] = $order;
		return $order;
	}

	private function bulk( array $orders, string $action = 'get_new_ecpay_no' ): string {
		$ids = array_map( fn( $order ) => is_object( $order ) ? $order->get_id() : $order, $orders );
		return (string) RY_ECPay_Shipping_admin::handle_bulk_order_status_update( 'https://example.org/list', $action, $ids );
	}

	private function notice(): string {
		ob_start();
		RY_ECPay_Shipping_Bulk::show_notices();
		return (string) ob_get_clean();
	}

	private function text( string $html ): string {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
	}

	private function info( WC_Order $order ): array {
		return (array) ( wc_get_order( $order->get_id() )->get_meta( '_ecpay_shipping_info' ) ?: [] );
	}

	private function notes( WC_Order $order ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}

	private function attempts( WC_Order $order ): array {
		return (array) wc_get_order( $order->get_id() )->get_meta( RY_ECPay_Shipping_Api::ATTEMPTS_META );
	}

	/** 目前登入者的批次工作 */
	private function jobs(): array {
		global $wpdb;
		return array_filter(
			get_user_meta( get_current_user_id() ),
			fn( $key ) => 0 === strpos( $key, $wpdb->get_blog_prefix() . 'woomp_ecpay_bulk_' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/** 呼叫 AJAX handler，回傳 JSON */
	private function ajax( string $job_id, string $task = 'run', ?string $nonce = null ): array {
		$_POST['job']      = $job_id;
		$_POST['do']       = $task;
		$_REQUEST['nonce'] = $nonce ?? wp_create_nonce( 'woomp_ecpay_bulk_shipping' );
		$die               = fn() => function ( $message = '' ) {
			throw new WPDieException( (string) $message );
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die, 99 );
		ob_start();
		try {
			RY_ECPay_Shipping_Bulk::handle_ajax();
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		}
		$output = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die, 99 );
		return json_decode( $output, true ) ?? [ 'die' => $message ?? '' ];
	}

	private function job_id( string $html ): string {
		$this->assertSame( 1, preg_match( '/data-job="([a-z0-9]+)"/', $html, $match ) );
		return $match[1];
	}

	/** 直接改寫工作，用來模擬中途斷掉或做到一半 */
	private function edit_job( callable $edit ): void {
		global $wpdb;
		$key = array_key_first( $this->jobs() );
		update_user_meta( get_current_user_id(), $key, $edit( get_user_meta( get_current_user_id(), $key, true ) ) );
	}

	// ---------------------------------------------------------------- 結果訊息

	public function test_全部成功只顯示一行且看過就消失() {
		$orders = [ $this->create_order(), $this->create_order() ];

		$this->assertSame( 'https://example.org/list', $this->bulk( $orders ) );
		$html = $this->notice();

		$this->assertSame( '綠界取號：2 張成功。 關閉這則訊息', str_replace( '。關', '。 關', $this->text( $html ) ) );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringNotContainsString( '<li>', $html );
		$this->assertCount( 2, $this->creates );
		$this->assertCount( 0, $this->queries );
		$this->assertSame( '', $this->notice(), '重新整理後不再顯示，也不會再送出' );
		$this->assertCount( 2, $this->creates );
	}

	public function test_失敗跳過與非綠界分開列出() {
		$ok      = $this->create_order();
		$bad     = $this->create_order();
		$has_no  = $this->create_order( 'ry_ecpay_shipping_cvs_711', 0, true );
		$other   = $this->create_order( 'flat_rate' );
		$bad_id  = $bad->get_id();
		$default = $this->on_create;

		$this->on_create = fn( $body ) => 0 === strpos( $body['MerchantTradeNo'], $bad_id . 'TS' )
			? $this->http( 200, '10500036|收件人姓名<script>alert(1)</script>請設定' )
			: $default( $body );

		$this->bulk( [ $ok, $has_no, $other, $bad ] );
		$html = $this->notice();
		$text = $this->text( $html );

		$this->assertStringContainsString( '綠界取號：1 張成功、1 張失敗、1 張已有單號所以跳過、1 張不是綠界物流所以沒有取號。', $text );
		$this->assertStringContainsString( '#' . $bad_id . '</a> 失敗：綠界回覆「收件人姓名&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '已有單號：#' . $has_no->get_id() . '。要多取一張，請到該訂單單獨操作。', $text );
		$this->assertStringContainsString( '不是綠界物流：#' . $other->get_id() . '。', $text );
		$this->assertLessThan( strpos( $text, '已有單號：' ), strpos( $text, '#' . $bad_id ), '失敗排在跳過前面' );
		$this->assertStringContainsString( esc_url( $bad->get_edit_order_url() ), $html );
		$this->assertStringContainsString( '收件人姓名', $this->notes( $bad ) );
		$this->assertCount( 2, $this->creates, '已有單號與非綠界物流不送出' );
		$this->assertSame( $html, $this->notice(), '有失敗時重新整理仍看得到' );
		$this->assertCount( 2, $this->creates );
	}

	/** @dataProvider provide_actions */
	public function test_兩個批次動作都跳過已有單號( string $action, string $collection ) {
		$has_no = $this->create_order( 'ry_ecpay_shipping_cvs_711', 0, true );
		$new    = $this->create_order();

		$this->bulk( [ $has_no, $new ], $action );

		$this->assertCount( 1, $this->creates );
		$this->assertSame( $collection, $this->creates[0]['IsCollection'] );
		$this->assertCount( 1, $this->info( $has_no ) );
		$text = $this->text( $this->notice() );
		$this->assertStringContainsString( '1 張成功、1 張已有單號所以跳過。', $text );
	}

	public function provide_actions(): array {
		return [
			'一般'   => [ 'get_new_ecpay_no', 'N' ],
			'代收貨款' => [ 'get_new_ecpay_no_cod', 'Y' ],
		];
	}

	public function test_刪除單號後可以再批次取號() {
		$order = $this->create_order();
		$order->update_meta_data( '_ecpay_shipping_info', [] );
		$order->save();
		$this->bulk( [ $order ] );
		$this->assertCount( 1, $this->info( $order ) );
	}

	public function test_超過十張失敗其餘收合() {
		$orders = [];
		for ( $i = 0; $i < 12; $i++ ) {
			$orders[] = $this->create_order();
		}
		$this->on_create = fn() => $this->http( 200, '0|門市代碼錯誤' );
		$this->bulk( $orders );
		$html = $this->notice();

		$this->assertStringContainsString( '12 張失敗', $html );
		$this->assertSame( 12, substr_count( $html, '<li>' ) );
		[ $shown, $folded ] = explode( '<details', $html );
		$this->assertSame( 10, substr_count( $shown, '<li>' ) );
		$this->assertStringContainsString( '顯示其餘 2 張', $folded );
	}

	public function test_找不到的訂單列為失敗() {
		$this->bulk( [ 99999999 ] );
		$this->assertStringContainsString( '#99999999 失敗：找不到這張訂單', $this->text( $this->notice() ) );
	}

	public function test_多件部分成功如實顯示() {
		$order   = $this->create_order( 'ry_ecpay_shipping_cvs_711', 3 );
		$default = $this->on_create;

		$this->on_create = fn( $body ) => 2 === count( $this->creates ) ? $this->http( 200, '0|系統忙碌' ) : $default( $body );
		$this->bulk( [ $order ] );

		$this->assertCount( 3, $this->creates );
		$this->assertCount( 2, $this->info( $order ) );
		$text = $this->text( $this->notice() );
		$this->assertStringContainsString( '1 張只取到部分單號', $text );
		$this->assertStringContainsString( '3 件只取到 2 件：綠界回覆「系統忙碌」', $text );
	}

	public function test_多件的代收那件失敗會提醒() {
		$order   = $this->create_order( 'ry_ecpay_shipping_cvs_711', 2 );
		$default = $this->on_create;

		$this->on_create = fn( $body ) => 'Y' === $body['IsCollection'] ? $this->http( 200, '0|系統忙碌' ) : $default( $body );
		$this->bulk( [ $order ], 'get_new_ecpay_no_cod' );

		$this->assertStringContainsString( '請確認代收金額', $this->notice() );
	}

	// ---------------------------------------------------------------- 沒有明確結果

	/** @dataProvider provide_no_answer */
	public function test_沒有明確結果且確認沒建單才算失敗( $response, string $reason ) {
		$order           = $this->create_order();
		$this->on_create = fn() => is_array( $response ) ? $this->http( ...$response ) : $this->timeout();

		$this->bulk( [ $order ] );

		$this->assertCount( 1, $this->creates );
		$this->assertCount( 1, $this->queries );
		$this->assertSame( $this->creates[0]['MerchantTradeNo'], $this->queries[0]['MerchantTradeNo'] );
		$this->assertArrayNotHasKey( 'AllPayLogisticsID', $this->queries[0] );
		$text = $this->text( $this->notice() );
		$this->assertStringContainsString( '1 張失敗', $text );
		$this->assertStringContainsString( $reason, $text );
		$this->assertStringContainsString( '確認沒有建立物流單，可以重新取號', $text );
		$this->assertStringContainsString( $reason, $this->notes( $order ) );
		$this->assertSame( [], $this->info( $order ) );
	}

	/** @dataProvider provide_no_answer */
	public function test_沒有明確結果但綠界已建單會補存單號( $response ) {
		$order           = $this->create_order();
		$this->on_create = fn() => is_array( $response ) ? $this->http( ...$response ) : $this->timeout();
		$this->on_query  = fn( $body ) => $this->found( $body );
		$hooked          = [];
		$listener        = function ( $result, $info ) use ( &$hooked ) {
			$hooked[] = [ $result['RtnCode'], $info['PaymentNo'] ];
		};
		add_action( 'ry_ecpay_shipping_get_cvs_no', $listener, 10, 2 );

		$this->bulk( [ $order ], 'get_new_ecpay_no_cod' );
		remove_action( 'ry_ecpay_shipping_get_cvs_no', $listener, 10 );

		$this->assertStringContainsString( '1 張成功', $this->notice() );
		$info = $this->info( $order );
		$this->assertCount( 1, $info );
		$info = reset( $info );
		$this->assertSame( 'CVS', $info['LogisticsType'] );
		$this->assertSame( 'UNIMARTC2C', $info['LogisticsSubType'] );
		$this->assertSame( '5678', $info['ValidationNo'] );
		$this->assertSame( 300, $info['status'] );
		$this->assertSame( 'Y', $info['IsCollection'] );
		$this->assertSame( 100, $info['amount'] );
		$this->assertSame( '2026-12-27T10:18:17+08:00', $info['create'] );
		$this->assertSame( [ [ '300', $info['PaymentNo'] ] ], $hooked );
		$this->assertCount( 1, $this->creates );
	}

	/** @dataProvider provide_no_answer */
	public function test_查不出來標為結果不明( $response, string $reason ) {
		$order           = $this->create_order();
		$this->on_create = fn() => is_array( $response ) ? $this->http( ...$response ) : $this->timeout();
		$this->on_query  = fn() => $this->timeout();

		$this->bulk( [ $order ] );

		$text = $this->text( $this->notice() );
		$this->assertStringContainsString( '1 張結果不明', $text );
		$this->assertStringContainsString( $reason, $text );
		$this->assertStringContainsString( '請先到綠界後台確認', $text );
		$this->assertStringNotContainsString( 'data-do="resume"', $this->notice(), '不提供重試按鈕' );
		$this->assertStringContainsString( $this->creates[0]['MerchantTradeNo'], $this->notes( $order ) );
	}

	public function provide_no_answer(): array {
		return [
			'逾時'   => [ null, '連線綠界逾時或中斷' ],
			'500'  => [ [ 500, 'Internal Server Error' ], '綠界系統異常（HTTP 500）' ],
			'空白'   => [ [ 200, '' ], '無法判讀' ],
			'HTML' => [ [ 200, '<html>維護中|請稍後</html>' ], '無法判讀' ],
			'缺欄位' => [ [ 200, '1|RtnCode=300' ], '無法判讀' ],
		];
	}

	/** @dataProvider provide_bad_query */
	public function test_查詢回應不可信時不可當成有或沒有建單( callable $respond ) {
		$order           = $this->create_order();
		$this->on_create = fn() => $this->timeout();
		$this->on_query  = $respond->bindTo( $this, self::class );

		$this->bulk( [ $order ] );

		$this->assertStringContainsString( '結果不明', $this->notice() );
		$this->assertSame( [], $this->info( $order ) );
	}

	public function provide_bad_query(): array {
		return [
			'時間戳過期' => [ fn() => $this->http( 200, '0|TimeStamp Is Expired' ) ],
			'500 頁面' => [ fn() => $this->http( 500, 'Internal Server Error' ) ],
			'別筆交易'  => [ fn( $body ) => $this->found( $body, 'OTHERTRADE' ) ],
			'驗章不符'  => [
				function ( $body ) {
					$response         = $this->found( $body );
					$response['body'] = str_replace( 'CVSPaymentNo=Q', 'CVSPaymentNo=Z', $response['body'] );
					return $response;
				},
			],
		];
	}

	public function test_送出前就存下交易編號() {
		$order           = $this->create_order();
		$saved           = null;
		$this->on_create = function ( $body ) use ( $order, &$saved ) {
			$saved = $this->attempts( $order )[ $body['MerchantTradeNo'] ]['status'] ?? null;
			return $this->created( $body );
		};
		$this->bulk( [ $order ] );
		$this->assertSame( 'sending', $saved );
		$this->assertSame( [ 'success' ], array_column( $this->attempts( $order ), 'status' ) );
	}

	public function test_結果不明的訂單再次批次不會重建() {
		$order           = $this->create_order();
		$this->on_create = fn() => $this->timeout();
		$this->on_query  = fn() => $this->timeout();
		$this->bulk( [ $order ] );
		$this->bulk( [ $order ] );
		$this->bulk( [ $order ], 'get_new_ecpay_no_cod' );
		RY_ECPay_Shipping_Api::get_code( $order->get_id() );
		$this->assertCount( 1, $this->creates, '仍查不出來就不可再建單' );

		$this->on_query = fn( $body ) => $this->found( $body );
		$this->bulk( [ $order ] );
		$this->assertCount( 1, $this->creates, '查到了就補存，不建新的' );
		$this->assertCount( 1, $this->info( $order ) );
	}

	public function test_剛確認沒建單後綠界才建好也不會重複() {
		$order           = $this->create_order();
		$this->on_create = fn() => $this->timeout();
		$this->bulk( [ $order ] );
		$this->on_query = fn( $body ) => $this->found( $body );
		$this->bulk( [ $order ] );
		$this->assertCount( 1, $this->creates );
		$this->assertCount( 1, $this->info( $order ) );
	}

	public function test_確認沒建單後可以重新取號() {
		$order           = $this->create_order();
		$default         = $this->on_create;
		$this->on_create = fn() => $this->timeout();
		$this->bulk( [ $order ] );
		$this->on_create = $default;
		$this->bulk( [ $order ] );
		$this->assertCount( 2, $this->creates );
		$this->assertCount( 1, $this->info( $order ) );
	}

	public function test_結果不明可由店家確認後從單張訂單繼續() {
		global $theorder;
		$order           = $this->create_order();
		$default         = $this->on_create;
		$theorder        = wc_get_order( $order->get_id() );
		$this->assertArrayNotHasKey( 'woomp_ecpay_confirm_retry', RY_ECPay_Shipping_admin::add_order_actions( [] ) );

		$this->on_create = fn() => $this->timeout();
		$this->on_query  = fn() => $this->timeout();
		$this->bulk( [ $order ], 'get_new_ecpay_no_cod' );

		$theorder = wc_get_order( $order->get_id() );
		$actions  = RY_ECPay_Shipping_admin::add_order_actions( [] );
		$this->assertArrayHasKey( 'woomp_ecpay_confirm_retry', $actions );
		$this->assertArrayHasKey( 'get_new_ecpay_no', $actions );

		$this->on_create = $default;
		do_action( 'woocommerce_order_action_woomp_ecpay_confirm_retry', $theorder );
		$this->assertCount( 2, $this->creates );
		$this->assertSame( 'Y', $this->creates[1]['IsCollection'], '沿用上次的代收設定' );
		$this->assertCount( 1, $this->info( $order ) );
		$this->assertStringContainsString( '已由操作者確認', $this->notes( $order ) );

		$theorder = wc_get_order( $order->get_id() );
		$this->assertArrayNotHasKey( 'woomp_ecpay_confirm_retry', RY_ECPay_Shipping_admin::add_order_actions( [] ) );
		$theorder = null;
	}

	public function test_多件中途結果不明就停止且補存後仍顯示不足() {
		$order           = $this->create_order( 'ry_ecpay_shipping_cvs_711', 3 );
		$this->on_create = fn() => $this->timeout();
		$this->on_query  = fn() => $this->timeout();
		$this->bulk( [ $order ] );
		$this->assertCount( 1, $this->creates );
		$this->assertStringContainsString( '其餘 2 件沒有送出', $this->notice() );

		$this->on_query = fn( $body ) => $this->found( $body );
		$this->bulk( [ $order ] );
		$this->assertStringContainsString( '3 件只取到 1 件', $this->notice() );
	}

	// ---------------------------------------------------------------- 單張與自動取號

	public function test_單張訂單動作已有單號仍可再取一張() {
		$order = $this->create_order( 'ry_ecpay_shipping_cvs_711', 0, true );
		do_action( 'woocommerce_order_action_get_new_ecpay_no', wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $this->creates );
		$this->assertCount( 2, $this->info( $order ) );
	}

	public function test_自動取號失敗也留備註() {
		$order           = $this->create_order();
		$this->on_create = fn() => $this->http( 503, '' );
		do_action( 'wmp_get_ecpay_cvs_code', $order->get_id() );
		$this->assertStringContainsString( 'HTTP 503', $this->notes( $order ) );
	}

	public function test_get_code回傳值維持不變() {
		$this->assertFalse( RY_ECPay_Shipping_Api::get_code( 99999999 ) );
		$this->assertNull( RY_ECPay_Shipping_Api::get_code( $this->create_order()->get_id() ) );
	}

	public function test_另一個請求正在取號時不重複送出() {
		$order = $this->create_order();
		$name  = 'woomp_ecpay_shipping_lock_' . $order->get_id();
		$lock  = RY_ECPay_Shipping_Api::acquire_lock( $name, 60 );
		$this->bulk( [ $order ] );
		$this->assertCount( 0, $this->creates );
		$this->assertStringContainsString( '沒有重複送出', $this->notice() );

		RY_ECPay_Shipping_Api::release_lock( $name, 'someone-else' );
		$this->assertSame( '', RY_ECPay_Shipping_Api::acquire_lock( $name, 60 ), '不可釋放別人的鎖' );
		RY_ECPay_Shipping_Api::release_lock( $name, $lock );

		RY_ECPay_Shipping_Api::acquire_lock( $name, -1 );
		$this->bulk( [ $order ] );
		$this->assertCount( 1, $this->creates, '逾時的鎖可以搶回' );
	}

	public function test_複製訂單帶來的取號紀錄不採用() {
		$order           = $this->create_order();
		$this->on_create = fn() => $this->timeout();
		$this->on_query  = fn() => $this->timeout();
		$this->bulk( [ $order ] );
		$copy = $this->create_order();
		$copy->update_meta_data( RY_ECPay_Shipping_Api::ATTEMPTS_META, $this->attempts( $order ) );
		$copy->save();
		$this->assertTrue( RY_ECPay_Shipping_Api::has_unknown_attempt( wc_get_order( $order->get_id() ) ) );
		$this->assertFalse( RY_ECPay_Shipping_Api::has_unknown_attempt( wc_get_order( $copy->get_id() ) ) );
	}

	// ---------------------------------------------------------------- 分批、權限

	public function test_連續結果不明先暫停並可繼續() {
		$orders = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$orders[] = $this->create_order();
		}
		$default         = $this->on_create;
		$this->on_create = fn() => $this->timeout();
		$this->on_query  = fn() => $this->timeout();
		$this->bulk( $orders );
		$this->assertCount( 3, $this->creates );
		$html = $this->notice();
		$this->assertStringContainsString( 'data-state="paused"', $html );
		$this->assertStringContainsString( '還有 2 張沒有送出', $html );

		$this->on_create = $default;
		$job_id          = $this->job_id( $html );
		$this->ajax( $job_id );
		$this->assertCount( 3, $this->creates, '暫停時不會自己繼續' );
		$result = $this->ajax( $job_id, 'resume' );
		$this->assertCount( 5, $this->creates );
		$this->assertStringContainsString( '2 張成功、3 張結果不明', $this->text( $result['data']['html'] ) );
		$this->assertStringContainsString( 'data-state="done"', $result['data']['html'] );

		$this->assertSame( '', $this->ajax( $job_id, 'close' )['data']['html'] );
		$this->assertSame( '', $this->notice() );
	}

	public function test_中途斷掉後接著做不會重複取號() {
		$orders = [ $this->create_order(), $this->create_order(), $this->create_order() ];
		$this->bulk( [ $this->create_order( 'flat_rate' ), $orders[0] ] );
		$this->edit_job(
			function ( $job ) use ( $orders ) {
				// 第一張已取到單號但沒記到結果就斷掉，後兩張還沒開始。
				array_pop( $job['results'] );
				$job['total']   = 4;
				$job['current'] = [
					'id'     => $orders[0]->get_id(),
					'had_no' => false,
				];
				$job['queue']   = [ $orders[1]->get_id(), $orders[2]->get_id() ];
				return $job;
			}
		);
		$html = $this->notice();
		$this->assertStringContainsString( 'data-state="running"', $html );
		$this->assertStringContainsString( '已處理 1／4 張', $html );

		$result = $this->ajax( $this->job_id( $html ) );
		$this->assertCount( 3, $this->creates );
		$this->assertCount( 1, $this->info( $orders[0] ) );
		$this->assertStringContainsString( '3 張成功、1 張不是綠界物流', $this->text( $result['data']['html'] ) );
	}

	public function test_太久沒有進度不會自動繼續() {
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		$order = $this->create_order();
		$this->edit_job(
			function ( $job ) use ( $order ) {
				$job['queue']   = [ $order->get_id() ];
				$job['updated'] = time() - 700;
				return $job;
			}
		);
		$this->assertStringContainsString( 'data-state="paused"', $this->notice() );
		$this->edit_job(
			function ( $job ) {
				$job['updated'] = time() - DAY_IN_SECONDS - 10;
				return $job;
			}
		);
		$this->assertSame( '', $this->notice() );
		$this->assertCount( 0, $this->jobs() );
	}

	public function test_結果只有操作者看得到且要權限() {
		$owner = get_current_user_id();
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		$job_id = $this->job_id( $this->notice() );

		wp_set_current_user( $this->create_manager() );
		$this->assertSame( '', $this->notice() );
		$this->assertSame( '', $this->ajax( $job_id, 'close' )['data']['html'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->bulk( [ $this->create_order() ] );
		$this->assertCount( 0, $this->creates, '沒有權限不送出' );
		$this->assertFalse( $this->ajax( $job_id )['success'] );

		wp_set_current_user( $owner );
		$this->assertSame( [ 'die' => '-1' ], $this->ajax( $job_id, 'close', 'bad' ) );
		$this->assertNotSame( '', $this->notice(), '別人不能關掉' );
	}

	public function test_新的批次取代上一批已完成的結果但保留未完成的() {
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		$this->assertSame( 1, substr_count( $this->notice(), 'data-job=' ) );

		$this->edit_job(
			function ( $job ) {
				$job['queue'] = [ 99999999 ];
				return $job;
			}
		);
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		$this->assertSame( 2, substr_count( $this->notice(), 'data-job=' ) );
	}

	public function test_隱藏選單不會在轉址前輸出錯誤() {
		// PHP 8.1 起 add_submenu_page( null ) 會輸出 Deprecated，讓批次操作後的轉址失效。
		RY_ECPay_Shipping_admin::admin_menu();
		global $submenu;
		$this->assertSame( 'ry_print_ecpay_shipping', $submenu[''][0][2] ?? '' );
		$this->assertSame( 'admin_page_ry_print_ecpay_shipping', get_plugin_page_hookname( 'ry_print_ecpay_shipping', '' ) );
	}

	public function test_只在訂單列表顯示() {
		$this->bulk( [ $this->create_order( 'flat_rate' ) ] );
		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->notice() );
		set_current_screen( 'woocommerce_page_wc-orders' );
		$this->assertNotSame( '', $this->notice() );
		$_GET['action'] = 'edit';
		$this->assertSame( '', $this->notice() );
	}
}
