<?php
/**
 * ezPay 載具舊名稱「ezPay 電子發票載具」整合測試
 *
 * 2025-03 設定頁把選項改名為「雲端電子發票載具」，但舊設定、結帳頁預設值與舊訂單仍是舊名稱。
 * 以前商家在設定頁不改內容按儲存，舊名稱就會消失，結帳頁因此少一個（或唯一的）雲端載具；
 * 訂單編輯頁也會因為找不到舊名稱而停在第一項，按開立就用錯的載具。
 *
 * @package Woomp\Tests\Integration
 */

use WOOMPEZPAYINVOICE\APIs\EzPayInvoiceHandler;
use WOOMPEZPAYINVOICE\ShopOrder\Ajax;
use WOOMPEZPAYINVOICE\ShopOrder\Field;
use WOOMPEZPAYINVOICE\Templates\Checkout;

/**
 * @covers Woomp_Invoice_Data
 * @group invoice
 */
final class EzpayCarrierOldNameTest extends WP_UnitTestCase {

	private const OPTION = 'wc_woomp_ezpay_invoice_carrier_type';
	private const OLD    = 'ezPay 電子發票載具';
	private const CLOUD  = '雲端電子發票載具';

	/** @var string yes 或 no */
	private $hpos = 'yes';

	/** @var array<int,array> 假的 ezPay 平台收到的開立參數 */
	private $created = [];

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

