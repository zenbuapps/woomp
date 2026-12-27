<?php

namespace WOOMPEZPAYINVOICE\APIs;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

class EzPayInvoiceHandler {

	/**
	 * 訂單 meta：每次向 ezPay 送出開立的紀錄（自訂編號 → 紀錄），送出前就先寫入（issue #202）
	 *
	 * 紀錄的 status：
	 * - sending：已送出、還沒有結果（行程中止時會停在這裡）
	 * - unknown：沒有收到明確結果，也還查不出來
	 * - issued：已開立
	 * - failed：ezPay 明確回覆失敗
	 * - absent：已向 ezPay 查詢，確定沒有開立
	 * - voided：已向 ezPay 查詢，已作廢
	 * - dismissed：店家確認沒有開立
	 */
	public const ATTEMPTS_META = '_woomp_ezpay_invoice_attempts';

	/**
	 * 還沒有結果的紀錄狀態，重開之前必須先查清楚
	 */
	private const UNRESOLVED = [ 'sending', 'unknown' ];

	/**
	 * 送出後多久內查無發票都不算數（ezPay 可能還在處理），必須大於 EzPayClient 最長的等待時間
	 */
	private const SETTLE_SECONDS = 180;

	/**
	 * 每張訂單保留的紀錄數
	 */
	private const MAX_ATTEMPTS = 20;

	/**
	 * 這些錯誤代碼不代表沒有開立（TimeOut、異常終止、網路連線異常），要再查詢
	 */
	private const AMBIGUOUS_CODES = [ 'KEY10014', 'INV10021', 'NOR10001' ];

	/**
	 * EzPay invoice object
	 *
	 * @var object
	 */
	private $invoice;

	/**
	 * 最近一次開立是否被擋下（已有發票、正在處理、結果不明），沒有開出新發票
	 *
	 * @var bool
	 */
	private $issue_blocked = false;

	/**
	 * Construct
	 *
	 * @param object|null $invoice 測試時可注入假的 API 物件；未傳入時依設定建立真正的 API 物件。
	 */
	public function __construct( $invoice = null ) {
		if ( null !== $invoice ) {
			$this->invoice = $invoice;
			return;
		}

		if ( ( wc_string_to_bool( get_option( 'wc_woomp_ezpay_invoice_testmode_enabled' ) ) ) ) {
			$account       = [
				'merchantID' => get_option( 'wc_woomp_ezpay_invoice_merchant_id_test' ),
				'hashKey'    => get_option( 'wc_woomp_ezpay_invoice_hashkey_test' ),
				'hashIV'     => get_option( 'wc_woomp_ezpay_invoice_hashiv_test' ),
			];
			$is_production = false;
		} else {
			$account       = [
				'merchantID' => get_option( 'wc_woomp_ezpay_invoice_merchant_id' ),
				'hashKey'    => get_option( 'wc_woomp_ezpay_invoice_hashkey' ),
				'hashIV'     => get_option( 'wc_woomp_ezpay_invoice_hashiv' ),
			];
			$is_production = true;
		}
		$this->invoice = new EzPayClient( $account, $is_production );
	}

