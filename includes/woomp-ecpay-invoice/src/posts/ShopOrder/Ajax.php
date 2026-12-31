<?php

namespace WOOMPECPAYINVOICE\ShopOrder;

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;
use WOOMPECPAYINVOICE\APIs\EcpayInvoiceIssuer;

defined( 'ABSPATH' ) || exit;

class Ajax {


	private $invoice_handler;

	public static function init() {
		$class = new self();
		add_action( 'wp_ajax_gen_invoice', [ $class, 'generate_invoice' ] );
		add_action( 'wp_ajax_invalid_invoice', [ $class, 'invalid_invoice' ] );
		add_action( 'wp_ajax_update_invoice', [ $class, 'update_invoice' ] );
	}

	public function __construct() {
		$this->invoice_handler = new EcpayInvoiceHandler();
	}

	/**
	 * 開立發票
	 */
	public function generate_invoice() {

		if ( ! \wp_verify_nonce( $_POST['nonce'] ?? '', 'invoice_handler' ) ) { // phpcs:ignore
			\wp_send_json_error( __( '發生錯誤，不合法的請求來源！', 'woomp' ) );
			\wp_die();
		}

		$order_id = (int) ( $_POST['orderId'] ?? 0 ); // phpcs:ignore

		// 已有發票時先擋下，才不會連訂單上的發票資料都被改掉。
		if ( $this->invoice_handler->get_issuer()->has_valid_invoice( $order_id ) ) {
			\wp_send_json_error( EcpayInvoiceIssuer::get_exists_message() );
		}

		$update_result = $this->update_invoice_data();

		if ( $update_result ) {
			$msg = $this->invoice_handler->generate_invoice( $order_id );
			// 提示視窗只能顯示文字，整個 WP_Error 送出去只會顯示「errors」。
			if ( \is_wp_error( $msg ) ) {
				\wp_send_json_error( $msg->get_error_message() );
			}
			if ( $this->invoice_handler->is_issue_blocked() ) {
				\wp_send_json_error( $msg );
			}
			\wp_send_json_success( $msg );
		} else {
			\wp_send_json_error( __( '發票資料更新失敗！', 'woomp' ) );
		}
		\wp_die();
	}

	/**
	 * 作廢發票
	 */
	public function invalid_invoice() {

		if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'invoice_handler' ) ) { // phpcs:ignore
			\wp_send_json_error( __( '發生錯誤，不合法的請求來源！', 'woomp' ) );
		}

		$order_id = (int) ( $_POST['orderId'] ?? 0 ); // phpcs:ignore

		if ( ! empty( $order_id ) ) {
			$msg = $this->invoice_handler->invalid_invoice( $order_id );
			\wp_send_json_success( self::to_plain_text( (string) $msg ) );
		}

		\wp_die();
	}


	/**
	 * 把訂單備註用的 HTML 轉成提示視窗用的純文字
	 *
	 * 提示視窗是瀏覽器的 alert()，只能顯示純文字：<br> 換成換行，其他標籤拿掉。
	 * 綠界回傳的文字在組備註時已跳脫，這裡最後才還原，所以內容裡的標籤會原樣顯示成文字，不會被當成 HTML。
	 *
	 * @param string $html 訂單備註.
	 * @return string
	 */
	private static function to_plain_text( string $html ): string {
		$text = wp_strip_all_tags( preg_replace( '#<br\s*/?>#i', "\n", $html ) );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Ajax 更新發票資料
	 *
	 * @return void
	 */
	public function update_invoice(): void {

		if ( ! \wp_verify_nonce( $_POST['nonce'] ?? '', 'invoice_handler' ) ) { // phpcs:ignore
			\wp_send_json_error( __( '發生錯誤，不合法的請求來源！', 'woomp' ) );
			\wp_die();
		}

		$update_result = $this->update_invoice_data();

		if ( $update_result ) {
			\wp_send_json_success( __( '發票資料更新成功！', 'woomp' ) );
		} else {
			\wp_send_json_error( __( '發票資料更新失敗！', 'woomp' ) );
		}

		\wp_die();
	}


	/**
	 * 更新發票資料
	 *
	 * @return bool 是否成功
	 */
	public function update_invoice_data(): bool {

		$order_id = (int) ( $_POST['orderId'] ?? 0 ); // phpcs:ignore

		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}
		if ( ! $order->get_meta( '_ecpay_invoice_data' ) && ! isset( $_POST['_invoice_type'] ) ) { // phpcs:ignore
			( new Admin() )->convert_legacy_invoice_data( $order );
		}

		$invoice_data = \Woomp_Invoice_Data::merge( '_invoice_', $order->get_meta( '_ecpay_invoice_data' ), \wp_unslash( $_POST ), 'individual' ); // phpcs:ignore
		if ( null === $invoice_data ) {
			return true;
		}
		$order->update_meta_data( '_ecpay_invoice_data', $invoice_data );
		$order->save();

		return true;
	}
}

Ajax::init();
