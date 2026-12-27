<?php

/**
 * 前台訂單相關功能
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WooMP_Order_Public' ) ) {
	class WooMP_Order_Public {
		/**
		 * 初始化
		 */
		public static function init() {
			$class = new self();
			add_action( 'woocommerce_view_order', [ $class, 'display_order_shipping_number' ] );
		}

		/**
		 * 取得訂單的綠界物流單號（訂單頁與出貨信共用）
		 *
		 * @param WC_Order $order 訂單
		 * @return string[] 尚無可供查詢的單號時為空陣列
		 */
		public static function get_ecpay_shipping_numbers( $order ): array {
			$ecpay_no = [];
			// 使用 $single = false 取得所有同名 meta（HPOS 相容）
			foreach ( (array) $order->get_meta( '_ecpay_shipping_info', false ) as $meta ) {
				$data = $meta->value ?? $meta;
				if ( ! is_array( $data ) ) {
					continue;
				}
				foreach ( $data as $i ) {
					if ( ! is_array( $i ) ) {
						continue;
					}
					if ( ! empty( $i['PaymentNo'] ) ) {
						// 超商取貨：寄貨編號 + 驗證碼（B2C 無驗證碼，trim 去掉尾隨空白）。
						$ecpay_no[] = trim( $i['PaymentNo'] . ' ' . ( $i['ValidationNo'] ?? '' ) );
					} elseif ( ! empty( $i['BookingNote'] ) ) {
						// 宅配（黑貓／郵局）：托運單號存在 BookingNote。
						$ecpay_no[] = $i['BookingNote'];
					}
					// 兩者皆無：尚無可供查詢的單號，整筆略過，避免只印出標題與空白欄位。
				}
			}
			return $ecpay_no;
		}

		/**
		 * 取得店家手動填寫的物流單號（訂單頁與出貨信共用）
		 *
		 * @param WC_Order $order 訂單
		 * @return mixed 沒有填寫時為空字串
		 */
		public static function get_manual_shipping_number( $order ) {
			return $order->get_meta( 'wmp_shipping_no', true );
		}

		/**
		 * 前台訂單查詢顯示物流單號
		 */
		public function display_order_shipping_number( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$ecpay_no = self::get_ecpay_shipping_numbers( $order );
			if ( $ecpay_no ) {
				?>
				<h2 class="woocommerce-order-details__title">
				<?php echo __( 'Ecpay Shipping details', 'woomp' ); ?>
				</h2>

				<table class="woocommerce-table woocommerce-table--shipping-details shop_table shipping_details">
					<thead>
						<tr>
							<th class="woocommerce-table__shipping-no shipping-no">
				<?php echo __( 'Shipping payment no', 'woomp' ); ?>
							</th>
						</tr>
					</thead>
					<tbody>
				<?php foreach ( $ecpay_no as $value ) : ?>
						<tr>

							<td class="woocommerce-table__shipping-no shipping-no">
					<?php echo esc_html( $value ); ?>
							</td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php
			}

			// 自行輸入物流單號（HPOS 相容：使用 $order->get_meta()）
			$wmp_shipping_no = self::get_manual_shipping_number( $order );
			if ( $wmp_shipping_no ) {
				?>
				<h2 class="woocommerce-order-details__title">
				<?php echo __( 'Shipping details', 'woomp' ); ?>
				</h2>

				<table class="woocommerce-table woocommerce-table--shipping-details shop_table shipping_details">
					<thead>
						<tr>
							<th class="woocommerce-table__shipping-no shipping-no">
				<?php echo __( 'Shipping payment no', 'woomp' ); ?>
							</th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td class="woocommerce-table__shipping-no shipping-no">
				<?php
				echo esc_html( $wmp_shipping_no );
				?>
							</td>
						</tr>
					</tbody>
				</table>
				<?php
			}
		}
	}
	WooMP_Order_Public::init();
}