	/**
	 * Get issue data.
	 *
	 * @param int   $order_id Order Id.
	 * @param array $attempts 這張訂單以前的開立紀錄，自訂編號不可重複.
	 *
	 * @return array $issue_data Invoice issue data.
	 */
	private function get_issue_data( $order_id, array $attempts = [] ) {

		$order              = \wc_get_order( $order_id );
		$ezpay_invoice_data = (array) $order->get_meta( '_ezpay_invoice_data' );

		if ( '0' === $order->get_total() || ! $ezpay_invoice_data ) {
			return;
		}

		// 取得顧客發票資訊.
		$invoice_type       = $ezpay_invoice_data['_ezpay_invoice_type'] ?? '';
		$invoice_individual = $ezpay_invoice_data['_ezpay_invoice_individual'] ?? '';

		switch ( $invoice_individual ) {
			case '手機條碼':
				$invoice_individual = 0;
				break;
			case '自然人憑證':
				$invoice_individual = 1;
				break;
			case 'ezPay 電子發票載具':
			case '雲端電子發票載具':
				$invoice_individual = 2;
				break;
			default:
				$invoice_individual = '';
				break;
		}

		$invoice_carrier      = $ezpay_invoice_data['_ezpay_invoice_carrier'] ?? '';
		$invoice_company_name = $ezpay_invoice_data['_ezpay_invoice_company_name'] ?? '';
		$invoice_tax_id       = $ezpay_invoice_data['_ezpay_invoice_tax_id'] ?? '';
		$invoice_donate       = $ezpay_invoice_data['_ezpay_invoice_donate'] ?? '';

		// 取得商品相關資訊.
		$i             = 0;
		$product_name  = '';
		$product_count = '';
		$product_unit  = '';
		$product_price = '';
		$product_amt   = '';

		$items = $order->get_items();
		foreach ( $items as $item ) {
			/**
			 * @var \WC_Order_Item_Product $item
			 */
			if (!( $item instanceof \WC_Order_Item_Product )) {
				continue;
			}

			$qty        = $item->get_quantity();
			$subtotal   = round( (float) $item->get_subtotal(), 2);
			$unit_price = $qty ? ( $subtotal / $qty ) : 0;
			$unit_price = round($unit_price, 2);

			$divide        = ( $i > 0 ) ? '|' : '';
			$product_name .= $divide . preg_replace( '/[\s|()｜（）]+/u', '-', mb_substr( $item->get_name(), 0, 30, 'UTF-8' ) );
			// $product_name .= $divide . '網路商品';
			$product_count .= $divide . str_replace( ' ', '', $qty );
			$product_unit  .= $divide . '件';

			$product_price .= $divide . $unit_price;
			$product_amt   .= $divide . $subtotal;

			++$i;
		}

		// coupons
		$coupons = $order->get_items('coupon');
		foreach ( $coupons as $coupon ) {
			/**
			 * @var \WC_Order_Item_Coupon $coupon
			 */
			if (!( $coupon instanceof \WC_Order_Item_Coupon )) {
				continue;
			}

			$qty            = $coupon->get_quantity();
			$discount       = -1 * $coupon->get_discount();
			$total_discount = ( (float) $discount )* $qty;

			$divide        = ( $i > 0 ) ? '|' : '';
			$product_name .= $divide . preg_replace( '/[\s|()｜（）]+/u', '-', mb_substr( $coupon->get_name(), 0, 30, 'UTF-8' ) );
			// $product_name .= $divide . '網路商品';
			$product_count .= $divide . str_replace( ' ', '', $qty );
			$product_unit  .= $divide . '式';
			$product_price .= $divide . $discount;
			$product_amt   .= $divide . $total_discount;

			++$i;
		}

		// 運費
		$shipping_total = number_format( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), wc_get_price_decimals(), '.', '' );
		if ( $shipping_total != 0 ) {
			$divide         = ( $i > 0 ) ? '|' : '';
			$product_name  .= $divide . '運費';
			$product_count .= $divide . 1;
			$product_unit  .= $divide . '式';
			$product_price .= $divide . $shipping_total;
			$product_amt   .= $divide . $shipping_total;
			++$i;
		}

		// 取得費用
		$fee_amount = 0;
		$fees       = $order->get_fees();
		foreach ( $fees as $fee ) {
			$fee_amount += (float) $fee->get_amount();
		}
		$fee_amount = round( (float) $fee_amount, 2 );
		if ( $fee_amount !== 0 ) {
			$divide         = ( $i > 0 ) ? '|' : '';
			$product_name  .= $divide . '費用';
			$product_count .= $divide . 1;
			$product_unit  .= $divide . '式';
			$product_price .= $divide . $fee_amount;
			$product_amt   .= $divide . $fee_amount;
			++$i;
		}

