<?php

/**
 * Email sent to customers when their CVS pickup has expired
 */
final class RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired extends WC_Email { // phpcs:ignore

	/**
	 * 是否為「逾期未取」通知：訂單已是 ry-out-cvs，包裹已離店，不可再請顧客前往取貨（issue #201）
	 *
	 * @return bool
	 */
	private function is_overdue() {
		return $this->object instanceof WC_Order && $this->object->has_status( 'ry-out-cvs' );
	}

	/**
	 * 設定欄位：另外提供逾期未取通知的主旨與標題
	 *
	 * 以前這封信只會在逾期未取時寄出，店家若自訂過主旨／標題，就是寫給逾期未取用的，所以拿來當新欄位的預設值。
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$saved = get_option( $this->get_option_key(), [] );
		$saved = is_array( $saved ) ? $saved : [];

		$fields = [
			'overdue_subject' => [
				'title'       => __( '逾期未取通知的主旨', 'ry-woocommerce-tools' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => __( '訂單變成「逾期未取」時使用。可用的變數：{site_title}', 'ry-woocommerce-tools' ),
				'placeholder' => $this->get_default_overdue_subject(),
				'default'     => $saved['subject'] ?? '',
			],
			'overdue_heading' => [
				'title'       => __( '逾期未取通知的標題', 'ry-woocommerce-tools' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => __( '訂單變成「逾期未取」時使用。可用的變數：{site_title}', 'ry-woocommerce-tools' ),
				'placeholder' => $this->get_default_overdue_heading(),
				'default'     => $saved['heading'] ?? '',
			],
		];

		$position          = array_search( 'additional_content', array_keys( $this->form_fields ), true );
		$position          = false === $position ? count( $this->form_fields ) : $position;
		$this->form_fields = array_slice( $this->form_fields, 0, $position, true ) + $fields + array_slice( $this->form_fields, $position, null, true );
	}

	/**
	 * 逾期未取通知的預設主旨
	 *
	 * @return string
	 */
	public function get_default_overdue_subject() {
		return __( '您在 {site_title} 訂購的商品已超過取貨期限', 'ry-woocommerce-tools' );
	}

	/**
	 * 逾期未取通知的預設標題
	 *
	 * @return string
	 */
	public function get_default_overdue_heading() {
		return __( '超商取貨逾期通知', 'ry-woocommerce-tools' );
	}

	/**
	 * Get email subject.
	 *
	 * @return string
	 */
	public function get_subject() {
		if ( ! $this->is_overdue() ) {
			return parent::get_subject();
		}
		$subject = $this->get_option( 'overdue_subject' );
		$subject = '' === (string) $subject ? $this->get_default_overdue_subject() : $subject;
		return apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $subject ), $this->object, $this );
	}

	/**
	 * Get email heading.
	 *
	 * @return string
	 */
	public function get_heading() {
		if ( ! $this->is_overdue() ) {
			return parent::get_heading();
		}
		$heading = $this->get_option( 'overdue_heading' );
		$heading = '' === (string) $heading ? $this->get_default_overdue_heading() : $heading;
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $heading ), $this->object, $this );
	}

	/**
	 * 附加內容：預設的「期待盡快完成您的訂單」不適合逾期未取通知，店家有自訂時才顯示
	 *
	 * @return string
	 */
	public function get_additional_content() {
		if ( $this->is_overdue() && $this->get_option( 'additional_content' ) === $this->get_default_additional_content() ) {
			return '';
		}
		return parent::get_additional_content();
	}

	/**
	 * 信件開頭的說明文字
	 *
	 * @return string
	 */
	public function get_message() {
		if ( $this->is_overdue() ) {
			return __( '您訂購的商品已超過超商取貨期限，包裹將退回賣家，請不要再前往門市取貨。如需重新寄送，請與我們聯絡。', 'ry-woocommerce-tools' );
		}
		$date = $this->object instanceof WC_Order ? (string) $this->object->get_meta( 'ecpay_cvs_at_store_expired' ) : '';
		if ( '' === $date ) {
			return __( '您訂購的商品已送達取貨門市，今天是最後取貨日，請儘速前往取貨，逾期包裹將會退回。', 'ry-woocommerce-tools' );
		}
		/* translators: %s: 最後取貨日 */
		return sprintf( __( '您訂購的商品已送達取貨門市，最後取貨日是今天（%s），請儘速前往取貨，逾期包裹將會退回。', 'ry-woocommerce-tools' ), $date );
	}

	/**
	 * Constructor for the email.
	 */
	public function __construct() {
		$this->id             = 'ry_ecpay_shipping_customer_cvs_get_expired';
		$this->customer_email = true;

		$this->title          = __( '超商取貨到期', 'ry-woocommerce-tools' );
		$this->description    = __( '最後取貨日當天的提醒，以及訂單變成「逾期未取」時的通知。', 'ry-woocommerce-tools' );
		$this->template_base  = RY_WT_PLUGIN_DIR . 'templates/';
		$this->template_html  = 'emails/customer-cvs-pickup-reminder.php';
		$this->template_plain = 'emails/plain/customer-cvs-pickup-reminder.php';
		$this->placeholders   = [
			'{site_title}' => $this->get_blogname(),
		];

		parent::__construct();
	}

	/**
	 * Get email subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '您在 {site_title} 訂購的商品今天到期了，請儘速前往取貨', 'ry-woocommerce-tools' );
	}

	/**
	 * Get email heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( '超商取貨到期提醒', 'ry-woocommerce-tools' );
	}

	/**
	 * Trigger the sending of this email.
	 *
	 * @param int|string     $order_id The order ID.
	 * @param WC_Order|false $order Order object.
	 */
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
	 * Get content html.
	 *
	 * @return string
	 */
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

	/**
	 * Get content plain.
	 *
	 * @return string
	 */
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

	/**
	 * Get default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'We look forward to fulfilling your order soon.', 'woocommerce' );
	}
}


return new RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired();
