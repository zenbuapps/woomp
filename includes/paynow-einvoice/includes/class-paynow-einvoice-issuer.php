<?php
/**
 * PayNow 電子發票防重複開立
 *
 * PayNow 的商家自訂編號固定是訂單編號。官方手冊（V1.5）沒有寫明重複編號送出的回應，
 * 所以只要沒有收到「成功」，就用查詢 API 確認，不靠重送來判斷：
 *
 * 1. Check_invoiceOrder：用訂單編號查發票號碼。
 * 2. Invoice_Info：確認那張發票有效、金額相符，才補記到訂單。
 * 3. Invoice_PatchData_Check：PayNow 用來檢查訂單編號是否已開立，回「S_」才算確定沒有開立。
 *
 * @package Woomp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Paynow_Einvoice_Issuer
 */
final class Paynow_Einvoice_Issuer extends Woomp_Invoice_Issuer {

	/**
	 * PayNow 電子發票模組
	 *
	 * @var Paynow_Einvoice
	 */
	private $einvoice;

	/**
	 * Construct
	 *
	 * @param Paynow_Einvoice $einvoice PayNow 電子發票模組.
	 */
	public function __construct( Paynow_Einvoice $einvoice ) {
		$this->einvoice = $einvoice;
	}

	/**
	 * 開立發票，並寫訂單備註、通知開立成功
	 *
	 * @param int  $order_id  訂單 ID.
	 * @param bool $confirmed 店家已確認結果不明的那次沒有開立.
	 * @return array{result:string,message:string,number:string}
	 */
	public function issue( int $order_id, bool $confirmed = false ): array {
		$result = parent::issue( $order_id, $confirmed );
		$order  = wc_get_order( $order_id );
		if ( ! $order ) {
			return $result;
		}

		if ( 'issued' === $result['result'] ) {
			$order->add_order_note( __( 'E-Invoice issued successfully.', 'paynow-einvoice' ) . $result['number'] );
		} elseif ( 'failed' === $result['result'] ) {
			$order->add_order_note( __( 'E-Invoice issued failed.', 'paynow-einvoice' ) . esc_html( $result['message'] ) );
		} elseif ( 'skipped' === $result['result'] ) {
			$result['message'] = __( '訂單沒有商品金額，沒有送出開立。', 'woomp' );
			$order->add_order_note( __( 'E-Invoice issued failed.', 'paynow-einvoice' ) . $result['message'] );
		}
		if ( in_array( $result['result'], [ 'issued', 'recovered' ], true ) ) {
			do_action( 'paynow_einvoice_after_issued_success', $order_id, $result['number'] );
		}
		return $result;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_name(): string {
		return 'PayNow ';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_slug(): string {
		return 'paynow';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_meta_keys(): array {
		return [
			'number' => '_paynow_ei_result_invoice_number',
			'status' => '_paynow_ei_issued',
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * 自訂訂單編號的舊訂單可能只有 yes、沒有發票號碼，也算已開立。
	 */
	protected function is_valid_invoice( string $number, string $status ): bool {
		return 'yes' === $status || ( '' !== $number && 'no' !== $status );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_merchant_id(): string {
		return (string) get_option( 'wc_settings_tab_mem_cid' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function is_production(): bool {
		return 'yes' !== get_option( 'wc_settings_tab_paynow_einvoice_sandbox' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function prepare( WC_Order $order, string $reuse ): ?array {
		$rows = $this->einvoice->build_invoice_rows( $order );
		if ( ! $rows ) {
			return null;
		}
		return [
			'order_no' => ltrim( $rows[0]['orderno'], "'" ),
			'amount'   => (string) array_sum( array_map( static fn( $row ) => (float) ltrim( $row['Amount'], "'" ), $rows ) ),
			'payload'  => $rows,
		];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function send( WC_Order $order, array $prepared ): array {
		$response = $this->einvoice->upload_invoices( $prepared['payload'] );
		$number   = $response['invoices'][ $prepared['order_no'] ] ?? '';
		$message  = '' === $response[0] ? 'PayNow 回應空白' : $response[0];
		$status   = '' !== $number ? 'issued' : 'unknown';

		// PayNow 明確拒絕。編號若已經開立過（例如以前回應遺失），維持 unknown，由後續查詢補記。
		if ( 'unknown' === $status && '' !== $response[0] && 0 !== strpos( $response[0], 'S' ) ) {
			$checked = $this->query( $order, $prepared['order_no'], $prepared );
			$status  = 'issued' === $checked['status'] ? 'unknown' : 'failed';
		}
		return [
			'status'  => $status,
			'number'  => $number,
			'message' => $message,
		];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function query( WC_Order $order, string $order_no, array $attempt ): array {
		$answer = [
			'status' => 'unknown',
			'number' => '',
			'detail' => '',
		];

		$number = $this->find_number( $order_no );
		if ( $number ) {
			$info = explode( ',', $this->einvoice->call_api( 'Invoice_Info', [ 'InvoiceNo' => $number ] ) );
			if ( in_array( $info[0], [ '開立', '折讓' ], true ) ) {
				if ( (float) ( $info[1] ?? -1 ) === (float) $attempt['amount'] ) {
					$answer['status'] = 'issued';
					$answer['number'] = $number;
				} else {
					$answer['detail'] = "查到發票 {$number}，但金額和這次送出的不同";
				}
				return $answer;
			}
			if ( '作廢' !== $info[0] ) {
				$answer['detail'] = "查到發票 {$number}，但查不到狀態：{$info[0]}";
				return $answer;
			}
		}

		// 沒有查到，或查到的是以前作廢的那張：再確認這個編號可以開立。
		$rows   = $this->einvoice->build_invoice_rows( $order );
		$result = $rows ? $this->einvoice->check_invoices( $rows ) : '';
		if ( 0 === strpos( $result, 'S_' ) ) {
			$answer['status'] = 'absent';
		} else {
			$answer['detail'] = '訂單編號檢查結果：' . $result;
		}
		return $answer;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function set_issued( WC_Order $order, string $number ): void {
		$order->update_meta_data( '_paynow_ei_issued', 'yes' );
		$order->update_meta_data( '_paynow_ei_result_invoice_number', $number );
	}

	/**
	 * 用訂單編號查發票號碼
	 *
	 * @param string $order_no 訂單編號.
	 * @return string 沒有查到時為空字串
	 */
	private function find_number( string $order_no ): string {
		$parts = explode( ',', $this->einvoice->call_api( 'Check_invoiceOrder', [ 'orderno' => $order_no ] ) );
		return 'S' === $parts[0] ? trim( $parts[1] ?? '' ) : '';
	}
}
