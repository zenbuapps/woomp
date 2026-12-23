<?php
/**
 * 一頁式結帳：購物車頁改伺服器端轉址（issue #194）
 *
 * 以前 WooMP_Checkout::redirect_cart_page_to_checkout() 只掛 wp_head 用 JS 跳轉，
 * 瀏覽器要等整個購物車頁做完才開始載結帳頁。現在同一個方法也掛在 template_redirect，
 * 用 wp_safe_redirect() 直接 302；wp_head 的 JS 只在 template_redirect 沒轉成時才輸出。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 購物車轉址測試類別
 *
 * @covers public/class-woomp-checkout.php
 * @group checkout
 */
class CartRedirectToCheckoutTest extends WP_UnitTestCase {

	/**
	 * 受測物件
	 *
	 * @var WooMP_Checkout
	 */
	private $checkout;

	/**
	 * 攔到的轉址網址
	 *
	 * @var string|null
	 */
	private $redirect_to = null;

	/**
	 * 購物車頁 ID
	 *
	 * @var int
	 */
	private $cart_page_id = 0;

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'WooMP_Checkout' ) || ! function_exists( 'WC' ) ) {
			$this->markTestSkipped( 'WooMP_Checkout 或 WooCommerce 未載入' );
		}

		$this->checkout = new WooMP_Checkout();

		$this->cart_page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Cart',
			]
		);
		$checkout_page_id   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Checkout',
			]
		);
		update_option( 'woocommerce_cart_page_id', $this->cart_page_id );
		update_option( 'woocommerce_checkout_page_id', $checkout_page_id );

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

		$_SERVER['REQUEST_METHOD'] = 'GET';

		add_filter( 'woomp_redirect_cart_to_checkout_exit', '__return_false' );
		add_filter( 'woomp_redirect_cart_to_checkout_headers_sent', '__return_false' );
		add_filter( 'wp_redirect', [ $this, 'capture_redirect' ], 1 );
	}

	/**
	 * 清除測試環境
	 */
	public function tearDown(): void {
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ], 1 );
		remove_filter( 'woomp_redirect_cart_to_checkout_exit', '__return_false' );
		remove_filter( 'woomp_redirect_cart_to_checkout_headers_sent', '__return_false' );
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tearDown();
	}

	/**
	 * 攔下 wp_redirect，回傳 false 讓 WordPress 不真的送 header
	 *
	 * @param string $location 轉址網址.
	 * @return false
	 */
	public function capture_redirect( $location ) {
		$this->redirect_to = $location;
		return false;
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * 前往指定網址，並清掉 WooCommerce 對「是否為購物車／結帳頁」的請求內快取
	 *
	 * @param string $url 網址.
	 */
	private function visit( string $url ): void {
		$class = 'Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';
		if ( class_exists( $class ) ) {
			$ref = new ReflectionClass( $class );
			foreach ( [ 'is_cart_page', 'is_checkout_page' ] as $prop ) {
				if ( $ref->hasProperty( $prop ) ) {
					$ref->getProperty( $prop )->setAccessible( true );
					$ref->setStaticPropertyValue( $prop, null );
				}
			}
		}
		$this->go_to( $url );
	}

	/**
	 * 前往購物車頁
	 */
	private function go_to_cart(): void {
		$this->visit( get_permalink( $this->cart_page_id ) );
		$this->assertTrue( is_cart(), '前置條件：目前應該在購物車頁' );
	}

	/**
	 * 放一件商品進購物車
	 */
	private function add_product_to_cart(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Redirect Test' );
		$product->set_regular_price( '100' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
	}

	/**
	 * 模擬在指定 action 中呼叫受測方法
	 *
	 * @param string $hook action 名稱.
	 * @return string 輸出內容
	 */
	private function run_in_action( string $hook ): string {
		$callback = [ $this->checkout, 'redirect_cart_page_to_checkout' ];
		ob_start();
		// 只跑我們的 callback，避免觸發其他 template_redirect 邏輯。
		global $wp_filter;
		$saved             = $wp_filter[ $hook ] ?? null;
		$wp_filter[ $hook ] = new WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_filter[ $hook ]->add_filter( $hook, $callback, 10, 1 );
		do_action( $hook );
		if ( null === $saved ) {
			unset( $wp_filter[ $hook ] );
		} else {
			$wp_filter[ $hook ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		return (string) ob_get_clean();
	}

	// ------------------------------------------------------------------
	// Tests
	// ------------------------------------------------------------------

	/**
	 * 購物車有東西：template_redirect 直接伺服器端轉到結帳頁，不輸出 JS
	 */
	public function test_redirects_on_template_redirect_when_cart_has_items(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();

		$output = $this->run_in_action( 'template_redirect' );

		$this->assertSame( wc_get_checkout_url(), $this->redirect_to );
		$this->assertSame( '', $output );
	}

	/**
	 * 空購物車：不轉址
	 */
	public function test_does_not_redirect_when_cart_is_empty(): void {
		$this->go_to_cart();

		$this->run_in_action( 'template_redirect' );
		$output = $this->run_in_action( 'wp_head' );

		$this->assertNull( $this->redirect_to );
		$this->assertSame( '', $output );
	}

	/**
	 * 不在購物車頁：不轉址
	 */
	public function test_does_not_redirect_outside_cart_page(): void {
		$this->add_product_to_cart();
		$this->visit( home_url( '/' ) );

		$this->run_in_action( 'template_redirect' );

		$this->assertNull( $this->redirect_to );
	}

	/**
	 * POST 請求（例如購物車表單送出）：不轉址
	 */
	public function test_does_not_redirect_on_post_request(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->run_in_action( 'template_redirect' );

		$this->assertNull( $this->redirect_to );
	}

	/**
	 * AJAX 請求：不轉址
	 */
	public function test_does_not_redirect_during_ajax(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();
		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->run_in_action( 'template_redirect' );

		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertNull( $this->redirect_to );
	}

	/**
	 * 購物車頁與結帳頁是同一頁：不轉址（避免無限轉址）
	 */
	public function test_does_not_redirect_when_cart_and_checkout_are_same_page(): void {
		update_option( 'woocommerce_checkout_page_id', $this->cart_page_id );
		$this->add_product_to_cart();
		$this->visit( get_permalink( $this->cart_page_id ) );

		$this->run_in_action( 'template_redirect' );

		$this->assertNull( $this->redirect_to );
	}

	/**
	 * filter 可關閉轉址
	 */
	public function test_filter_can_disable_redirect(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();
		add_filter( 'woomp_redirect_cart_to_checkout', '__return_false' );

		$this->run_in_action( 'template_redirect' );
		$output = $this->run_in_action( 'wp_head' );

		remove_filter( 'woomp_redirect_cart_to_checkout', '__return_false' );
		$this->assertNull( $this->redirect_to );
		$this->assertSame( '', $output );
	}

	/**
	 * header 已送出：template_redirect 不轉址（交給 wp_head 備援），不會有 header warning
	 */
	public function test_skips_server_redirect_when_headers_sent(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();
		add_filter( 'woomp_redirect_cart_to_checkout_headers_sent', '__return_true', 20 );

		$output = $this->run_in_action( 'template_redirect' );

		remove_filter( 'woomp_redirect_cart_to_checkout_headers_sent', '__return_true', 20 );
		$this->assertNull( $this->redirect_to );
		$this->assertSame( '', $output );
	}

	/**
	 * wp_head 備援：template_redirect 沒轉成時，仍輸出 JS 轉址（跳脫過的網址）
	 */
	public function test_wp_head_fallback_outputs_js_redirect(): void {
		$this->add_product_to_cart();
		$this->go_to_cart();

		$output = $this->run_in_action( 'wp_head' );

		$this->assertNull( $this->redirect_to, 'wp_head 不應該送 header 轉址' );
		$this->assertStringContainsString( 'window.location.href', $output );
		$this->assertStringContainsString( wp_json_encode( esc_url_raw( wc_get_checkout_url() ) ), $output );
	}

	/**
	 * 一頁式模式下，template_redirect 與 wp_head 都有掛（後者是備援，既有 hook 不移除）
	 */
	public function test_hooks_registered_in_onepage_mode_source(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/public/class-woomp-checkout.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( "add_action( 'template_redirect', [ \$checkout, 'redirect_cart_page_to_checkout' ], 1 );", $source );
		$this->assertStringContainsString( "add_action( 'wp_head', [ \$checkout, 'redirect_cart_page_to_checkout' ], 1 );", $source );
	}
}
