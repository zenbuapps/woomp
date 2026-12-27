<?php
/**
 * 兩個真實 PHP 行程同時開立同一張訂單的 ezPay 發票（issue #202）
 *
 * PHPUnit 的測試資料包在交易裡，另一個行程看不到，所以獨立成這個腳本。
 * 假的 ezPay 固定延遲 2 秒，不會連線到真正的 ezPay。測試訂單結束後會刪除。
 *
 * 用法（只能在測試站執行）：
 *   wp eval-file wp-content/plugins/woomp/tests/standalone/ezpay-invoice-concurrency.php
 *
 * @package Woomp\Tests
 */

use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;
use WOOMPEZPAYINVOICE\ShopOrder\Admin;

defined( 'ABSPATH' ) || exit( 1 );

if ( ! class_exists( EzPayInvoiceHandler::class ) ) {
	WP_CLI::error( '請先啟用 ezPay 電子發票（wc_woomp_enabled_ezpay_invoice）' );
}

if ( ! class_exists( 'Woomp_Slow_Ezpay' ) ) {
	final class Woomp_Slow_Ezpay {
		private $file;
		private $response;

		public function __construct( string $file ) {
			$this->file = $file;
		}

		public function create( $data ) {
			file_put_contents( $this->file, $data['MerchantOrderNo'] . "\n", FILE_APPEND | LOCK_EX );
			sleep( 2 );
			$this->response = (object) [
				'code'    => 'SUCCESS',
				'message' => 'OK',
				'result'  => (object) [
					'MerchantOrderNo' => $data['MerchantOrderNo'],
					'InvoiceNumber'   => 'AB' . wp_rand( 10000000, 99999999 ),
					'RandomNum'       => '0991',
					'CreateTime'      => '2026-12-27 10:00:00',
				],
			];
		}

		public function getResponse() {
			return $this->response;
		}

		public function getResult( $property ) {
			return $this->response->result->$property;
		}

		public function isOK() {
			return true;
		}
	}
}

// 子行程：開立指定的訂單。
if ( isset( $args[1] ) ) {
	add_filter(
		'woomp_ezpay_invoice_handler',
		static function () use ( $args ) {
			return new EzPayInvoiceHandler( new Woomp_Slow_Ezpay( $args[1] ) );
		}
	);
	( new Admin() )->issue_invoice( (int) $args[0] );
	return;
}

$order = wc_create_order();
$order->set_total( 1050 );
$order->update_meta_data( '_ezpay_invoice_data', [ '_ezpay_invoice_type' => 'individual' ] );
$order->save();

$file = tempnam( sys_get_temp_dir(), 'ezpay' );
$cmd  = sprintf( 'wp eval-file %s %d %s 2>&1', escapeshellarg( __FILE__ ), $order->get_id(), escapeshellarg( $file ) );

$pipes = [];
for ( $i = 0; $i < 2; $i++ ) {
	$pipes[] = popen( $cmd, 'r' );
}
foreach ( $pipes as $pipe ) {
	echo stream_get_contents( $pipe );
	pclose( $pipe );
}

global $wpdb;
$sent  = array_filter( explode( "\n", file_get_contents( $file ) ) );
$table = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? [ $wpdb->prefix . 'wc_orders_meta', 'order_id' ] : [ $wpdb->postmeta, 'post_id' ];
$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table[0]} WHERE {$table[1]} = %d AND meta_key = '_ezpay_invoice_number'", $order->get_id() ) ); // phpcs:ignore
$order->delete( true );
unlink( $file );

WP_CLI::log( sprintf( '儲存：%s｜送出 %d 次（%s）｜訂單上的發票號碼 %d 列', $table[0], count( $sent ), implode( '、', $sent ), count( $rows ) ) );
if ( 1 !== count( $sent ) || 1 !== count( $rows ) ) {
	WP_CLI::error( '重複開立' );
}
WP_CLI::success( '只開立一次' );
