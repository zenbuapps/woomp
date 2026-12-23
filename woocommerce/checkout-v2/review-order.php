<?php
/**
 * 新版一頁式結帳的訂單摘要（issue #194）：商品縮圖、數量加減、移除、金額
 *
 * 結帳頁背景更新（update_order_review）會用這個檔重畫 .woocommerce-checkout-review-order-table。
 * hook 跟 WooCommerce 原本的 checkout/review-order.php 一樣（訂閱的定期金額掛在 woocommerce_review_order_after_order_total）。
 *
 * @package Woomp
 */

defined( 'ABSPATH' ) || exit;

$woomp_ship_first = class_exists( 'WooMP_Checkout_V2' ) && WooMP_Checkout_V2::is_ship_first();
?>
<div class="woocommerce-checkout-review-order-table woomp-sum">
	<table class="woomp-sum__items">
		<tbody>
		<?php
		do_action( 'woocommerce_review_order_before_cart_contents' );

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );
			$visible  = apply_filters( 'woocommerce_checkout_cart_item_visible', true, $cart_item, $cart_item_key ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

			if ( ! ( $_product instanceof WC_Product ) || ! $_product->exists() || $cart_item['quantity'] <= 0 || ! $visible ) {
				continue;
			}

			// WC 11.4 起才有 get_item_product_name()（名稱含所選規格）；舊版跟 WooCommerce 原本的版型一樣用商品名稱。
			$cart_item_name = method_exists( WC()->cart, 'get_item_product_name' ) ? WC()->cart->get_item_product_name( $cart_item, $_product ) : $_product->get_name();
			$product_name   = apply_filters( 'woocommerce_cart_item_name', $cart_item_name, $cart_item, $cart_item_key );
			$thumbnail      = apply_filters( 'woocommerce_cart_item_thumbnail', $_product->get_image( 'woocommerce_gallery_thumbnail' ), $cart_item, $cart_item_key );
			$qty            = (int) $cart_item['quantity'];
			$can_change     = ! WooMP_Checkout_V2::is_item_qty_locked( $cart_item );
			$max            = WooMP_Checkout_V2::get_item_max_qty( $_product );
			?>
			<tr class="<?php echo esc_attr( apply_filters( 'woocommerce_cart_item_class', 'cart_item', $cart_item, $cart_item_key ) ); ?> woomp-sum__item" data-key="<?php echo esc_attr( $cart_item_key ); ?>">
				<td class="woomp-sum__thumb">
					<span class="woomp-sum__thumb-img"><?php echo $thumbnail; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				</td>
				<td class="product-name woomp-sum__info">
					<div class="woomp-sum__name"><?php echo wp_kses_post( $product_name ); ?></div>
					<?php echo wc_get_formatted_cart_item_data( $cart_item, false, $cart_item_name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php do_action( 'woocommerce_checkout_after_cart_item_meta', $cart_item, $cart_item_key ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment ?>
					<div class="woomp-sum__ctl">
						<?php if ( $can_change ) : ?>
							<div class="woomp-step" data-max="<?php echo esc_attr( $max > 0 ? (string) $max : '' ); ?>">
								<button type="button" class="woomp-step__btn" data-d="-1" aria-label="<?php esc_attr_e( '減少數量', 'woomp' ); ?>"<?php disabled( $qty <= 1 ); ?>>&minus;</button>
								<span class="woomp-step__val" aria-live="polite"><?php echo esc_html( $qty ); ?></span>
								<button type="button" class="woomp-step__btn" data-d="1" aria-label="<?php esc_attr_e( '增加數量', 'woomp' ); ?>"<?php disabled( $max > 0 && $qty >= $max ); ?>>+</button>
							</div>
						<?php else : ?>
							<span class="woomp-sum__qty"><?php echo esc_html( sprintf( /* translators: %d: quantity */ __( '數量 %d', 'woomp' ), $qty ) ); ?></span>
						<?php endif; ?>
						<button type="button" class="woomp-sum__remove" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: product name */ __( '從訂單移除 %s', 'woomp' ), wp_strip_all_tags( $product_name ) ) ); ?>"><?php esc_html_e( '移除', 'woomp' ); ?></button>
					</div>
				</td>
				<td class="product-total woomp-sum__price">
					<?php echo apply_filters( 'woocommerce_cart_item_subtotal', WC()->cart->get_product_subtotal( $_product, $cart_item['quantity'] ), $cart_item, $cart_item_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</td>
			</tr>
			<?php
		}

		do_action( 'woocommerce_review_order_after_cart_contents' );
		?>
		</tbody>
	</table>

	<table class="shop_table woomp-sum__totals">
		<tbody>
		<tr class="cart-subtotal">
			<th><?php esc_html_e( 'Subtotal', 'woocommerce' ); ?></th>
			<td><?php wc_cart_totals_subtotal_html(); ?></td>
		</tr>

		<?php foreach ( WC()->cart->get_coupons() as $code => $coupon ) : ?>
			<tr class="cart-discount coupon-<?php echo esc_attr( sanitize_title( $code ) ); ?>">
				<th><?php wc_cart_totals_coupon_label( $coupon ); ?></th>
				<td><?php wc_cart_totals_coupon_html( $coupon ); ?></td>
			</tr>
		<?php endforeach; ?>

		<?php if ( WC()->cart->needs_shipping() && WC()->cart->show_shipping() ) : ?>
			<?php if ( $woomp_ship_first ) : ?>
				<?php // 運送方式的選項在左邊（WooMP_Checkout_V2::render_shipping_methods()），摘要只顯示運費。 ?>
				<tr class="woomp-sum__ship">
					<th><?php esc_html_e( '運費', 'woomp' ); ?></th>
					<td><?php echo WooMP_Checkout_V2::get_summary_shipping_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
				</tr>
			<?php else : ?>
				<?php do_action( 'woocommerce_review_order_before_shipping' ); ?>
				<?php wc_cart_totals_shipping_html(); ?>
				<?php do_action( 'woocommerce_review_order_after_shipping' ); ?>
			<?php endif; ?>
		<?php endif; ?>

		<?php foreach ( WC()->cart->get_fees() as $fee ) : ?>
			<tr class="fee">
				<th><?php echo esc_html( $fee->name ); ?></th>
				<td><?php wc_cart_totals_fee_html( $fee ); ?></td>
			</tr>
		<?php endforeach; ?>

		<?php if ( wc_tax_enabled() && ! WC()->cart->display_prices_including_tax() ) : ?>
			<?php if ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) ) : ?>
				<?php foreach ( WC()->cart->get_tax_totals() as $code => $tax ) : // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited ?>
					<tr class="tax-rate tax-rate-<?php echo esc_attr( sanitize_title( $code ) ); ?>">
						<th><?php echo esc_html( $tax->label ); ?></th>
						<td><?php echo wp_kses_post( $tax->formatted_amount ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php else : ?>
				<tr class="tax-total">
					<th><?php echo esc_html( WC()->countries->tax_or_vat() ); ?></th>
					<td><?php wc_cart_totals_taxes_total_html(); ?></td>
				</tr>
			<?php endif; ?>
		<?php endif; ?>

		<?php do_action( 'woocommerce_review_order_before_order_total' ); ?>

		<tr class="order-total woomp-sum__total">
			<th><?php esc_html_e( '應付金額', 'woomp' ); ?></th>
			<td><?php wc_cart_totals_order_total_html(); ?></td>
		</tr>

		<?php do_action( 'woocommerce_review_order_after_order_total' ); ?>
		</tbody>
	</table>
</div>
