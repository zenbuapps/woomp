<?php
/**
 * 假的綠界、PayNow 電子發票平台，掛在 pre_http_request，不會連線到真正的服務
 *
 * 綠界的回應格式依測試平台實測（2026-12-27）；PayNow 依官方手冊 V1.5。
 * 手冊沒有寫 PayNow 遇到重複訂單編號會怎樣，所以用最壞的情況：照樣再開一張。
 *
 * @package Woomp\Tests
 */

/**
 * 假的電子發票平台
 */
final class Woomp_Fake_Invoice_Platform {

	/** @var array<int, array{order_no:string,number:string,amount:float,void:bool}> 開過的發票 */
	public $invoices = [];

	/** @var array<int, array> 收到的開立請求 */
	public $created = [];

	/** @var int 收到的查詢次數 */
	public $queries = 0;

	/** @var string 開立時的行為：ok、lost（開了但沒回應）、dead（沒開也沒回應）、reject（明確拒絕） */
	public $create_mode = 'ok';

	/** @var string 查詢時的行為：ok、dead */
	public $query_mode = 'ok';

	/** @var string 作廢時的行為：ok、dead */
	public $void_mode = 'ok';

	/** @var callable|null 等待開立回應期間執行（模擬延遲時另一個請求進來） */
	public $while_waiting;

	/** @var callable|null 等待作廢回應期間執行 */
	public $while_voiding;

	/**
	 * pre_http_request 的 callback
	 *
	 * @param mixed  $pre  前一個 filter 的結果.
	 * @param array  $args 請求參數.
	 * @param string $url  網址.
	 * @return mixed
	 */
	public function handle( $pre, $args, $url ) {
		if ( ! is_array( $args['headers'] ) ) {
			throw new TypeError( 'headers 不是陣列時，WordPress 送出會出錯' );
		}
		if ( false !== strpos( $url, 'ecpay.com.tw' ) ) {
			return $this->ecpay( (string) wp_parse_url( $url, PHP_URL_PATH ), (string) $args['body'] );
		}
		if ( false !== strpos( $url, 'PayNowEInvoice.asmx' ) ) {
			return $this->paynow( (string) $args['body'] );
		}
		return $pre;
	}

	/** 目前有效（未作廢）的發票數 */
	public function count_valid(): int {
		return count( array_filter( $this->invoices, static fn( $invoice ) => ! $invoice['void'] ) );
	}

	private function ecpay( string $path, string $body ) {
		parse_str( $body, $data );
		switch ( $path ) {
			case '/Invoice/Issue':
				$no       = $data['RelateNumber'];
				$existing = $this->find( 'order_no', $no );
				$reply    = $existing ? 'RtnCode=5070357&RtnMsg=自訂編號重覆&InvoiceNumber=&InvoiceDate=' : null;
				$invoice  = $this->issue( $data, $no, (float) $data['SalesAmount'], (bool) $existing );
				if ( is_wp_error( $invoice ) ) {
					return $invoice;
				}
				if ( 'reject' === $this->create_mode ) {
					return self::reply( 'InvoiceDate=&InvoiceNumber=&RandomNumber=&RtnCode=1200031&RtnMsg=金額錯誤', 500 );
				}
				return self::reply( $reply ?? "InvoiceDate=2026-12-27 10:00:00&InvoiceNumber={$invoice}&RandomNumber=0991&RtnCode=1&RtnMsg=開立發票成功" );
			case '/Query/Issue':
				++$this->queries;
				if ( 'dead' === $this->query_mode ) {
					return self::timeout();
				}
				$found = $this->find( 'order_no', $data['RelateNumber'] );
				return self::reply(
					$found
						? "IIS_Invalid_Status=" . (int) $found['void'] . "&IIS_Issue_Status=1&IIS_Number={$found['number']}&IIS_Relate_Number={$found['order_no']}&IIS_Sales_Amount={$found['amount']}&RtnCode=1&RtnMsg=查詢發票成功"
						: 'RtnCode=1000002&RtnMsg=查詢開立發票失敗'
				);
			case '/Invoice/IssueInvalid':
				return $this->void( $data['InvoiceNumber'] ) ?? self::reply( "InvoiceNumber={$data['InvoiceNumber']}&RtnCode=1&RtnMsg=作廢發票成功" );
		}
		return self::timeout();
	}

