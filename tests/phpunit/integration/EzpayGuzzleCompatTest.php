<?php
/**
 * ezPay 電子發票與 guzzle 7 的相容性測試（issue #181）
 *
 * 用 guzzle 的 MockHandler 取代網路層，讓 `InvoicePorter\EzpayApi` 走真正的 guzzle 程式碼，驗證：
 * - 以大寫 POST 送出表單（guzzle 7.11 起小寫方法會觸發 deprecated，guzzle 8 不再自動轉大寫）
 * - 成功與失敗回應都能正確解析，過程沒有任何 deprecated（含 guzzle 以 @ 抑制的）
 * - init.php 略過的 Composer 檔案代碼確實是 guzzle 的 functions_include.php
 *
 * @package Woomp\Tests\Integration
 */

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvoicePorter\EzpayApi;
use InvoicePorter\EzpayInvoice;

/**
 * Class EzpayGuzzleCompatTest
 */
class EzpayGuzzleCompatTest extends WP_UnitTestCase {

	private const HASH_KEY = 'abcdefghijklmnopqrstuvwxyz123456';
	private const HASH_IV  = '1234567890123456';

	/**
	 * 送出的請求紀錄。
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $history = [];

	/**
	 * 以指定回應建立 EzpayApi。
	 *
	 * @param array<string, mixed> $body ezPay 回應內容。
	 */
	private function make_api( array $body ): EzpayApi {
		$invoice = new EzpayInvoice(
			[
				'merchantID' => '30000001',
				'hashKey'    => self::HASH_KEY,
				'hashIV'     => self::HASH_IV,
			],
			false
		);
		// 套件建構時會換掉全域 exception handler，測試中要還原。
		restore_exception_handler();

		$api   = new EzpayApi( $invoice );
		$stack = HandlerStack::create( new MockHandler( [ new Response( 200, [], (string) wp_json_encode( $body ) ) ] ) );
		$stack->push( Middleware::history( $this->history ) );

		$property = new ReflectionProperty( EzpayApi::class, 'httpClient' );
		$property->setAccessible( true );
		$property->setValue(
			$api,
			new Client(
				[
					'base_uri' => $invoice->config['api-gate-testing'],
					'handler'  => $stack,
				]
			)
		);
		return $api;
	}

	/**
	 * 執行 callback，並收集過程中所有 PHP 錯誤（含以 @ 抑制的）。
	 *
	 * @param callable $callback 要執行的內容。
	 * @return array{0: mixed, 1: array<int, string>}
	 */
	private function run_collecting_errors( callable $callback ): array {
		$errors = [];
		set_error_handler(
			static function ( $no, $message ) use ( &$errors ) {
				$errors[] = $message;
				return true;
			}
		);
		try {
			$result = $callback();
		} finally {
			restore_error_handler();
		}
		return [ $result, $errors ];
	}

	/**
	 * 開立成功：請求格式正確、驗章通過、沒有 deprecated。
	 */
	public function test_開立成功時以大寫POST送出且沒有deprecated(): void {
		$result = [
			'MerchantID'      => '30000001',
			'InvoiceTransNo'  => '20051309002377869',
			'MerchantOrderNo' => '123_1700000000',
			'TotalAmt'        => 500,
			'InvoiceNumber'   => 'AA00000076',
			'RandomNum'       => '0991',
			'CreateTime'      => '2026-12-12 12:00:00',
		];
		$check  = [
			'InvoiceTransNo'  => $result['InvoiceTransNo'],
			'MerchantID'      => $result['MerchantID'],
			'MerchantOrderNo' => $result['MerchantOrderNo'],
			'RandomNum'       => $result['RandomNum'],
			'TotalAmt'        => $result['TotalAmt'],
		];

		$result['CheckCode'] = strtoupper( hash( 'sha256', 'HashIV=' . self::HASH_IV . '&' . http_build_query( $check ) . '&HashKey=' . self::HASH_KEY ) );

		$api = $this->make_api(
			[
				'Status'  => 'SUCCESS',
				'Message' => '發票開立成功',
				'Result'  => wp_json_encode( $result ),
			]
		);

		[ $response, $errors ] = $this->run_collecting_errors( static fn() => $api->send( 'invoice_issue', [ 'TotalAmt' => 500 ] ) );

		$this->assertSame( [], $errors );
		$this->assertSame( 'SUCCESS', $response->status );
		$this->assertSame( 'AA00000076', $response->result->InvoiceNumber );

		$request = $this->history[0]['request'];
		$this->assertSame( 'POST', $request->getMethod() );
		$this->assertSame( 'https://cinv.ezpay.com.tw/Api/invoice_issue', (string) $request->getUri() );
		$this->assertSame( 'application/x-www-form-urlencoded', $request->getHeaderLine( 'Content-Type' ) );
		parse_str( (string) $request->getBody(), $form );
		$this->assertSame( '30000001', $form['MerchantID_'] );
		$this->assertSame( '500', $api->decryptPostData( $form['PostData_'] )['TotalAmt'] );
	}

	/**
	 * 開立失敗：ezPay 回傳錯誤代碼與空的 Result 時要能解析，不丟例外。
	 */
	public function test_開立失敗時回傳ezPay的錯誤訊息(): void {
		$api = $this->make_api(
			[
				'Status'  => 'KEY10002',
				'Message' => '資料解密錯誤',
				'Result'  => [],
			]
		);

		[ $response, $errors ] = $this->run_collecting_errors( static fn() => $api->send( 'invoice_issue', [ 'TotalAmt' => 500 ] ) );

		$this->assertSame( [], $errors );
		$this->assertSame( 'KEY10002', $response->status );
		$this->assertSame( '資料解密錯誤', $response->message );
		$this->assertNull( $response->result );
	}

	/**
	 * init.php 以固定代碼略過 guzzle 的全域函式檔，升級 guzzle 後代碼若改變要能發現。
	 */
	public function test_init略過的檔案代碼對應guzzle函式檔(): void {
		$id    = md5( 'guzzlehttp/guzzle:src/functions_include.php' );
		$files = require WOOMP_PLUGIN_DIR_TEST . 'vendor/composer/autoload_files.php';

		$this->assertArrayHasKey( $id, $files );
		$this->assertStringEndsWith( '/guzzlehttp/guzzle/src/functions_include.php', $files[ $id ] );
		$this->assertStringContainsString( $id, (string) file_get_contents( WOOMP_PLUGIN_DIR_TEST . 'init.php' ) );
	}
}
