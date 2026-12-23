<?php
/**
 * 新版一頁式結帳（issue #194）
 *
 * hook 跟 WooCommerce 原本的 checkout/form-checkout.php、payment.php 一樣，只是排版不同：
 * 桌機左邊填資料、付款方式、送出；右邊訂單摘要（sticky）。手機一欄，訂單摘要在最上面可收合。
 *
 * 只在結帳流程設定選「新版一頁式結帳」時由 WooMP_Checkout_V2::locate_template() 載入。
 *
 * @package Woomp
 * @var WC_Checkout $checkout
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_before_checkout_form', $checkout );

// If checkout registration is disabled and not logged in, the user cannot checkout.
if ( ! $checkout->is_registration_enabled() && $checkout->is_registration_required() && ! is_user_logged_in() ) {
	echo esc_html( apply_filters( 'woocommerce_checkout_must_be_logged_in_message', __( 'You must be logged in to checkout.', 'woocommerce' ) ) );
	return;
}

$woomp_ship_first = WooMP_Checkout_V2::is_ship_first();
$woomp_has_fields = (bool) $checkout->get_checkout_fields();
$woomp_order_text = apply_filters( 'woocommerce_order_button_text', __( 'Place order', 'woocommerce' ) );
?>
<form name="checkout" method="post" class="checkout woocommerce-checkout woomp-co<?php echo $woomp_ship_first ? ' woomp-co--ship-first' : ''; ?>" action="<?php echo esc_url( wc_get_checkout_url() ); ?>" enctype="multipart/form-data" aria-label="<?php echo esc_attr__( 'Checkout', 'woocommerce' ); ?>">
	<div class="woomp-co__grid">

		<aside class="woomp-co__aside" aria-label="<?php esc_attr_e( '訂單摘要', 'woomp' ); ?>">
			<button type="button" class="woomp-co__toggle" aria-expanded="false" aria-controls="woomp-co-summary">
				<span class="woomp-co__toggle-label"><?php esc_html_e( '顯示訂單摘要', 'woomp' ); ?></span>
				<span class="woomp-co__toggle-total"><?php wc_cart_totals_order_total_html(); ?></span>
			</button>
			<div class="woomp-co__card woomp-co__summary" id="woomp-co-summary">
				<?php do_action( 'woocommerce_checkout_before_order_review_heading' ); ?>
				<h2 class="woomp-co__title" id="order_review_heading"><?php esc_html_e( '訂單摘要', 'woomp' ); ?></h2>
				<?php do_action( 'woocommerce_checkout_before_order_review' ); ?>

				<?php woocommerce_order_review(); ?>

				<?php if ( wc_coupons_enabled() ) : ?>
					<div class="woomp-co__coupon">
						<label for="woomp-coupon-code"><?php esc_html_e( '折價券', 'woomp' ); ?></label>
						<div class="woomp-co__coupon-row">
							<input type="text" id="woomp-coupon-code" class="input-text" autocomplete="off" placeholder="<?php esc_attr_e( '輸入折價券代碼', 'woomp' ); ?>" />
							<button type="button" class="button woomp-co__coupon-apply"><?php esc_html_e( '套用', 'woomp' ); ?></button>
						</div>
						<div class="woomp-co__coupon-msg" role="status" aria-live="polite"></div>
					</div>
				<?php endif; ?>

				<?php
				// 訂單摘要、付款方式在版型裡各自呼叫，其他掛在 woocommerce_checkout_order_review 的 callback（例如 WCS_ATT）照跑。
				$woomp_review_removed  = remove_action( 'woocommerce_checkout_order_review', 'woocommerce_order_review', 10 );
				$woomp_payment_removed = remove_action( 'woocommerce_checkout_order_review', 'woocommerce_checkout_payment', 20 );
				do_action( 'woocommerce_checkout_order_review' );
				if ( $woomp_review_removed ) {
					add_action( 'woocommerce_checkout_order_review', 'woocommerce_order_review', 10 );
				}
				if ( $woomp_payment_removed ) {
					add_action( 'woocommerce_checkout_order_review', 'woocommerce_checkout_payment', 20 );
				}
				?>

				<?php do_action( 'woocommerce_checkout_after_order_review' ); ?>
			</div>
		</aside>

		<div class="woomp-co__main">
			<?php if ( $woomp_ship_first && $woomp_has_fields ) : ?>
				<?php include __DIR__ . '/steps.php'; ?>
			<?php elseif ( $woomp_has_fields ) : ?>
				<section class="woomp-co__card woomp-co__step">
					<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '聯絡與發票資料', 'woomp' ); ?></h2>
					<?php do_action( 'woocommerce_checkout_before_customer_details' ); ?>
					<div id="customer_details">
						<div class="woomp-co__billing"><?php do_action( 'woocommerce_checkout_billing' ); ?></div>
						<div class="woomp-co__shipping"><?php do_action( 'woocommerce_checkout_shipping' ); ?></div>
					</div>
					<?php do_action( 'woocommerce_checkout_after_customer_details' ); ?>
				</section>
			<?php endif; ?>

			<section class="woomp-co__card woomp-co__step woomp-co__step--pay">
				<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '付款方式', 'woomp' ); ?></h2>
				<?php woocommerce_checkout_payment(); ?>
				<?php // Woomp 舊版 woomp-checkout.js 看到這兩個 id 就不會再搬動付款區和送出按鈕。 ?>
				<div id="paymentWrap" hidden></div>
				<div id="placeOrderWrap" class="form-row place-order woomp-co__place">
					<noscript>
						<?php
						/* translators: $1 and $2 opening and closing emphasis tags respectively */
						printf( esc_html__( 'Since your browser does not support JavaScript, or it is disabled, please ensure you click the %1$sUpdate Totals%2$s button before placing your order. You may be charged more than the amount stated above if you fail to do so.', 'woocommerce' ), '<em>', '</em>' );
						?>
						<br/><button type="submit" class="button alt" name="woocommerce_checkout_update_totals" value="<?php esc_attr_e( 'Update totals', 'woocommerce' ); ?>"><?php esc_html_e( 'Update totals', 'woocommerce' ); ?></button>
					</noscript>

					<?php wc_get_template( 'checkout/terms.php' ); ?>

					<?php do_action( 'woocommerce_review_order_before_submit' ); ?>

					<?php echo apply_filters( 'woocommerce_order_button_html', '<button type="submit" class="button alt" name="woocommerce_checkout_place_order" id="place_order" value="' . esc_attr( $woomp_order_text ) . '" data-value="' . esc_attr( $woomp_order_text ) . '">' . esc_html( $woomp_order_text ) . '</button>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

					<?php do_action( 'woocommerce_review_order_after_submit' ); ?>

					<?php wp_nonce_field( 'woocommerce-process_checkout', 'woocommerce-process-checkout-nonce' ); ?>
				</div>
			</section>
		</div>

	</div>
</form>

<?php do_action( 'woocommerce_after_checkout_form', $checkout ); ?>
