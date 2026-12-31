<?php
/**
 * 綠界發票開立、作廢失敗時的原因說明
 *
 * 以前送出前的檢查不過時，提示視窗只顯示「errors」，訂單備註也沒有紀錄。
 * 提示視窗是 alert()，只能顯示純文字；訂單備註是 HTML，要跳脫。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceErrors;
use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;
use WOOMPECPAYINVOICE\ShopOrder\Admin;
use WOOMPECPAYINVOICE\ShopOrder\Ajax;

/**
 * @group invoice
 */
final class EcpayInvoiceErrorMessageTest extends WP_UnitTestCase {

	/** @var string yes 或 no */
	private $hpos = 'yes';

	/** @var string 綠界的回應內容 */
	private $reply = '';

	/** @var int 送出的請求數 */
	private $requests = 0;

	public function setUp(): void {
		parent::setUp();
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'yes' );
		foreach ( [ 'merchant_id', 'hashkey', 'hashiv' ] as $name ) {
			delete_option( "wc_woomp_ecpay_invoice_{$name}" );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_http_request', [ $this, 'answer' ] );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'answer' ] );
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST = [];
		parent::tearDown();
	}

	public function get_hpos(): string {
		return $this->hpos;
	}

	/** 攔截所有對外請求 */
	public function answer(): array {
		++$this->requests;
		return [
			'headers'  => [],
			'body'     => $this->reply,
			'response' => [
				'code'    => 500,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	public function hpos_cases(): array {
		return [
			'HPOS 開' => [ 'yes' ],
			'HPOS 關' => [ 'no' ],
		];
	}

	private function make_order( array $invoice_data = [ '_invoice_type' => 'individual' ], string $phone = '0912345678' ): int {
		$product = new WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '100' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_last_name( '王小明' );
		$order->set_billing_phone( $phone );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_address_1( '測試路 1 號' );
		$order->update_meta_data( '_ecpay_invoice_data', $invoice_data );
		$order->calculate_totals();
		$order->save();
		$this->assertSame( 'yes' === $this->hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ), '訂單儲存方式要和測試情境一致' );
		return $order->get_id();
	}

	/** 按下開立或作廢（訂單頁與訂單列表都只送訂單 ID），回傳提示視窗會顯示的文字 */
	private function click( int $id, string $method = 'generate_invoice' ): string {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new WPDieException( 'die' );
				};
			}
		);
		$_POST = [
			'nonce'   => wp_create_nonce( 'invoice_handler' ),
			'orderId' => $id,
		];
		ob_start();
		try {
			( new Ajax() )->$method();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$json = json_decode( ob_get_clean(), true );
		$this->assertIsString( $json['data'] ?? null, '提示視窗只能顯示文字' );
		return $json['data'];
	}

	private function last_note( int $id ): string {
		$notes = wc_get_order_notes( [ 'order_id' => $id ] );
		return $notes ? $notes[0]->content : '';
	}

	/** 內容都是看得懂的純文字 */
	private function assert_plain( string $text ): void {
		$this->assertDoesNotMatchRegularExpression( '#</?[a-z]|&\w+;|is required|Invalid|length#i', $text );
	}

	/**
	 * @testdox 沒有送出就檢查不過：視窗列出全部原因，訂單備註也有
	 * @dataProvider hpos_cases
	 */
	public function test_all_local_errors_are_listed( string $hpos ): void {
		$this->hpos = $hpos;
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'no' );
		$id   = $this->make_order();
		$text = $this->click( $id );

