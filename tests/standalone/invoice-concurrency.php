<?php
/**
 * 兩個真實 PHP 行程同時開立同一張訂單的綠界、PayNow 發票
 *
 * PHPUnit 的測試資料包在交易裡，另一個行程看不到，所以獨立成這個腳本。
 * 假的發票平台固定延遲 2 秒，不會連線到真正的服務。測試訂單結束後會刪除。
 *
 * 用法（只能在測試站執行，兩家發票都要啟用）：
 *   wp eval-file wp-content/plugins/woomp/tests/standalone/invoice-concurrency.php
 *
 * @package Woomp\Tests
 */

use WOOMPECPAYINVOICE\APIs\EcpayInvoiceHandler;

defined( 'ABSPATH' ) || exit( 1 );

require_once dirname( __DIR__ ) . '/phpunit/support/FakeInvoicePlatform.php';

if ( ! class_exists( EcpayInvoiceHandler::class ) || ! class_exists( 'Paynow_Einvoice' ) ) {
	WP_CLI::error( '請先啟用綠界與 PayNow 電子發票' );
}

// 子行程：開立指定的訂單。
if ( isset( $args[2] ) ) {
	$platform                = new Woomp_Fake_Invoice_Platform();
	$platform->while_waiting = static function () use ( $args ) {
		file_put_contents( $args[2], "x\n", FILE_APPEND | LOCK_EX );
		sleep( 2 );
	};
	add_filter( 'pre_http_request', [ $platform, 'handle' ], 1, 3 );
	if ( 'ecpay' === $args[1] ) {
		( new EcpayInvoiceHandler() )->generate_invoice( (int) $args[0] );
	} else {
		( new Paynow_Einvoice() )->paynow_bulk_action_handler( '', 'paynow_bulk_issue_einvoice', [ (int) $args[0] ] );
	}
	return;
}

$failed = false;
foreach ( [ 'ecpay', 'paynow' ] as $provider ) {
	$item = new WC_Order_Item_Product();
	$item->set_props(
		[
			'name'     => '測試商品',
			'quantity' => 1,
			'subtotal' => 1050,
			'total'    => 1050,
		]
	);
	$order = wc_create_order();
	$order->add_item( $item );
	$order->set_total( 1050 );
	$order->save();

	$file  = tempnam( sys_get_temp_dir(), 'invoice' );
	$admin = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0];
	$cmd   = sprintf( 'wp --user=%d eval-file %s %d %s %s 2>&1', $admin, escapeshellarg( __FILE__ ), $order->get_id(), $provider, escapeshellarg( $file ) );
	$pipes = [ popen( $cmd, 'r' ), popen( $cmd, 'r' ) ];
	foreach ( $pipes as $pipe ) {
		echo stream_get_contents( $pipe );
		pclose( $pipe );
	}

	$sent = substr_count( file_get_contents( $file ), 'x' );
	$order->delete( true );
	unlink( $file );
	WP_CLI::log( "{$provider}：送出 {$sent} 次" );
	$failed = $failed || 1 !== $sent;
}

$failed ? WP_CLI::error( '重複開立' ) : WP_CLI::success( '兩家都只開立一次' );
