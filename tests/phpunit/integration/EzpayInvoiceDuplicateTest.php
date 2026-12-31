<?php
/**
 * ezPay 電子發票重複開立整合測試（issue #202）
 *
 * 用假的 ezPay 平台取代真正的 API。平台會依自訂編號記住開過的發票，
 * 並可模擬「開立了但回應遺失」「沒有開立也沒有回應」「等待回應時另一個請求進來」。
 *
 * 兩個真實 PHP 行程同時開立的測試在 tests/standalone/ezpay-invoice-concurrency.php。
 *
 * 對應規格：specs/ezpay-invoice-issue.feature
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPEZPAYINVOICE\APIs\EzPayClient;
use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;
use WOOMPEZPAYINVOICE\APIs\InvoiceLock;
use WOOMPEZPAYINVOICE\ShopOrder\Admin;
use WOOMPEZPAYINVOICE\ShopOrder\Ajax;

/**
 * 假的 ezPay 平台
 */
final class Woomp_Fake_Ezpay_Platform {

	/** @var string 商店代號 */
	public $merchantID = 'M1';

	/** @var bool 正式環境 */
	public $isProduction = true;

	/** @var array<string, object> 自訂編號 → 發票 */
	public $invoices = [];

	/** @var array<int, array> 收到的開立參數 */
	public $created = [];

	/** @var array<int, array> 收到的查詢參數 */
	public $queries = [];

	/** @var string 開立時的行為：ok、lost（開了但沒回應）、dead（沒開也沒回應）、或 ezPay 錯誤代碼 */
	public $create_mode = 'ok';

	/** @var string 查詢時的行為：ok、dead、或 ezPay 錯誤代碼 */
	public $info_mode = 'ok';

	/** @var callable|null 等待 ezPay 回應期間執行（模擬延遲時另一個請求進來） */
	public $while_waiting;

	/** @var object|null */
	private $response;

	public function create( $data ) {
		$this->created[] = $data;
		if ( $this->while_waiting ) {
			$callback            = $this->while_waiting;
			$this->while_waiting = null;
			$callback();
		}
		if ( 'dead' === $this->create_mode ) {
			throw new Exception( 'cURL error 28: timed out' );
		}
		if ( ! in_array( $this->create_mode, [ 'ok', 'lost' ], true ) ) {
			$this->response = self::reply( $this->create_mode, '錯誤' );
			return $this;
		}

		$no = $data['MerchantOrderNo'];
		if ( isset( $this->invoices[ $no ] ) ) {
			$this->response = self::reply( 'LIB10003', '商店自訂編號重覆' );
			return $this;
		}
		$this->invoices[ $no ] = (object) [
			'MerchantOrderNo' => $no,
			'InvoiceNumber'   => sprintf( 'AB%08d', count( $this->invoices ) + 1 ),
			'RandomNum'       => '0991',
			'TotalAmt'        => (string) (int) $data['TotalAmt'],
			'CreateTime'      => '2026-12-27 10:00:00',
			'InvoiceStatus'   => '1',
		];
		if ( 'lost' === $this->create_mode ) {
			throw new Exception( 'cURL error 28: timed out' );
		}
		$this->response = self::reply( 'SUCCESS', '電子發票開立成功', $this->invoices[ $no ] );
		return $this;
	}

	public function info( $data ) {
		$this->queries[] = $data;
		if ( 'dead' === $this->info_mode ) {
			throw new Exception( 'cURL error 7: refused' );
		}
		if ( 'ok' !== $this->info_mode ) {
			$this->response = self::reply( $this->info_mode, '錯誤' );
			return $this;
		}
		$found = null;
		foreach ( $this->invoices as $invoice ) {
			if ( 1 === $data['SearchType']
				? $invoice->MerchantOrderNo === $data['MerchantOrderNo'] && $invoice->TotalAmt === $data['TotalAmt']
				: $invoice->InvoiceNumber === $data['InvoiceNumber'] ) {
				$found = $invoice;
			}
		}
		$this->response = $found ? self::reply( 'SUCCESS', '查詢成功', $found ) : self::reply( 'INV20006', '查無發票資料' );
		return $this;
	}