		$this->assertSame( 0, $this->requests );
		$this->assert_plain( $text );
		$note = $this->last_note( $id );
		foreach ( [ '商家編號', 'HashKey', 'HashIV' ] as $name ) {
			$this->assertStringContainsString( $name, $text );
			$this->assertStringContainsString( $name, $note );
		}
		$this->assertCount( 4, explode( "\n", $text ), '一行說明加三個原因' );
		$this->assertSame( '', wc_get_order( $id )->get_meta( '_ecpay_invoice_number' ) );
	}

	/**
	 * @testdox 批次改訂單狀態觸發自動開立時沒有視窗，原因寫在每張訂單的備註
	 * @dataProvider hpos_cases
	 */
	public function test_auto_issue_writes_reason_to_note( string $hpos ): void {
		$this->hpos = $hpos;
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'no' );
		update_option( 'wc_woomp_ecpay_invoice_issue_mode', 'auto' );
		update_option( 'wc_woomp_ecpay_invoice_issue_at', 'wc-completed' );
		Admin::init();
		$ids = [ $this->make_order(), $this->make_order() ];
		foreach ( $ids as $id ) {
			wc_get_order( $id )->update_status( 'completed' );
		}
		foreach ( $ids as $id ) {
			$notes = implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
			$this->assertStringContainsString( '商家編號', $notes );
			$this->assertStringContainsString( 'HashIV', $notes );
			$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
		}
		$this->assertSame( 0, $this->requests );
	}

	/**
	 * @testdox 綠界退回時一次只說一個原因：另外列出這張訂單不合規定的所有資料
	 * @dataProvider hpos_cases
	 */
	public function test_rejected_order_lists_every_bad_field( string $hpos ): void {
		$this->hpos  = $hpos;
		$this->reply = 'InvoiceDate=&InvoiceNumber=&RandomNumber=&RtnCode=1200012&RtnMsg=統一編號格式錯誤';
		$id          = $this->make_order(
			[
				'_invoice_type'         => 'company',
				'_invoice_company_name' => str_repeat( '測試公司', 16 ),
				'_invoice_tax_id'       => '123',
			],
			'012345678901234567890123'
		);
		$text        = $this->click( $id );

		$this->assertSame( 1, $this->requests, '照舊送給綠界判斷，不在本機先擋' );
		$this->assert_plain( $text );
		$note = $this->last_note( $id );
		foreach ( [ '統一編號格式錯誤', '統一編號必須是 8 碼數字', '客戶電話', '公司名稱' ] as $reason ) {
			$this->assertStringContainsString( $reason, $text );
			$this->assertStringContainsString( $reason, $note );
		}
	}

	/** @testdox 資料沒有問題、綠界因其他原因退回時，只顯示綠界的原因 */
	public function test_rejected_for_other_reason_has_no_extra_lines(): void {
		$this->reply = 'InvoiceDate=&InvoiceNumber=&RtnCode=1200031&RtnMsg=金額錯誤';
		$this->assertSame( '金額錯誤', $this->click( $this->make_order() ) );
	}

	/** @testdox 前一張訂單的錯誤不會出現在下一張 */
	public function test_hints_are_not_carried_over(): void {
		$this->reply = 'InvoiceDate=&InvoiceNumber=&RtnCode=1200031&RtnMsg=金額錯誤';
		$this->click( $this->make_order( [ '_invoice_type' => 'individual' ], '012345678901234567890123' ) );
		$this->assertSame( '金額錯誤', $this->click( $this->make_order() ) );
	}

	/** @testdox 綠界回傳的文字含 HTML：視窗沒有標籤，備註不會輸出未跳脫的內容 */
	public function test_remote_html(): void {
		$this->reply = 'InvoiceDate=&InvoiceNumber=&RtnCode=1200031&RtnMsg=' . rawurlencode( '金額錯誤<br>總額 <0<img src=x onerror=alert(1)><b>請確認</b>&amp;<script>1</script>' );
		$id          = $this->make_order();
		$this->assertSame( "金額錯誤\n總額 <0請確認&amp;1", $this->click( $id ) );
		$note = $this->last_note( $id );
		$this->assertStringNotContainsString( '<img', $note );
		$this->assertStringNotContainsString( '<script', $note );
		$this->assertStringContainsString( '金額錯誤<br>總額 &lt;0請確認&amp;1', $note );
	}

	/** @testdox 開立成功的訊息與備註照舊 */
	public function test_success_is_unchanged(): void {
		$this->reply = 'InvoiceDate=2026-12-28 10:00:00&InvoiceNumber=AB00000001&RtnCode=1&RtnMsg=開立發票成功';
		$id          = $this->make_order( [ '_invoice_type' => 'individual' ], '012345678901234567890123' );
		$this->assertSame( '開立發票成功', $this->click( $id ) );
		$this->assertSame( 'AB00000001', wc_get_order( $id )->get_meta( '_ecpay_invoice_number' ) );
		$this->assertStringContainsString( 'AB00000001', $this->last_note( $id ) );
	}

	/** @testdox 作廢時還沒送出就檢查不過：說明原因，不說成沒收到結果 */
	public function test_void_local_error(): void {
		$id    = $this->make_order();
		$order = wc_get_order( $id );
		$order->update_meta_data( '_ecpay_invoice_status', 1 );
		$order->update_meta_data( '_ecpay_invoice_number', 'A1' );
		$order->save();
		$text = $this->click( $id, 'invalid_invoice' );
		$this->assertSame( 0, $this->requests );
		$this->assert_plain( substr( $text, strpos( $text, '發票沒有作廢' ) ) );
		$this->assertStringContainsString( '發票號碼必須是 10 碼', $text );
		$this->assertStringNotContainsString( '沒有收到', $text );
		$this->assertSame( 'A1', wc_get_order( $id )->get_meta( '_ecpay_invoice_number' ) );
	}

	/** @testdox 直接呼叫 generate_invoice() 時照舊回傳 WP_Error */
	public function test_handler_still_returns_wp_error(): void {
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'no' );
		$error = ( new EcpayInvoiceHandler() )->generate_invoice( $this->make_order() );
		$this->assertWPError( $error );
		$this->assertStringContainsString( '商家編號', $error->get_error_message() );
	}

	/** @testdox 沒有對應說明的錯誤保留原文，相同的原因只列一次 */
	public function test_translate(): void {
		$this->assertSame(
			[ '統一編號必須是 8 碼數字。', '發票資料不符合綠界規定（99:Something new.）' ],
			EcpayInvoiceErrors::translate( '6:CustomerIdentifier length should be 8.<br>6:CustomerIdentifier length should be 8.<br>99:Something new.' )
		);
		$this->assertSame( [ '注意：壓碼錯誤' ], EcpayInvoiceErrors::translate( '注意：壓碼錯誤' ) );
	}
}
