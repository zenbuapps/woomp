<?php
/**
 * 綠界作廢發票的提示視窗
 *
 * 提示視窗是 alert()，只能顯示純文字；以前直接顯示訂單備註用的 HTML，店家會看到 <b>、<br>。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;
use WOOMPECPAYINVOICE\ShopOrder\Ajax;

/**
 * @group invoice
 */
final class EcpayInvoiceVoidMessageTest extends WP_UnitTestCase {

	/** @var string|WP_Error 綠界的回應內容 */
	private $reply;

	public function setUp(): void {
		parent::setUp();
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'yes' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_http_request', [ $this, 'answer' ] );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'answer' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST = [];
		parent::tearDown();
	}

	/** 攔截所有對外請求 */
	public function answer() {
		return is_wp_error( $this->reply ) ? $this->reply : [
			'headers'  => [],
			'body'     => $this->reply,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	private function make_order( string $number = 'AB00000001' ): int {
		$order = wc_create_order();
		$order->update_meta_data( '_ecpay_invoice_status', 1 );
		$order->update_meta_data( '_ecpay_invoice_number', $number );
		$order->save();
		return $order->get_id();
	}

	/** 按下作廢，回傳提示視窗會顯示的文字 */
	private function void_by_ajax( int $id ): string {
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
			( new Ajax() )->invalid_invoice();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$json = json_decode( ob_get_clean(), true );
		$this->assertTrue( $json['success'] );
		return $json['data'];
	}

	private function last_note( int $id ): string {
		return wc_get_order_notes( [ 'order_id' => $id ] )[0]->content;
	}

	/** @testdox 提示視窗是分行的純文字，訂單備註照舊是 HTML */
	public function test_popup_is_plain_text(): void {
		$this->reply = 'InvoiceNumber=AB00000001&RtnCode=1&RtnMsg=作廢發票成功';
		$id          = $this->make_order();
		$text        = $this->void_by_ajax( $id );

		$this->assertDoesNotMatchRegularExpression( '/<|&\w+;/', $text );
		$this->assertCount( 3, explode( "\n", $text ) );
		$this->assertStringContainsString( 'AB00000001', $text );
		$this->assertStringContainsString( '作廢發票成功', $text );

		$note = $this->last_note( $id );
		$this->assertStringContainsString( '<b>', $note );
		$this->assertSame( 2, substr_count( $note, '<br>' ) );
		$this->assertSame( '', wc_get_order( $id )->get_meta( '_ecpay_invoice_number' ) );
	}

	/** @testdox 綠界回傳的文字含 HTML 時：備註跳脫，提示視窗原樣顯示成文字 */
	public function test_remote_text_is_escaped(): void {
		$evil        = '失敗<img src=x onerror=alert(1)><b>粗體</b> A&B';
		$this->reply = 'InvoiceNumber=' . rawurlencode( '<script>1</script>' ) . '&RtnCode=5070450&RtnMsg=' . rawurlencode( $evil );
		$id          = $this->make_order();
		$text        = $this->void_by_ajax( $id );

		$note = $this->last_note( $id );
		$this->assertStringNotContainsString( '<img', $note );
		$this->assertStringNotContainsString( '<script', $note );
		$this->assertStringContainsString( esc_html( $evil ), $note );
		$this->assertStringContainsString( $evil, $text );
		$this->assertSame( 'AB00000001', wc_get_order( $id )->get_meta( '_ecpay_invoice_number' ), '作廢失敗要保留發票號碼' );
	}

	/** @testdox 沒有收到結果、或送出前檢查不過時，也不會出現標籤 */
	public function test_error_text_has_no_tags(): void {
		$this->reply = new WP_Error( 'http_request_failed', 'timed out' );
		$text        = $this->void_by_ajax( $this->make_order() );
		$this->assertStringContainsString( '請稍後再作廢一次', $text );
		$this->assertDoesNotMatchRegularExpression( '/<\/?\w/', $text );

		// 發票號碼長度不對，SDK 用 <br> 串接多個錯誤.
		$text = $this->void_by_ajax( $this->make_order( 'A1' ) );
		$this->assertStringContainsString( '發票號碼必須是 10 碼', $text );
		$this->assertDoesNotMatchRegularExpression( '/<\/?\w/', $text );
	}

	/** @testdox invalid_invoice() 仍回傳訂單備註用的 HTML，直接呼叫的程式不受影響 */
	public function test_handler_return_value_is_unchanged(): void {
		$this->reply = 'InvoiceNumber=AB00000001&RtnCode=1&RtnMsg=作廢發票成功';
		$id          = $this->make_order();
		$this->assertSame( ( new EcpayInvoiceHandler() )->invalid_invoice( $id ), $this->last_note( $id ) );
	}
}
