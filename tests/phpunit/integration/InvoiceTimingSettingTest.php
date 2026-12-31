<?php
/**
 * 綠界、ezPay 發票自動開立與作廢時機的設定
 *
 * 以前下拉選單第一項是「等待付款」「已退款」，沒存過設定的店家只是按儲存，
 * 就會變成客人付款前自動開立、退款時自動作廢。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;

/**
 * @group invoice
 */
final class InvoiceTimingSettingTest extends WP_UnitTestCase {

	/** @var string yes 或 no */
	private $hpos = 'yes';

	/** @var array<string,int> 觸發開立與作廢的次數 */
	private $sent = [
		'issue' => 0,
		'void'  => 0,
	];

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
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		foreach ( [ 'ecpay', 'ezpay' ] as $provider ) {
			update_option( "wc_woomp_enabled_{$provider}_invoice", 'yes' );
			foreach ( [ 'issue_mode', 'issue_at', 'invalid_mode', 'invalid_at' ] as $name ) {
				delete_option( self::option( $provider, $name ) );
			}
		}
		// 綠界 SDK 直接用 cURL，攔不到。不填商店代號，SDK 就會在連線前停止.
		update_option( 'wc_woomp_ecpay_invoice_testmode_enabled', 'no' );
		add_filter( 'pre_option_wc_woomp_ecpay_invoice_merchant_id', [ $this, 'count_ecpay_void' ] );
		add_filter( 'woomp_ecpay_invoice_issue_in_background', [ $this, 'count_ecpay_issue' ] );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		// ezPay 用 Guzzle，也攔不到，改用不會連線的處理器.
		add_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_ezpay_spy' ] );
	}

	public function tearDown(): void {
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_filter( 'pre_option_wc_woomp_ecpay_invoice_merchant_id', [ $this, 'count_ecpay_void' ] );
		remove_filter( 'woomp_ecpay_invoice_issue_in_background', [ $this, 'count_ecpay_issue' ] );
		remove_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_ezpay_spy' ] );
		parent::tearDown();
	}

	public function get_hpos(): string {
		return $this->hpos;
	}

	/** 綠界開立前一定會經過這個 filter；改成排背景工作，就不會連線 */
	public function count_ecpay_issue(): bool {
		++$this->sent['issue'];
		return true;
	}

	/** 綠界作廢時會讀商店代號；空值會讓 SDK 在連線前停止 */
	public function count_ecpay_void(): string {
		++$this->sent['void'];
		return '';
	}

	public function get_ezpay_spy(): EzPayInvoiceHandler {
		return new class( $this->sent ) extends EzPayInvoiceHandler {
			/** @var array<string,int> */
			private $sent;

			public function __construct( array &$sent ) {
				$this->sent = &$sent;
			}

			public function generate_invoice( $order_id ) {
				++$this->sent['issue'];
				return '';
			}

			public function invalid_invoice( $order_id ) {
				++$this->sent['void'];
				return '';
			}
		};
	}

	private static function option( string $provider, string $name ): string {
		return "wc_woomp_{$provider}_invoice_{$name}";
	}

	private static function get_field( string $id ): array {
		$section = false !== strpos( $id, 'ezpay' ) ? 'ezpay' : 'ecpay';
		return current( wp_list_filter( ( new Woomp_Setting_Invoice() )->get_settings( $section ), [ 'id' => $id ] ) );
	}

	/** 畫面上目前選到的選項，沒有 selected 時瀏覽器會選第一項 */
	private static function get_shown_value( string $id ): string {
		ob_start();
		WC_Admin_Settings::output_fields( [ self::get_field( $id ) ] );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR );
		$options = ( new DOMXPath( $dom ) )->query( "//select[@id='{$id}']/option" );
		foreach ( $options as $option ) {
			if ( $option->hasAttribute( 'selected' ) ) {
				return $option->getAttribute( 'value' );
			}
		}
		return $options->item( 0 )->getAttribute( 'value' );
	}

	/** 打開設定頁直接按儲存：送出畫面上顯示的值 */
	private static function save_page( string $provider, array $changes = [] ): void {
		foreach ( [ 'issue_mode', 'issue_at', 'invalid_mode', 'invalid_at' ] as $name ) {
			$id = self::option( $provider, $name );
			WC_Admin_Settings::save_fields( [ self::get_field( $id ) ], [ $id => $changes[ $name ] ?? self::get_shown_value( $id ) ] );
		}
	}

	/** 依目前的設定重新掛載自動開立與作廢 */
	private static function reload( string $provider ): void {
		'ecpay' === $provider ? \WOOMPECPAYINVOICE\ShopOrder\Admin::init() : \WOOMPEZPAYINVOICE\ShopOrder\Admin::init();
	}

	/** 訂單依序經過各狀態，回傳開立時的狀態 */
	private function get_issued_at( string $provider ): array {
		self::reload( $provider );
		$product = new WC_Product_Simple();
		$product->set_regular_price( '100' );
		$product->save();
		$order = wc_create_order( [ 'status' => 'checkout-draft' ] );
		$order->add_product( $product, 1 );
		$order->update_meta_data( '_ecpay_invoice_data', [ '_invoice_type' => 'individual' ] );
		$order->calculate_totals();
		$this->assertSame( 'yes' === $this->hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ), '訂單儲存方式要和測試情境一致' );

		$issued = [];
		foreach ( [ 'pending', 'processing', 'completed' ] as $status ) {
			$this->sent['issue'] = 0;
			$order->update_status( $status );
			if ( $this->sent['issue'] ) {
				$issued[] = $status;
			}
		}
		return $issued;
	}

	/** 已有發票的訂單改成這個狀態時，有沒有作廢 */
	private function is_voided_at( string $provider, string $status ): bool {
		self::reload( $provider );
		$order = wc_create_order( [ 'status' => 'processing' ] );
		$order->update_meta_data( "_{$provider}_invoice_status", '1' );
		$order->update_meta_data( "_{$provider}_invoice_number", 'AB12345678' );
		$order->save();
		$this->assertSame( 'yes' === $this->hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ), '訂單儲存方式要和測試情境一致' );
		$this->sent['void'] = 0;
		$order->update_status( $status );
		return $this->sent['void'] > 0;
	}

	/** 兩家 × HPOS 開關 */
	public function cases(): array {
		return [
			'綠界 HPOS 開'  => [ 'ecpay', 'yes' ],
			'綠界 HPOS 關'  => [ 'ecpay', 'no' ],
			'ezPay HPOS 開' => [ 'ezpay', 'yes' ],
			'ezPay HPOS 關' => [ 'ezpay', 'no' ],
		];
	}

	/**
	 * @testdox 沒存過設定的站，更新後本來就不會自動開立或作廢（和更新前相同）
	 * @dataProvider cases
	 */
	public function test_never_saved_site_does_nothing( string $provider, string $hpos ): void {
		$this->hpos = $hpos;
		$this->assertSame( [], $this->get_issued_at( $provider ) );
		$this->assertFalse( $this->is_voided_at( $provider, 'refunded' ) );
		$this->assertFalse( $this->is_voided_at( $provider, 'failed' ) );
	}

	/**
	 * @testdox 只存過模式、沒存過時機的站（WooCommerce 更新時會寫入模式的預設值），不會自動開立或作廢（和更新前相同）
	 * @dataProvider cases
	 */
	public function test_mode_without_timing_does_nothing( string $provider, string $hpos ): void {
		$this->hpos = $hpos;
		update_option( self::option( $provider, 'issue_mode' ), 'auto' );
		update_option( self::option( $provider, 'invalid_mode' ), 'auto' );
		$this->assertSame( [], $this->get_issued_at( $provider ) );
		$this->assertFalse( $this->is_voided_at( $provider, 'refunded' ) );
	}

	/**
	 * @testdox 沒存過設定：顯示「請選擇」，直接按儲存或改成自動後，沒選時機就不會自動開立或作廢
	 * @dataProvider cases
	 */
	public function test_unset_stays_off_after_saving( string $provider, string $hpos ): void {
		$this->hpos = $hpos;
		$this->assertSame( '', self::get_shown_value( self::option( $provider, 'issue_at' ) ) );
		$this->assertSame( '', self::get_shown_value( self::option( $provider, 'invalid_at' ) ) );

		foreach ( [ [], [ 'issue_mode' => 'auto', 'invalid_mode' => 'auto' ] ] as $changes ) {
			self::save_page( $provider, $changes );
			$this->assertSame( '', get_option( self::option( $provider, 'issue_at' ) ) );
			$this->assertSame( '', get_option( self::option( $provider, 'invalid_at' ) ) );
			$this->assertSame( [], $this->get_issued_at( $provider ) );
			$this->assertFalse( $this->is_voided_at( $provider, 'refunded' ) );
		}
	}

	/**
	 * @testdox 已存過的設定：顯示與再次儲存的值都不變，照舊在同一個時機自動開立與作廢
	 * @dataProvider cases
	 */
	public function test_saved_values_are_kept( string $provider, string $hpos ): void {
		$this->hpos = $hpos;
		$keep       = [
			'issue_mode'   => 'auto',
			'invalid_mode' => 'auto',
		];
		foreach ( [ 'wc-processing' => 'wc-failed', 'wc-pending' => 'wc-refunded' ] as $issue_at => $invalid_at ) {
			$keep['issue_at']   = $issue_at;
			$keep['invalid_at'] = $invalid_at;
			foreach ( $keep as $name => $value ) {
				update_option( self::option( $provider, $name ), $value );
			}
			self::save_page( $provider );
			foreach ( $keep as $name => $value ) {
				$this->assertSame( $value, get_option( self::option( $provider, $name ) ), $name );
			}
			remove_all_actions( 'woocommerce_order_status_processing' );
			remove_all_actions( 'woocommerce_order_status_failed' );
			$this->assertSame( [ substr( $issue_at, 3 ) ], $this->get_issued_at( $provider ) );
			$this->assertTrue( $this->is_voided_at( $provider, substr( $invalid_at, 3 ) ) );
		}
	}

	/**
	 * @testdox 存成手動的站，有存時機也不會自動開立或作廢
	 * @dataProvider cases
	 */
	public function test_manual_mode_does_nothing( string $provider, string $hpos ): void {
		$this->hpos = $hpos;
		update_option( self::option( $provider, 'issue_mode' ), 'manual' );
		update_option( self::option( $provider, 'issue_at' ), 'wc-processing' );
		update_option( self::option( $provider, 'invalid_mode' ), 'manual' );
		update_option( self::option( $provider, 'invalid_at' ), 'wc-refunded' );
		$this->assertSame( [], $this->get_issued_at( $provider ) );
		$this->assertFalse( $this->is_voided_at( $provider, 'refunded' ) );
	}

	/**
	 * @testdox 原本能選的時機都還在，表單沒送出這個欄位時存成空值
	 * @dataProvider providers
	 */
	public function test_options( string $provider ): void {
		$issue   = self::get_field( self::option( $provider, 'issue_at' ) );
		$invalid = self::get_field( self::option( $provider, 'invalid_at' ) );
		$this->assertSame( array_merge( [ '' ], array_keys( wc_get_order_statuses() ) ), array_keys( $issue['options'] ) );
		$this->assertSame( [ '', 'wc-refunded', 'wc-failed' ], array_keys( $invalid['options'] ) );
		// WooCommerce 安裝與更新時會把 default 寫進資料庫，這兩個欄位不可有 default.
		$this->assertArrayNotHasKey( 'default', $issue );
		$this->assertArrayNotHasKey( 'default', $invalid );
		WC_Admin_Settings::save_fields( [ $issue, $invalid ], [ 'other' => '1' ] );
		$this->assertSame( '', get_option( $issue['id'] ) );
		$this->assertSame( '', get_option( $invalid['id'] ) );
	}

	public function providers(): array {
		return [
			'綠界'  => [ 'ecpay' ],
			'ezPay' => [ 'ezpay' ],
		];
	}

	/**
	 * @testdox 選「等待付款」時，頁面一打開就顯示提醒
	 * @dataProvider providers
	 */
	public function test_pending_notice( string $provider ): void {
		$id       = self::option( $provider, 'issue_at' );
		$is_shown = function () use ( $id, $provider ): bool {
			// WC 輸出說明時會過 wp_kses_post().
			$desc = wp_kses_post( self::get_field( $id )['desc'] );
			$this->assertStringContainsString( "id=\"woomp-{$provider}-issue-at-pending\"", $desc );
			$this->assertStringContainsString( '客人付款前就會開發票', $desc );
			return false === strpos( $desc, 'class="hidden"' );
		};
		$this->assertFalse( $is_shown() );
		update_option( $id, 'wc-pending' );
		$this->assertTrue( $is_shown() );
		update_option( $id, 'wc-processing' );
		$this->assertFalse( $is_shown() );
	}
}
