<?php
/**
 * 訂閱發票資訊 metabox 整合測試（issue #176）
 *
 * 啟用立吉富電子發票、未開 HPOS 時，後台訂閱編輯頁會渲染「訂閱發票資訊」metabox。
 * 以前 render_meta_box_content() 在命名空間內呼叫沒有開頭反斜線的
 * Woomp_HPOS_Helper，PHP 解析成 J7\Woomp\Admin\InoviceManagement\Woomp_HPOS_Helper
 * 而拋出 Class not found，整頁 HTTP 500。
 *
 * @package Woomp\Tests\Integration
 */

use J7\Woomp\Admin\InoviceManagement\InoviceManagement;

/**
 * 訂閱發票資訊 metabox 測試類別
 *
 * @covers \J7\Woomp\Admin\InoviceManagement\InoviceManagement
 * @group subscription
 * @group invoice
 */
final class SubscriptionInvoiceMetaboxTest extends WP_UnitTestCase {

	/**
	 * 設定測試環境
	 */
	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'Paynow_Einvoice' ) ) {
			$this->markTestSkipped( 'PayNow 電子發票模組未載入' );
		}
		if ( ! class_exists( 'WC_Subscription' ) || ! function_exists( 'wcs_create_subscription' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未載入' );
		}
		// woocommerce_wp_select() 等只在後台載入
		if ( ! function_exists( 'woocommerce_wp_select' ) ) {
			require_once WC()->plugin_path() . '/includes/admin/wc-meta-box-functions.php';
		}
		update_option( 'wc_settings_tab_active_paynow_einvoice', 'yes' );
	}

	/**
	 * 清理測試環境
	 */
	public function tear_down(): void {
		delete_option( 'wc_settings_tab_active_paynow_einvoice' );
		parent::tear_down();
	}

	/**
	 * 建立含發票資料的訂閱
	 *
	 * @return \WC_Subscription
	 */
	private function create_subscription(): \WC_Subscription {
		$customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$order       = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->save();

		$subscription = wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'customer_id'      => $customer_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'status'           => 'active',
			]
		);
		$subscription->update_meta_data( '_paynow_ei_carrier_type', 'mobile' );
		$subscription->save();

		return $subscription;
	}

	/**
	 * 以 WP_Post 渲染（未開 HPOS 時 WP 傳入的參數）不會拋錯，且讀到訂閱上的發票資料
	 */
	public function test_render_with_post_does_not_fatal(): void {
		$subscription = $this->create_subscription();
		$post         = get_post( $subscription->get_id() );
		$this->assertInstanceOf( \WP_Post::class, $post, '未開 HPOS 時訂閱是 post' );

		ob_start();
		( new InoviceManagement() )->render_meta_box_content( $post );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'woomp_invoice_management_select', $html, '有渲染電子發票廠商選單' );
		$this->assertStringContainsString( 'paynow_ei_carrier_type', $html, '有渲染發票欄位' );
	}

	/**
	 * 以訂閱物件渲染（HPOS 傳入物件時）也不會拋錯
	 */
	public function test_render_with_subscription_object_does_not_fatal(): void {
		$subscription = $this->create_subscription();

		ob_start();
		( new InoviceManagement() )->render_meta_box_content( $subscription );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'woomp_invoice_management_select', $html );
	}
}