		update_option( 'wc_woomp_enabled_ezpay_invoice', 'yes' );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		add_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_handler' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		remove_filter( 'gettext_paynow-einvoice', [ self::class, 'translate' ] );
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'get_hpos' ] );
		remove_filter( 'woomp_ezpay_invoice_handler', [ $this, 'get_handler' ] );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		set_current_screen( 'front' );
		parent::tearDown();
	}

	public function get_hpos(): string {
		return $this->hpos;
	}

	/** 記下開立參數後回覆失敗，不會連線 */
	public function get_handler(): EzPayInvoiceHandler {
		return new EzPayInvoiceHandler(
			new class( $this->created ) {
				/** @var string */
				public $merchantID = 'M1';
				/** @var bool */
				public $isProduction = false;
				/** @var array */
				private $created;

				public function __construct( array &$created ) {
					$this->created = &$created;
				}

				public function create( $data ) {
					$this->created[] = $data;
					return $this;
				}

				public function getResponse() {
					return (object) [
						'Status'  => 'INV10003',
						'Message' => '測試',
					];
				}

				public function getResult() {
					return null;
				}

				public function isOK() {
					return false;
				}

				public function getErrorMessage() {
					return '測試';
				}
			}
		);
	}

	/** 測試環境是英文，用這個模擬繁體中文後台 */
	public static function translate( $text ) {
		return [ 'Mobile Code' => '手機條碼', 'Citizen Digital Certificate' => '自然人憑證' ][ $text ] ?? $text;
	}

	private static function get_field(): array {
		return current( wp_list_filter( ( new Woomp_Setting_Invoice() )->get_settings( 'ezpay' ), [ 'id' => self::OPTION ] ) );
	}

	/** 依畫面順序取得下拉選單的選項，值 => [ 文字, 是否選取 ] */
	private static function read_options( string $html, string $name ): array {
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR );
		$options = [];
		foreach ( ( new DOMXPath( $dom ) )->query( "//select[@name='{$name}']/option" ) as $option ) {
			$options[ $option->getAttribute( 'value' ) ] = [ trim( $option->textContent ), $option->hasAttribute( 'selected' ) ];
		}
		return $options;
	}

	private static function get_settings_page_options(): array {
		ob_start();
		WC_Admin_Settings::output_fields( [ self::get_field() ] );
		return self::read_options( ob_get_clean(), self::OPTION . '[]' );
	}

	/** 打開設定頁直接按儲存：瀏覽器依選項順序送出選取的值，都沒選就不送這個欄位 */
	private static function save_page( ?array $selected = null ): void {
		$selected ??= array_keys( array_filter( self::get_settings_page_options(), static fn( $option ) => $option[1] ) );
		WC_Admin_Settings::save_fields( [ self::get_field() ], $selected ? [ self::OPTION => wp_slash( $selected ) ] : [] );
	}

	private static function get_checkout_options(): array {
		wc_load_cart();
		WC()->cart->set_total( '100' );
		ob_start();
		( new Checkout() )->set_invoice_field();
		return array_keys( self::read_options( ob_get_clean(), 'ezpay-individual-invoice' ) );
	}

	/** 已存的設定 × 後台語言 */
	public function saved_settings(): array {
		$settings = [
			'2025-03 以前的預設值'   => [ '手機條碼', '自然人憑證', self::OLD ],
			'目前的預設值'           => [ '手機條碼', '自然人憑證', self::OLD, self::CLOUD ],
			'只提供舊名稱'           => [ self::OLD ],
			'只提供手機條碼'         => [ '手機條碼' ],
			'在新設定頁存過'         => [ self::CLOUD, '手機條碼', '自然人憑證' ],
		];
		$cases    = [];
		foreach ( $settings as $name => $saved ) {
			$cases[ "{$name}，中文後台" ] = [ $saved, true ];
			$cases[ "{$name}，英文後台" ] = [ $saved, false ];
		}
		return $cases;
	}

	/**
	 * @testdox 設定頁不改內容按儲存，設定值與結帳頁的選項、順序都不變
	 * @dataProvider saved_settings
	 */
	public function test_saving_unchanged_keeps_options( array $saved, bool $is_chinese ) {
		if ( $is_chinese ) {
			add_filter( 'gettext_paynow-einvoice', [ self::class, 'translate' ] );
		}
		update_option( self::OPTION, $saved );
		$this->assertSame( $saved, self::get_checkout_options() );

		self::get_settings_page_options();
		$this->assertSame( $saved, get_option( self::OPTION ), '只是打開設定頁不會改寫設定' );

		self::save_page();
		$this->assertSame( $saved, get_option( self::OPTION ) );
		$this->assertSame( $saved, self::get_checkout_options() );
	}

	/**
	 * @testdox 舊名稱有存才列出並標明；商家取消後就不再出現
	 */
	public function test_old_name_is_labelled_and_removable() {
		add_filter( 'gettext_paynow-einvoice', [ self::class, 'translate' ] );
		delete_option( self::OPTION );
		$this->assertSame( [ self::CLOUD, '手機條碼', '自然人憑證' ], array_keys( self::get_settings_page_options() ), '沒有存過設定時和以前相同' );

		update_option( self::OPTION, [ '手機條碼', self::OLD ] );
		$options = self::get_settings_page_options();
		$this->assertSame( [ 'ezPay 電子發票載具（舊名稱，同雲端電子發票載具）', true ], $options[ self::OLD ] );
		$this->assertSame( [ self::CLOUD, false ], $options[ self::CLOUD ], '新名稱照樣可以選' );

		self::save_page( [ '手機條碼', self::CLOUD ] );
		$this->assertSame( [ '手機條碼', self::CLOUD ], get_option( self::OPTION ) );
		$this->assertArrayNotHasKey( self::OLD, self::get_settings_page_options() );
	}

	private function make_order( string $individual, string $carrier = '' ): int {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_total( '1050' );
		$order->update_meta_data(
			'_ezpay_invoice_data',
			[
				'_ezpay_invoice_type'       => 'individual',
				'_ezpay_invoice_individual' => $individual,
				'_ezpay_invoice_carrier'    => $carrier,
			]
		);
		$order->save();
		$this->assertSame( 'yes' === $this->hpos ? 'shop_order_placehold' : 'shop_order', get_post_type( $order->get_id() ), '訂單儲存方式要和測試情境一致' );
		return $order->get_id();
	}

	/** 訂單編輯頁發票區塊的載具選項 */
	private function get_metabox_options( int $id ): array {
		global $wp_meta_boxes;
		$wp_meta_boxes = [];
		remove_all_actions( 'current_screen' );
		remove_all_actions( 'add_meta_boxes' );
		if ( 'yes' === $this->hpos ) {
			$screen = 'woocommerce_page_wc-orders';
			$_GET   = [ 'page' => 'wc-orders', 'action' => 'edit', 'id' => (string) $id ];
		} else {
			$screen = 'shop_order';
			$_GET   = [ 'post' => (string) $id, 'action' => 'edit' ];
		}
		set_current_screen( $screen );
		( new Field() )->set_metabox();
		$object = 'yes' === $this->hpos ? wc_get_order( $id ) : get_post( $id );
		do_action( 'add_meta_boxes', $screen, $object );
		do_action( "add_meta_boxes_{$screen}", $object );
		$box = $wp_meta_boxes[ $screen ]['side']['default']['ezpay_invoice'];
		ob_start();
		call_user_func( $box['callback'], $object, $box );
		return self::read_options( ob_get_clean(), '_ezpay_invoice_individual' );
	}

	/** 在編輯頁直接按「開立發票」，回傳送給 ezPay 的參數 */
	private function issue_from_edit_page( int $id, string $carrier = '' ): array {
		$options = $this->get_metabox_options( $id );
		$chosen  = array_keys( array_filter( $options, static fn( $option ) => $option[1] ) );
		$_POST   = wp_slash(
			[
				'nonce'                     => wp_create_nonce( 'invoice_handler' ),
				'orderId'                   => (string) $id,
				'_ezpay_invoice_type'       => 'individual',
				'_ezpay_invoice_individual' => $chosen[0] ?? array_key_first( $options ), // 都沒選取時瀏覽器會停在第一項
				'_ezpay_invoice_carrier'    => $carrier,
			]
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new WPDieException( 'die' );
				};
			}
		);
		ob_start();
		try {
			( new Ajax() )->generate_invoice();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		ob_get_clean();
		$this->assertCount( 1, $this->created );
		return $this->created[0];
	}

	/** HPOS × 設定裡還有沒有舊名稱 */
	public function old_orders(): array {
		$cases = [];
		foreach ( [ 'HPOS' => 'yes', '傳統訂單表' => 'no' ] as $storage => $hpos ) {
			$cases[ "{$storage}，設定只剩手機條碼、自然人憑證" ] = [ $hpos, [ '手機條碼', '自然人憑證' ] ];
			$cases[ "{$storage}，設定已改成新名稱" ]             = [ $hpos, [ self::CLOUD, '手機條碼', '自然人憑證' ] ];
			$cases[ "{$storage}，設定仍有舊名稱" ]               = [ $hpos, [ '手機條碼', '自然人憑證', self::OLD ] ];
			$cases[ "{$storage}，沒有存過設定" ]                 = [ $hpos, null ];
		}
		return $cases;
	}

	/**
	 * @testdox 舊名稱的訂單在編輯頁顯示原本的載具，按開立用雲端載具（Email）開立，訂單資料不變
	 * @dataProvider old_orders
	 */
	public function test_old_order_is_issued_with_same_carrier( string $hpos, ?array $setting ) {
		$this->hpos = $hpos;
		$id         = $this->make_order( self::OLD );
		null === $setting ? delete_option( self::OPTION ) : update_option( self::OPTION, $setting );

		$selected = array_keys( array_filter( $this->get_metabox_options( $id ), static fn( $option ) => $option[1] ) );
		$this->assertSame( [ self::OLD ], $selected );

		$sent = $this->issue_from_edit_page( $id );
		$this->assertSame( 2, $sent['CarrierType'] );
		$this->assertSame( rawurlencode( 'buyer@example.com' ), $sent['CarrierNum'] );
		$this->assertSame( 'N', $sent['PrintFlag'] );
		$this->assertSame( self::OLD, wc_get_order( $id )->get_meta( '_ezpay_invoice_data' )['_ezpay_invoice_individual'] );
	}

	/**
	 * @testdox 客人選的載具後來被商家停用，編輯頁仍顯示並照原本的載具開立
	 */
	public function test_disabled_carrier_is_kept() {
		$id = $this->make_order( '自然人憑證', 'AB12345678901234' );
		update_option( self::OPTION, [ '手機條碼' ] );
		$this->assertSame( [ '自然人憑證（已停用）', true ], $this->get_metabox_options( $id )['自然人憑證'] );
		$sent = $this->issue_from_edit_page( $id, 'AB12345678901234' );
		$this->assertSame( 1, $sent['CarrierType'] );
		$this->assertSame( 'AB12345678901234', $sent['CarrierNum'] );
	}

	/** 英文載具名稱 × 設定 => 中文名稱、畫面文字、號碼、CarrierType */
	public function english_names(): array {
		return [
			'手機條碼，仍在設定裡'     => [ 'Mobile Code', [ '自然人憑證', '手機條碼', self::CLOUD ], '手機條碼', '手機條碼', '/ABC1234', 0 ],
			'手機條碼，已停用'         => [ 'Mobile Code', [ '自然人憑證' ], '手機條碼', '手機條碼（已停用）', '/ABC1234', 0 ],
			'自然人憑證，仍在設定裡'   => [ 'Citizen Digital Certificate', [ '手機條碼', '自然人憑證' ], '自然人憑證', '自然人憑證', 'AB12345678901234', 1 ],
			'自然人憑證，已停用'       => [ 'Citizen Digital Certificate', [ '手機條碼' ], '自然人憑證', '自然人憑證（已停用）', 'AB12345678901234', 1 ],
		];
	}

	/**
	 * @testdox 載具名稱是英文的訂單，從編輯頁開立用對應的載具，不會變紙本
	 * @dataProvider english_names
	 */
	public function test_english_name_is_issued_with_matching_carrier( string $english, array $setting, string $name, string $label, string $number, int $type ) {
		$id = $this->make_order( $english, $number );
		update_option( self::OPTION, $setting );
		$options = $this->get_metabox_options( $id );
		$this->assertSame( [ $name => [ $label, true ] ], array_filter( $options, static fn( $option ) => $option[1] ) );
		$this->assertArrayNotHasKey( $english, $options );
		$sent = $this->issue_from_edit_page( $id, $number );
		$this->assertSame( [ $type, $number, 'N' ], [ $sent['CarrierType'], $sent['CarrierNum'], $sent['PrintFlag'] ] );
	}

	/**
	 * @testdox 設定裡仍是英文名稱時、以及不認得的名稱，編輯頁的選項和以前相同
	 */
	public function test_unknown_names_unchanged() {
		update_option( self::OPTION, [ 'Mobile Code', self::CLOUD ] );
		$this->assertSame( [ 'Mobile Code' => [ 'Mobile Code', true ], self::CLOUD => [ self::CLOUD, false ] ], $this->get_metabox_options( $this->make_order( 'Mobile Code' ) ) );
		update_option( self::OPTION, [ '手機条码', self::CLOUD ] );
		$this->assertSame( [ '手機条码' => [ '手機条码', false ], self::CLOUD => [ self::CLOUD, false ] ], $this->get_metabox_options( $this->make_order( 'モバイルコード' ) ) );
	}

	/**
	 * @testdox 設定只剩舊名稱時，新名稱的訂單不標成已停用；兩個名稱都沒有才標
	 */
	public function test_new_name_is_not_disabled_while_old_name_is_enabled() {
		$id = $this->make_order( self::CLOUD );
		update_option( self::OPTION, [ '手機條碼' ] );
		$this->assertSame( [ self::CLOUD . '（已停用）', true ], $this->get_metabox_options( $id )[ self::CLOUD ] );
		update_option( self::OPTION, [ '手機條碼', self::OLD ] );
		$this->assertSame( [ self::CLOUD, true ], $this->get_metabox_options( $id )[ self::CLOUD ] );
		$this->assertSame( 2, $this->issue_from_edit_page( $id )['CarrierType'] );
	}

	/**
	 * @testdox 訂單沒有載具資料，或載具還在設定裡時，編輯頁的選項和以前相同
	 */
	public function test_metabox_options_unchanged_for_other_orders() {
		update_option( self::OPTION, [ '手機條碼', self::CLOUD ] );
		$expected = [ '手機條碼' => [ '手機條碼', false ], self::CLOUD => [ self::CLOUD, false ] ];
		$this->assertSame( $expected, $this->get_metabox_options( $this->make_order( '' ) ) );
		$expected[ self::CLOUD ][1] = true;
		$this->assertSame( $expected, $this->get_metabox_options( $this->make_order( self::CLOUD ) ) );
	}
}