	public function invalid( $data ) {
		foreach ( $this->invoices as $invoice ) {
			if ( $invoice->InvoiceNumber === $data['InvoiceNumber'] ) {
				$this->response         = '2' === $invoice->InvoiceStatus ? self::reply( 'LIB10005', '發票已作廢過' ) : self::reply( 'SUCCESS', '作廢成功', $invoice );
				$invoice->InvoiceStatus = '2';
			}
		}
		return $this;
	}

	public function getResponse() {
		return $this->response;
	}

	public function getResult( $property = null ) {
		return $property ? $this->response->result->$property : $this->response->result;
	}

	public function isOK() {
		return 'SUCCESS' === $this->response->code;
	}

	public function getErrorMessage() {
		return [
			'code'    => $this->response->code,
			'message' => $this->response->message,
		];
	}

	/** 目前有效（未作廢）的發票數 */
	public function count_valid(): int {
		return count( wp_list_filter( $this->invoices, [ 'InvoiceStatus' => '1' ] ) );
	}

	private static function reply( string $code, string $message, $result = null ) {
		return (object) [
			'code'    => $code,
			'message' => $message,
			'result'  => $result ? clone $result : null,
		];
	}
}

/**
 * @covers includes/woomp-ezpay-invoice/
 * @group invoice
 * @group ezpay-invoice
 */
final class EzpayInvoiceDuplicateTest extends WP_UnitTestCase {

	/** @var Woomp_Fake_Ezpay_Platform */
	private $ezpay;

	/** @var WC_Order */
	private $order;

	/** @var string yes 或 no */
	private $hpos = 'yes';

	public function setUp(): void {
		parent::setUp();
		$this->ezpay = new Woomp_Fake_Ezpay_Platform();
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		add_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_handler' ] );
	}

	public function tearDown(): void {
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_handler' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST    = [];
		$_REQUEST = [];
		parent::tearDown();
	}

	public function get_hpos() {
		return $this->hpos;
	}

	public function get_handler() {
		return new EzPayInvoiceHandler( $this->ezpay );
	}

	/** 傳統訂單表與 HPOS 都測 */
	public function storages(): array {
		return [
			'HPOS 開' => [ 'yes' ],
			'HPOS 關' => [ 'no' ],
		];
	}

