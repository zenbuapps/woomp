<?php
/**
 * 新版一頁式結帳「先選運送方式」的前幾步（issue #194）：聯絡資訊 → 運送方式 → 收件地址 → 發票與備註。
 * 付款方式在 form-checkout.php。
 *
 * WooCommerce 原本 checkout/form-billing.php、form-shipping.php 的 hook 都照原名稱、原順序呼叫，
 * 只是把帳單欄位拆成「聯絡資訊」與「收件地址」兩塊、中間插入運送方式。
 *
 * @package Woomp
 * @var WC_Checkout $checkout
 */

defined( 'ABSPATH' ) || exit;

$woomp_needs_shipping = WC()->cart->needs_shipping() && WC()->cart->show_shipping();
list( $woomp_contact_fields, $woomp_address_fields ) = WooMP_Checkout_V2::split_billing_fields( $checkout->get_checkout_fields( 'billing' ) );
// 這次不用選運送方式時，離島勾選框沒有作用，跟收件地址一起隱藏（issue #214）。
if ( ! $woomp_needs_shipping && isset( $woomp_contact_fields['billing_island'] ) ) {
	$woomp_address_fields['billing_island'] = $woomp_contact_fields['billing_island'];
	unset( $woomp_contact_fields['billing_island'] );
}
?>
<div id="customer_details" class="woomp-co__details">
	<?php do_action( 'woocommerce_checkout_before_customer_details' ); ?>

	<section class="woomp-co__card woomp-co__step woomp-co__step--contact">
		<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '聯絡資訊', 'woomp' ); ?></h2>
		<?php // Woomp 的縣市鄉鎮下拉會找 .woocommerce-billing-fields，這塊不用那個 class，只給「收件地址」用。 ?>
		<div class="woomp-co__contact">
			<?php do_action( 'woocommerce_before_checkout_billing_form', $checkout ); ?>
			<div class="woocommerce-billing-fields__field-wrapper">
				<?php
				foreach ( $woomp_contact_fields as $key => $field ) {
					woocommerce_form_field( $key, $field, $checkout->get_value( $key ) );
				}
				?>
			</div>
		</div>
	</section>

	<?php if ( $woomp_needs_shipping ) : ?>
		<section class="woomp-co__card woomp-co__step woomp-co__step--ship">
			<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '運送方式', 'woomp' ); ?></h2>
			<?php WooMP_Checkout_V2::render_shipping_methods(); ?>
		</section>
	<?php endif; ?>

	<section class="woomp-co__card woomp-co__step woomp-co__step--addr"<?php echo $woomp_needs_shipping ? '' : ' hidden'; ?>>
		<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '收件地址', 'woomp' ); ?></h2>
		<div class="woocommerce-billing-fields">
			<div class="woocommerce-billing-fields__field-wrapper">
				<?php
				foreach ( $woomp_address_fields as $key => $field ) {
					woocommerce_form_field( $key, $field, $checkout->get_value( $key ) );
				}
				?>
			</div>
		</div>
		<?php // 以下同 WooCommerce checkout/form-shipping.php 的上半段（RY 的超商門市欄位也在這裡）。 ?>
		<div class="woocommerce-shipping-fields">
			<?php if ( true === WC()->cart->needs_shipping_address() ) : ?>
				<h3 id="ship-to-different-address">
					<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
						<input id="ship-to-different-address-checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" <?php checked( apply_filters( 'woocommerce_ship_to_different_address_checked', 'shipping' === get_option( 'woocommerce_ship_to_destination' ) ? 1 : 0 ), 1 ); ?> type="checkbox" name="ship_to_different_address" value="1" /> <span><?php esc_html_e( 'Ship to a different address?', 'woocommerce' ); ?></span>
					</label>
				</h3>
				<div class="shipping_address">
					<?php do_action( 'woocommerce_before_checkout_shipping_form', $checkout ); ?>
					<div class="woocommerce-shipping-fields__field-wrapper">
						<?php
						foreach ( $checkout->get_checkout_fields( 'shipping' ) as $key => $field ) {
							woocommerce_form_field( $key, $field, $checkout->get_value( $key ) );
						}
						?>
					</div>
					<?php do_action( 'woocommerce_after_checkout_shipping_form', $checkout ); ?>
				</div>
			<?php endif; ?>
		</div>
	</section>

	<section class="woomp-co__card woomp-co__step woomp-co__step--extra">
		<h2 class="woomp-co__title"><span class="woomp-co__num" aria-hidden="true"></span><?php esc_html_e( '發票與備註', 'woomp' ); ?></h2>
		<div class="woomp-co__invoice">
			<?php do_action( 'woocommerce_after_checkout_billing_form', $checkout ); ?>
		</div>

		<?php // 以下同 WooCommerce checkout/form-billing.php 的註冊帳號區塊。 ?>
		<?php if ( ! is_user_logged_in() && $checkout->is_registration_enabled() ) : ?>
			<div class="woocommerce-account-fields">
				<?php if ( ! $checkout->is_registration_required() ) : ?>
					<p class="form-row form-row-wide create-account">
						<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
							<input class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" id="createaccount" <?php checked( ( true === $checkout->get_value( 'createaccount' ) || ( true === apply_filters( 'woocommerce_create_account_default_checked', false ) ) ), true ); ?> type="checkbox" name="createaccount" value="1" /> <span><?php esc_html_e( 'Create an account?', 'woocommerce' ); ?></span>
						</label>
					</p>
				<?php endif; ?>
				<?php do_action( 'woocommerce_before_checkout_registration_form', $checkout ); ?>
				<?php if ( $checkout->get_checkout_fields( 'account' ) ) : ?>
					<div class="create-account">
						<?php foreach ( $checkout->get_checkout_fields( 'account' ) as $key => $field ) : ?>
							<?php woocommerce_form_field( $key, $field, $checkout->get_value( $key ) ); ?>
						<?php endforeach; ?>
						<div class="clear"></div>
					</div>
				<?php endif; ?>
				<?php do_action( 'woocommerce_after_checkout_registration_form', $checkout ); ?>
			</div>
		<?php endif; ?>

		<?php // 以下同 WooCommerce checkout/form-shipping.php 的下半段（訂單備註）。 ?>
		<div class="woocommerce-additional-fields">
			<?php do_action( 'woocommerce_before_order_notes', $checkout ); ?>
			<?php if ( apply_filters( 'woocommerce_enable_order_notes_field', 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' ) ) ) : ?>
				<div class="woocommerce-additional-fields__field-wrapper">
					<?php foreach ( $checkout->get_checkout_fields( 'order' ) as $key => $field ) : ?>
						<?php woocommerce_form_field( $key, $field, $checkout->get_value( $key ) ); ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<?php do_action( 'woocommerce_after_order_notes', $checkout ); ?>
		</div>

		<?php
		// 其他外掛掛在 woocommerce_checkout_billing／woocommerce_checkout_shipping 的 callback 照跑；
		// WooCommerce 自己的帳單／運送表單已在上面拆開輸出，這裡暫時拿掉避免重複。
		WooMP_Checkout_V2::do_action_without_core_form( 'woocommerce_checkout_billing', 'checkout_form_billing' );
		WooMP_Checkout_V2::do_action_without_core_form( 'woocommerce_checkout_shipping', 'checkout_form_shipping' );
		?>
	</section>

	<?php do_action( 'woocommerce_checkout_after_customer_details' ); ?>
</div>
