<?php

namespace WOOMPEZPAYINVOICE\ShopOrder;

use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;

defined( 'ABSPATH' ) || exit;

class Ajax {


	private $invoice_handler;

	public static function init() {
		$class = new self();
		add_action( 'wp_ajax_gen_invoice_ezpay', [ $class, 'generate_invoice' ] );
		add_action( 'wp_ajax_update_invoice_ezpay', [ $class, 'update_invoice' ] );
		add_action( 'wp_ajax_invalid_invoice_ezpay', [ $class, 'invalid_invoice' ] );
	}

	public function __construct() {
		$this->invoice_handler = new EzPayInvoiceHandler();
	}

	/**
	 * 取得發票處理器，和自動開立一樣可透過 `woomp_ezpay_invoice_handler` filter 替換
	 *
	 * @return EzPayInvoiceHandler
	 */
	private function get_handler() {
		$handler = \apply_filters( 'woomp_ezpay_invoice_handler', null );
		return $handler instanceof EzPayInvoiceHandler ? $handler : $this->invoice_handler;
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
		if ( EzPayInvoiceHandler::has_valid_invoice( $order_id ) ) {
			\wp_send_json_error( EzPayInvoiceHandler::get_exists_message() );
		}

		$update_result = $this->update_invoice_data();

		if ($update_result ) {
			$handler = $this->get_handler();
			$msg     = $handler->generate_invoice( $order_id );
			if ( $handler->is_issue_blocked() ) {
				\wp_send_json_error( $msg );
			}
			\wp_send_json_success( $msg );
		} else {
			\wp_send_json_error( __( '發票資料更新失敗！', 'woomp' ) );
		}

		wp_die();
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
	 * 作廢發票
	 */
	public function invalid_invoice() {

		if ( ! \wp_verify_nonce( $_POST['nonce'] ?? '', 'invoice_handler' ) ) { // phpcs:ignore
			\wp_send_json_error( __( '發生錯誤，不合法的請求來源！', 'woomp' ) );
			\wp_die();
		}

		$order_id = (int) ( $_POST['orderId'] ?? 0 ); // phpcs:ignore

		if ( ! empty( $order_id ) ) {
			$msg = $this->get_handler()->invalid_invoice( $order_id );
			\wp_send_json_success( $msg );
		} else {
			\wp_send_json_error( __( '發票作廢失敗！', 'woomp' ) );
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

		$invoice_data_keys = [
			'_ezpay_invoice_type',
			'_ezpay_invoice_individual',
			'_ezpay_invoice_carrier',
			'_ezpay_invoice_company_name',
			'_ezpay_invoice_tax_id',
			'_ezpay_invoice_donate',
		];

		$invoice_data = [];
		foreach ( $invoice_data_keys as $key ) {
			$invoice_data[ $key ] = \sanitize_text_field( $_POST[ $key ] ?? '' ); // phpcs:ignore
		}

		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}
		$order->update_meta_data( '_ezpay_invoice_data', $invoice_data );
		$order->save();

		return true;
	}
}

Ajax::init();
