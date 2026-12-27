<?php
/**
 * 通知信附上物流單號（issue #205）
 *
 * @package RyWoocommerceTools
 */

defined( 'ABSPATH' ) || exit;

if ( ! trait_exists( 'Woomp_Email_Shipping_No' ) ) {
	/**
	 * 給「已出貨」「配送中」兩封信共用：設定開關與取得單號
	 */
	trait Woomp_Email_Shipping_No {

		/**
		 * 在這封信的設定加上「附上物流單號」開關，預設關閉
		 *
		 * @return void
		 */
		final public function init_form_fields() {
			parent::init_form_fields();

			$description = __( '請先填好物流單號，再把訂單改成對應的狀態。信寄出後不會補上單號；寄信當下沒有單號，信裡就不會出現這一行。', 'ry-woocommerce-tools' );
			$overridden  = $this->get_overridden_templates();
			if ( $overridden ) {
				$description .= '<br><strong>' . sprintf(
					/* translators: %s: 範本檔案路徑 */
					esc_html__( '你的佈景主題覆寫了這封信的範本（%s）。範本沒有加入物流單號的程式時，開啟後信裡不會出現單號，信件照常寄出。', 'ry-woocommerce-tools' ),
					esc_html( implode( '、', $overridden ) )
				) . '</strong>';
			}

			$field = [
				'show_shipping_no' => [
					'title'       => __( '物流單號', 'ry-woocommerce-tools' ),
					'type'        => 'checkbox',
					'label'       => __( '在信中附上物流單號', 'ry-woocommerce-tools' ),
					'description' => $description,
					'default'     => 'no',
				],
			];

			// 放在「啟用」下面。
			$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + $field + array_slice( $this->form_fields, 1, null, true );
		}

		/**
		 * 取得要放進信件的物流單號，來源與「我的帳號」訂單頁相同
		 *
		 * @return string[] 開關關閉或沒有單號時為空陣列
		 */
		final protected function get_shipping_numbers(): array {
			if ( 'yes' !== $this->get_option( 'show_shipping_no', 'no' ) || ! $this->object instanceof WC_Order || ! class_exists( 'WooMP_Order_Public' ) ) {
				return [];
			}

			$numbers   = WooMP_Order_Public::get_ecpay_shipping_numbers( $this->object );
			$numbers[] = WooMP_Order_Public::get_manual_shipping_number( $this->object );
			$numbers   = array_map( 'trim', array_map( 'strval', array_filter( $numbers, 'is_scalar' ) ) );

			return array_values( array_unique( array_filter( $numbers, static fn( $number ) => '' !== $number ) ) );
		}

		/**
		 * 佈景主題覆寫了哪些這封信的範本
		 *
		 * @return string[] 相對於佈景主題資料夾的路徑
		 */
		private function get_overridden_templates(): array {
			$overridden = [];
			foreach ( [ $this->template_html, $this->template_plain ] as $template ) {
				$path = WC()->template_path() . $template;
				if ( locate_template( [ $path ] ) ) {
					$overridden[] = $path;
				}
			}
			return $overridden;
		}
	}
}
