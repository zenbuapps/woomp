<?php

/**
 * 電子郵件相關功能
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WooMP_Email' ) ) {
	class WooMP_Email {
		/**
		 * 初始化
		 */
		public static function init() {
			$class = new self();
			add_action( 'woocommerce_email_after_order_table', [ $class, 'add_payment_info' ], 10, 4 );
		}

		/**
		 * 加入付款資訊
		 */
		public function add_payment_info( $order, $sent_to_admin, $plain_text, $email ) {
			if ( 'customer_on_hold_order' === $email->id ) {
				$payment_method = $order->get_payment_method();
				switch ( $payment_method ) {
					case 'ry_ecpay_atm':
						echo '<h2 style="color: #96588a;font-family: &quot;Helvetica Neue&quot;, Helvetica, Roboto, Arial, sans-serif;font-size: 18px;font-weight: bold;line-height: 130%;margin: 0 0 18px;text-align: left">付款資訊</h2>
						<div style="margin-bottom: 40px">
							<table class="td" cellspacing="0" cellpadding="6" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;width: 100%;font-family: \'Helvetica Neue\', Helvetica, Roboto, Arial, sans-serif">
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">轉帳銀行:</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										<span>' . _x( $order->get_meta( '_ecpay_atm_BankCode' ), 'Bank code', 'ry-woocommerce-tools' ) . '</span>
									</td>
								</tr>
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">銀行代碼:</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										<span>' . $order->get_meta( '_ecpay_atm_BankCode' ) . '</span>
									</td>
								</tr>
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">ATM 繳費帳號:</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										' . wordwrap( $order->get_meta( '_ecpay_atm_vAccount' ), 4, '<span> </span>', true ) . '
									</td>
								</tr>
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">付款截止日:</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										' . wc_string_to_datetime( $order->get_meta( '_ecpay_atm_ExpireDate' ) )->date_i18n( wc_date_format() ) . '
									</td>
								</tr>
							</table>
						</div>';
						break;
					case 'ry_ecpay_cvs':
						echo '<h2 style="color: #96588a;font-family: &quot;Helvetica Neue&quot;, Helvetica, Roboto, Arial, sans-serif;font-size: 18px;font-weight: bold;line-height: 130%;margin: 0 0 18px;text-align: left">付款資訊</h2>
						<div style="margin-bottom: 40px">
							<table class="td" cellspacing="0" cellpadding="6" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;width: 100%;font-family: \'Helvetica Neue\', Helvetica, Roboto, Arial, sans-serif">
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">' . __( 'Bank code', 'ry-woocommerce-tools' ) . ':</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										' . $order->get_meta( '_ecpay_cvs_PaymentNo' ) . '
									</td>
								</tr>
								<tr>
									<th class="td" scope="row" colspan="2" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">' . __( 'Payment deadline', 'ry-woocommerce-tools' ) . ':</th>
									<td class="td" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;">
										' . sprintf( _x( '%1$s %2$s', 'Datetime', 'ry-woocommerce-tools' ), wc_string_to_datetime( $order->get_meta( '_ecpay_cvs_ExpireDate' ) )->date_i18n( wc_date_format() ), wc_string_to_datetime( $order->get_meta( '_ecpay_cvs_ExpireDate' ) )->date_i18n( wc_time_format() ) ) . '
									</td>
								</tr>
							</table>
						</div>';
						break;
					case 'ry_ecpay_barcode':
						// 條碼改用外掛產生的 PNG，不再依賴 Google 網路字型（多數信箱不載入，只會顯示文字）（issue #162）。
						echo $plain_text ? $this->get_ecpay_barcode_plain_text( $order ) : $this->get_ecpay_barcode_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已在組字串時跳脫。
						break;

					default:
						// code...
						break;
				}
			}
		}

		/**
		 * 綠界超商條碼：三段條碼號碼
		 *
		 * @param WC_Order $order 訂單。
		 * @return array<string, string> 標籤 => 號碼
		 */
		private function get_ecpay_barcodes( $order ) {
			return [
				__( 'Barcode 1', 'ry-woocommerce-tools' ) => (string) $order->get_meta( '_ecpay_barcode_Barcode1' ),
				__( 'Barcode 2', 'ry-woocommerce-tools' ) => (string) $order->get_meta( '_ecpay_barcode_Barcode2' ),
				__( 'Barcode 3', 'ry-woocommerce-tools' ) => (string) $order->get_meta( '_ecpay_barcode_Barcode3' ),
			];
		}

		/**
		 * 綠界超商條碼：繳費期限
		 *
		 * @param WC_Order $order 訂單。
		 * @return string
		 */
		private function get_ecpay_barcode_deadline( $order ) {
			$expire_date = wc_string_to_datetime( $order->get_meta( '_ecpay_barcode_ExpireDate' ) );

			/* translators: %1$s: date %2$s: time */
			return sprintf( _x( '%1$s %2$s', 'Datetime', 'ry-woocommerce-tools' ), $expire_date->date_i18n( wc_date_format() ), $expire_date->date_i18n( wc_time_format() ) );
		}

		/**
		 * 綠界超商條碼的付款資訊（HTML 信件）
		 *
		 * 每段條碼佔一整列：Code 39 圖片（外掛產生，白底黑線含靜區），圖片下方保留純文字號碼；
		 * 主機沒有 GD 時只顯示文字。表格下方附訂單頁連結，供圖片被擋時出示或列印。
		 *
		 * @param WC_Order $order 訂單。
		 * @return string
		 */
		private function get_ecpay_barcode_html( $order ) {
			$cell_style = 'color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;padding: 12px;text-align: left;';

			$rows = '';
			foreach ( $this->get_ecpay_barcodes( $order ) as $label => $code ) {
				$rows .= '<tr>
									<td class="td" colspan="3" style="' . $cell_style . '">
										<div style="margin: 0 0 8px;font-weight: bold;">' . esc_html( $label ) . ':</div>
										' . $this->get_barcode_image_html( $code ) . '
										<div style="margin: 6px 0 0;font-family: Menlo, Consolas, \'Courier New\', monospace;font-size: 16px;letter-spacing: 2px;color: #000000;">' . esc_html( $code ) . '</div>
									</td>
								</tr>';
			}

			$order_link = sprintf(
				/* translators: %s: 訂單頁網址 */
				__( '條碼無法顯示或刷不到時，請開啟<a href="%s" style="color: #96588a;">訂單頁面</a>出示或列印條碼。', 'woomp' ),
				esc_url( $order->get_checkout_order_received_url() )
			);

			return '<h2 style="color: #96588a;font-family: &quot;Helvetica Neue&quot;, Helvetica, Roboto, Arial, sans-serif;font-size: 18px;font-weight: bold;line-height: 130%;margin: 0 0 18px;text-align: left">付款資訊</h2>
						<div style="margin-bottom: 40px">
							<table class="td" cellspacing="0" cellpadding="6" style="color: #636363;border: 1px solid #e5e5e5;vertical-align: middle;width: 100%;font-family: \'Helvetica Neue\', Helvetica, Roboto, Arial, sans-serif">
								' . $rows . '
								<tr>
									<th class="td" scope="row" colspan="2" style="' . $cell_style . '">' . esc_html__( 'Payment deadline', 'ry-woocommerce-tools' ) . ':</th>
									<td class="td" style="' . $cell_style . '">
										' . esc_html( $this->get_ecpay_barcode_deadline( $order ) ) . '
									</td>
								</tr>
							</table>
							<p style="margin: 12px 0 0;color: #636363;font-size: 14px;">' . wp_kses_post( $order_link ) . '</p>
						</div>';
		}

		/**
		 * 綠界超商條碼的付款資訊（純文字信件）
		 *
		 * @param WC_Order $order 訂單。
		 * @return string
		 */
		private function get_ecpay_barcode_plain_text( $order ) {
			$lines = [ '付款資訊' ];
			foreach ( $this->get_ecpay_barcodes( $order ) as $label => $code ) {
				$lines[] = $label . ': ' . $code;
			}
			$lines[] = __( 'Payment deadline', 'ry-woocommerce-tools' ) . ': ' . $this->get_ecpay_barcode_deadline( $order );
			$lines[] = __( '條碼請至訂單頁面出示或列印：', 'woomp' ) . $order->get_checkout_order_received_url();

			return "\n" . wp_strip_all_tags( implode( "\n", $lines ) ) . "\n\n";
		}

		/**
		 * 條碼圖片；主機不支援或號碼不合法時回傳空字串（只顯示文字號碼）
		 *
		 * @param string $code 號碼。
		 * @return string
		 */
		private function get_barcode_image_html( $code ) {
			if ( ! class_exists( 'Woomp_Barcode' ) ) {
				return '';
			}

			$url = Woomp_Barcode::get_image_url( $code );
			if ( '' === $url ) {
				return '';
			}

			$size = Woomp_Barcode::get_display_size( $code );

			return '<img src="' . esc_url( $url ) . '" width="' . (int) $size['width'] . '" height="' . (int) $size['height'] . '" alt="' . esc_attr( $code ) . '" style="display: block;width: ' . (int) $size['width'] . 'px;max-width: 100%;height: auto;margin: 0;border: 0;outline: none;text-decoration: none;background-color: #ffffff;" />';
		}
	}
	WooMP_Email::init();
}
