<?php

namespace WOOMPECPAYINVOICE\APIs;

defined( 'ABSPATH' ) || exit;

class EcpayInvoiceHandler {


	/**
	 * 最近一次開立是否被擋下（已有發票、正在處理、結果不明）
	 *
	 * @var bool
	 */
	private $issue_blocked = false;

	/**
	 * 防重複開立
	 *
	 * @var EcpayInvoiceIssuer
	 */
	private $issuer;

	/**
	 * Construct
	 */
	public function __construct() {
		$this->issuer = new EcpayInvoiceIssuer( $this );
	}

	/**
	 * 防重複開立的處理器
	 *
	 * @return EcpayInvoiceIssuer
	 */
	public function get_issuer(): EcpayInvoiceIssuer {
		return $this->issuer;
	}

	/**
	 * 開立發票
	 *
	 * 自動、手動、背景開立都走這裡，重複開立的保護見 Woomp_Invoice_Issuer。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string|\WP_Error|null 結果訊息
	 */
	public function generate_invoice( $order_id ) {
		$result              = $this->issuer->issue( (int) $order_id );
		$this->issue_blocked = in_array( $result['result'], [ 'exists', 'busy', 'unknown', 'error' ], true );

		if ( 'skipped' === $result['result'] ) {
			return null;
		}
		return 'failed' === $result['result'] && $this->issuer->get_data_error() ? $this->issuer->get_data_error() : $result['message'];
	}

	/**
	 * 最近一次開立是否被擋下
	 *
	 * @return bool
	 */
	public function is_issue_blocked(): bool {
		return $this->issue_blocked;
	}

	/**
	 * 建立綠界請求，並填入商店代號與金鑰
	 *
	 * @param string $method  SDK 的動作名稱.
	 * @param string $url_key get_api_key() 裡的網址 key.
	 * @return ECPay_Woo_EcpayInvoice
	 */
	public function create_request( string $method, string $url_key ): ECPay_Woo_EcpayInvoice {
		$api_key                 = $this->get_api_key();
		$request                 = new ECPay_Woo_EcpayInvoice();
		$request->Invoice_Method = $method;
		$request->Invoice_Url    = $api_key[ $url_key ];
		$request->MerchantID     = $api_key['merchant_id'];
		$request->HashKey        = $api_key['hashkey'];
		$request->HashIV         = $api_key['hashiv'];
		return $request;
	}