		/**
		 * B2C
		 */
		$issue_data['MerchantOrderNo'] = self::generate_order_no( (int) $order_id, $attempts );
		$issue_data['Status']          = 1;
		$issue_data['Category']        = 'B2C';
		$issue_data['BuyerName']       = $order->get_billing_last_name() . $order->get_billing_first_name();
		$issue_data['BuyerAddress']    = $order->get_billing_postcode() . $order->get_billing_country() . $order->get_billing_state() . $order->get_billing_city() . $order->get_billing_address_1() . $order->get_billing_address_2();
		$issue_data['BuyerEmail']      = $order->get_billing_email();
		$issue_data['CarrierType']     = $invoice_individual;
		$issue_data['CarrierNum']      = ( 2 === $invoice_individual ) ? rawurlencode( $order->get_billing_email() ) : $invoice_carrier;
		$issue_data['PrintFlag']       = ( '' === $invoice_individual && '' === $invoice_donate ) ? 'Y' : 'N'; // 索取紙本發票.
		$issue_data['TaxType']         = 1; // 課稅別.
		$issue_data['TaxRate']         = 5; // 稅率5%.
		$issue_data['Amt']             = round( $order->get_total() / 1.05 ); // 未稅.
		$issue_data['TaxAmt']          = $order->get_total() - round( $order->get_total() / 1.05 ); // 稅額.
		$issue_data['TotalAmt']        = $order->get_total(); // 發票金額.
		$issue_data['ItemName']        = $product_name; // 商品名稱.
		$issue_data['ItemCount']       = $product_count; // 商品數量.
		$issue_data['ItemUnit']        = $product_unit; // 商品單位.
		$issue_data['ItemPrice']       = $product_price; // 商品單價.
		$issue_data['ItemAmt']         = $product_amt; // 商品小計.

		if ( 2 === $invoice_individual ) {
			$issue_data['KioskPrintFlag'] = 1;
		}

		/**
		 * B2B
		 */
		if ( 'company' === $invoice_type ) {
			$issue_data['Category']    = 'B2B';
			$issue_data['BuyerName']   = $invoice_company_name; // ''
			$issue_data['BuyerUBN']    = $invoice_tax_id; // '藍新好像根本不需要這個參數!?'
			$issue_data['CarrierType'] = '';
			$issue_data['PrintFlag']   = 'Y';
		}

		/**
		 * Donate
		 */
		if ( 'donate' === $invoice_type ) {
			$issue_data['CarrierType'] = '';
			$issue_data['LoveCode']    = $invoice_donate;
		}

