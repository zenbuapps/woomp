<?php
/**
 * 新版一頁式結帳的付款方式（issue #194）
 *
 * 跟 WooCommerce 原本的 checkout/payment.php 一樣，只是送出按鈕、條款、nonce 搬到 form-checkout.php 的 #placeOrderWrap。
 * 結帳頁背景更新（update_order_review）也會用這個檔重畫 .woocommerce-checkout-payment。
 *
 * @package Woomp
 * @var WC_Payment_Gateway[] $available_gateways
 * @var bool                 $has_chosen_gateway
 */

defined( 'ABSPATH' ) || exit;

if ( ! wp_doing_ajax() ) {
	do_action( 'woocommerce_review_order_before_payment' );
}
?>
<div id="payment" class="woocommerce-checkout-payment">
	<?php if ( WC()->cart && WC()->cart->needs_payment() ) : ?>
		<ul class="wc_payment_methods payment_methods methods" aria-label="<?php esc_attr_e( 'Payment methods', 'woocommerce' ); ?>" data-preselected="<?php echo esc_attr( ( $has_chosen_gateway ?? true ) ? 'yes' : 'no' ); ?>">
			<?php
			if ( ! empty( $available_gateways ) ) {
				foreach ( $available_gateways as $gateway ) {
					wc_get_template( 'checkout/payment-method.php', [ 'gateway' => $gateway ] );
				}
			} else {
				echo '<li>';
				wc_print_notice( apply_filters( 'woocommerce_no_available_payment_methods_message', WC()->customer->get_billing_country() ? esc_html__( 'Sorry, it seems that there are no available payment methods. Please contact us if you require assistance or wish to make alternate arrangements.', 'woocommerce' ) : esc_html__( 'Please fill in your details above to see available payment methods.', 'woocommerce' ) ), 'notice' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
				echo '</li>';
			}
			?>
		</ul>
	<?php else : ?>
		<p class="woomp-co__free"><?php esc_html_e( '這筆訂單不需要付款。', 'woomp' ); ?></p>
	<?php endif; ?>
</div>
<?php
if ( ! wp_doing_ajax() ) {
	do_action( 'woocommerce_review_order_after_payment' );
}
