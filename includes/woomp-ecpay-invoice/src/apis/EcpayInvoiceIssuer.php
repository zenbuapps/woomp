<?php

namespace WOOMPECPAYINVOICE\APIs;

defined( 'ABSPATH' ) || exit;

/**
 * 綠界電子發票防重複開立
 *
 * 綠界的自訂編號（RelateNumber）同一商店不可重複，重複送出會回 5070357 且不會再開一張。
 * 所以結果不明、查詢後確定沒有開立時，沿用同一個編號重送，不必等待。
 */
final class EcpayInvoiceIssuer extends \Woomp_Invoice_Issuer {

	/**
	 * 自訂編號重複：代表這個編號已經開立過
	 */
	private const CODE_DUPLICATED = '5070357';

	/**
	 * 查無發票（Query/Issue，2026-12-27 於測試平台實測）
	 */
	private const CODE_NOT_FOUND = '1000002';

	/**
	 * 開立與作廢共用的處理器
	 *
	 * @var EcpayInvoiceHandler
	 */
	private $handler;

	/**
	 * 送出前就發現資料不合規定時的錯誤
	 *
	 * @var \WP_Error|null
	 */
	private $data_error = null;

	/**
	 * Construct
	 *
	 * @param EcpayInvoiceHandler $handler 處理器.
	 */
	public function __construct( EcpayInvoiceHandler $handler ) {
		$this->handler = $handler;
	}

