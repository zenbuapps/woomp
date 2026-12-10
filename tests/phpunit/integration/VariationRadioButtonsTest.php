<?php
/**
 * 變化商品前台按鈕樣式整合測試（issue #151）
 *
 * `WooMP_Product::variation_radio_buttons()` 掛在 `woocommerce_dropdown_variation_attribute_options_html`。
 * 以前一開頭用 global $post 取商品、直接串 `->get_type()`：在一般文章／頁面裡放「單一商品」區塊、
 * `[product_page]` 短代碼等情境，global $post 不是商品，`wc_get_product()` 回傳 false，整頁 Fatal。
 * 後面讀前台介面設定（`attribute_{name}_type` meta）也用 global $post，在一般文章裡會讀到文章的 meta。
 *
 * 修正後：
 * - 前台介面設定優先讀 `$args['product']`（WooCommerce 傳進來的商品），拿不到才退回本頁主商品。
 * - WPC 組合商品（woosb／woosg）的判斷改看本頁主商品與 global $product，拿不到商品就跳過，不再 Fatal。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 變化商品前台按鈕樣式測試類別
 *
 * @covers admin/class-woomp-product.php
 * @group product
 */
class VariationRadioButtonsTest extends WP_UnitTestCase {

	/** 原始 select（WooCommerce 產生的下拉選單） */
	private const ORIGINAL_HTML = '<select id="size" name="attribute_size"><option value="">Choose an option</option></select>';

	/**
	 * 可變商品
	 *
	 * @var WC_Product_Variable
	 */
	private $product;

