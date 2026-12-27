<?php
/**
 * PayNow 發票自動開立時機的設定
 *
 * 以前下拉選單第一項是「等待付款」，沒存過設定的店家只是按儲存，就會變成客人付款前自動開立。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @group invoice
 */
final class PaynowInvoiceIssueAtSettingTest extends WP_UnitTestCase {

	private const OPTION = 'wc_settings_tab_issue_at';

	/** @var int 送往 PayNow 的請求數 */
	private $requests = 0;

	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Settings_Page' ) ) {
			include_once WC_ABSPATH . 'includes/admin/settings/class-wc-settings-page.php';
		}
		if ( ! class_exists( 'WC_Admin_Settings' ) ) {
			include_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
		}
		if ( ! class_exists( 'Woomp_Setting_Invoice' ) ) {
			include WOOMP_PLUGIN_DIR . 'admin/settings/class-woomp-setting-invoice.php';
		}
		require_once PAYNOW_EINVOICE_PLUGIN_DIR . 'includes/settings/class-paynow-einvoice-settings-tab.php';
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		update_option( 'wc_settings_tab_active_paynow_einvoice', 'yes' );
		update_option( 'wc_settings_tab_issue_mode', 'auto' );
		delete_option( self::OPTION );
		add_filter( 'pre_http_request', [ $this, 'block_request' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'block_request' ], 10 );
		parent::tearDown();
	}

	/** 攔截所有對外請求，只計算 PayNow */
	public function block_request( $pre, $args, $url ) {
		if ( false !== strpos( $url, 'paynow.com.tw' ) ) {
			++$this->requests;
		}
		return new WP_Error( 'http_request_failed', 'blocked in test' );
	}

	private function get_fields(): array {
		return ( new Woomp_Setting_Invoice() )->get_settings( 'paynow' );
	}

	/** 畫面上目前選到的選項，沒有 selected 時瀏覽器會選第一項 */
	private function get_shown_value(): string {
		ob_start();
		WC_Admin_Settings::output_fields( [ $this->get_fields()['issue_at'] ] );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR );
		$options = ( new DOMXPath( $dom ) )->query( '//select[@id="' . self::OPTION . '"]/option' );
		foreach ( $options as $option ) {
			if ( $option->hasAttribute( 'selected' ) ) {
				return $option->getAttribute( 'value' );
			}
		}
		return $options->item( 0 )->getAttribute( 'value' );
	}

	/** 打開設定頁直接按儲存：送出畫面上顯示的值 */
	private function save_page(): void {
		WC_Admin_Settings::save_fields( [ $this->get_fields()['issue_at'] ], [ self::OPTION => $this->get_shown_value() ] );
	}

	/** 區塊結帳下單：草稿 → 等待付款 */
	private function place_unpaid_order(): WC_Order {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '100' );
		$product->save();
		$order = wc_create_order( [ 'status' => 'checkout-draft' ] );
		$order->add_product( $product, 1 );
		$order->update_meta_data( '_paynow_ei_issue_type', 'b2c' );
		$order->calculate_totals();
		$this->requests = 0;
		$order->update_status( 'pending' );
		return $order;
	}

	/** @testdox 沒存過設定：顯示「請選擇」，按儲存後仍不會自動開立 */
	public function test_unset_stays_off_after_saving(): void {
		$this->assertSame( '', $this->get_shown_value() );
		$this->save_page();

		$this->assertSame( '', get_option( self::OPTION ) );
		$order = $this->place_unpaid_order();
		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		$this->assertSame( 0, $this->requests );
	}

	/** @testdox 表單沒有送出這個欄位時，也不會存成第一個訂單狀態 */
	public function test_missing_field_is_saved_as_unset(): void {
		WC_Admin_Settings::save_fields( [ $this->get_fields()['issue_at'] ], [ 'other' => '1' ] );
		$this->assertSame( '', get_option( self::OPTION ) );
	}

	/**
	 * @testdox 已存過的設定，顯示、再次儲存的值都不變
	 * @dataProvider saved_values
	 */
	public function test_saved_value_is_kept( string $value ): void {
		update_option( self::OPTION, $value );
		$this->assertSame( $value, $this->get_shown_value() );
		$this->save_page();
		$this->assertSame( $value, get_option( self::OPTION ) );
	}

	public function saved_values(): array {
		return [
			'等待付款' => [ 'pending' ],
			'保留'   => [ 'on-hold' ],
			'處理中'  => [ 'processing' ],
			'已完成'  => [ 'completed' ],
		];
	}

	/** @testdox 已存成等待付款的站，下單時照舊自動開立 */
	public function test_saved_pending_still_issues(): void {
		update_option( self::OPTION, 'pending' );
		$this->place_unpaid_order();
		$this->assertGreaterThan( 0, $this->requests );
	}

	/** @testdox 只有自動開立且選「等待付款」時，頁面一打開就顯示提醒 */
	public function test_pending_notice(): void {
		// WC 輸出說明時會過 wp_kses_post().
		$is_shown = function (): bool {
			$desc = wp_kses_post( $this->get_fields()['issue_at']['desc'] );
			$this->assertStringContainsString( 'id="woomp-paynow-issue-at-pending"', $desc );
			return false === strpos( $desc, 'class="hidden"' );
		};
		$this->assertStringContainsString( '客人付款前就會開發票', $this->get_fields()['issue_at']['desc'] );
		$this->assertFalse( $is_shown() );
		update_option( self::OPTION, 'pending' );
		$this->assertTrue( $is_shown() );
		update_option( 'wc_settings_tab_issue_mode', 'manual' );
		$this->assertFalse( $is_shown() );
		update_option( 'wc_settings_tab_issue_mode', 'auto' );
		update_option( self::OPTION, 'processing' );
		$this->assertFalse( $is_shown() );
	}

	/** @testdox 另一個選項 ID 相同的設定頁，第一項也是空值 */
	public function test_other_settings_tab_has_same_first_option(): void {
		$fields = ( new WC_Settings_Tab_PayNow_EInvoice() )->get_settings( 'einvoice' );
		$this->assertSame( '', array_key_first( $fields['issue_at']['options'] ) );
	}
}
