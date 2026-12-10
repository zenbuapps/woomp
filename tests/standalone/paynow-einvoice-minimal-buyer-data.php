<?php
// Standalone synthetic tests: no WordPress bootstrap, no PayNow request.
// 驗證「只傳開立發票必要欄位」設定：開啟後電話、地址一律送空值，其他欄位與位置不變。
define( 'ABSPATH', __DIR__ );

$GLOBALS['test_options'] = [];
$GLOBALS['test_filters'] = [];
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['test_filters'][ $hook ] ?? [] as $cb ) { $value = $cb( $value, ...$args ); }
	return $value;
}

require dirname( __DIR__, 2 ) . '/includes/paynow-einvoice/includes/class-paynow-einvoice.php';

class FakeOrder {
	public function get_billing_state() { return '台北市'; }
	public function get_billing_city() { return '中正區'; }
	public function get_billing_address_1() { return '重慶南路一段 122 號'; }
	public function get_billing_address_2() { return ''; }
}

$einvoice = ( new ReflectionClass( 'Paynow_Einvoice' ) )->newInstanceWithoutConstructor();
$format   = new ReflectionMethod( $einvoice, 'format_invoice_row' );
$addr     = new ReflectionMethod( $einvoice, 'get_buyer_addr' );
// PHP 8.0 要 setAccessible 才能呼叫 private 方法；8.1 起沒有作用，8.5 起會出 Deprecated。
if ( PHP_VERSION_ID < 80100 ) {
	$format->setAccessible( true );
	$addr->setAccessible( true );
}

$order = new FakeOrder();
$row   = [
	'orderno' => '1001', 'buyer_id' => '', 'buyer_name' => '王小明', 'buyer_add' => '', 'buyer_phone' => '0912345678',
	'buyer_email' => 'buyer@example.com', 'CarrierType' => '3J0002', 'CarrierID_1' => '/ABC1234', 'CarrierID_2' => '/ABC1234',
	'LoveCode' => '', 'Description' => '測試商品', 'Quantity' => '1', 'UnitPrice' => '100', 'Amount' => '100',
	'Remark' => '', 'ItemTaxtype' => '1', 'IsPassCustoms' => '',
];

function check( $cond, $msg ) { if ( ! $cond ) { throw new Exception( $msg ); } }
function reset_state() { $GLOBALS['test_options'] = []; $GLOBALS['test_filters'] = []; }
$count = 0;

// 1. 預設（設定關閉）：維持現狀，電話照送，地址不送（#150）
reset_state();
$out = $format->invoke( $einvoice, $row, $order, null );
check( "'0912345678" === $out['buyer_phone'], '預設應維持送電話' );
check( '' === $addr->invoke( $einvoice, $order ), '預設不送地址' );
check( 17 === count( $out ), '欄位數固定 17' );
$count++;

// 2. 設定開啟：電話清空，其他必要欄位保留
reset_state();
$GLOBALS['test_options']['wc_settings_tab_paynow_einvoice_minimal_buyer_data'] = 'yes';
$out = $format->invoke( $einvoice, $row, $order, null );
check( "'" === $out['buyer_phone'], '開啟後不送電話' );
check( "'" === $out['buyer_add'], '開啟後不送地址' );
check( "'buyer@example.com" === $out['buyer_email'], 'Email 保留' );
check( "'/ABC1234" === $out['CarrierID_1'], '載具保留' );
check( "'測試商品" === $out['Description'] && "'100" === $out['Amount'], '品項金額保留' );
check( array_keys( $row ) === array_keys( $out ), '欄位順序不變' );
$count++;

// 3. 設定開啟時，filter 也無法把電話、地址加回去
$GLOBALS['test_filters']['paynow_ei_send_buyer_address'][] = static function () { return true; };
$GLOBALS['test_filters']['paynow_ei_invoice_data'][]       = static function ( $d ) { $d['buyer_phone'] = '0900000000'; $d['buyer_add'] = 'BRING台北市'; return $d; };
check( '' === $addr->invoke( $einvoice, $order ), '設定優先於 paynow_ei_send_buyer_address' );
$out = $format->invoke( $einvoice, $row, $order, null );
check( "'" === $out['buyer_phone'] && "'" === $out['buyer_add'], '設定優先於 paynow_ei_invoice_data' );
$count++;

// 4. 設定關閉時，原本的 filter 行為不變
$GLOBALS['test_options'] = [];
check( 'BRING台北市中正區重慶南路一段 122 號' === $addr->invoke( $einvoice, $order ), '關閉時 filter 仍可送地址' );
$count++;

echo "PASS {$count} cases\n";