	/**
	 * 模擬為 WPC 組合商品的商品 ID
	 *
	 * @var int[]
	 */
	private $wpc_bundle_ids = [];

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'WooMP_Product' ) ) {
			$this->markTestSkipped( 'WooMP_Product 未載入（wc_woomp_setting_product_variations_ui = no）' );
		}

		$this->product = new WC_Product_Variable();
		$this->product->set_name( '測試可變商品' );
		$this->product->set_status( 'publish' );
		$this->product->save();
		update_post_meta( $this->product->get_id(), 'attribute_size_type', 'radio' );

		add_filter( 'woocommerce_product_type_query', [ $this, 'map_wpc_product_type' ], 10, 2 );
		add_filter( 'woocommerce_product_class', [ $this, 'map_wpc_product_class' ], 10, 2 );
	}

	/**
	 * 還原 global
	 */
	public function tearDown(): void {
		remove_filter( 'woocommerce_product_type_query', [ $this, 'map_wpc_product_type' ], 10 );
		remove_filter( 'woocommerce_product_class', [ $this, 'map_wpc_product_class' ], 10 );
		unset( $GLOBALS['product'] );
		$GLOBALS['post'] = null;
		parent::tearDown();
	}

	/**
	 * 把指定商品的類型回報為 woosb（模擬 WPC Product Bundles）
	 *
	 * @param string|false $override   類型覆寫值。
	 * @param int          $product_id 商品 ID。
	 * @return string|false
	 */
	public function map_wpc_product_type( $override, $product_id ) {
		return in_array( (int) $product_id, $this->wpc_bundle_ids, true ) ? 'woosb' : $override;
	}

	/**
	 * 把 product_type = woosb 的商品對應到測試用的組合商品類別（模擬 WPC Product Bundles）
	 *
	 * @param string $classname    類別名稱。
	 * @param string $product_type 商品類型。
	 * @return string
	 */
	public function map_wpc_product_class( $classname, $product_type ) {
		return 'woosb' === $product_type ? Woomp_Test_WPC_Bundle_Product::class : $classname;
	}

	/**
	 * 呼叫被測函式
	 *
	 * @return string
	 */
	private function render() {
		return WooMP_Product::variation_radio_buttons(
			self::ORIGINAL_HTML,
			[
				'options'   => [ 'S', 'M' ],
				'attribute' => 'size',
				'product'   => $this->product,
			]
		);
	}

	/**
	 * 建立 WPC 組合商品
	 *
	 * @return int
	 */
	private function create_wpc_bundle() {
		$bundle = new WC_Product_Simple();
		$bundle->set_name( '組合商品' );
		$bundle->save();
		$this->wpc_bundle_ids[] = $bundle->get_id();

		return $bundle->get_id();
	}

	/**
	 * 一般文章裡的單一商品區塊：global $post 不是商品，不可 Fatal，且仍套用商品的按鈕樣式
	 */
	public function test_regular_post_context_renders_buttons_without_fatal() {
		$GLOBALS['post'] = get_post( self::factory()->post->create() );

		$html = $this->render();

		$this->assertStringContainsString( 'class="variation-radios radio"', $html, '按鈕樣式要依商品設定輸出' );
		$this->assertStringContainsString( 'value="S"', $html );
		$this->assertStringEndsWith( self::ORIGINAL_HTML, $html, '原始 select 仍保留在後面，供 WooCommerce 變化商品 JS 使用' );
	}

	/**
	 * 沒有 global $post（例如 AJAX 快速檢視）也不可出錯
	 */
	public function test_without_global_post_renders_buttons() {
		$GLOBALS['post'] = null;

		$this->assertStringContainsString( 'class="variation-radios radio"', $this->render() );
	}

	/**
	 * 商品頁本身（global $post 就是該商品）行為不變
	 */
	public function test_product_page_still_renders_buttons() {
		$GLOBALS['post'] = get_post( $this->product->get_id() );

		$this->assertStringContainsString( 'class="variation-radios radio"', $this->render() );
	}

	/**
	 * 介面設定以傳進來的商品為準，不讀本頁其他商品的 meta
	 */
	public function test_attribute_type_comes_from_args_product() {
		$other = new WC_Product_Simple();
		$other->set_name( '本頁其他商品' );
		$other->save();
		update_post_meta( $other->get_id(), 'attribute_size_type', 'select' );
		$GLOBALS['post'] = get_post( $other->get_id() );

		$this->assertStringContainsString( 'class="variation-radios radio"', $this->render() );
	}

	/**
	 * 商品沒有設定前台介面時，原樣回傳
	 */
	public function test_returns_original_html_when_type_not_set() {
		delete_post_meta( $this->product->get_id(), 'attribute_size_type' );
		$GLOBALS['post'] = get_post( self::factory()->post->create() );

		$this->assertSame( self::ORIGINAL_HTML, $this->render() );
	}

	/**
	 * WPC 組合商品頁（global $post 是組合商品）：子商品選單維持原樣
	 */
	public function test_wpc_bundle_page_keeps_original_html() {
		$GLOBALS['post'] = get_post( $this->create_wpc_bundle() );

		$this->assertSame( 'woosb', wc_get_product( $GLOBALS['post'] )->get_type(), '前置條件：模擬的組合商品類型' );
		$this->assertSame( self::ORIGINAL_HTML, $this->render() );
	}

	/**
	 * 一般文章裡輸出 WPC 組合商品（global $product 是組合商品）：子商品選單維持原樣
	 */
	public function test_wpc_bundle_in_regular_post_keeps_original_html() {
		$GLOBALS['post']    = get_post( self::factory()->post->create() );
		$GLOBALS['product'] = wc_get_product( $this->create_wpc_bundle() );

		$this->assertSame( self::ORIGINAL_HTML, $this->render() );
	}

	/**
	 * get_attribute_highlighted() 既有呼叫方式（只給屬性名稱）行為不變，沒有 global $post 時回傳 false
	 */
	public function test_get_attribute_highlighted_keeps_legacy_signature() {
		$GLOBALS['post'] = get_post( $this->product->get_id() );
		$this->assertSame( 'radio', WooMP_Product::get_attribute_highlighted( 'size' ) );

		$GLOBALS['post'] = null;
		$this->assertFalse( WooMP_Product::get_attribute_highlighted( 'size' ) );
		$this->assertSame( 'radio', WooMP_Product::get_attribute_highlighted( 'size', $this->product->get_id() ) );
	}
}

/**
 * 測試用：模擬 WPC Product Bundles 的組合商品類別
 */
class Woomp_Test_WPC_Bundle_Product extends WC_Product_Simple {

	/**
	 * 商品類型
	 *
	 * @return string
	 */
	public function get_type() {
		return 'woosb';
	}
}
