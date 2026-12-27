<?php
/**
 * 電子發票後台操作的權限檢查
 *
 * @package Woomp
 */

defined( 'ABSPATH' ) || exit;

/**
 * 發票 nonce 在每個後台頁面都拿得到，能進後台的投稿者、作者也有，所以不能只靠 nonce。
 *
 * AJAX 檢查掛在各發票模組的 callback 之前（priority 1），新增發票 AJAX 時要加進 AJAX_ACTIONS。
 * 自動開立、排程、金流回呼不經過這裡，沒有登入者時照常執行。
 */
final class Woomp_Invoice_Permission {

	/**
	 * 需要檢查的 AJAX action => 訂單 ID 的參數名稱
	 */
	private const AJAX_ACTIONS = [
		'gen_invoice'            => 'orderId',
		'invalid_invoice'        => 'orderId',
		'update_invoice'         => 'orderId',
		'gen_invoice_ezpay'      => 'orderId',
		'invalid_invoice_ezpay'  => 'orderId',
		'update_invoice_ezpay'   => 'orderId',
		'paynow_issue_einvoice'  => 'order_id',
		'paynow_cancel_einvoice' => 'order_id',
	];

	/**
	 * 註冊 hook
	 *
	 * @return void
	 */
	public static function init(): void {
		foreach ( array_keys( self::AJAX_ACTIONS ) as $action ) {
			add_action( 'wp_ajax_' . $action, [ __CLASS__, 'check_ajax' ], 1 );
		}
	}

	/**
	 * 目前登入者能不能編輯這張訂單（或訂閱）
	 *
	 * HPOS 訂單在 posts 只有佔位文章（shop_order_placehold），它套用的是一般文章的權限：
	 * 直接檢查 edit_shop_order 會放行「編輯」角色，卻擋掉只有訂單權限的自訂角色，所以改查訂單權限本身。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return bool
	 */
	public static function can_edit_order( int $order_id ): bool {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( $order_id > 0 && in_array( get_post_type( $order_id ), [ 'shop_order', 'shop_subscription' ], true ) ) {
			return current_user_can( 'edit_shop_order', $order_id );
		}
		return current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_others_shop_orders' );
	}

	/**
	 * 發票 AJAX 執行前檢查權限，不符合就直接回錯誤
	 *
	 * @return void
	 */
	public static function check_ajax(): void {
		$action    = substr( (string) current_action(), strlen( 'wp_ajax_' ) );
		$is_paynow = 0 === strpos( $action, 'paynow_' );
		$param     = self::AJAX_ACTIONS[ $action ];

		// 來源要和各模組讀取訂單 ID 的地方一致：PayNow 讀 $_GET，其他讀 $_POST。nonce 由各模組檢查。
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$order_id = (int) ( $is_paynow ? ( $_GET[ $param ] ?? 0 ) : ( $_POST[ $param ] ?? 0 ) );
		if ( self::can_edit_order( $order_id ) ) {
			return;
		}

		// 各模組前端讀取錯誤訊息的格式不同。
		$message = __( '你沒有編輯這張訂單的權限，無法處理發票。', 'woomp' );
		wp_send_json_error( $is_paynow ? [ 'message' => $message ] : $message );
	}
}

Woomp_Invoice_Permission::init();
