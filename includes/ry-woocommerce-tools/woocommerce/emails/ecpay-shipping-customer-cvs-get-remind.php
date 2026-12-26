<?php
if ( ! class_exists( 'RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind', false ) ) {
	class RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind extends WC_Email {

		public function __construct() {
			$this->id             = 'ry_ecpay_shipping_customer_cvs_get_remind';
			$this->customer_email = true;

			$this->title          = __( '超商取貨提醒', 'ry-woocommerce-tools' );
			$this->description    = __( '這是在商品經由綠界物流到店後距離取貨到期日前一天的通知。', 'ry-woocommerce-tools' );
			$this->template_base  = RY_WT_PLUGIN_DIR . 'templates/';
			$this->template_html  = 'emails/customer-cvs-pickup-reminder.php';
			$this->template_plain = 'emails/plain/customer-cvs-pickup-reminder.php';
			$this->placeholders   = [
				'{site_title}' => $this->get_blogname(),
			];

			// add_action( 'ry_ecpay_shipping_cvs_to_transporting_notification', array( $this, 'trigger' ), 10, 2 );

			parent::__construct();
		}

		public function get_default_subject() {
			return __( '您在 {site_title} 訂購的商品明天就要到期了，請儘速前往取貨', 'ry-woocommerce-tools' );
		}

		public function get_default_heading() {
			return __( '超商取貨提醒', 'ry-woocommerce-tools' );
		}

		public function trigger( $order_id, $order = false ) {
			$sent = false;
			$this->setup_locale();

			if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
				$order = wc_get_order( $order_id );
			}

			if ( is_a( $order, 'WC_Order' ) ) {
				$this->object    = $order;
				$this->recipient = $this->object->get_billing_email();
			}

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->restore_locale();

			return (bool) $sent;
		}

		/**
		 * 信件開頭的說明文字
		 *
		 * @return string
		 */
		public function get_message() {
			$date = $this->object instanceof WC_Order ? (string) $this->object->get_meta( 'ecpay_cvs_at_store_expired' ) : '';
			if ( '' === $date ) {
				return __( '您訂購的商品已送達取貨門市，明天是最後取貨日，請記得前往取貨。', 'ry-woocommerce-tools' );
			}
			/* translators: %s: 最後取貨日 */
			return sprintf( __( '您訂購的商品已送達取貨門市，最後取貨日是明天（%s），請記得前往取貨。', 'ry-woocommerce-tools' ), $date );
		}

		public function get_content_html() {
			$args = [
				'order'              => $this->object,
				'message'            => $this->get_message(),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			];
			return wc_get_template_html( $this->template_html, $args, '', RY_WT_PLUGIN_DIR . 'templates/' );
		}

		public function get_content_plain() {
			$args = [
				'order'              => $this->object,
				'message'            => $this->get_message(),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			];
			return wc_get_template_html( $this->template_plain, $args, '', RY_WT_PLUGIN_DIR . 'templates/' );
		}

		public function get_default_additional_content() {
			return __( 'We look forward to fulfilling your order soon.', 'woocommerce' );
		}
	}
}

return new RY_ECPay_Shipping_Email_Customer_CVS_Get_Remind();
