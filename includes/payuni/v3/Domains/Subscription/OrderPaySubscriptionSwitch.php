<?php
/**
 * order-pay 補付訂閱母單時，把訂閱付款方式切成 V3 定期定額（issue #173）
 *
 * WCS 只在「結帳頁建立訂閱」時設定訂閱的付款方式；客人從「請完成付款」連結在 order-pay 頁
 * 付母單時，WCS 不會更新訂閱的付款方式。客人明確選了 V3 定期定額、扣了首期，
 * 訂閱卻還是舊付款方式或手動續訂，之後就不會自動續扣。
 *
 * 範圍：只處理 order-pay（WC_Form_Handler::pay_action，非 WCS 換卡請求）以 V3 定期定額
 * 「成功付款」的訂閱母單。付款失敗、換卡、續訂單、一般結帳都不經過這裡：
 * - mark()：woocommerce_before_pay_action 時在母單留旗標（只有 pay_action 會觸發）。
 * - maybe_switch()：TradeHandler 付款成功、token 綁定後呼叫；沒有旗標就什麼都不做。
 *
 * @package J7\Payuni\Domains\Subscription
 */

declare( strict_types=1 );

namespace J7\Payuni\Domains\Subscription;

\defined( 'ABSPATH' ) || exit;

/**
 * order-pay 補付母單的訂閱付款方式切換
 */
final class OrderPaySubscriptionSwitch {

	/**
	 * 母單旗標：這次是 order-pay 以 V3 定期定額付款
	 *
	 * @var string
	 */
	public const META_FLAG = '_payuni_order_pay_switch_subscription';

	/**
	 * V3 定期定額閘道 ID
	 *
	 * @var string
	 */
	private const V3_GATEWAY_ID = 'payuni-credit-subscription-v3';

	/**
	 * order-pay 送出時標記母單
	 *
	 * 由 Bootstrap::save_order_pay_tmp_data()（woocommerce_before_pay_action）呼叫。
	 * 選的不是 V3 定期定額、或訂單不是訂閱母單時，清掉舊旗標（客人上一次選 V3 失敗、這次改別的付款方式）。
	 *
	 * @param \WC_Order $order          正在付款的訂單
	 * @param string    $payment_method 這次送出的付款方式
	 *
	 * @return void
	 */
	public static function mark( \WC_Order $order, string $payment_method ): void {
		if ( self::V3_GATEWAY_ID === $payment_method && self::is_parent_order( $order ) ) {
			$order->update_meta_data( self::META_FLAG, 'yes' );
		} else {
			$order->delete_meta_data( self::META_FLAG );
		}
		$order->save_meta_data();
	}

	/**
	 * 付款成功後，把母單的訂閱付款方式切成 V3 定期定額
	 *
	 * 冪等：旗標處理一次就刪；訂閱已是 V3 且不是手動續訂時不改、不寫備註。
	 *
	 * @param \WC_Order $order    已付款的母單
	 * @param int       $token_id 這次儲存的 V3 Token ID
	 *
	 * @return void
	 */
	public static function maybe_switch( \WC_Order $order, int $token_id ): void {
		if ( 'yes' !== $order->get_meta( self::META_FLAG ) ) {
			return;
		}

		$order->delete_meta_data( self::META_FLAG );
		$order->save_meta_data();

		if ( $token_id <= 0
			|| self::V3_GATEWAY_ID !== $order->get_payment_method()
			|| ! \function_exists( 'wcs_get_subscriptions_for_order' )
			|| ! \class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			return;
		}

		$subscriptions = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent' ] ] );
		foreach ( (array) $subscriptions as $subscription ) {
			if ( $subscription instanceof \WC_Subscription ) {
				self::switch_subscription( $subscription, $order, $token_id );
			}
		}
	}

	/**
	 * 切換單一訂閱
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param \WC_Order        $order        母單
	 * @param int              $token_id     Token ID
	 *
	 * @return void
	 */
	private static function switch_subscription( \WC_Subscription $subscription, \WC_Order $order, int $token_id ): void {
		$was_manual = $subscription->get_requires_manual_renewal();

		if ( self::V3_GATEWAY_ID === $subscription->get_payment_method() && ! $was_manual ) {
			return;
		}

		$old_title = self::describe_payment_method( $subscription );

		\WC_Subscriptions_Change_Payment_Gateway::update_payment_method(
			$subscription,
			self::V3_GATEWAY_ID,
			[
				'post_meta' => [
					PaymentMethodChange::META_TOKEN_ID => [ 'value' => (string) $token_id ],
				],
			]
		);

		// update_payment_method() 會自己吞掉例外，只能看結果判斷
		if ( self::V3_GATEWAY_ID !== $subscription->get_payment_method() ) {
			$message = \sprintf( '母單 #%d 已以 PayUni V3 定期定額付款，但訂閱付款方式更新失敗，仍為「%s」，請手動檢查。', $order->get_id(), $old_title );
			$subscription->add_order_note( \esc_html( $message ) );
			$order->add_order_note( \esc_html( \sprintf( '訂閱 #%d：%s', $subscription->get_id(), $message ) ) );
			\do_action(
				'woomp_payuni_log',
				'error',
				"#{$order->get_id()} order-pay 補付母單後切換訂閱 #{$subscription->get_id()} 付款方式失敗",
				[ 'order_id' => $order->get_id(), 'subscription_id' => $subscription->get_id() ]
			);
			return;
		}

		$gateways = \WC()->payment_gateways() ? \WC()->payment_gateways()->payment_gateways() : [];
		$new_title = isset( $gateways[ self::V3_GATEWAY_ID ] ) ? $gateways[ self::V3_GATEWAY_ID ]->get_title() : self::V3_GATEWAY_ID;
		$subscription->set_payment_method_title( $new_title );
		$subscription->update_meta_data( PaymentMethodChange::META_TOKEN_ID, (string) $token_id );
		$subscription->set_requires_manual_renewal( false );

		$note = \sprintf(
			'顧客於付款頁以 PayUni V3 定期定額補付母單 #%1$d，訂閱付款方式由「%2$s」改為「%3$s」%4$s，之後續扣使用這次綁定的信用卡。',
			$order->get_id(),
			$old_title,
			$new_title,
			$was_manual ? '並取消手動續訂' : ''
		);
		$subscription->add_order_note( \esc_html( $note ) );
		$subscription->save();

		$order->add_order_note( \esc_html( \sprintf( '訂閱 #%d：%s', $subscription->get_id(), $note ) ) );

		\do_action(
			'woomp_payuni_log',
			'info',
			"#{$order->get_id()} order-pay 補付母單，訂閱 #{$subscription->get_id()} 付款方式改為 V3 定期定額",
			[ 'order_id' => $order->get_id(), 'subscription_id' => $subscription->get_id() ]
		);
	}

	/**
	 * 舊付款方式的顯示文字
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 *
	 * @return string
	 */
	private static function describe_payment_method( \WC_Subscription $subscription ): string {
		$title = $subscription->get_payment_method_title() ?: $subscription->get_payment_method();
		if ( '' === (string) $title ) {
			return '手動續訂';
		}

		return $subscription->get_requires_manual_renewal() ? $title . '（手動續訂）' : (string) $title;
	}

	/**
	 * 訂單是否為訂閱母單
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return bool
	 */
	private static function is_parent_order( \WC_Order $order ): bool {
		if ( \function_exists( 'wcs_is_subscription' ) && \wcs_is_subscription( $order ) ) {
			return false;
		}

		return \function_exists( 'wcs_order_contains_subscription' )
			&& \wcs_order_contains_subscription( $order, 'parent' );
	}
}