	private function make_order( string $hpos = 'yes', string $total = '1050' ): int {
		$this->hpos  = $hpos;
		$this->order = wc_create_order();
		$this->order->set_billing_email( 'buyer@example.com' );
		$this->order->set_total( $total );
		$this->order->update_meta_data( '_ezpay_invoice_data', [ '_ezpay_invoice_type' => 'individual' ] );
		$this->order->save();
		$this->assertSame( 'yes' === $hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $this->order->get_id() ), '訂單儲存方式要和測試情境一致' );
		return $this->order->get_id();
	}

	private function number( int $id ): string {
		return (string) wc_get_order( $id )->get_meta( '_ezpay_invoice_number' );
	}

	private function attempts( int $id ): array {
		return array_values( (array) wc_get_order( $id )->get_meta( EzPayInvoiceHandler::ATTEMPTS_META ) );
	}

	/** 把開立紀錄的時間往前移，模擬過了一段時間 */
	private function age_attempts( int $id, array $changes = [] ): void {
		$order    = wc_get_order( $id );
		$attempts = $order->get_meta( EzPayInvoiceHandler::ATTEMPTS_META );
		foreach ( $attempts as $no => $attempt ) {
			$attempts[ $no ] = array_merge( $attempt, [ 'time' => time() - 600 ], $changes );
		}
		$order->update_meta_data( EzPayInvoiceHandler::ATTEMPTS_META, $attempts );
		$order->save();
	}

	/** 執行後台手動開立（或作廢），回傳 JSON */
	private function ajax_generate( int $id, string $method = 'generate_invoice' ): array {
		$_POST = [
			'nonce'               => wp_create_nonce( 'invoice_handler' ),
			'orderId'             => $id,
			'_ezpay_invoice_type' => 'company',
		];
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new WPDieException( 'die' );
				};
			}
		);
		ob_start();
		try {
			( new Ajax() )->$method();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		return json_decode( ob_get_clean(), true );
	}

	/**
	 * @testdox 等待 ezPay 回應時另一個請求也來開立，只送出一次
	 * @dataProvider storages
	 */
	public function test_second_request_while_waiting_is_not_sent( string $hpos ) {
		$id     = $this->make_order( $hpos );
		$second = null;

		$this->ezpay->while_waiting = function () use ( $id, &$second ) {
			( new Admin() )->issue_invoice( $id );
			$second = $this->ajax_generate( $id );
		};
		( new Admin() )->issue_invoice( $id );

		$this->assertCount( 1, $this->ezpay->created );
		$this->assertFalse( $second['success'] );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 後台連按兩次「開立發票」，第二次回錯誤並提示先作廢，且不改動發票資料
	 * @dataProvider storages
	 */
	public function test_manual_twice( string $hpos ) {
		$id = $this->make_order( $hpos );

		$first = $this->ajax_generate( $id );
		$order = wc_get_order( $id );
		$order->update_meta_data( '_ezpay_invoice_data', [ '_ezpay_invoice_type' => 'donate' ] );
		$order->save();
		$second = $this->ajax_generate( $id );

		$this->assertTrue( $first['success'] );
		$this->assertStringContainsString( '開立成功', $first['data'] );
		$this->assertFalse( $second['success'] );
		$this->assertStringContainsString( '先作廢', $second['data'] );
		$this->assertCount( 1, $this->ezpay->created );
		$this->assertSame( 'donate', wc_get_order( $id )->get_meta( '_ezpay_invoice_data' )['_ezpay_invoice_type'] );
	}

	/**
	 * @testdox 快取還是舊的（另一個行程剛寫入號碼）也不會再開
	 * @dataProvider storages
	 */
	public function test_stale_cache_does_not_reissue( string $hpos ) {
		global $wpdb;
		$id = $this->make_order( $hpos );
		$this->assertSame( '', $this->number( $id ) );

		// 直接寫資料庫，不清這個行程的快取。
		$wpdb->insert(
			'yes' === $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
			[
				'yes' === $hpos ? 'order_id' : 'post_id' => $id,
				'meta_key'                               => '_ezpay_invoice_number',
				'meta_value'                             => 'ZZ99999999',
			]
		);

		$this->get_handler()->generate_invoice( $id );
		$this->assertCount( 0, $this->ezpay->created );
	}

	/**
	 * @testdox 已開立但回應遺失：當下查詢補記，不再開第二張
	 * @dataProvider storages
	 */
	public function test_lost_response_is_recovered( string $hpos ) {
		$id                       = $this->make_order( $hpos, '1050.00' );
		$this->ezpay->create_mode = 'lost';

		( new Admin() )->issue_invoice( $id );

		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertSame( 1, $this->ezpay->queries[0]['SearchType'] );
		$this->assertSame( '1050', $this->ezpay->queries[0]['TotalAmt'] );

		$this->ezpay->create_mode = 'ok';
		$this->ajax_generate( $id );
		$this->assertCount( 1, $this->ezpay->created );

		// 補記的資料要能作廢。
		( new Admin() )->invalid_invoice( $id );
		$this->assertSame( 0, $this->ezpay->count_valid() );
		$this->assertSame( '', $this->number( $id ) );
	}

	/**
	 * @testdox 逾時且當下查不到：先不重開；之後補開時查到已開立就補記
	 * @dataProvider storages
	 */
	public function test_timeout_then_reissue_finds_invoice( string $hpos ) {
		$id                       = $this->make_order( $hpos );
		$this->ezpay->create_mode = 'lost';
		$this->ezpay->info_mode   = 'dead';

		$first = $this->ajax_generate( $id );
		$this->assertFalse( $first['success'] );
		$this->assertStringContainsString( '結果不明', $first['data'] );
		$this->assertSame( 'unknown', $this->attempts( $id )[0]['status'] );

		$this->ezpay->create_mode = 'ok';
		$this->assertFalse( $this->ajax_generate( $id )['success'], '仍查不出來就不可開新的' );

		$this->ezpay->info_mode = 'ok';
		$this->assertTrue( $this->ajax_generate( $id )['success'] );
		$this->assertCount( 1, $this->ezpay->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertSame( '1', wc_get_order( $id )->get_meta( '_ezpay_invoice_status' ) );
	}

	/**
	 * @testdox 行程在等待回應時中止：下次開立先查詢，查到就補記
	 */
	public function test_killed_process_is_recovered() {
		$id = $this->make_order();

		// 在等待期間另存一份紀錄，還原成行程被砍掉時的資料庫內容。
		$sending = null;
		$this->ezpay->while_waiting = function () use ( $id, &$sending ) {
			$sending = wc_get_order( $id )->get_meta( EzPayInvoiceHandler::ATTEMPTS_META );
		};
		$this->get_handler()->generate_invoice( $id );
		$this->assertSame( 'sending', array_values( $sending )[0]['status'], '送出前就要存好紀錄' );

		$order = wc_get_order( $id );
		$order->update_meta_data( EzPayInvoiceHandler::ATTEMPTS_META, $sending );
		$order->delete_meta_data( '_ezpay_invoice_number' );
		$order->delete_meta_data( '_ezpay_invoice_status' );
		$order->save();

		( new Admin() )->issue_invoice( $id );
		$this->assertCount( 1, $this->ezpay->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 沒有開立也沒有回應：剛送出不重開，過了等待時間確定沒有才重開
	 * @dataProvider storages
	 */
	public function test_absent_invoice_is_reissued_after_settle( string $hpos ) {
		$id                       = $this->make_order( $hpos );
		$this->ezpay->create_mode = 'dead';
		$this->ajax_generate( $id );
		$this->ezpay->create_mode = 'ok';

		$this->assertFalse( $this->ajax_generate( $id )['success'], '剛送出，ezPay 可能還在處理' );
		$this->assertCount( 1, $this->ezpay->created );

		$this->age_attempts( $id );
		$this->assertTrue( $this->ajax_generate( $id )['success'] );
		$this->assertCount( 2, $this->ezpay->created );
		$this->assertSame( 1, $this->ezpay->count_valid() );
	}

	/**
	 * @testdox ezPay 回 TimeOut 類的代碼不當成失敗，要先查詢
	 */
	public function test_ambiguous_code_is_queried() {
		$id                       = $this->make_order();
		$this->ezpay->create_mode = 'KEY10014';
		$this->assertFalse( $this->ajax_generate( $id )['success'] );
		$this->assertCount( 1, $this->ezpay->queries );
		$this->assertSame( 'unknown', $this->attempts( $id )[0]['status'] );
	}

	/**
	 * @testdox ezPay 明確回覆失敗時，修正後可以直接重開，不需要查詢
	 */
	public function test_explicit_failure_can_be_retried() {
		$id                       = $this->make_order();
		$this->ezpay->create_mode = 'INV10003';
		$this->get_handler()->generate_invoice( $id );
		$this->assertSame( '錯誤', wc_get_order( $id )->get_meta( '_ezpay_invoice_result' ) );

		$this->ezpay->create_mode = 'ok';
		$this->get_handler()->generate_invoice( $id );
		$this->assertSame( [], $this->ezpay->queries );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 查詢只有 INV20006 算查無發票，其他錯誤維持結果不明；店家確認後才能重開
	 */
	public function test_unknown_needs_confirm() {
		$id                       = $this->make_order();
		$this->ezpay->create_mode = 'dead';
		$this->ezpay->info_mode   = 'KEY10002';
		$this->get_handler()->generate_invoice( $id );
		$this->age_attempts( $id );
		$this->ezpay->create_mode = 'ok';
		$this->get_handler()->generate_invoice( $id );
		$this->assertCount( 1, $this->ezpay->created );

		// 沒有訂單權限的人不能執行。
		$admin = new Admin();
		$admin->confirm_reissue( wc_get_order( $id ) );
		$this->assertCount( 1, $this->ezpay->created );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertArrayHasKey( 'woomp_ezpay_confirm_reissue', $admin->add_confirm_reissue_action( [], wc_get_order( $id ) ) );
		$admin->confirm_reissue( wc_get_order( $id ) );
		$this->assertCount( 2, $this->ezpay->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertSame( [], $admin->add_confirm_reissue_action( [], wc_get_order( $id ) ) );
	}

	/**
	 * @testdox 店家確認後重開，仍會先查詢，查到已開立就只補記
	 */
	public function test_confirm_still_queries_first() {
		$id                       = $this->make_order();
		$this->ezpay->create_mode = 'lost';
		$this->ezpay->info_mode   = 'dead';
		$this->get_handler()->generate_invoice( $id );
		$this->ezpay->create_mode = 'ok';
		$this->ezpay->info_mode   = 'ok';

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		( new Admin() )->confirm_reissue( wc_get_order( $id ) );
		$this->assertCount( 1, $this->ezpay->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 商店代號換過就查不出來，不可當成沒有開立；測試環境的紀錄不影響正式環境
	 */
	public function test_merchant_and_environment_change() {
		$id                       = $this->make_order();
		$this->ezpay->create_mode = 'dead';
		$this->get_handler()->generate_invoice( $id );
		$this->ezpay->create_mode = 'ok';

		$this->age_attempts( $id, [ 'merchant_id' => 'OTHER' ] );
		$this->get_handler()->generate_invoice( $id );
		$this->assertCount( 1, $this->ezpay->created );

		$this->age_attempts( $id, [ 'production' => false ] );
		$this->get_handler()->generate_invoice( $id );
		$this->assertCount( 2, $this->ezpay->created );
	}

	/**
	 * @testdox 作廢後可以重開，同一秒內編號也不重複
	 * @dataProvider storages
	 */
	public function test_reissue_after_void( string $hpos ) {
		$id = $this->make_order( $hpos );
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( $this->ajax_generate( $id )['success'] );
			$this->assertSame( sprintf( 'AB%08d', $i ), $this->number( $id ) );
			( new Admin() )->invalid_invoice( $id );
			$this->assertSame( '', $this->number( $id ) );
		}
		$this->assertCount( 3, $this->ezpay->invoices );
		$this->assertSame( 0, $this->ezpay->count_valid() );
	}

	/**
	 * @testdox 後台手動作廢也使用 woomp_ezpay_invoice_handler 換上的處理器，作廢後可重開
	 */
	public function test_manual_void_uses_filter() {
		$id = $this->make_order();
		$this->ajax_generate( $id );
		$this->assertStringContainsString( '作廢成功', $this->ajax_generate( $id, 'invalid_invoice' )['data'] );
		$this->assertSame( 0, $this->ezpay->count_valid() );
		$this->assertTrue( $this->ajax_generate( $id )['success'] );
		$this->assertSame( 'AB00000002', $this->number( $id ) );
	}

	/**
	 * @testdox 舊訂單（只有號碼、沒有新 meta）不會再開，可以作廢，作廢後可以重開
	 * @dataProvider storages
	 */
	public function test_legacy_order( string $hpos ) {
		$id = $this->make_order( $hpos );
		$this->get_handler()->generate_invoice( $id );
		$order = wc_get_order( $id );
		$order->delete_meta_data( EzPayInvoiceHandler::ATTEMPTS_META );
		$order->delete_meta_data( '_ezpay_invoice_status' );
		$order->save();

		$this->assertFalse( $this->ajax_generate( $id )['success'] );
		( new Admin() )->invalid_invoice( $id );
		$this->assertSame( 0, $this->ezpay->count_valid() );

		// 舊訂單沒有編號紀錄，只能靠時間區分，錯開到下一秒。
		sleep( 1 );
		$this->assertTrue( $this->ajax_generate( $id )['success'] );
		$this->assertSame( 'AB00000002', $this->number( $id ) );
	}

	/**
	 * @testdox 自訂編號：一般長度格式不變，過長時保留訂單編號與唯一碼
	 */
	public function test_order_no_format() {
		$method = new ReflectionMethod( EzPayInvoiceHandler::class, 'generate_order_no' );
		$method->setAccessible( true );

		update_option( 'wc_woomp_ezpay_invoice_order_prefix', 'WMP' );
		$this->assertMatchesRegularExpression( '/^WMP123_\d{10}$/', $method->invoke( null, 123, [] ) );
		$this->assertMatchesRegularExpression( '/^WMP123456_\d{10}$/', $method->invoke( null, 123456, [] ), '剛好 20 字' );

		update_option( 'wc_woomp_ezpay_invoice_order_prefix', 'LONGSHOPPREFIX' );
		$first  = $method->invoke( null, 1234567, [] );
		$second = $method->invoke( null, 1234567, [ $first => [] ] );
		$this->assertMatchesRegularExpression( '/^LONGSH1234567_[0-9A-Z]{6}$/', $first );
		$this->assertSame( 20, strlen( $first ) );
		$this->assertNotSame( $first, $second );
	}

	/**
	 * @testdox 前綴過長時，作廢後仍可重開
	 */
	public function test_long_prefix_reissue() {
		update_option( 'wc_woomp_ezpay_invoice_order_prefix', 'VERYLONGSHOPPREFIX2026' );
		$id = $this->make_order();
		$this->get_handler()->generate_invoice( $id );
		( new Admin() )->invalid_invoice( $id );
		$this->get_handler()->generate_invoice( $id );
		$this->assertSame( 'AB00000002', $this->number( $id ) );
	}

	/**
	 * @testdox 複製訂單帶來的紀錄不會把別張訂單的發票記過來
	 */
	public function test_copied_attempts_are_ignored() {
		$id = $this->make_order();
		$this->ezpay->create_mode = 'lost';
		$this->ezpay->info_mode   = 'dead';
		$this->get_handler()->generate_invoice( $id );
		$copied = wc_get_order( $id )->get_meta( EzPayInvoiceHandler::ATTEMPTS_META );

		$other = $this->make_order();
		$this->order->update_meta_data( EzPayInvoiceHandler::ATTEMPTS_META, $copied );
		$this->order->save();
		$this->ezpay->create_mode = 'ok';
		$this->ezpay->info_mode   = 'ok';
		$this->get_handler()->generate_invoice( $other );

		$this->assertSame( 'AB00000002', $this->number( $other ) );
	}

	/**
	 * @testdox 鎖：不可重入、不可釋放別人的、過期可搶、被搶走後不能延長
	 */
	public function test_lock() {
		global $wpdb;
		$first  = new InvoiceLock( 1 );
		$second = new InvoiceLock( 1 );
		$this->assertTrue( $first->acquire() );
		$this->assertFalse( $second->acquire() );
		$this->assertFalse( $second->has_failed() );
		$second->release();
		$this->assertFalse( ( new InvoiceLock( 1 ) )->acquire() );
		$this->assertTrue( $first->extend() );

		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = '1|dead' WHERE option_name = 'woomp_ezpay_invoice_lock_1'" );
		$this->assertFalse( $first->extend() );
		$this->assertTrue( $second->acquire() );
		$first->release();
		$this->assertFalse( ( new InvoiceLock( 1 ) )->acquire() );
		$second->release();
		$this->assertTrue( $first->acquire() );
		$this->assertGreaterThan( EzPayClient::TIMEOUT * ( 1 + EzPayClient::MAX_REDIRECTS ), InvoiceLock::TTL, '最長的等待時間要比鎖短' );
	}

	/**
	 * @testdox 用完的鎖會刪除；行程中止殘留的鎖過期一天後由別張訂單清掉，沒過期的不動
	 */
	public function test_lock_leaves_no_residue() {
		global $wpdb;
		$rows = static function () use ( $wpdb ) {
			return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woomp\\_ezpay\\_invoice\\_lock\\_%' ORDER BY option_name" );
		};
		$wpdb->insert( $wpdb->options, [ 'option_name' => 'woomp_ezpay_invoice_lock_901', 'option_value' => ( time() - 90000 ) . '|dead' ] );
		$wpdb->insert( $wpdb->options, [ 'option_name' => 'woomp_ezpay_invoice_lock_902', 'option_value' => ( time() - 60 ) . '|recent' ] );
		$wpdb->insert( $wpdb->options, [ 'option_name' => 'woomp_ezpay_invoice_lock_903', 'option_value' => ( time() + 100 ) . '|active' ] );

		$this->get_handler()->generate_invoice( $this->make_order() );
		$this->assertCount( 1, $this->ezpay->created );
		$this->assertSame( [ 'woomp_ezpay_invoice_lock_902', 'woomp_ezpay_invoice_lock_903' ], $rows() );
	}

	/**
	 * @testdox 資料庫無法鎖定時不送出，並寫入訂單備註
	 */
	public function test_database_error_blocks_issue() {
		global $wpdb;
		$id   = $this->make_order();
		$fail = static function ( $query ) {
			return str_contains( $query, 'INSERT IGNORE' ) && str_contains( $query, 'woomp_ezpay_invoice_lock_' ) ? 'SELECT * FROM woomp_no_such_table' : $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors( true );
		$result   = $this->ajax_generate( $id );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertFalse( $result['success'] );
		$this->assertCount( 0, $this->ezpay->created );
		$this->assertStringContainsString( '無法鎖定', wc_get_order_notes( [ 'order_id' => $id ] )[0]->content );
	}

	/**
	 * @testdox 作廢和開立共用鎖：開立中不會作廢
	 */
	public function test_void_is_blocked_while_issuing() {
		$id   = $this->make_order();
		$void = null;
		$this->ezpay->while_waiting = function () use ( $id, &$void ) {
			$void = $this->get_handler()->invalid_invoice( $id );
		};
		$this->get_handler()->generate_invoice( $id );
		$this->assertStringContainsString( '另一個操作', $void );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 作廢等太久、期間已重開新發票時，舊的作廢不可清掉新號碼
	 * @dataProvider storages
	 */
	public function test_late_void_keeps_new_number( string $hpos ) {
		$id = $this->make_order( $hpos );
		$this->get_handler()->generate_invoice( $id );
		$fake = new class( function () use ( $id ) {
			$order = wc_get_order( $id );
			$order->update_meta_data( '_ezpay_invoice_number', 'ZZ00000009' );
			$order->save();
		} ) extends Woomp_Void_Fake {};
		( new EzPayInvoiceHandler( $fake ) )->invalid_invoice( $id );
		$this->assertSame( 'ZZ00000009', $this->number( $id ) );
	}

	/**
	 * @testdox 作廢逾時不會讓頁面出錯：保留發票號碼、寫備註，可以再作廢一次
	 */
	public function test_void_timeout() {
		$id = $this->make_order();
		$this->get_handler()->generate_invoice( $id );
		$fake    = new Woomp_Void_Fake( function () {
			throw new RuntimeException( 'cURL error 28' );
		} );
		$message = ( new EzPayInvoiceHandler( $fake ) )->invalid_invoice( $id );
		$this->assertStringContainsString( '請稍後再作廢一次', $message );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertStringContainsString( 'cURL error 28', wc_get_order_notes( [ 'order_id' => $id ] )[0]->content );

		$this->get_handler()->invalid_invoice( $id );
		$this->assertSame( '', $this->number( $id ) );
	}
}

/**
 * 作廢時先執行指定動作再回成功的假 ezPay
 */
class Woomp_Void_Fake {
	/** @var callable */
	private $during;

	public function __construct( callable $during ) {
		$this->during = $during;
	}

	public function info( $data ) {
		return $this;
	}

	public function invalid( $data ) {
		( $this->during )();
		return $this;
	}

	public function getResult( $key = null ) {
		return 'X';
	}

	public function getResponse() {
		return (object) [ 'code' => 'SUCCESS', 'result' => (object) [ 'InvoiceNumber' => 'AB00000001', 'CreateTime' => '2026-12-27 10:00:00' ] ];
	}

	public function isOK() {
		return true;
	}
}
