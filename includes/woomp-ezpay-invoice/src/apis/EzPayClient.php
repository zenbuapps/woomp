<?php

namespace WOOMPEZPAYINVOICE\APIs;

use GuzzleHttp\Client;
use InvoicePorter\EzpayApi;
use InvoicePorter\EzpayInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * 連線 ezPay 的用戶端（issue #202）
 *
 * 套件 invoice-porter 的 HTTP client 沒有逾時，也不檢查回應格式，而且無法從外部設定。
 * 鎖的安全性靠「等待時間一定比鎖短」，所以送出請求由這裡負責，不依賴 vendor 裡的修改：
 * vendor 被還原成原版時，保護仍然有效。
 */
final class EzPayClient extends EzpayInvoice {

	/**
	 * 每次連線的秒數上限
	 */
	public const TIMEOUT = 60;

	/**
	 * 最多跟隨幾次轉址，每次轉址會重新計時。
	 *
	 * TIMEOUT × ( 1 + MAX_REDIRECTS ) 必須小於 InvoiceLock::TTL。
	 */
	public const MAX_REDIRECTS = 1;

	/**
	 * Guzzle handler，測試時注入
	 *
	 * @var callable|null
	 */
	private $handler;

	/**
	 * Construct
	 *
	 * @param array         $account       商店代號與金鑰.
	 * @param bool          $is_production 是否為正式環境.
	 * @param callable|null $handler       測試用的 guzzle handler.
	 */
	public function __construct( array $account, $is_production = true, ?callable $handler = null ) {
		parent::__construct( $account, $is_production );
		$this->handler = $handler;
		$this->config  = [
			'response-type'    => 'JSON',
			'api-gate'         => 'https://inv.ezpay.com.tw/Api/',
			'api-gate-testing' => 'https://cinv.ezpay.com.tw/Api/',
			'success-code'     => 'SUCCESS',
		];
	}

	/**
	 * 開立發票
	 *
	 * @param array $post_data 開立參數.
	 * @return $this
	 */
	public function create( $post_data ) {
		$this->request( 'invoice_issue', '1.4', $post_data );
		return $this;
	}

	/**
	 * 查詢發票
	 *
	 * @param array $post_data 查詢參數.
	 * @return $this
	 */
	public function info( $post_data ) {
		$this->request( 'invoice_search', '1.2', $post_data );
		return $this;
	}

	/**
	 * 作廢發票
	 *
	 * 作廢的回應缺少驗章需要的欄位，所以有隨機碼時先查詢發票，用查到的資料驗章。
	 *
	 * @param array $post_data 作廢參數.
	 * @return $this
	 */
	public function invalid( $post_data ) {
		$invoice = null;
		if ( array_key_exists( 'RandomNum', $post_data ) ) {
			$invoice = $this->info(
				[
					'SearchType'    => 0,
					'InvoiceNumber' => $post_data['InvoiceNumber'],
					'RandomNum'     => $post_data['RandomNum'],
				]
			)->getResult();
		}

		$this->request( 'invoice_invalid', '1.0', $post_data, null !== $invoice, $invoice );
		return $this;
	}

	/**
	 * 送出請求並存下回應
	 *
	 * @param string      $api        API 名稱.
	 * @param string      $version    API 版本.
	 * @param array       $post_data  參數.
	 * @param bool        $do_check   是否驗章.
	 * @param object|null $check_data 驗章用的發票資料，沒有就用回應內容.
	 * @return void
	 * @throws \RuntimeException 連線失敗、逾時、回應格式不對或驗章失敗.
	 */
	private function request( string $api, string $version, array $post_data, bool $do_check = true, $check_data = null ): void {
		$options = [
			'connect_timeout' => 15,
			'timeout'         => self::TIMEOUT,
			'allow_redirects' => [ 'max' => self::MAX_REDIRECTS ],
		];
		if ( null !== $this->handler ) {
			$options['handler'] = $this->handler;
		}

		$post_data = array_merge(
			[
				'Version'     => $version,
				'RespondType' => 'JSON',
				'TimeStamp'   => time(),
			],
			$post_data
		);

		$gate = $this->config[ $this->isProduction ? 'api-gate' : 'api-gate-testing' ];
		$body = (string) ( new Client( $options ) )->request(
			'POST',
			$gate . $api,
			[
				'form_params' => [
					'MerchantID_' => $this->merchantID,
					'PostData_'   => ( new EzpayApi( $this ) )->encryptPostData( $post_data ),
				],
			]
		)->getBody();

		// 不是 ezPay 的回應格式（例如閘道的錯誤頁）時，不知道有沒有開立，不可當成成功或失敗。
		$response = json_decode( $body );
		$status   = $response->Status ?? '';
		if ( ! is_string( $status ) || '' === $status ) {
			throw new \RuntimeException( 'ezPay 回應格式錯誤' );
		}

		// Result 正常是 JSON 字串；失敗時是空陣列。
		$result = $response->Result ?? null;
		$result = is_string( $result ) ? json_decode( $result ) : null;

		if ( 'SUCCESS' === $status && $do_check && ! $this->is_check_code_valid( $result, $check_data ?? $result ) ) {
			throw new \RuntimeException( 'ezPay 回應驗章失敗' );
		}

		$parsed = [
			'message' => (string) ( $response->Message ?? '' ),
			'code'    => $status,
			'result'  => $result,
		];
		$raw    = [
			'status'  => $status,
			'message' => $parsed['message'],
			'result'  => $result,
		];
		$this->setResponse( (object) ( $parsed + [ 'raw' => (object) $raw ] ), $status );
	}

	/**
	 * 驗證 CheckCode
	 *
	 * @param object|null $result  回應內容.
	 * @param object|null $invoice 驗章用的發票資料.
	 * @return bool
	 */
	private function is_check_code_valid( $result, $invoice ): bool {
		// 欄位依名稱 A 到 Z 排序。
		$fields = [
			'InvoiceTransNo'  => $invoice->InvoiceTransNo ?? '',
			'MerchantID'      => $this->merchantID,
			'MerchantOrderNo' => $invoice->MerchantOrderNo ?? '',
			'RandomNum'       => $invoice->RandomNum ?? '',
			'TotalAmt'        => $invoice->TotalAmt ?? '',
		];
		$code   = strtoupper( hash( 'sha256', "HashIV={$this->hashIV}&" . http_build_query( $fields ) . "&HashKey={$this->hashKey}" ) );

		return hash_equals( $code, (string) ( $result->CheckCode ?? '' ) );
	}
}
