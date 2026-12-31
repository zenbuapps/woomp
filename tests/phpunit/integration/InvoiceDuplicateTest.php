<?php
/**
 * 綠界、PayNow 電子發票不重複開立整合測試
 *
 * 兩家走同一套流程（Woomp_Invoice_Issuer），所以大部分情境兩家、HPOS 開關都跑一次。
 * 兩個真實 PHP 行程同時開立的測試在 tests/standalone/invoice-concurrency.php。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;
use WOOMPECPAYINVOICE\ShopOrder\Admin;
use WOOMPECPAYINVOICE\ShopOrder\Ajax;

require_once dirname( __DIR__ ) . '/support/FakeInvoicePlatform.php';

/**
 * @covers Woomp_Invoice_Issuer
 * @group invoice
 */
final class InvoiceDuplicateTest extends WP_UnitTestCase {

	/** @var Woomp_Fake_Invoice_Platform */
	private $platform;

	/** @var string yes 或 no */
	private $hpos = 'yes';

	/** @var string ecpay 或 paynow */
	private $provider = 'ecpay';

	/** @var array<string,string> 各家的發票號碼 meta */
	private const NUMBER_META = [
		'ecpay'  => '_ecpay_invoice_number',
		'paynow' => '_paynow_ei_result_invoice_number',
	];