	private function paynow( string $body ) {
		preg_match( '#<soap12:Body><(\w+)#', $body, $m );
		$method = $m[1];
		$param  = static fn( $name ) => preg_match( "#<{$name}>(.*?)</{$name}>#s", $body, $m ) ? html_entity_decode( $m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) : '';
		$rows   = [];
		foreach ( array_filter( explode( PHP_EOL, base64_decode( urldecode( $param( 'csvStr' ) ) ) ) ) as $line ) {
			$rows[] = array_map( static fn( $col ) => ltrim( $col, "'" ), explode( ',', $line ) );
		}

		switch ( $method ) {
			case 'UploadInvoice_Patch':
				$orders = [];
				foreach ( $rows as $row ) {
					$orders[ $row[0] ] = ( $orders[ $row[0] ] ?? 0 ) + (float) $row[13];
				}
				$issued = [];
				foreach ( $orders as $no => $amount ) {
					$number = $this->issue( $rows, (string) $no, $amount );
					if ( is_wp_error( $number ) ) {
						return $number;
					}
					$issued[] = "{$no}_{$number}";
				}
				return self::soap( $method, 'reject' === $this->create_mode || ! $issued ? '統一編號格式錯誤' : 'S_' . count( $issued ) . ',' . implode( ',', $issued ) );
			case 'Get_InvoiceURL_I':
				return self::soap( $method, 'https://example.com/' . $param( 'InvoiceNo' ) );
			case 'CancelInvoice_I':
				return $this->void( $param( 'InvoiceNo' ) ) ?? self::soap( $method, 'S' );
		}

		++$this->queries;
		if ( 'dead' === $this->query_mode ) {
			return self::timeout();
		}
		if ( 'Check_invoiceOrder' === $method ) {
			$found = $this->find( 'order_no', $param( 'orderno' ) );
			return self::soap( $method, $found ? 'S,' . $found['number'] : 'F' );
		}
		if ( 'Invoice_Info' === $method ) {
			$found = $this->find( 'number', $param( 'InvoiceNo' ) );
			return self::soap( $method, ! $found ? '沒有此筆發票資訊' : ( $found['void'] ? '作廢' : '開立,' . $found['amount'] ) );
		}
		$found = $this->find( 'order_no', $rows[0][0] );
		return self::soap( $method, $found && ! $found['void'] ? '訂單編號重複' : 'S_資料驗證成功' );
	}

	/** 開立一張，回傳發票號碼；沒有回應時回傳 WP_Error */
	private function issue( array $data, string $order_no, float $amount, bool $duplicated = false ) {
		$this->created[] = $data;
		if ( $this->while_waiting ) {
			$callback            = $this->while_waiting;
			$this->while_waiting = null;
			$callback();
		}
		$number = '';
		if ( in_array( $this->create_mode, [ 'ok', 'lost' ], true ) && ! $duplicated ) {
			$number           = sprintf( 'AB%08d', count( $this->invoices ) + 1 );
			$this->invoices[] = [
				'order_no' => $order_no,
				'number'   => $number,
				'amount'   => $amount,
				'void'     => false,
			];
		}
		return in_array( $this->create_mode, [ 'lost', 'dead' ], true ) ? self::timeout() : $number;
	}

	/** 作廢一張；沒有回應時回傳 WP_Error */
	private function void( string $number ) {
		foreach ( $this->invoices as $key => $invoice ) {
			if ( $invoice['number'] === $number && 'ok' === $this->void_mode ) {
				$this->invoices[ $key ]['void'] = true;
			}
		}
		if ( $this->while_voiding ) {
			$callback            = $this->while_voiding;
			$this->while_voiding = null;
			$callback();
		}
		return 'ok' === $this->void_mode ? null : self::timeout();
	}

	/** 找最後一張符合的發票 */
	private function find( string $field, string $value ): ?array {
		$found = array_filter( $this->invoices, static fn( $invoice ) => $invoice[ $field ] === $value );
		return $found ? end( $found ) : null;
	}

	private static function timeout(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}

	private static function soap( string $method, string $result ): array {
		return self::reply( '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope"><soap:Body><' . $method . 'Response xmlns="https://invoice.PayNow.com.tw/"><' . $method . 'Result>' . $result . '</' . $method . 'Result></' . $method . 'Response></soap:Body></soap:Envelope>' );
	}

	/** 綠界的錯誤回應實測是 HTTP 500 加上內容 */
	private static function reply( string $body, int $code = 200 ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [
				'code'    => $code,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}
}