	/**
	 * 組合開立發票的請求
	 *
	 * @param \WC_Order $order         訂單.
	 * @param string    $relate_number 自訂編號.
	 * @return ECPay_Woo_EcpayInvoice
	 */
	public function build_issue_request( \WC_Order $order, string $relate_number ): ECPay_Woo_EcpayInvoice {
		$order_id   = $order->get_id();
		$order_info = $order->get_address();

		// 訂購人資料.
		$customerName = $order_info['last_name'] . $order_info['first_name'];
		$orderPhone   = preg_replace( '/[^0-9]/', '', str_replace( '+886', '0', $order_info['phone'] ) ); // 清成純數字，避免海外號碼的 + 破壞 CheckMacValue
		$orderAddress = $order_info['country'] . $order_info['state'] . $order_info['city'] . $order_info['address_1'] . $order_info['address_2'];

		$customerIdentifier = EcpayInvoiceFields::get_meta( $order_id, 'tax_id' ); // 統一編號
		$invoiceType        = EcpayInvoiceFields::get_meta( $order_id, 'type' );

		$donation = ( $invoiceType == 'donate' ) ? 1 : 0; // 捐贈
		$donation = ( empty( $customerIdentifier ) ) ? $donation : 0; // 如果有寫統一發票號碼則無法捐贈

		$loveCode    = EcpayInvoiceFields::get_meta( $order_id, 'donate' ); // 捐贈碼
		$carruerType = EcpayInvoiceFields::get_meta( $order_id, 'individual' ); // 載具
		$carruerType = ( $carruerType == 0 ) ? '' : $carruerType;

		// 有統一編號 則取得公司名稱
		if ( ! empty( $customerIdentifier ) ) {
			$sCompany_Name = EcpayInvoiceFields::get_meta( $order_id, 'company_name' ); // 公司名稱
			$customerName  = ( ! empty( $sCompany_Name ) ) ? $sCompany_Name : $customerName;
		}

		// 無載具 強制列印；有捐贈項目 不允許列印
		$print = ( empty( $carruerType ) && 1 !== $donation ) ? 1 : 0;

		$carruerNum = '';
		if ( 2 === $carruerType || 3 === $carruerType ) {
			$carruerNum = EcpayInvoiceFields::get_meta( $order_id, 'carrier' ); // 載具編號
		}

		// 組合發票明細（明細加總必須等於 SalesAmount）
		$invoice_items = $this->build_invoice_items( $order );

		$request                             = $this->create_request( 'INVOICE', 'request_url_issue' );
		$request->Send['Items']              = $invoice_items['items'];
		$request->Send['RelateNumber']       = $relate_number;
		$request->Send['CustomerID']         = '';
		$request->Send['CustomerIdentifier'] = $customerIdentifier;
		$request->Send['CustomerName']       = $customerName;
		$request->Send['CustomerAddr']       = $orderAddress;
		$request->Send['CustomerPhone']      = $orderPhone;
		$request->Send['CustomerEmail']      = $order_info['email'];
		$request->Send['ClearanceMark']      = '';
		$request->Send['Print']              = $print;
		$request->Send['Donation']           = $donation;
		$request->Send['LoveCode']           = $loveCode;
		$request->Send['CarruerType']        = $carruerType;
		$request->Send['CarruerNum']         = $carruerNum;
		$request->Send['TaxType']            = 1;
		$request->Send['SalesAmount']        = round( (float) $invoice_items['sales_amount'] );
		$request->Send['InvoiceRemark']      = '';
		$request->Send['InvType']            = '07';
		$request->Send['vat']                = '';
		return $request;
	}

	/**
	 * 作廢發票
	 *
	 * 和開立共用同一把鎖：舊的作廢請求晚到時，才不會清掉剛重開的發票號碼。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string 結果訊息
	 */
	public function invalid_invoice( $order_id ) {
		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return __( 'Invalid order', 'woomp' );
		}

		// 資料庫無法鎖定時照舊作廢，重複作廢綠界會自己擋下。
		$lock = $this->issuer->get_lock( (int) $order_id );
		if ( ! $lock->acquire() && ! $lock->has_failed() ) {
			return EcpayInvoiceIssuer::get_busy_message();
		}