		return $issue_data;
	}

	/**
	 * 開立發票
	 *
	 * 自動與手動開立共用這裡的保護（issue #202）：每張訂單同時只有一個請求能開立，
	 * 拿到鎖之後重新讀取訂單，已有有效發票就不再送出；上次沒有收到結果的，先向 ezPay 查詢。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string|null 結果訊息
	 */
	public function generate_invoice( $order_id ) {
		return $this->issue_with_lock( (int) $order_id, false );
	}

	/**
	 * 店家已到 ezPay 後台確認沒有開立，解除「結果不明」並重新開立
	 *
	 * 仍會先查詢一次，查到已開立就只補記，不會再開。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string|null 結果訊息
	 */
	public function reissue_after_confirm( $order_id ) {
		return $this->issue_with_lock( (int) $order_id, true );
	}

	/**
	 * 最近一次開立是否被擋下（已有發票、正在處理、結果不明）
	 *
	 * @return bool
	 */
	public function is_issue_blocked(): bool {
		return $this->issue_blocked;
	}

	/**
	 * 訂單是否已有有效發票，直接讀資料庫，不受快取影響
	 *
	 * @param int $order_id 訂單 ID.
	 * @return bool
	 */
	public static function has_valid_invoice( $order_id ): bool {
		$state = self::read_state( (int) $order_id );
		return null !== $state && '' !== $state['number'];
	}

	/**
	 * 已有發票時的提示
	 *
	 * @return string
	 */
	public static function get_exists_message(): string {
		return __( '這張訂單已經開立發票，沒有再開新的一張。要重新開立，請先作廢原本的發票。', 'woomp' );
	}

	/**
	 * 「確認後重新開立」訂單動作的名稱
	 *
	 * @return string
	 */
	public static function get_confirm_label(): string {
		return __( '重開 ezPay 發票（已確認未開立）', 'woomp' );
	}

	/**
	 * 訂單是否有結果不明的開立紀錄（剛送出、可能還在處理的不算）
	 *
	 * @param \WC_Order $order 訂單.
	 * @return bool
	 */
	public static function has_unknown_attempt( $order ): bool {
		$attempts = $order->get_meta( self::ATTEMPTS_META );
		foreach ( is_array( $attempts ) ? $attempts : [] as $attempt ) {
			if ( (int) ( $attempt['order_id'] ?? 0 ) !== $order->get_id() ) {
				continue;
			}
			if ( 'unknown' === $attempt['status'] || ( 'sending' === $attempt['status'] && ! self::is_settling( $attempt ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 取得鎖之後開立發票
	 *
	 * @param int  $order_id  訂單 ID.
	 * @param bool $confirmed 店家已確認結果不明的那次沒有開立.
	 * @return string|null
	 */
	private function issue_with_lock( int $order_id, bool $confirmed ) {
		$this->issue_blocked = false;

		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$lock = new InvoiceLock( $order_id );
		if ( ! $lock->acquire() ) {
			if ( $lock->has_failed() ) {
				return $this->block( $order, __( '資料庫無法鎖定這張訂單，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
			}
			$this->issue_blocked = true;
			return self::get_busy_message();
		}

		try {
			return $this->issue( $order, $lock, $confirmed );
		} finally {
			$lock->release();
		}
	}

	/**
	 * 開立發票（呼叫前必須已取得這張訂單的鎖）
	 *
	 * @param \WC_Order   $order     訂單.
	 * @param InvoiceLock $lock      這張訂單的鎖.
	 * @param bool        $confirmed 店家已確認結果不明的那次沒有開立.
	 * @return string|null
	 */
	private function issue( $order, InvoiceLock $lock, bool $confirmed ) {
		$state = self::read_state( $order->get_id() );
		if ( null === $state ) {
			return $this->block( $order, __( '讀不到這張訂單的發票紀錄，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
		}
		if ( '' !== $state['number'] ) {
			$this->issue_blocked = true;
			return self::get_exists_message();
		}

		// 等鎖或進來之前，訂單物件可能已經是舊的。
		$order->read_meta_data( true );

		$attempts = $state['attempts'];
		foreach ( $attempts as $order_no => $attempt ) {
			$order_no = (string) $order_no;
			if ( ! in_array( $attempt['status'], self::UNRESOLVED, true ) || ! $this->is_same_environment( $attempt ) ) {
				continue;
			}

			$checked = $this->query_attempt( $order_no, $attempt, $lock );
			if ( 'issued' === $checked['status'] ) {
				return $this->save_recovered( $order, $attempts, $order_no, $checked['response'] );
			}
			if ( in_array( $checked['status'], [ 'absent', 'voided' ], true ) ) {
				$attempts[ $order_no ]['status'] = $checked['status'];
			} elseif ( $confirmed ) {
				$attempts[ $order_no ]['status'] = 'dismissed';
				$order->add_order_note( 'ezPay電子發票：店家已確認自訂編號 ' . esc_html( $order_no ) . ' 沒有開立，重新開立發票。' );
			} else {
				$attempts[ $order_no ]['status'] = 'unknown';
				$this->save_attempts( $order, $attempts );
				return $this->block( $order, self::get_unknown_message( $order_no, $checked['status'] ), $checked['detail'] );
			}
		}

		$issue_data = $this->get_issue_data( $order->get_id(), $attempts );
		if ( ! $issue_data ) {
			return null;
		}

		return $this->send( $order, $lock, $attempts, $issue_data );
	}

	/**
	 * 先存下這次的自訂編號與金額，再送出開立請求
	 *
	 * @param \WC_Order   $order      訂單.
	 * @param InvoiceLock $lock       這張訂單的鎖.
	 * @param array       $attempts   開立紀錄.
	 * @param array       $issue_data 開立參數.
	 * @return string
	 */
	private function send( $order, InvoiceLock $lock, array $attempts, array $issue_data ) {
		$order_no              = (string) $issue_data['MerchantOrderNo'];
		$attempts[ $order_no ] = [
			'order_id'    => $order->get_id(),
			'status'      => 'sending',
			'time'        => time(),
			'amount'      => (string) $issue_data['TotalAmt'],
			'merchant_id' => $this->get_merchant_id(),
			'production'  => $this->is_production(),
		];
		$this->save_attempts( $order, $attempts );

		// 紀錄沒有真的寫進資料庫就不送，否則回應遺失時無從查起。
		$saved = self::read_state( $order->get_id() );
		if ( ! isset( $saved['attempts'][ $order_no ] ) ) {
			return $this->block( $order, __( '無法儲存這次的開立紀錄，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
		}
		if ( ! $lock->extend() ) {
			$attempts[ $order_no ]['status'] = 'failed';
			$this->save_attempts( $order, $attempts );
			$this->issue_blocked = true;
			return self::get_busy_message();
		}

		$response = null;
		$detail   = '';
		try {
			$this->invoice->create( $issue_data );
			$response = $this->invoice->getResponse();
		} catch ( \Throwable $e ) {
			$detail = $e->getMessage();
		}
		$code = (string) ( $response->code ?? '' );

		if ( 'SUCCESS' === $code && ! empty( $response->result->InvoiceNumber ) ) {
			$this->save_issued( $order, $attempts, $order_no, $response );
			$order->add_order_note(
				"ezPay電子發票開立結果<br>回傳訊息：{$response->message}<br>回應代碼：{$code}"
				. "<br>發票號碼：{$response->result->InvoiceNumber}"
				. '<br>開立時間：' . ( $response->result->CreateTime ?? '' )
			);
			return '開立結果：' . esc_html( $response->message );
		}

		if ( '' !== $code && 'SUCCESS' !== $code && ! in_array( $code, self::AMBIGUOUS_CODES, true ) ) {
			$attempts[ $order_no ]['status'] = 'failed';
			$order->update_meta_data( self::ATTEMPTS_META, $attempts );
			$order->update_meta_data( '_ezpay_invoice_result', $response->message );
			$order->save();
			$order->add_order_note( 'ezPay電子發票開立結果<br>回傳訊息：' . $response->message );
			return '開立結果：' . esc_html( $response->message );
		}

		// 沒有明確結果：ezPay 可能已經開立，用同一個編號查詢。
		$checked = $this->query_attempt( $order_no, $attempts[ $order_no ], $lock );
		if ( 'issued' === $checked['status'] ) {
			return $this->save_recovered( $order, $attempts, $order_no, $checked['response'] );
		}

		$attempts[ $order_no ]['status'] = 'unknown';
		$this->save_attempts( $order, $attempts );
		$details = array_filter( [ $detail, '' === $code ? '' : $code, $checked['detail'] ] );
		return $this->block( $order, self::get_unknown_message( $order_no, $checked['status'] ), implode( '；', $details ) );
	}

	/**
	 * 用自訂編號與發票金額向 ezPay 查詢（invoice_search，SearchType=1）
	 *
	 * 回傳的 status：
	 * - issued：已開立
	 * - voided：已作廢
	 * - absent：確定沒有開立
	 * - settling：查無發票，但剛送出不久，ezPay 可能還在處理
	 * - unknown：查不出來
	 *
	 * @param string      $order_no 自訂編號.
	 * @param array       $attempt  開立紀錄.
	 * @param InvoiceLock $lock     這張訂單的鎖.
	 * @return array{status:string,detail:string,response:object|null}
	 */
	private function query_attempt( string $order_no, array $attempt, InvoiceLock $lock ): array {
		$answer = [
			'status'   => 'unknown',
			'detail'   => '',
			'response' => null,
		];

		if ( (string) ( $attempt['merchant_id'] ?? '' ) !== $this->get_merchant_id() ) {
			$answer['detail'] = '開立時的商店代號和目前設定不同，無法查詢';
			return $answer;
		}
		if ( ! $lock->extend() ) {
			$answer['detail'] = '訂單鎖已失效';
			return $answer;
		}

		// ezPay 的發票金額是整數，WooCommerce 的總額可能帶小數位（1050.00）。
		$amount = (float) $attempt['amount'];
		try {
			$this->invoice->info(
				[
					'SearchType'      => 1,
					'MerchantOrderNo' => $order_no,
					'TotalAmt'        => (string) (int) round( $amount ),
				]
			);
			$response = $this->invoice->getResponse();
		} catch ( \Throwable $e ) {
			$answer['detail'] = '查詢失敗：' . $e->getMessage();
			return $answer;
		}

		$code   = (string) ( $response->code ?? '' );
		$result = $response->result ?? null;

		if ( 'INV20006' === $code ) {
			if ( self::is_settling( $attempt ) ) {
				$answer['status'] = 'settling';
			} elseif ( round( $amount ) === $amount ) {
				$answer['status'] = 'absent';
			}
			$answer['detail'] = '查詢結果：查無發票資料';
			return $answer;
		}

		if ( 'SUCCESS' === $code && (string) ( $result->MerchantOrderNo ?? '' ) === $order_no ) {
			$invoice_status = (string) ( $result->InvoiceStatus ?? '' );
			if ( '2' === $invoice_status ) {
				$answer['status'] = 'voided';
				return $answer;
			}
			if ( '1' === $invoice_status && ! empty( $result->InvoiceNumber ) ) {
				$answer['status']   = 'issued';
				$answer['response'] = $response;
				return $answer;
			}
		}

		$answer['detail'] = '查詢結果：' . $code . ' ' . ( $response->message ?? '' );
		return $answer;
	}

	/**
	 * 寫入已開立的發票
	 *
	 * @param \WC_Order $order    訂單.
	 * @param array     $attempts 開立紀錄.
	 * @param string    $order_no 自訂編號.
	 * @param object    $response ezPay 回應.
	 * @return void
	 */
	private function save_issued( $order, array $attempts, string $order_no, $response ): void {
		$attempts[ $order_no ]['status'] = 'issued';
		$order->update_meta_data( self::ATTEMPTS_META, $attempts );
		$order->update_meta_data( '_ezpay_invoice_result', $response );
		$order->update_meta_data( '_ezpay_invoice_number', $response->result->InvoiceNumber );
		$order->update_meta_data( '_ezpay_invoice_status', '1' );
		$order->save();
	}

	/**
	 * 補記查詢到的發票
	 *
	 * @param \WC_Order $order    訂單.
	 * @param array     $attempts 開立紀錄.
	 * @param string    $order_no 自訂編號.
	 * @param object    $response ezPay 查詢回應.
	 * @return string
	 */
	private function save_recovered( $order, array $attempts, string $order_no, $response ): string {
		$this->save_issued( $order, $attempts, $order_no, $response );
		$order->add_order_note(
			'ezPay電子發票開立結果<br>送出後沒有收到 ezPay 的回應，查詢後確認已經開立，已補記到訂單，沒有再開新的一張。'
			. '<br>發票號碼：' . esc_html( $response->result->InvoiceNumber )
			. '<br>開立時間：' . esc_html( $response->result->CreateTime ?? '' )
		);
		return __( '開立結果：上次送出的發票已經開立成功，已補記到訂單，沒有再開新的一張。', 'woomp' );
	}

	/**
	 * 儲存開立紀錄，超過保留數時刪掉最舊、已有結果的
	 *
	 * @param \WC_Order $order    訂單.
	 * @param array     $attempts 開立紀錄.
	 * @return void
	 */
	private function save_attempts( $order, array $attempts ): void {
		foreach ( $attempts as $order_no => $attempt ) {
			if ( count( $attempts ) <= self::MAX_ATTEMPTS ) {
				break;
			}
			if ( ! in_array( $attempt['status'], self::UNRESOLVED, true ) ) {
				unset( $attempts[ $order_no ] );
			}
		}
		$order->update_meta_data( self::ATTEMPTS_META, $attempts );
		$order->save_meta_data();
	}

	/**
	 * 這次沒有開立：記下原因並回傳訊息
	 *
	 * @param \WC_Order $order   訂單.
	 * @param string    $message 給店家看的訊息.
	 * @param string    $detail  技術訊息，只寫進訂單備註與 log.
	 * @return string
	 */
	private function block( $order, string $message, string $detail = '' ): string {
		$this->issue_blocked = true;

		$detail = mb_substr( $detail, 0, 300 );
		$note   = 'ezPay電子發票開立結果<br>' . esc_html( $message );
		if ( '' !== $detail ) {
			$note .= '<br>技術訊息：' . esc_html( $detail );
		}
		$order->add_order_note( $note );
		\wc_get_logger()->error( "訂單 #{$order->get_id()}：{$message} {$detail}", [ 'source' => 'woomp-ezpay-invoice' ] );

		return $message;
	}

	/**
	 * 正在處理中的提示
	 *
	 * @return string
	 */
	private static function get_busy_message(): string {
		return __( '另一個操作正在處理這張訂單的發票，這次沒有重複送出。請稍後重新整理再查看。', 'woomp' );
	}

	/**
	 * 結果不明的說明
	 *
	 * @param string $order_no 自訂編號.
	 * @param string $status   查詢結果，settling 或 unknown.
	 * @return string
	 */
	private static function get_unknown_message( string $order_no, string $status ): string {
		if ( 'settling' === $status ) {
			return sprintf(
				/* translators: 1: 分鐘數 2: 自訂編號 */
				__( '沒有收到 ezPay 的開立結果，目前也查不到這張發票，ezPay 可能還在處理，所以先不重開。請約 %1$d 分鐘後再按一次「開立發票」，系統會先查詢，確定沒有開立才會重開（自訂編號 %2$s）。', 'woomp' ),
				(int) ceil( self::SETTLE_SECONDS / 60 ),
				$order_no
			);
		}
		return sprintf(
			/* translators: 1: 自訂編號 2: 訂單動作名稱 */
			__( '發票開立結果不明：沒有收到 ezPay 的回應，也查不出有沒有開立，所以沒有再開新的一張。請稍後再按一次「開立發票」重新查詢；或到 ezPay 後台查詢自訂編號 %1$s，確認沒有開立後，在這張訂單的「訂單動作」選「%2$s」。', 'woomp' ),
			$order_no,
			self::get_confirm_label()
		);
	}

	/**
	 * 產生 ezPay 自訂編號：前綴 + 訂單編號 + 底線 + 時間，最長 20 字
	 *
	 * 超過 20 字時不能從尾端截斷（會截掉唯一的部分），改用 36 進位的時間並縮短前綴。
	 *
	 * @param int   $order_id 訂單 ID.
	 * @param array $attempts 以前的開立紀錄；同一秒作廢後重開時，編號不可和上次相同.
	 * @return string
	 */
	private static function generate_order_no( int $order_id, array $attempts ): string {
		$prefix = (string) get_option( 'wc_woomp_ezpay_invoice_order_prefix' );
		$time   = time();

		do {
			$order_no = $prefix . $order_id . '_' . $time;
			if ( strlen( $order_no ) > 20 ) {
				$tail     = $order_id . '_' . strtoupper( base_convert( (string) $time, 10, 36 ) );
				$order_no = substr( $prefix, 0, max( 0, 20 - strlen( $tail ) ) ) . $tail;
			}
			++$time;
		} while ( isset( $attempts[ $order_no ] ) );

		return $order_no;
	}

	/**
	 * 紀錄是否剛送出不久，ezPay 可能還在處理
	 *
	 * @param array $attempt 開立紀錄.
	 * @return bool
	 */
	private static function is_settling( array $attempt ): bool {
		return time() - (int) ( $attempt['time'] ?? 0 ) < self::SETTLE_SECONDS;
	}

	/**
	 * 紀錄是否和目前設定同為正式或測試環境；不同環境的發票互不相干
	 *
	 * @param array $attempt 開立紀錄.
	 * @return bool
	 */
	private function is_same_environment( array $attempt ): bool {
		return (bool) ( $attempt['production'] ?? true ) === $this->is_production();
	}

	/**
	 * 目前設定的商店代號
	 *
	 * @return string
	 */
	private function get_merchant_id(): string {
		return (string) ( $this->invoice->merchantID ?? '' );
	}

	/**
	 * 目前是否為正式環境
	 *
	 * @return bool
	 */
	private function is_production(): bool {
		return (bool) ( $this->invoice->isProduction ?? true );
	}

	/**
	 * 直接從資料庫讀取發票號碼與開立紀錄
	 *
	 * 不經過 WC_Order 與物件快取：拿到鎖之後，快取裡可能還是另一個請求寫入前的內容。
	 * 用 LOCK IN SHARE MODE，外層有資料庫交易時才讀得到交易開始之後的寫入。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return array{number:string,attempts:array}|null 有效的發票號碼（沒有為空字串）與開立紀錄；讀取失敗為 null
	 */
	private static function read_state( int $order_id ): ?array {
		global $wpdb;

		$is_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		$table   = $is_hpos ? OrdersTableDataStore::get_meta_table_name() : $wpdb->postmeta;
		$column  = $is_hpos ? 'order_id' : 'post_id';
		$order   = $is_hpos ? 'id' : 'meta_id';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT meta_key, meta_value FROM {$table} WHERE {$column} = %d AND meta_key IN ( '_ezpay_invoice_number', '_ezpay_invoice_status', %s ) ORDER BY {$order} ASC",
			$order_id,
			self::ATTEMPTS_META
		);
		// phpcs:enable

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql . ' LOCK IN SHARE MODE' );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$number   = '';
		$status   = '';
		$attempts = [];
		foreach ( (array) $rows as $row ) {
			if ( '_ezpay_invoice_number' === $row->meta_key ) {
				// 以前重複開立過的訂單可能有兩列，任何一列有號碼都算。
				$number = '' !== (string) $row->meta_value ? (string) $row->meta_value : $number;
			} elseif ( '_ezpay_invoice_status' === $row->meta_key ) {
				$status = (string) $row->meta_value;
			} else {
				$value = maybe_unserialize( $row->meta_value );
				foreach ( is_array( $value ) ? $value : [] as $order_no => $attempt ) {
					// 訂單被複製時會連同紀錄一起複製，別張訂單的發票不可記到這裡。
					if ( is_array( $attempt ) && (int) ( $attempt['order_id'] ?? 0 ) === $order_id ) {
						$attempts[ $order_no ] = $attempt + [ 'status' => 'unknown' ];
					}
				}
			}
		}

		return [
			'number'   => '0' === $status ? '' : $number,
			'attempts' => $attempts,
		];
	}

	/**
	 * 作廢發票
	 */
	public function invalid_invoice( $order_id ) {
		$order = wc_get_order( $order_id );

		// 和開立共用同一把鎖：舊的作廢請求晚到時，才不會清掉剛重開的發票號碼。
		// 資料庫無法鎖定時照舊作廢，重複作廢 ezPay 會自己擋下。
		$lock = new InvoiceLock( (int) $order_id );
		if ( ! $lock->acquire() && ! $lock->has_failed() ) {
			return self::get_busy_message();
		}

		try {
			$order->read_meta_data( true );
			return $this->void_invoice( $order );
		} catch ( \Throwable $e ) {
			// 逾時或回應無法判讀：保留發票號碼，再按一次作廢即可（已作廢過 ezPay 會回 LIB10005）。
			$message = '沒有收到 ezPay 的作廢結果，請稍後再作廢一次。';
			$order->add_order_note( 'ezPay電子發票作廢結果<br>' . $message . '<br>' . esc_html( $e->getMessage() ) );
			return '作廢結果：' . $message;
		} finally {
			$lock->release();
		}
	}

	/**
	 * 作廢發票（呼叫前必須已取得這張訂單的鎖）
	 *
	 * @param \WC_Order $order 訂單.
	 * @return string|null
	 */
	private function void_invoice( $order ) {
		$invoice_number = $order->get_meta( '_ezpay_invoice_number' );
		$result_data    = $order->get_meta( '_ezpay_invoice_result' );

		if ( $invoice_number ) {

			$this->invoice = $this->invoice->info(
				[
					'SearchType'      => 0,
					'MerchantOrderNo' => $result_data->result->MerchantOrderNo,
					'InvoiceNumber'   => $result_data->result->InvoiceNumber,
					'RandomNum'       => $result_data->result->RandomNum,
				]
			);

			$this->invoice->invalid(
				[
					'InvoiceNumber' => $this->invoice->getResult( 'InvoiceNumber' ), // 發票號碼.
					'InvalidReason' => '發票作廢', // 作廢原因.
					'RandomNum'     => $this->invoice->getResult( 'RandomNum' ),
				]
			);
			$result_data = $this->invoice->getResponse();

			if ( $this->invoice->isOK() ) {
				$order_note = "ezPay電子發票作廢結果<br>回傳訊息：發票作廢成功<br>回應代碼：{$result_data->code}";
				if ( 'SUCCESS' === $result_data->code ) {
					$order_note .= "<br>發票號碼：{$result_data->result->InvoiceNumber}";
					$order_note .= "<br>作廢時間：{$result_data->result->CreateTime}";
				}
				$order->add_order_note( $order_note );
				$this->clear_invoice_meta( $order );
				return '作廢結果：' . esc_html( '發票作廢成功' );
			}

			$error = $this->invoice->getErrorMessage();
			$order->add_order_note( 'ezPay電子發票作廢結果<br>回傳訊息：' . $error['message'] . '<br>回傳代碼：' . $error['code'] );
			// LIB10005：發票已作廢過，視同作廢完成。
			if ( 'LIB10005' === $error['code'] ) {
				$this->clear_invoice_meta( $order );
			}
			return '作廢結果：' . esc_html( $error['message'] );
		}
	}

	/**
	 * 作廢完成後清空發票資料，並將狀態設為未開立
	 *
	 * 作廢要連線多次，等待可能比鎖久；這段時間內若已重開新發票，不可清掉新的號碼。
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private function clear_invoice_meta( $order ) {
		$state = self::read_state( $order->get_id() );
		if ( $state && '' !== $state['number'] && $state['number'] !== (string) $order->get_meta( '_ezpay_invoice_number' ) ) {
			return;
		}

		$order->update_meta_data( '_ezpay_invoice_number', '' );
		$order->update_meta_data( '_ezpay_invoice_result', '' );
		$order->update_meta_data( '_ezpay_invoice_status', '0' );
		$order->save();
	}
}