	public function setUp(): void {
		parent::setUp();
		$this->platform = new Woomp_Fake_Invoice_Platform();
		add_filter( 'pre_http_request', [ $this->platform, 'handle' ], 10, 3 );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		// 綠界自訂編號只有「秒數＋兩位亂數」可以區別，測試在同一秒內重開時約 1/90 會撞號；每次給不同前綴就不會。
		$serial = 0;
		add_filter(
			'pre_option_wc_woomp_ecpay_invoice_order_prefix',
			static function () use ( &$serial ) {
				return 'T' . ( ++$serial ) . 'N';
			}
		);
		update_option( 'wc_settings_tab_mem_cid', 'M1' );
		update_option( 'wc_settings_tab_issue_at', 'completed' );
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'yes' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'pre_option_wc_woomp_ecpay_invoice_order_prefix' );
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST    = [];
		$_GET     = [];
		$_REQUEST = [];
		parent::tearDown();
	}

	public function get_hpos() {
		return $this->hpos;
	}

	/** 兩家 × HPOS 開關 */
	public function cases(): array {
		return [
			'綠界 HPOS 開'   => [ 'ecpay', 'yes' ],
			'綠界 HPOS 關'   => [ 'ecpay', 'no' ],
			'PayNow HPOS 開' => [ 'paynow', 'yes' ],
			'PayNow HPOS 關' => [ 'paynow', 'no' ],
		];
	}

	/** 只測兩家 */
	public function providers(): array {
		return [
			'綠界'   => [ 'ecpay' ],
			'PayNow' => [ 'paynow' ],
		];
	}

	private function make_order( string $provider = 'ecpay', string $hpos = 'yes' ): int {
		$this->provider = $provider;
		$this->hpos     = $hpos;

		$product = new WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '1050' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_first_name( '小明' );
		$order->set_billing_last_name( '王' );
		$order->set_billing_phone( '0912345678' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_address_1( '重慶南路一段 122 號' );
		$order->update_meta_data( '_ecpay_invoice_data', [ '_invoice_type' => 'individual' ] );
		$order->update_meta_data( '_paynow_ei_issue_type', 'b2c' );
		$order->calculate_totals();
		$order->save();
		$this->assertSame( 'yes' === $hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ), '訂單儲存方式要和測試情境一致' );
		return $order->get_id();
	}

	private function issuer(): Woomp_Invoice_Issuer {
		return 'ecpay' === $this->provider ? ( new EcpayInvoiceHandler() )->get_issuer() : new Paynow_Einvoice_Issuer( new Paynow_Einvoice() );
	}

	private function number( int $id ): string {
		return (string) wc_get_order( $id )->get_meta( self::NUMBER_META[ $this->provider ] );
	}

	private function attempts( int $id ): array {
		return array_values( array_filter( (array) wc_get_order( $id )->get_meta( $this->issuer()->get_attempts_key() ) ) );
	}

	/** 把開立紀錄的時間往前移，模擬過了一段時間 */
	private function age_attempts( int $id ): void {
		$order    = wc_get_order( $id );
		$attempts = $order->get_meta( $this->issuer()->get_attempts_key() );
		foreach ( $attempts as $no => $attempt ) {
			$attempts[ $no ]['time'] = time() - 600;
		}
		$order->update_meta_data( $this->issuer()->get_attempts_key(), $attempts );
		$order->save();
	}

	private function notes( int $id ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
	}

	/** 訂單狀態變更時的自動開立 */
	private function auto_issue( int $id ): void {
		if ( 'ecpay' === $this->provider ) {
			( new Admin() )->issue_invoice( $id );
		} else {
			( new Paynow_Einvoice() )->paynow_after_order_status_changed( $id, 'processing', 'completed' );
		}
	}

	/** 後台手動開立或作廢，回傳 JSON */
	private function ajax( int $id, string $action = 'issue' ): array {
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
			if ( 'ecpay' === $this->provider ) {
				$_POST = [
					'nonce'         => wp_create_nonce( 'invoice_handler' ),
					'orderId'       => $id,
					'_invoice_type' => 'individual',
				];
				'issue' === $action ? ( new Ajax() )->generate_invoice() : ( new Ajax() )->invalid_invoice();
			} else {
				$_GET     = [ 'order_id' => (string) $id ];
				$_REQUEST = [ '_wpnonce' => wp_create_nonce( 'issue' === $action ? 'paynow_issue_einvoice' : 'paynow_cancel_einvoice' ) ];
				'issue' === $action ? ( new Paynow_Einvoice() )->paynow_ajax_issue_einvoice() : ( new Paynow_Einvoice() )->paynow_ajax_cancel_einvoice();
			}
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		return json_decode( ob_get_clean(), true );
	}

	/** 錯誤訊息 */
	private static function message( array $json ): string {
		return is_array( $json['data'] ) ? $json['data']['message'] : $json['data'];
	}

	/**
	 * @testdox 等待回應時另一個請求也來開立，只送出一次
	 * @dataProvider cases
	 */
	public function test_second_request_while_waiting_is_not_sent( string $provider, string $hpos ) {
		$id     = $this->make_order( $provider, $hpos );
		$second = null;

		$this->platform->while_waiting = function () use ( $id, &$second ) {
			$this->auto_issue( $id );
			$second = $this->ajax( $id );
		};
		$this->auto_issue( $id );

		$this->assertCount( 1, $this->platform->created );
		$this->assertFalse( $second['success'] );
		$this->assertStringContainsString( '正在處理', self::message( $second ) );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 後台連按、自動與手動先後開立，第二次都不會送出
	 * @dataProvider cases
	 */
	public function test_issue_twice( string $provider, string $hpos ) {
		$id = $this->make_order( $provider, $hpos );
		$this->assertTrue( $this->ajax( $id )['success'] );
		$second = $this->ajax( $id );
		$this->auto_issue( $id );

		$this->assertFalse( $second['success'] );
		$this->assertStringContainsString( '先作廢', self::message( $second ) );
		$this->assertCount( 1, $this->platform->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 快取還是舊的（另一個行程剛寫入號碼）也不會再開
	 * @dataProvider cases
	 */
	public function test_stale_cache_does_not_reissue( string $provider, string $hpos ) {
		global $wpdb;
		$id = $this->make_order( $provider, $hpos );
		$this->assertSame( '', $this->number( $id ) );
		$wpdb->insert(
			'yes' === $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
			[
				'yes' === $hpos ? 'order_id' : 'post_id' => $id,
				'meta_key'                               => self::NUMBER_META[ $provider ],
				'meta_value'                             => 'ZZ99999999',
			]
		);
		$this->auto_issue( $id );
		$this->assertCount( 0, $this->platform->created );
	}

	/**
	 * @testdox 已開立但回應遺失：當下查詢補記，不再開第二張，補記的可以作廢
	 * @dataProvider cases
	 */
	public function test_lost_response_is_recovered( string $provider, string $hpos ) {
		$id                          = $this->make_order( $provider, $hpos );
		$this->platform->create_mode = 'lost';
		$this->auto_issue( $id );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertStringContainsString( '已補記', $this->notes( $id ) );

		$this->platform->create_mode = 'ok';
		$this->ajax( $id );
		$this->assertCount( 1, $this->platform->created );

		$this->assertTrue( $this->ajax( $id, 'void' )['success'] );
		$this->assertSame( 0, $this->platform->count_valid() );
		$this->assertSame( '', $this->number( $id ) );
	}

	/**
	 * @testdox 回應遺失且當下查不到：停止；之後補開先查，查到就補記
	 * @dataProvider cases
	 */
	public function test_unknown_then_found( string $provider, string $hpos ) {
		$id                          = $this->make_order( $provider, $hpos );
		$this->platform->create_mode = 'lost';
		$this->platform->query_mode  = 'dead';
		$first                       = $this->ajax( $id );
		$this->assertFalse( $first['success'] );
		$this->assertStringContainsString( '結果不明', self::message( $first ) );
		$this->assertSame( 'unknown', $this->attempts( $id )[0]['status'] );

		$this->platform->create_mode = 'ok';
		$this->assertFalse( $this->ajax( $id )['success'], '仍查不出來就不可開新的' );

		$this->platform->query_mode = 'ok';
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertCount( 1, $this->platform->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 送出前就存好紀錄；行程中止後下次開立先查詢，查到就補記
	 * @dataProvider providers
	 */
	public function test_killed_process_is_recovered( string $provider ) {
		$id      = $this->make_order( $provider );
		$key     = $this->issuer()->get_attempts_key();
		$sending = null;

		$this->platform->while_waiting = function () use ( $id, $key, &$sending ) {
			$sending = wc_get_order( $id )->get_meta( $key );
		};
		$this->auto_issue( $id );
		$this->assertSame( 'sending', array_values( $sending )[0]['status'] );

		// 還原成行程被砍掉時的資料庫內容。
		$order = wc_get_order( $id );
		$order->update_meta_data( $key, $sending );
		foreach ( [ '_ecpay_invoice_number', '_ecpay_invoice_status', '_paynow_ei_issued', '_paynow_ei_result_invoice_number' ] as $meta ) {
			$order->delete_meta_data( $meta );
		}
		$order->save();

		$this->auto_issue( $id );
		$this->assertCount( 1, $this->platform->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 綠界確定沒有開立：沿用同一個自訂編號重送，即使綠界晚到才開立也不會多一張
	 */
	public function test_ecpay_absent_reuses_relate_number() {
		$id                          = $this->make_order( 'ecpay' );
		$this->platform->create_mode = 'dead';
		$this->assertFalse( $this->ajax( $id )['success'] );

		$this->platform->create_mode = 'ok';
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertCount( 2, $this->platform->created );
		$this->assertSame( $this->platform->created[0]['RelateNumber'], $this->platform->created[1]['RelateNumber'] );
		$this->assertSame( 1, $this->platform->count_valid() );
	}

	/**
	 * @testdox 綠界回「自訂編號重覆」代表已經開過，查詢後補記
	 */
	public function test_ecpay_duplicated_relate_number_is_recovered() {
		$id                          = $this->make_order( 'ecpay' );
		$this->platform->create_mode = 'dead';
		$this->ajax( $id );
		$relate_number               = $this->platform->created[0]['RelateNumber'];
		$this->platform->create_mode = 'ok';

		// 查詢後、重送前，綠界才處理完第一次的請求。
		$this->platform->while_waiting = null;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $relate_number ) {
				if ( strpos( $url, '/Invoice/Issue' ) && ! $this->platform->invoices ) {
					$this->platform->invoices[] = [
						'order_no' => $relate_number,
						'number'   => 'AB00000001',
						'amount'   => 1050.0,
						'void'     => false,
					];
				}
				return $pre;
			},
			5,
			3
		);
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertCount( 1, $this->platform->invoices );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox PayNow 沒有開立也沒有回應：剛送出不重開，過了等待時間、確定沒有才重開
	 */
	public function test_paynow_absent_is_reissued_after_settle() {
		$id                          = $this->make_order( 'paynow' );
		$this->platform->create_mode = 'dead';
		$this->ajax( $id );
		$this->platform->create_mode = 'ok';
		$this->assertFalse( $this->ajax( $id )['success'], '剛送出，PayNow 可能還在處理' );
		$this->assertCount( 1, $this->platform->created );

		$this->age_attempts( $id );
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertCount( 2, $this->platform->created );
		$this->assertSame( 1, $this->platform->count_valid() );
	}

	/**
	 * @testdox 查到的發票金額不同時不補記，維持結果不明
	 * @dataProvider providers
	 */
	public function test_amount_mismatch_is_unknown( string $provider ) {
		$id                          = $this->make_order( $provider );
		$this->platform->create_mode = 'lost';
		$this->platform->query_mode  = 'dead';
		$this->ajax( $id );
		$this->platform->invoices[0]['amount'] = 999.0;
		$this->platform->create_mode           = 'ok';
		$this->platform->query_mode            = 'ok';
		$this->assertFalse( $this->ajax( $id )['success'] );
		$this->assertCount( 1, $this->platform->created );
		$this->assertSame( '', $this->number( $id ) );
		$this->assertStringContainsString( '金額和這次送出的不同', $this->notes( $id ) );
	}

	/**
	 * @testdox 廠商明確拒絕：保留原本的錯誤訊息，修正後可以直接重開
	 * @dataProvider cases
	 */
	public function test_explicit_failure_can_be_retried( string $provider, string $hpos ) {
		$id                          = $this->make_order( $provider, $hpos );
		$this->platform->create_mode = 'reject';
		$first                       = $this->ajax( $id );
		$this->assertStringContainsString( 'ecpay' === $provider ? '金額錯誤' : '統一編號格式錯誤', self::message( $first ) );
		$this->assertStringContainsString( 'ecpay' === $provider ? '金額錯誤' : '統一編號格式錯誤', $this->notes( $id ) );
		$this->assertSame( 'failed', $this->attempts( $id )[0]['status'] );

		$this->platform->create_mode = 'ok';
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 結果不明時才出現「確認後重開」；確認後仍先查詢，沒有權限不執行
	 * @dataProvider providers
	 */
	public function test_unknown_needs_confirm( string $provider ) {
		$id     = $this->make_order( $provider );
		$issuer = $this->issuer();
		$this->assertSame( [], $issuer->add_confirm_action( [], wc_get_order( $id ) ) );

		$this->platform->create_mode = 'dead';
		$this->platform->query_mode  = 'dead';
		$this->ajax( $id );
		$this->platform->create_mode = 'ok';
		$this->assertArrayHasKey( "woomp_{$provider}_confirm_reissue", $issuer->add_confirm_action( [], wc_get_order( $id ) ) );

		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$issuer->confirm_reissue( wc_get_order( $id ) );
		$this->assertCount( 1, $this->platform->created );

		wp_set_current_user( $admin );
		$issuer->confirm_reissue( wc_get_order( $id ) );
		$this->assertCount( 2, $this->platform->created );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->assertSame( [], $issuer->add_confirm_action( [], wc_get_order( $id ) ) );
	}

	/**
	 * @testdox 作廢後可以重開；重開時回應遺失，不會把作廢的那張記回來
	 * @dataProvider cases
	 */
	public function test_reissue_after_void( string $provider, string $hpos ) {
		$id = $this->make_order( $provider, $hpos );
		for ( $i = 1; $i <= 2; $i++ ) {
			$this->assertTrue( $this->ajax( $id )['success'] );
			$this->assertSame( sprintf( 'AB%08d', $i ), $this->number( $id ) );
			$this->assertTrue( $this->ajax( $id, 'void' )['success'] );
			$this->assertSame( '', $this->number( $id ) );
		}

		$this->platform->create_mode = 'dead';
		$this->assertFalse( $this->ajax( $id )['success'] );
		$this->assertSame( '', $this->number( $id ) );
		$this->age_attempts( $id );
		$this->platform->create_mode = 'ok';
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertSame( 'AB00000003', $this->number( $id ) );
		$this->assertSame( 1, $this->platform->count_valid() );
	}

	/**
	 * @testdox 作廢沒有回應：保留發票號碼、寫備註，之後可以再作廢
	 * @dataProvider providers
	 */
	public function test_void_without_response_keeps_number( string $provider ) {
		$id = $this->make_order( $provider );
		$this->ajax( $id );
		$this->platform->void_mode = 'dead';
		$this->ajax( $id, 'void' );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
		$this->platform->void_mode = 'ok';
		$this->ajax( $id, 'void' );
		$this->assertSame( '', $this->number( $id ) );
	}

	/**
	 * @testdox 等待作廢回應時不能開立，也不會重複作廢
	 * @dataProvider providers
	 */
	public function test_void_and_issue_share_lock( string $provider ) {
		$id = $this->make_order( $provider );
		$this->ajax( $id );
		$this->platform->while_voiding = function () use ( $id ) {
			$this->auto_issue( $id );
			$this->ajax( $id, 'void' );
		};
		$this->ajax( $id, 'void' );
		$this->assertCount( 1, $this->platform->created );
		$this->assertSame( '', $this->number( $id ) );
	}

	/**
	 * @testdox 舊訂單（沒有開立紀錄）：有發票就不再開，可以作廢後重開
	 * @dataProvider cases
	 */
	public function test_legacy_order( string $provider, string $hpos ) {
		$id = $this->make_order( $provider, $hpos );
		$this->ajax( $id );
		$order = wc_get_order( $id );
		$order->delete_meta_data( $this->issuer()->get_attempts_key() );
		$order->save();

		$this->assertFalse( $this->ajax( $id )['success'] );
		$this->ajax( $id, 'void' );
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertSame( 'AB00000002', $this->number( $id ) );
	}

	/**
	 * @testdox PayNow 舊訂單只有「已開立」、沒有發票號碼時，也不再開
	 */
	public function test_paynow_issued_without_number() {
		$id    = $this->make_order( 'paynow' );
		$order = wc_get_order( $id );
		$order->update_meta_data( '_paynow_ei_issued', 'yes' );
		$order->save();
		$this->auto_issue( $id );
		$this->ajax( $id );
		$this->assertCount( 0, $this->platform->created );
	}

	/**
	 * @testdox PayNow 使用自訂訂單編號（含底線）時，發票號碼要能對應到訂單
	 */
	public function test_paynow_custom_order_number() {
		$id = $this->make_order( 'paynow' );
		add_filter( 'woocommerce_order_number', static fn( $number, $order ) => 'WEB_2026_' . $order->get_id(), 10, 2 );
		$this->assertTrue( $this->ajax( $id )['success'] );
		remove_all_filters( 'woocommerce_order_number' );
		$this->assertSame( 'AB00000001', $this->number( $id ) );
	}

	/**
	 * @testdox 訂單被複製時，不會把原訂單的發票記到新訂單
	 * @dataProvider providers
	 */
	public function test_copied_attempts_are_ignored( string $provider ) {
		$id                          = $this->make_order( $provider );
		$this->platform->create_mode = 'lost';
		$this->platform->query_mode  = 'dead';
		$this->ajax( $id );
		$attempts = wc_get_order( $id )->get_meta( $this->issuer()->get_attempts_key() );

		$copy  = $this->make_order( $provider );
		$order = wc_get_order( $copy );
		$order->update_meta_data( $this->issuer()->get_attempts_key(), $attempts );
		$order->save();
		$this->platform->create_mode = 'ok';
		$this->platform->query_mode  = 'ok';
		$this->assertTrue( $this->ajax( $copy )['success'] );
		$this->assertSame( 'AB00000002', $this->number( $copy ) );
	}

	/**
	 * @testdox PayNow 批次：跳過已開立的訂單並列出，其餘照常開立
	 * @dataProvider cases
	 */
	public function test_paynow_bulk_skips_issued( string $provider, string $hpos ) {
		if ( 'ecpay' === $provider ) {
			$this->assertFalse( has_filter( 'handle_bulk_actions-edit-shop_order', 'ecpay_bulk_issue' ), '綠界沒有批次開立' );
			return;
		}
		$issued = $this->make_order( 'paynow', $hpos );
		$this->ajax( $issued );
		$fresh = $this->make_order( 'paynow', $hpos );

		$url = ( new Paynow_Einvoice() )->paynow_bulk_action_handler( 'http://example.org/?paynow_ei_failed=1:9', 'paynow_bulk_issue_einvoice', [ $issued, $fresh ] );
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );

		$this->assertCount( 2, $this->platform->created );
		$this->assertSame( 'AB00000001', $this->number( $issued ) );
		$this->assertSame( 'AB00000002', $this->number( $fresh ) );
		$this->assertSame( [ 'issued_orders' => '1', 'paynow_ei_skipped' => "1:{$issued}" ], $args );

		$_REQUEST = $args;
		ob_start();
		( new Paynow_Einvoice() )->paynow_bulk_action_admin_notice();
		$this->assertStringContainsString( "1 張訂單已經開立過發票，已跳過：#{$issued}", ob_get_clean() );
	}

	/**
	 * @testdox PayNow 批次：連續三張結果不明就停止；錯誤訊息輸出要跳脫
	 */
	public function test_paynow_bulk_stops_after_unknown() {
		$ids                         = array_map( fn() => $this->make_order( 'paynow' ), range( 1, 5 ) );
		$this->platform->create_mode = 'dead';
		$this->platform->query_mode  = 'dead';
		$url                         = ( new Paynow_Einvoice() )->paynow_bulk_action_handler( 'http://example.org/', 'paynow_bulk_issue_einvoice', $ids );
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertCount( 3, $this->platform->created );
		$this->assertSame( '3:' . implode( '.', array_slice( $ids, 0, 3 ) ), $args['paynow_ei_unknown'] );
		$this->assertSame( "2:{$ids[3]}.{$ids[4]}", $args['paynow_ei_stopped'] );

		$_REQUEST = [ 'issue_invoice_error' => '<script>alert(1)</script>錯誤&amp;<b>' ];
		ob_start();
		( new Paynow_Einvoice() )->paynow_bulk_action_admin_notice();
		$html = ob_get_clean();
		$this->assertStringContainsString( '錯誤', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	/**
	 * @testdox 綠界金額為 0 的訂單不開立，也不留紀錄
	 */
	public function test_ecpay_zero_total_is_skipped() {
		update_option( 'woocommerce_price_num_decimals', '0' );
		$id    = $this->make_order( 'ecpay' );
		$order = wc_get_order( $id );
		$order->set_total( '0' );
		$order->save();
		$this->assertNull( ( new EcpayInvoiceHandler() )->generate_invoice( $id ) );
		$this->assertCount( 0, $this->platform->created );
		$this->assertSame( [], $this->attempts( $id ) );
	}

	/**
	 * @testdox 綠界沒有設定金鑰（沒有送出）：照舊回傳 WP_Error，不當成結果不明
	 */
	public function test_ecpay_invalid_data_is_failed() {
		$id    = $this->make_order( 'ecpay' );
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'no' );
		$this->assertWPError( ( new EcpayInvoiceHandler() )->generate_invoice( $id ) );
		$this->assertCount( 0, $this->platform->created );
		$this->assertSame( 'failed', $this->attempts( $id )[0]['status'] );
	}
}
