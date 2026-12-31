<?php
/**
 * 新版一頁式結帳（issue #194）
 *
 * - 只有結帳流程設定選 onepage_v2 才換版型；其他模式、order-pay 頁不受影響。
 * - 訂單摘要調整數量：nonce、只能改自己購物車的項目、鎖定項目、最大數量、移除。
 * - 先選運送方式：門市自取／超商時收件地址改不必填（伺服器端）；宅配照原本設定。
 * - 先選運送方式拆開帳單表單時，其他外掛掛在 woocommerce_checkout_billing 的 callback 照跑。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 新版一頁式結帳測試類別
 *
 * @covers public/class-woomp-checkout-v2.php
 * @group checkout
 */
class CheckoutV2Test extends WP_UnitTestCase {

	/**
	 * 測試商品
	 *
	 * @var WC_Product_Simple
	 */
	private $product;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'WooMP_Checkout_V2' ) || ! function_exists( 'WC' ) ) {
			$this->markTestSkipped( 'WooMP_Checkout_V2 或 WooCommerce 未載入' );
		}

		WC()->frontend_includes();
		if ( null === WC()->session ) {
			WC()->session = new WC_Session_Handler();
			WC()->session->init();
		}
		if ( null === WC()->customer ) {
			WC()->customer = new WC_Customer( 0, true );
		}
		if ( null === WC()->cart ) {
			WC()->cart = new WC_Cart();
		}
		WC()->cart->empty_cart();

		$this->product = new WC_Product_Simple();
		$this->product->set_name( 'V2 Test' );
		$this->product->set_regular_price( '100' );
		$this->product->save();

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'die_handler' ] );
	}

	/**
	 * 清除測試環境
	 */
	public function tearDown(): void {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'die_handler' ] );
		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', null );
		delete_option( 'wc_woomp_setting_mode' );
		delete_option( WooMP_Checkout_V2::SHIP_FIRST_OPTION );
		$_POST    = [];
		$_REQUEST = [];
		parent::tearDown();
	}

	/**
	 * wp_send_json() 在 AJAX 情境會 wp_die()，改成丟例外讓測試接住
	 *
	 * @return callable
	 */
	public function die_handler() {
		return static function () {
			throw new WPAjaxDieStopException( 'die' );
		};
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * 呼叫數量 AJAX，回傳解出的 JSON
	 *
	 * @param array $post $_POST.
	 * @return array
	 */
	private function call_qty( array $post ): array {
		$_POST    = $post;
		$_REQUEST = $post;
		ob_start();
		try {
			WooMP_Checkout_V2::ajax_set_cart_item_qty();
		} catch ( WPAjaxDieStopException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// 預期：wp_send_json() 結束請求.
		}
		$output = (string) ob_get_clean();
		return (array) json_decode( $output, true );
	}

	/**
	 * 放商品進購物車
	 *
	 * @param int $qty 數量.
	 * @return string cart item key
	 */
	private function add_to_cart( int $qty = 1 ): string {
		return (string) WC()->cart->add_to_cart( $this->product->get_id(), $qty );
	}

	// ------------------------------------------------------------------
	// 模式與版型
	// ------------------------------------------------------------------

	/**
	 * @testdox 沒有設定（既有站升級）時，新版一頁式不啟用
	 */
	public function test_disabled_by_default(): void {
		delete_option( 'wc_woomp_setting_mode' );
		$this->assertFalse( WooMP_Checkout_V2::is_enabled() );
		$this->assertFalse( WooMP_Checkout_V2::is_ship_first() );
	}

	/**
	 * @testdox 其他結帳模式都不啟用新版
	 */
	public function test_other_modes_do_not_enable_v2(): void {
		foreach ( [ 'default', 'onepage', 'twopage' ] as $mode ) {
			update_option( 'wc_woomp_setting_mode', $mode );
			update_option( WooMP_Checkout_V2::SHIP_FIRST_OPTION, 'yes' );
			$this->assertFalse( WooMP_Checkout_V2::is_enabled(), $mode );
			$this->assertFalse( WooMP_Checkout_V2::is_ship_first(), $mode . '：子選項只在新版模式下有效' );
		}
	}

	/**
	 * @testdox 新版模式換掉結帳表單、付款區、訂單摘要三個版型，其他版型不動
	 */
	public function test_locate_template_maps_three_templates(): void {
		update_option( 'wc_woomp_setting_mode', 'onepage_v2' );

		foreach ( [ 'form-checkout', 'payment', 'review-order' ] as $name ) {
			$located = WooMP_Checkout_V2::locate_template( '/theme/' . $name . '.php', 'checkout/' . $name . '.php' );
			$this->assertStringEndsWith( 'woocommerce/checkout-v2/' . $name . '.php', $located );
			$this->assertFileExists( $located );
		}

		$this->assertSame( '/theme/terms.php', WooMP_Checkout_V2::locate_template( '/theme/terms.php', 'checkout/terms.php' ) );
		$this->assertSame( '/theme/payment-method.php', WooMP_Checkout_V2::locate_template( '/theme/payment-method.php', 'checkout/payment-method.php' ) );
	}

	/**
	 * @testdox Woomp 判斷離島規則的結帳模式包含新版一頁式
	 */
	public function test_is_woomp_checkout_mode_includes_v2(): void {
		update_option( 'wc_woomp_setting_mode', 'onepage_v2' );
		$this->assertTrue( WooMP_Checkout::is_woomp_checkout_mode() );
	}

	// ------------------------------------------------------------------
	// 數量 AJAX
	// ------------------------------------------------------------------

	/**
	 * @testdox 數量 AJAX 沒帶正確 nonce 一律拒絕，不改購物車
	 */
	public function test_qty_rejects_invalid_nonce(): void {
		$key = $this->add_to_cart( 1 );

		$res = $this->call_qty(
			[
				'security' => 'bad',
				'key'      => $key,
				'qty'      => '5',
			]
		);

		$this->assertFalse( $res['success'] ?? true );
		$this->assertSame( 1, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 數量 AJAX 可以改數量
	 */
	public function test_qty_updates_quantity(): void {
		$key = $this->add_to_cart( 1 );

		$res = $this->call_qty(
			[
				'security' => wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION ),
				'key'      => $key,
				'qty'      => '3',
			]
		);

		$this->assertTrue( $res['success'] ?? false );
		$this->assertFalse( $res['data']['empty'] );
		$this->assertSame( 3, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 數量 0 為移除；購物車空了回傳 empty
	 */
	public function test_qty_zero_removes_item(): void {
		$key = $this->add_to_cart( 2 );

		$res = $this->call_qty(
			[
				'security' => wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION ),
				'key'      => $key,
				'qty'      => '0',
			]
		);

		$this->assertTrue( $res['success'] ?? false );
		$this->assertTrue( $res['data']['empty'] );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	/**
	 * @testdox 不在購物車裡的 key、負數、非數字都拒絕
	 */
	public function test_qty_rejects_unknown_key_and_invalid_qty(): void {
		$key   = $this->add_to_cart( 1 );
		$nonce = wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION );

		foreach (
			[
				[ 'not-in-cart', '2' ],
				[ $key, '-1' ],
				[ $key, 'abc' ],
			] as $case
		) {
			$res = $this->call_qty(
				[
					'security' => $nonce,
					'key'      => $case[0],
					'qty'      => $case[1],
				]
			);
			$this->assertFalse( $res['success'] ?? true, wp_json_encode( $case ) );
		}
		$this->assertSame( 1, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 單獨販售的商品不能改數量
	 */
	public function test_qty_locked_for_sold_individually(): void {
		$this->product->set_sold_individually( true );
		$this->product->save();
		$key = $this->add_to_cart( 1 );

		$this->call_qty(
			[
				'security' => wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION ),
				'key'      => $key,
				'qty'      => '4',
			]
		);

		$this->assertSame( 1, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 數量不超過商品最大購買量（庫存）
	 */
	public function test_qty_capped_at_max_purchase_quantity(): void {
		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 2 );
		$this->product->save();
		$key = $this->add_to_cart( 1 );

		$this->call_qty(
			[
				'security' => wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION ),
				'key'      => $key,
				'qty'      => '9',
			]
		);

		$this->assertSame( 2, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 其他外掛可透過 woocommerce_update_cart_validation 擋下
	 */
	public function test_qty_respects_update_cart_validation(): void {
		$key = $this->add_to_cart( 1 );
		$cb  = static function () {
			wc_add_notice( '最多買一件', 'error' );
			return false;
		};
		add_filter( 'woocommerce_update_cart_validation', $cb );

		$res = $this->call_qty(
			[
				'security' => wp_create_nonce( WooMP_Checkout_V2::QTY_ACTION ),
				'key'      => $key,
				'qty'      => '2',
			]
		);

		remove_filter( 'woocommerce_update_cart_validation', $cb );
		$this->assertFalse( $res['success'] ?? true );
		$this->assertSame( '最多買一件', $res['data']['message'] );
		$this->assertSame( 1, WC()->cart->get_cart_item( $key )['quantity'] );
	}

	/**
	 * @testdox 訂閱續訂／升降級的購物車項目不能改數量
	 */
	public function test_subscription_renewal_items_are_locked(): void {
		$this->assertTrue( WooMP_Checkout_V2::is_item_qty_locked( [ 'subscription_renewal' => [ 'subscription_id' => 1 ] ] ) );
		$this->assertTrue( WooMP_Checkout_V2::is_item_qty_locked( [ 'subscription_switch' => [] ] ) );
		$this->assertTrue( WooMP_Checkout_V2::is_item_qty_locked( [ 'subscription_resubscribe' => [] ] ) );
		$this->assertFalse( WooMP_Checkout_V2::is_item_qty_locked( [ 'data' => $this->product ] ) );
	}

	// ------------------------------------------------------------------
	// 先選運送方式
	// ------------------------------------------------------------------

	/**
	 * @testdox 運送方式分類：超商、門市自取、宅配
	 */
	public function test_shipping_kind(): void {
		$this->assertSame( 'cvs', WooMP_Checkout_V2::get_shipping_kind( 'ry_ecpay_shipping_cvs_711:3' ) );
		$this->assertSame( 'cvs', WooMP_Checkout_V2::get_shipping_kind( 'paynow_shipping_c2c_family:2' ) );
		$this->assertSame( 'pickup', WooMP_Checkout_V2::get_shipping_kind( 'local_pickup:5' ) );
		$this->assertSame( 'pickup', WooMP_Checkout_V2::get_shipping_kind( 'pickup_location:0' ) );
		$this->assertSame( 'home', WooMP_Checkout_V2::get_shipping_kind( 'flat_rate:1' ) );
		$this->assertSame( 'home', WooMP_Checkout_V2::get_shipping_kind( 'ry_ecpay_shipping_home_tcat:4' ) );
	}

	/**
	 * 運送方式標籤：在背景更新時套用新格式
	 *
	 * @param string           $label 原本的標籤.
	 * @param WC_Shipping_Rate $rate  運送方式.
	 * @return string
	 */
	private function label_on_update_order_review( string $label, WC_Shipping_Rate $rate ): string {
		$_GET['wc-ajax'] = 'update_order_review';
		try {
			return WooMP_Checkout_V2::shipping_method_label( $label, $rate );
		} finally {
			unset( $_GET['wc-ajax'] );
		}
	}

	/**
	 * @testdox 運送方式標籤：拿掉冒號、金額包一層；免運顯示「免費」並保留其他外掛附加的說明；開頭不是名稱時不動
	 */
	public function test_shipping_method_label(): void {
		$paid = new WC_Shipping_Rate( 'flat_rate:1', '宅配', 100, [], 'flat_rate', 1 );
		$this->assertSame( '宅配 <span class="woomp-ship-price"><b>NT$100</b></span>', $this->label_on_update_order_review( '宅配: <b>NT$100</b>', $paid ) );

		$free = new WC_Shipping_Rate( 'local_pickup:2', '門市自取', 0, [], 'local_pickup', 2 );
		$this->assertSame( '門市自取 <span class="woomp-ship-price">免費</span>', $this->label_on_update_order_review( '門市自取', $free ) );
		$this->assertSame( '門市自取 <small>週一公休</small> <span class="woomp-ship-price">免費</span>', $this->label_on_update_order_review( '門市自取 <small>週一公休</small>', $free ) );

		// 其他外掛先改過標籤（開頭不是名稱）：原樣回傳，避免名稱重複.
		$this->assertSame( '<i>icon</i> 宅配: NT$100', $this->label_on_update_order_review( '<i>icon</i> 宅配: NT$100', $paid ) );

		// 不是結帳頁也不是背景更新：不改.
		$this->assertSame( '宅配: NT$100', WooMP_Checkout_V2::shipping_method_label( '宅配: NT$100', $paid ) );
	}

	/**
	 * 結帳欄位（含必填地址）
	 *
	 * @return array
	 */
	private function sample_fields(): array {
		return [
			'billing'  => [
				'billing_first_name' => [ 'required' => true ],
				'billing_email'      => [ 'required' => true ],
				'billing_address_1'  => [ 'required' => true ],
				'billing_city'       => [ 'required' => true ],
				'billing_state'      => [ 'required' => true ],
				'billing_postcode'   => [ 'required' => true ],
			],
			'shipping' => [
				'shipping_first_name' => [ 'required' => true ],
				'shipping_address_1'  => [ 'required' => true ],
			],
		];
	}

	/**
	 * @testdox 送出時選門市自取：地址（帳單與運送）改不必填，聯絡資料仍必填
	 */
	public function test_pickup_relaxes_address_fields(): void {
		$this->add_to_cart();
		$_POST['shipping_method'] = [ 'local_pickup:2' ];

		$fields = WooMP_Checkout_V2::relax_address_fields( $this->sample_fields() );

		$this->assertFalse( $fields['billing']['billing_address_1']['required'] );
		$this->assertFalse( $fields['billing']['billing_postcode']['required'] );
		$this->assertFalse( $fields['shipping']['shipping_address_1']['required'] );
		$this->assertTrue( $fields['billing']['billing_first_name']['required'] );
		$this->assertTrue( $fields['billing']['billing_email']['required'] );
	}

	/**
	 * @testdox 送出時選超商：帳單地址不必填，運送欄位（取件人、門市）交給 RY 管理不動
	 */
	public function test_cvs_relaxes_billing_address_only(): void {
		$this->add_to_cart();
		$_POST['shipping_method'] = [ 'ry_ecpay_shipping_cvs_711:3' ];

		$fields = WooMP_Checkout_V2::relax_address_fields( $this->sample_fields() );

		$this->assertFalse( $fields['billing']['billing_address_1']['required'] );
		$this->assertTrue( $fields['shipping']['shipping_first_name']['required'] );
	}

	/**
	 * @testdox 送出時選宅配：地址照原本設定必填
	 */
	public function test_home_delivery_keeps_address_required(): void {
		$this->add_to_cart();
		$_POST['shipping_method'] = [ 'flat_rate:1' ];

		$fields = WooMP_Checkout_V2::relax_address_fields( $this->sample_fields() );

		$this->assertTrue( $fields['billing']['billing_address_1']['required'] );
		$this->assertTrue( $fields['shipping']['shipping_address_1']['required'] );
	}

	/**
	 * @testdox 沒送 shipping_method 時改看 session 裡選的運送方式
	 */
	public function test_falls_back_to_session_shipping_method(): void {
		$this->add_to_cart();
		WC()->session->set( 'chosen_shipping_methods', [ 'local_pickup:2' ] );

		$fields = WooMP_Checkout_V2::relax_address_fields( $this->sample_fields() );

		$this->assertFalse( $fields['billing']['billing_address_1']['required'] );
	}

	/**
	 * @testdox 帳單欄位拆成聯絡資訊與收件地址，順序與內容不遺漏
	 */
	public function test_split_billing_fields(): void {
		$billing = [
			'billing_first_name' => [],
			'billing_country'    => [],
			'billing_address_1'  => [],
			'billing_phone'      => [],
			'billing_postcode'   => [],
			'billing_island'     => [],
		];

		list( $contact, $address ) = WooMP_Checkout_V2::split_billing_fields( $billing );

		$this->assertSame( [ 'billing_first_name', 'billing_country', 'billing_phone', 'billing_island' ], array_keys( $contact ), '離島勾選框不跟著收件地址隱藏（issue #214）' );
		$this->assertSame( [ 'billing_address_1', 'billing_postcode' ], array_keys( $address ) );
	}

	/**
	 * @testdox 已套用 issue #214 暫時處理（把 billing_island 拿掉的 filter）的網站，升級後結果相同；filter 仍可自訂
	 */
	public function test_address_keys_filter_still_works(): void {
		$default    = WooMP_Checkout_V2::get_address_keys();
		$workaround = static function ( $keys ) {
			return array_values( array_diff( $keys, [ 'billing_island' ] ) );
		};
		add_filter( 'woomp_checkout_v2_address_keys', $workaround );
		$this->assertSame( $default, WooMP_Checkout_V2::get_address_keys() );
		remove_filter( 'woomp_checkout_v2_address_keys', $workaround );

		$custom = static function ( $keys ) {
			$keys[] = 'billing_company';
			return $keys;
		};
		add_filter( 'woomp_checkout_v2_address_keys', $custom );
		list( $contact, $address ) = WooMP_Checkout_V2::split_billing_fields( [ 'billing_phone' => [], 'billing_company' => [] ] );
		remove_filter( 'woomp_checkout_v2_address_keys', $custom );
		$this->assertSame( [ 'billing_phone' ], array_keys( $contact ) );
		$this->assertSame( [ 'billing_company' ], array_keys( $address ) );
	}

	/**
	 * @testdox 拆開輸出帳單表單時，WooCommerce 自己的表單不重複輸出，其他外掛的 callback 照跑
	 */
	public function test_do_action_without_core_form_keeps_third_party_callbacks(): void {
		$called = 0;
		$cb     = static function () use ( &$called ) {
			++$called;
		};
		add_action( 'woocommerce_checkout_billing', $cb, 20 );

		ob_start();
		WooMP_Checkout_V2::do_action_without_core_form( 'woocommerce_checkout_billing', 'checkout_form_billing' );
		$output = (string) ob_get_clean();

		remove_action( 'woocommerce_checkout_billing', $cb, 20 );
		$this->assertSame( 1, $called );
		$this->assertStringNotContainsString( 'woocommerce-billing-fields', $output );
		$this->assertNotFalse(
			has_action( 'woocommerce_checkout_billing', [ WC()->checkout(), 'checkout_form_billing' ] ),
			'WooCommerce 的 callback 要放回去'
		);
	}
	// ------------------------------------------------------------------
	// 版型：第三方 hook 相容（issue #194 相容表）
	// ------------------------------------------------------------------

	/**
	 * 用新版版型輸出結帳頁，記錄觸發過的 hook
	 *
	 * @param bool $ship_first 是否先選運送方式.
	 * @return array{0: string, 1: array<string, int>} [ HTML, hook => 次數 ]
	 */
	private function render_checkout( bool $ship_first ): array {
		update_option( 'wc_woomp_setting_mode', 'onepage_v2' );
		update_option( WooMP_Checkout_V2::SHIP_FIRST_OPTION, $ship_first ? 'yes' : 'no' );
		remove_filter( 'wp_doing_ajax', '__return_true' ); // payment.php 在非 AJAX 才觸發 before/after_payment.
		$this->add_to_cart();
		WC()->cart->calculate_totals();

		// 運費計算機的版型會讀 global $post，模擬在結帳頁上.
		$page_id = self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] );
		update_option( 'woocommerce_checkout_page_id', $page_id );
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// WC_Checkout 只在第一次建立實例時掛 hook；若實例是在前一個測試建立的，那次掛的 hook 已被測試框架還原掉，這裡補回。
		foreach ( [ 'woocommerce_checkout_billing' => 'checkout_form_billing', 'woocommerce_checkout_shipping' => 'checkout_form_shipping' ] as $hook => $method ) {
			if ( false === has_action( $hook, [ WC()->checkout(), $method ] ) ) {
				add_action( $hook, [ WC()->checkout(), $method ] );
			}
		}

		$fired  = [];
		$record = static function () use ( &$fired ) {
			$hook           = current_filter();
			$fired[ $hook ] = ( $fired[ $hook ] ?? 0 ) + 1;
		};
		$hooks  = [
			'woocommerce_before_checkout_form',
			'woocommerce_checkout_before_customer_details',
			'woocommerce_checkout_billing',
			'woocommerce_checkout_shipping',
			'woocommerce_before_checkout_billing_form',
			'woocommerce_before_checkout_shipping_form',
			'woocommerce_after_checkout_shipping_form',
			'woocommerce_review_order_before_shipping',
			'woocommerce_review_order_after_shipping',
			'woocommerce_after_checkout_billing_form',
			'woocommerce_before_order_notes',
			'woocommerce_after_order_notes',
			'woocommerce_checkout_after_customer_details',
			'woocommerce_checkout_before_order_review_heading',
			'woocommerce_checkout_before_order_review',
			'woocommerce_checkout_order_review',
			'woocommerce_checkout_after_order_review',
			'woocommerce_review_order_before_cart_contents',
			'woocommerce_review_order_after_cart_contents',
			'woocommerce_review_order_before_order_total',
			'woocommerce_review_order_after_order_total',
			'woocommerce_review_order_before_payment',
			'woocommerce_review_order_after_payment',
			'woocommerce_review_order_before_submit',
			'woocommerce_review_order_after_submit',
			'woocommerce_checkout_after_terms_and_conditions',
			'woocommerce_after_checkout_form',
		];
		foreach ( $hooks as $hook ) {
			add_action( $hook, $record, 1 );
		}
		$button = static function ( $html ) {
			return $html . '<span id="order-button-html-filtered"></span>';
		};
		add_filter( 'woocommerce_order_button_html', $button );
		add_filter( 'wc_get_template', [ 'WooMP_Checkout_V2', 'locate_template' ], 100, 2 );

		ob_start();
		wc_get_template( 'checkout/form-checkout.php', [ 'checkout' => WC()->checkout() ] );
		$html = (string) ob_get_clean();

		remove_filter( 'wc_get_template', [ 'WooMP_Checkout_V2', 'locate_template' ], 100 );
		remove_filter( 'woocommerce_order_button_html', $button );
		foreach ( $hooks as $hook ) {
			remove_action( $hook, $record, 1 );
		}
		add_filter( 'wp_doing_ajax', '__return_true' );

		return [ $html, $fired ];
	}

	/**
	 * 兩種版面都要觸發的 hook
	 *
	 * @return string[]
	 */
	private function required_hooks(): array {
		return [
			'woocommerce_before_checkout_form',
			'woocommerce_checkout_before_customer_details',
			'woocommerce_before_checkout_billing_form',
			'woocommerce_before_checkout_shipping_form',
			'woocommerce_after_checkout_shipping_form',
			'woocommerce_review_order_before_shipping',
			'woocommerce_review_order_after_shipping',
			'woocommerce_after_checkout_billing_form',
			'woocommerce_before_order_notes',
			'woocommerce_after_order_notes',
			'woocommerce_checkout_after_customer_details',
			'woocommerce_checkout_before_order_review_heading',
			'woocommerce_checkout_before_order_review',
			'woocommerce_checkout_order_review',
			'woocommerce_checkout_after_order_review',
			'woocommerce_review_order_before_cart_contents',
			'woocommerce_review_order_after_cart_contents',
			'woocommerce_review_order_before_order_total',
			'woocommerce_review_order_after_order_total',
			'woocommerce_review_order_before_payment',
			'woocommerce_review_order_after_payment',
			'woocommerce_review_order_before_submit',
			'woocommerce_review_order_after_submit',
			'woocommerce_checkout_after_terms_and_conditions',
			'woocommerce_after_checkout_form',
		];
	}

	/**
	 * @testdox 新版版面：相容表的 hook 都照原名稱各觸發一次，nonce、送出按鈕 filter、fragment class 都在
	 */
	public function test_v2_template_fires_compat_hooks(): void {
		list( $html, $fired ) = $this->render_checkout( false );

		foreach ( array_merge( $this->required_hooks(), [ 'woocommerce_checkout_billing', 'woocommerce_checkout_shipping' ] ) as $hook ) {
			$this->assertSame( 1, $fired[ $hook ] ?? 0, $hook );
		}
		$this->assertStringContainsString( 'name="woocommerce-process-checkout-nonce"', $html );
		$this->assertStringContainsString( 'id="order-button-html-filtered"', $html );
		$this->assertStringContainsString( 'id="place_order"', $html );
		$this->assertStringContainsString( 'woocommerce-checkout-review-order-table', $html );
		$this->assertStringContainsString( 'woocommerce-checkout-payment', $html );
		$this->assertStringContainsString( 'id="placeOrderWrap"', $html );
		$this->assertStringContainsString( 'id="paymentWrap"', $html );
		$this->assertSame( 1, substr_count( $html, 'id="payment"' ), '付款區只輸出一次' );
		$this->assertSame( 1, substr_count( $html, 'id="place_order"' ), '送出按鈕只輸出一次' );
		$this->assertStringContainsString( 'data-key="', $html );
		$this->assertStringNotContainsString( 'id="order_review"', $html, '#order_review 只給 order-pay 用' );
	}

	/**
	 * @testdox 先選運送方式：相容表的 hook 照樣各觸發一次，帳單表單不重複輸出
	 */
	public function test_ship_first_template_fires_compat_hooks(): void {
		list( $html, $fired ) = $this->render_checkout( true );

		foreach ( array_merge( $this->required_hooks(), [ 'woocommerce_checkout_billing', 'woocommerce_checkout_shipping' ] ) as $hook ) {
			$this->assertSame( 1, $fired[ $hook ] ?? 0, $hook );
		}
		$this->assertSame( 1, substr_count( $html, 'id="billing_email"' ), '帳單欄位只輸出一次' );
		$this->assertSame( 1, substr_count( $html, 'id="billing_address_1"' ) );
		$this->assertStringContainsString( 'woomp-co__step--contact', $html );
		$this->assertStringContainsString( 'woomp-co__step--extra', $html );
		$this->assertMatchesRegularExpression( '/class="woomp-co__ship" data-needs="1" data-kinds="\\{/', $html, '運送方式區塊帶伺服器端的分類' );
		$this->assertStringContainsString( 'name="woocommerce-process-checkout-nonce"', $html );
	}

	// ------------------------------------------------------------------
	// 先選運送方式：離島勾選框（issue #214）
	// ------------------------------------------------------------------

	/**
	 * 輸出「先選運送方式」結帳頁，帳單欄位經過 Woomp 的 set_shipping_field()（與正式頁面相同，由它加離島勾選框）
	 *
	 * @param string[] $postcodes 運送區域設定的郵遞區號.
	 * @return array<string, bool> 步驟 class 後綴 => 勾選框是否在這個步驟裡
	 */
	private function find_island_checkbox_steps( array $postcodes ): array {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( '離島測試區域' );
		$zone->add_location( 'TW', 'country' );
		foreach ( $postcodes as $postcode ) {
			$zone->add_location( $postcode, 'postcode' );
		}
		$zone->save();

		$this->add_to_cart(); // 購物車要先有實體商品，set_shipping_field() 才會加離島欄位.

		// 結帳欄位會快取在 WC_Checkout 裡，換成每次都重新加上離島欄位.
		$checkout = new WooMP_Checkout();
		$fields   = WC()->checkout()->get_checkout_fields();
		unset( $fields['billing']['billing_island'] );
		$property = new ReflectionProperty( WC_Checkout::class, 'fields' );
		$property->setAccessible( true );
		$original = $property->getValue( WC()->checkout() );
		$property->setValue( WC()->checkout(), WooMP_Checkout_V2::relax_address_fields( $checkout->set_shipping_field( $fields ) ) );
		try {
			list( $html ) = $this->render_checkout( true );
		} finally {
			$property->setValue( WC()->checkout(), $original );
			$zone->delete();
		}

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xpath = new DOMXPath( $dom );
		$steps = [];
		foreach ( [ 'contact', 'ship', 'addr', 'extra' ] as $step ) {
			$steps[ $step ] = $xpath->query( "//section[contains(@class,'woomp-co__step--{$step}')]//input[@id='billing_island']" )->length > 0;
		}
		return $steps;
	}

	/**
	 * @testdox 先選運送方式：離島勾選框在「聯絡資訊」，不在會隱藏的「收件地址」、也不在會重畫的運送方式區塊
	 */
	public function test_ship_first_island_checkbox_outside_address_step(): void {
		$this->assertSame(
			[
				'contact' => true,
				'ship'    => false,
				'addr'    => false,
				'extra'   => false,
			],
			$this->find_island_checkbox_steps( [ '890', '891', '892' ] )
		);
	}

	/**
	 * @testdox 先選運送方式：運送區域沒有離島郵遞區號時不出現勾選框
	 */
	public function test_ship_first_no_island_checkbox_without_island_zone(): void {
		$this->assertNotContains( true, $this->find_island_checkbox_steps( [ '100' ] ) );
	}

	/**
	 * @testdox 先選運送方式：購物車不需要選運送方式時，勾選框跟收件地址一起隱藏
	 */
	public function test_ship_first_island_checkbox_hidden_when_shipping_not_needed(): void {
		add_filter( 'woocommerce_cart_needs_shipping', '__return_false' );
		$steps = $this->find_island_checkbox_steps( [ '890', '891', '892' ] );
		remove_filter( 'woocommerce_cart_needs_shipping', '__return_false' );

		$this->assertFalse( $steps['contact'] );
		$this->assertTrue( $steps['addr'] );
	}

	/**
	 * @testdox 只設定一個離島郵遞區號時，離島欄位不產生 PHP warning
	 */
	public function test_island_field_without_warning_for_single_postcode(): void {
		$warnings = [];
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( $no, $message ) use ( &$warnings ) {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			$steps = $this->find_island_checkbox_steps( [ '890' ] );
		} finally {
			restore_error_handler();
		}

		$this->assertTrue( $steps['contact'] );
		$this->assertSame( [], array_values( array_filter( $warnings, static fn( $m ) => str_contains( $m, 'Undefined array key' ) ) ) );
	}
}