	/**
	 * 最近一次開立時，送出前就發現的資料錯誤
	 *
	 * @return \WP_Error|null
	 */
	public function get_data_error(): ?\WP_Error {
		return $this->data_error;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_name(): string {
		return '綠界';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_slug(): string {
		return 'ecpay';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_meta_keys(): array {
		return [
			'number' => '_ecpay_invoice_number',
			'status' => '_ecpay_invoice_status',
		];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function is_valid_invoice( string $number, string $status ): bool {
		return '' !== $number && '0' !== $status;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_merchant_id(): string {
		return (string) $this->handler->get_api_key()['merchant_id'];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function is_production(): bool {
		return ! wc_string_to_bool( get_option( 'wc_woomp_ecpay_invoice_testmode_enabled' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_settle_seconds(): int {
		return 0;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function prepare( \WC_Order $order, string $reuse ): ?array {
		if ( '0' === $order->get_total() ) {
			return null;
		}
		// 自訂編號必須唯一：時間(秒) + 訂單編號 + 亂數，避免同一秒批次開立時撞號。
		$order_no = '' !== $reuse ? $reuse : get_option( 'wc_woomp_ecpay_invoice_order_prefix' ) . date( 'YmdHis' ) . $order->get_id() . wp_rand( 10, 99 ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$request  = $this->handler->build_issue_request( $order, $order_no );
		return [
			'order_no' => $order_no,
			'amount'   => (string) $request->Send['SalesAmount'],
			'payload'  => $request,
		];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function send( \WC_Order $order, array $prepared ): array {
		$this->data_error             = null;
		Ecpay_Woo_Invoice_Send::$sent = false;

		self::log( '送給綠界前的資料: ', $prepared['payload']->Send );
		try {
			$return_info = self::parse( $prepared['payload']->Check_Out() );
		} catch ( \Exception $e ) {
			if ( Ecpay_Woo_Invoice_Send::$sent ) {
				throw $e;
			}
			$message          = EcpayInvoiceErrors::to_list( __( '發票沒有開立，請修正後再開立一次：', 'woomp' ), EcpayInvoiceErrors::translate( $e->getMessage() ) );
			$this->data_error = new \WP_Error( 'error', $message );
			// 批次改狀態等自動開立沒有提示視窗，店家只能從備註看到原因.
			$order->add_order_note( __( '<b>Invoice issue faild</b>', 'woomp' ) . '<br>' . EcpayInvoiceErrors::to_html( $message ) );
			return self::answer( 'failed', '', $message );
		}
		self::log( '綠界回傳的資料: ', $return_info );

		$code    = (string) ( $return_info['RtnCode'] ?? '' );
		$number  = (string) ( $return_info['InvoiceNumber'] ?? '' );
		$message = (string) ( $return_info['RtnMsg'] ?? array_key_first( $return_info ) ?? '' );
		if ( '' === $code || self::CODE_DUPLICATED === $code || ( '1' === $code && '' === $number ) ) {
			return self::answer( 'unknown', '', trim( "{$code} " . wp_strip_all_tags( $message ) ) );
		}

		$message  = EcpayInvoiceErrors::to_text( $message );
		$problems = '1' === $code ? [] : EcpayInvoiceErrors::get_data_problems();
		if ( $problems ) {
			$message = EcpayInvoiceErrors::to_list( $message . "\n" . __( '這張訂單的資料有以下問題，請一併修正：', 'woomp' ), $problems );
		}

		// 於備註區寫入發票資訊.
		$date = (string) ( $return_info['InvoiceDate'] ?? '' );
		$note = __( '<b>Invoice issue faild</b>', 'woomp' );
		if ( '' !== $date ) {
			$note = __( '<b>Invoice issue result</b>', 'woomp' ) . __( '<br>Generate Time: ', 'woomp' ) . esc_html( $date ) . __( '<br>Invoice Number: ', 'woomp' ) . esc_html( $number );
		}
		$order->add_order_note( $note . __( '<br>Invoice Message: ', 'woomp' ) . EcpayInvoiceErrors::to_html( $message ) );

		return self::answer( '1' === $code ? 'issued' : 'failed', $number, $message );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function query( \WC_Order $order, string $order_no, array $attempt ): array {
		$request                       = $this->handler->create_request( 'INVOICE_SEARCH', 'request_url_query' );
		$request->Send['RelateNumber'] = $order_no;

		$info   = self::parse( $request->Check_Out() );
		$code   = (string) ( $info['RtnCode'] ?? '' );
		$answer = [
			'status' => 'unknown',
			'number' => '',
			'detail' => '查詢結果：' . $code . ' ' . ( $info['RtnMsg'] ?? '' ),
		];

		if ( self::CODE_NOT_FOUND === $code ) {
			$answer['status'] = 'absent';
		} elseif ( '1' === $code && ( $info['IIS_Relate_Number'] ?? '' ) === $order_no && ! empty( $info['IIS_Number'] ) ) {
			if ( '1' === ( $info['IIS_Invalid_Status'] ?? '' ) ) {
				$answer['status'] = 'voided';
			} elseif ( (float) ( $info['IIS_Sales_Amount'] ?? -1 ) === (float) $attempt['amount'] ) {
				$answer['status'] = 'issued';
				$answer['number'] = $info['IIS_Number'];
			} else {
				$answer['detail'] = "查到發票 {$info['IIS_Number']}，但金額和這次送出的不同";
			}
		}
		return $answer;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function set_issued( \WC_Order $order, string $number ): void {
		// 異動已經開立發票的狀態 1.已經開立 0.尚未開立.
		$order->update_meta_data( '_ecpay_invoice_status', 1 );
		$order->update_meta_data( '_ecpay_invoice_number', $number );
	}

	/**
	 * 解析綠界回應
	 *
	 * @param mixed $result SDK 回傳值.
	 * @return array
	 */
	private static function parse( $result ): array {
		if ( is_string( $result ) ) {
			$info = [];
			parse_str( $result, $info );
			return $info;
		}
		return (array) $result;
	}

	/**
	 * 組合 send() 的回傳值
	 *
	 * @param string $status  結果.
	 * @param string $number  發票號碼.
	 * @param string $message 訊息.
	 * @return array{status:string,number:string,message:string}
	 */
	private static function answer( string $status, string $number, string $message ): array {
		return [
			'status'  => $status,
			'number'  => $number,
			'message' => $message,
		];
	}

	/**
	 * 紀錄 log
	 *
	 * @param string $title 標題.
	 * @param mixed  $data  內容.
	 * @return void
	 */
	private static function log( string $title, $data ): void {
		ob_start();
		var_dump( $data ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump
		wc_get_logger()->info( $title . ob_get_clean(), [ 'source' => 'woomp-ecpay-invoice' ] );
	}
}