		try {
			$order->read_meta_data( true );
			return $this->void_invoice( $order );
		} finally {
			$lock->release();
		}
	}

	/**
	 * 作廢發票（呼叫前必須已取得這張訂單的鎖）
	 *
	 * @param \WC_Order $order 訂單.
	 * @return string
	 */
	private function void_invoice( $order ) {
		$order_id = $order->get_id();
		$orderStatus  = $order->get_status();
		$orderInfo    = [];
		$relateNumber = date( 'YmdHis' ) . $order_id . wp_rand( 10, 99 );

		// 付款成功最後的次 第一次付款或沒有此欄位則設定為空值
		// $totalSuccessTimes = ( isset( $orderInfo['_total_success_times'][0] ) && $orderInfo['_total_success_times'][0] == '' ) ? '' : $orderInfo['_total_success_times'][0];
		$totalSuccessTimes = '';

		// 已經開立發票才允許(找出最後一次)
		$_ecpay_invoice_status = '_ecpay_invoice_status' . $totalSuccessTimes;

		$invoice_status_value = $order->get_meta( $_ecpay_invoice_status );
		if ( $invoice_status_value == 1 ) {

			// 發票號碼
			$_ecpay_invoice_number = '_ecpay_invoice_number' . $totalSuccessTimes;
			$invoice_number        = $order->get_meta( $_ecpay_invoice_number );

			// 呼叫SDK 作廢發票
			$msg    = '';
			$result = '';

			Ecpay_Woo_Invoice_Send::$sent = false;
			try {

				$ecpayInvoice = new ECPay_Woo_EcpayInvoice();

				// 2.介接參數
				$ecpayInvoice->Invoice_Method = 'INVOICE_VOID';
				$ecpayInvoice->Invoice_Url    = $this->get_api_key()['request_url_invalid'];
				$ecpayInvoice->MerchantID     = $this->get_api_key()['merchant_id'];
				$ecpayInvoice->HashKey        = $this->get_api_key()['hashkey'];
				$ecpayInvoice->HashIV         = $this->get_api_key()['hashiv'];

				// 3.寫入發票相關資訊
				$ecpayInvoice->Send['InvoiceNumber'] = $invoice_number;
				$ecpayInvoice->Send['Reason']        = '發票作廢';

				// 4.送出
				$result = $ecpayInvoice->Check_Out();
			} catch ( \Exception $e ) {

				// 還沒送出就停止，是資料不合規定；送出後才出錯，是沒有收到結果。
				$msg = Ecpay_Woo_Invoice_Send::$sent
					? '沒有收到綠界的作廢結果，請稍後再作廢一次。' . $e->getMessage()
					: EcpayInvoiceErrors::to_list( __( '發票沒有作廢：', 'woomp' ), EcpayInvoiceErrors::translate( $e->getMessage() ) );
			}

			if ( \is_string( $result ) ) {
				$return_info = [];
				parse_str( $result, $return_info );
			} else {
				$return_info = $result;
			}

			// 於備註區寫入發票資訊
			$invoice_number  = $return_info['InvoiceNumber'] ?? $invoice_number;
			$invoice_message = $return_info['RtnMsg'] ?? ( $msg ?: '沒有收到綠界的作廢結果，請稍後再作廢一次。' );
			$invoiceNote     = __( '<b>Ecpay invalid invoice result</b>', 'woomp' ) . __( '<br>Invoice Number: ', 'woomp' ) . esc_html( $invoice_number ) . __( '<br>Invoice Message: ', 'woomp' ) . EcpayInvoiceErrors::to_html( $invoice_message );
			$order->add_order_note( $invoiceNote );

			if ( isset( $return_info['RtnCode'] ) && in_array( $return_info['RtnCode'], [ '1', '5070453' ] ) ) {

				if ( empty( $totalSuccessTimes ) ) {
					$_ecpay_invoice_stauts = '_ecpay_invoice_status';     // 欄位名稱 記錄狀態
					$_ecpay_invoice_number = '_ecpay_invoice_number';     // 欄位名稱 記錄發票號碼
				} else {
					$_ecpay_invoice_stauts = '_ecpay_invoice_status' . $totalSuccessTimes;  // 欄位 記錄狀態
					$_ecpay_invoice_number = '_ecpay_invoice_number' . $totalSuccessTimes;  // 欄位名稱 記錄發票號碼
				}

				// 異動已經開立發票的狀態 1.已經開立 0.尚未開立
				$order->update_meta_data( $_ecpay_invoice_stauts, 0 );

				// 清除發票號碼
				$order->update_meta_data( $_ecpay_invoice_number, '' );

				$order->save();
			}

			return $invoiceNote;
		} else {
			return __( 'Invalid Ecpay invoice error!', 'woomp' );
		}
	}

	/**
	 * 組合發票商品明細與發票總金額
	 *
	 * 綠界要求明細加總等於 SalesAmount，否則回 RtnCode 1200031。
	 * 商品、運費、費用一律列「含稅」金額；折扣行不自行重算稅額，
	 * 而是用「訂單總額 − 已列出的明細」的差額，涵蓋折價券、後台手改金額等情境（issue #137）。
	 *
	 * @param \WC_Order $order 訂單.
	 * @return array{items: array<int, array<string, mixed>>, sales_amount: float}
	 */
	public function build_invoice_items( \WC_Order $order ): array {
		$invoice_items = [];
		$items_total   = 0.0;

		// 商品（折扣前的含稅小計）
		foreach ( $order->get_items() as $item ) {
			$item_amount     = round( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax(), 2 );
			$item_count      = $item->get_quantity();
			$invoice_items[] = [
				'ItemName'    => wp_strip_all_tags( str_replace( '|', '-', $item->get_name() ), true ),
				'ItemCount'   => $item_count,
				'ItemWord'    => '批',
				'ItemPrice'   => round( $item_amount / (float) $item_count, 2 ),
				'ItemTaxType' => 1,
				'ItemAmount'  => $item_amount,
			];
			$items_total    += $item_amount;
		}

		// 運費（含稅）
		$shipping_total = round( round( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), wc_get_price_decimals() ), 2 );
		if ( 0.0 !== $shipping_total ) {
			$invoice_items[] = [
				'ItemName'    => '運費',
				'ItemCount'   => 1,
				'ItemWord'    => '式',
				'ItemPrice'   => $shipping_total,
				'ItemTaxType' => 1,
				'ItemAmount'  => $shipping_total,
			];
			$items_total    += $shipping_total;
		}

		// 費用（含稅）
		$fee_amount = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$fee_amount += (float) $fee->get_total() + (float) $fee->get_total_tax();
		}
		$fee_amount = round( $fee_amount, 2 );
		if ( 0.0 !== $fee_amount ) {
			$invoice_items[] = [
				'ItemName'    => '費用',
				'ItemCount'   => 1,
				'ItemWord'    => '式',
				'ItemPrice'   => $fee_amount,
				'ItemTaxType' => 1,
				'ItemAmount'  => $fee_amount,
			];
			$items_total    += $fee_amount;
		}

		// 折扣：訂單總額低於已列明細時，以差額補一行（折價券、後台手改金額都歸在這裡）
		$order_total = (float) $order->get_total();
		$diff_price  = round( $order_total - $items_total, 2 );
		if ( $diff_price < 0 ) {
			$invoice_items[] = [
				'ItemName'    => '折扣',
				'ItemCount'   => 1,
				'ItemWord'    => '式',
				'ItemPrice'   => $diff_price,
				'ItemTaxType' => 1,
				'ItemAmount'  => $diff_price,
			];
			$items_total    += $diff_price;
		}

		// 差距在 2 元內（四捨五入誤差）就以明細加總為準，確保兩者一致
		if ( abs( $order_total - $items_total ) < 2 ) {
			$order_total = $items_total;
		}

		return [
			'items'        => $invoice_items,
			'sales_amount' => $order_total,
		];
	}

	/**
	 * 取得 API 資料
	 */
	public function get_api_key() {
		$api_data = [];

		if ( wc_string_to_bool( get_option( 'wc_woomp_ecpay_invoice_testmode_enabled' ) ) ) {
			$api_data['request_url_issue']   = 'https://einvoice-stage.ecpay.com.tw/Invoice/Issue';
			$api_data['request_url_invalid'] = 'https://einvoice-stage.ecpay.com.tw/Invoice/IssueInvalid';
			$api_data['request_url_query']   = 'https://einvoice-stage.ecpay.com.tw/Query/Issue';
			$api_data['merchant_id']         = '2000132';
			$api_data['hashkey']             = 'ejCk326UnaZWKisg';
			$api_data['hashiv']              = 'q9jcZX8Ib9LM8wYk';
		} else {
			$api_data['request_url_issue']   = 'https://einvoice.ecpay.com.tw/Invoice/Issue';
			$api_data['request_url_invalid'] = 'https://einvoice.ecpay.com.tw/Invoice/IssueInvalid';
			$api_data['request_url_query']   = 'https://einvoice.ecpay.com.tw/Query/Issue';

			if ( get_option( 'RY_WEI_ecpay_MerchantID' ) && get_option( 'RY_WEI_ecpay_HashKey' ) && get_option( 'RY_WEI_ecpay_HashIV' ) ) {
				$api_data['merchant_id'] = get_option( 'RY_WEI_ecpay_MerchantID' );
				$api_data['hashkey']     = get_option( 'RY_WEI_ecpay_HashKey' );
				$api_data['hashiv']      = get_option( 'RY_WEI_ecpay_HashIV' );
			} else {
				$api_data['merchant_id'] = get_option( 'wc_woomp_ecpay_invoice_merchant_id' );
				$api_data['hashkey']     = get_option( 'wc_woomp_ecpay_invoice_hashkey' );
				$api_data['hashiv']      = get_option( 'wc_woomp_ecpay_invoice_hashiv' );
			}
		}

		return $api_data;
	}
}
