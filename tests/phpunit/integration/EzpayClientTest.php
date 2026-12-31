<?php
/**
 * EzPayClient 整合測試（issue #202）
 *
 * 用 guzzle 的 MockHandler 取代網路層，驗證逾時、回應格式檢查與驗章都在 Woomp 自己的程式裡，
 * 不依賴 vendor/dennykuo/invoice-porter 的修改。
 *
 * @package Woomp\Tests\Integration
 */

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use WOOMPEZPAYINVOICE\APIs\EzPayClient;
use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;

/**
 * @covers includes/woomp-ezpay-invoice/
 * @group invoice
 * @group ezpay-invoice
 */
final class EzpayClientTest extends WP_UnitTestCase {

	private const KEY = '12345678901234567890123456789012';
	private const IV  = '1234567890123456';

	/** @var array<int, array> 送出的請求 */
	private $history = [];

	private function make_client( Response ...$responses ): EzPayClient {
		$stack = HandlerStack::create( new MockHandler( $responses ) );
		$stack->push( Middleware::history( $this->history ) );
		$client = new EzPayClient(
			[
				'merchantID' => '30000001',
				'hashKey'    => self::KEY,
				'hashIV'     => self::IV,
			],
			false,
			$stack
		);
		// 套件建構時會換掉全域 exception handler，測試中要還原。
		restore_exception_handler();
		return $client;
	}

	private static function reply( string $status, $result = [] ): Response {
		return new Response(
			200,
			[],
			wp_json_encode(
				[
					'Status'  => $status,
					'Message' => '訊息',
					'Result'  => $result ? wp_json_encode( $result ) : [],
				]
			)
		);
	}

	private static function invoice(): array {
		$check = [
			'InvoiceTransNo'  => '20051309002377869',
			'MerchantID'      => '30000001',
			'MerchantOrderNo' => '123_1700000000',
			'RandomNum'       => '0991',
			'TotalAmt'        => 500,
		];
		return $check + [
			'InvoiceNumber' => 'AA00000076',
			'CheckCode'     => strtoupper( hash( 'sha256', 'HashIV=' . self::IV . '&' . http_build_query( $check ) . '&HashKey=' . self::KEY ) ),
		];
	}

	private function sent( int $index ): array {
		parse_str( (string) $this->history[ $index ]['request']->getBody(), $form );
		$plain = openssl_decrypt( hex2bin( $form['PostData_'] ), 'AES-256-CBC', self::KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::IV );
		parse_str( substr( $plain, 0, -ord( $plain[-1] ) ), $data );
		return $data + [ 'MerchantID_' => $form['MerchantID_'] ];
	}

	/**
	 * @testdox 開立：網址、加密內容、逾時設定正確，驗章通過
	 */
	public function test_create() {
		$client = $this->make_client( self::reply( 'SUCCESS', self::invoice() ) );
		$client->create( [ 'TotalAmt' => 500 ] );

		$this->assertTrue( $client->isOK() );
		$this->assertSame( 'AA00000076', $client->getResult( 'InvoiceNumber' ) );
		$this->assertSame( 'POST', $this->history[0]['request']->getMethod() );
		$this->assertSame( 'https://cinv.ezpay.com.tw/Api/invoice_issue', (string) $this->history[0]['request']->getUri() );
		$this->assertSame( EzPayClient::TIMEOUT, $this->history[0]['options']['timeout'] );
		$sent = $this->sent( 0 );
		$this->assertSame( [ '500', '1.4', 'JSON', '30000001' ], [ $sent['TotalAmt'], $sent['Version'], $sent['RespondType'], $sent['MerchantID_'] ] );
	}

	/**
	 * @testdox 作廢：先查詢再作廢，並用查到的資料驗章
	 */
	public function test_invalid() {
		$invoice = self::invoice();
		$client  = $this->make_client(
			self::reply( 'SUCCESS', $invoice ),
			self::reply( 'SUCCESS', [ 'InvoiceNumber' => 'AA00000076', 'CheckCode' => $invoice['CheckCode'] ] )
		);
		$client->invalid( [ 'InvoiceNumber' => 'AA00000076', 'RandomNum' => '0991', 'InvalidReason' => '發票作廢' ] );
		$this->assertTrue( $client->isOK() );
		$this->assertSame( 'https://cinv.ezpay.com.tw/Api/invoice_invalid', (string) $this->history[1]['request']->getUri() );
	}

	/**
	 * @testdox ezPay 回錯誤代碼與空的 Result 時不丟例外
	 */
	public function test_error_code() {
		$client = $this->make_client( self::reply( 'KEY10002' ) );
		$client->create( [] );
		$this->assertFalse( $client->isOK() );
		$this->assertSame( 'KEY10002', $client->getErrorMessage()['code'] );
	}

	public function bad_responses(): array {
		return [
			'HTML'         => [ new Response( 200, [], '<html>Bad Gateway</html>' ) ],
			'空白'         => [ new Response( 200, [], '' ) ],
			'沒有 Status'  => [ new Response( 200, [], '{"foo":1}' ) ],
			'HTTP 502'     => [ new Response( 502, [], 'Bad Gateway' ) ],
			'驗章錯誤'     => [ self::reply( 'SUCCESS', [ 'CheckCode' => 'X' ] + self::invoice() ) ],
			'成功但沒內容' => [ self::reply( 'SUCCESS' ) ],
		];
	}

	/**
	 * @testdox 回應無法判讀時丟例外，不沿用上一次查詢的成功狀態
	 * @dataProvider bad_responses
	 */
	public function test_bad_response( Response $bad ) {
		$client = $this->make_client( self::reply( 'SUCCESS', self::invoice() ), $bad );
		$client->info( [] );
		$this->expectException( RuntimeException::class );
		$client->create( [] );
	}

	/**
	 * @testdox 外掛預設使用 EzPayClient
	 */
	public function test_handler_uses_client() {
		$property = new ReflectionProperty( EzPayInvoiceHandler::class, 'invoice' );
		$property->setAccessible( true );
		$this->assertInstanceOf( EzPayClient::class, $property->getValue( new EzPayInvoiceHandler() ) );
		restore_exception_handler();
	}
}
