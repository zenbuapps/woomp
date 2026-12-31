<?php
/**
 * 離島超商門市的運費整合測試
 *
 * 只設定金門、澎湖（沒有 209）的商店，勾「寄送到離島區域」後前端填不出郵遞區號，
 * 運費比對到本島區域而少收。修正後，運費以門市所在縣市為準（WooMP_Island_Shipping）。
 *
 * 每個案例都走「背景更新」與「送出結帳」兩段，兩段的區域與運費必須相同。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 離島超商運費測試類別
 *
 * @covers WooMP_Island_Shipping
 * @group shipping
 * @group checkout
 */
class IslandCvsShippingFeeTest extends WP_UnitTestCase {

	private const CVS = 'ry_ecpay_shipping_cvs_711';

	/**
	 * 門市地址
	 */
	private const STORES = [
		'金門' => '金門縣金城鎮民生路1號',
		'澎湖' => '澎湖縣馬公市中正路1號',
		'連江' => '連江縣南竿鄉介壽村1號',
		'七美' => '澎湖縣七美鄉南港村1號',
		'北竿' => '連江縣北竿鄉塘岐村1號',
		'不明' => '澎湖縣南港村1號',
		'本島' => '台北市信義區松仁路1號',
	];

	/**
	 * 運送區域名稱 => 運送方式 => rate id
	 *
	 * @var array<string, array<string, string>>
	 */
	private $rate_ids = [];

	/**
	 * 設定測試環境
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'WooMP_Checkout' ) || ! class_exists( 'RY_ECPay_Shipping' ) || ! function_exists( 'WC' ) ) {
			$this->markTestSkipped( 'WooMP_Checkout、綠界物流或 WooCommerce 未載入' );
		}

		add_filter( 'woocommerce_shipping_methods', [ 'RY_ECPay_Shipping', 'add_method' ] );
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
		WC()->shipping()->load_shipping_methods();
		$this->set_mode( 'onepage_v2' );

		$product = new WC_Product_Simple();
		$product->set_name( '離島運費測試' );
		$product->set_regular_price( '500' );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
	}

	/**
	 * 清除測試環境
	 */
	public function tearDown(): void {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
			foreach ( [ 'chosen_shipping_methods', 'shipping_method_counts', 'previous_shipping_methods', 'shipping_for_package_0' ] as $key ) {
				WC()->session->set( $key, null );
			}
			WC()->customer->set_props( $this->address_props( 'billing', '', '' ) + $this->address_props( 'shipping', '', '' ) );
		}
		delete_option( 'wc_woomp_setting_mode' );
		parent::tearDown();
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * 設定結帳模式並依模式註冊 hook（正式環境在外掛載入時註冊）
	 *
	 * @param string $mode 結帳模式.
	 */
	private function set_mode( string $mode ): void {
		update_option( 'wc_woomp_setting_mode', $mode );
		if ( class_exists( 'WooMP_Island_Shipping' ) ) {
			WooMP_Island_Shipping::init();
		}
	}

	/**
	 * 建立運送區域，最後自動加上「本島」（宅配 100、超商 60）
	 *
	 * @param array $zones 名稱 => [ 郵遞區號陣列, 超商運費, 宅配運費（沒有就不加） ].
	 */
	private function create_zones( array $zones ): void {
		$order = 0;
		foreach ( $zones + [ '本島' => [ [], 60, 100 ] ] as $name => $config ) {
			$zone = new WC_Shipping_Zone();
			$zone->set_zone_name( $name );
			$zone->set_zone_order( $order++ );
			$zone->add_location( 'TW', 'country' );
			foreach ( $config[0] as $postcode ) {
				$zone->add_location( $postcode, 'postcode' );
			}
			$zone->save();
			foreach ( [
				'flat_rate' => $config[2] ?? null,
				self::CVS   => $config[1],
			] as $method_id => $cost ) {
				if ( null === $cost ) {
					continue;
				}
				$instance_id = $zone->add_shipping_method( $method_id );
				$method      = WC_Shipping_Zones::get_shipping_method( $instance_id );
				update_option(
					$method->get_instance_option_key(),
					[
						'title'      => $method_id,
						'cost'       => (string) $cost,
						'tax_status' => 'none',
					]
				);
				$this->rate_ids[ $name ][ $method_id ] = $method_id . ':' . $instance_id;
			}
		}
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		$this->open_checkout();
	}

	/**
	 * 新顧客第一次打開結帳頁：還沒填地址，算在本島區域、選第一個運送方式
	 */
	private function open_checkout(): void {
		do_action( 'woocommerce_cart_emptied', false );
		// 運費快取的版本以秒為單位，同一秒內改設定不會失效，直接清掉.
		foreach ( [ 'shipping_for_package_0', 'chosen_shipping_methods', 'previous_shipping_methods', 'shipping_method_counts' ] as $key ) {
			WC()->session->set( $key, null );
		}
		$this->calculate( $this->form( '' ) );
	}

	/**
	 * 在運送區域加一個運送方式
	 *
	 * @param string $zone_name 運送區域名稱.
	 * @param string $title     運送方式名稱.
	 * @param int    $cost      運費.
	 * @param array  $settings  其他設定.
	 * @return string rate id
	 */
	private function add_cvs( string $zone_name, string $title, int $cost, array $settings = [] ): string {
		foreach ( WC_Shipping_Zones::get_zones() as $data ) {
			if ( $data['zone_name'] === $zone_name ) {
				$instance_id = ( new WC_Shipping_Zone( $data['zone_id'] ) )->add_shipping_method( self::CVS );
			}
		}
		$method = WC_Shipping_Zones::get_shipping_method( $instance_id );
		update_option( $method->get_instance_option_key(), $settings + [ 'title' => $title, 'cost' => (string) $cost, 'tax_status' => 'none' ] );
		$this->rate_ids[ $zone_name ][ $title ] = self::CVS . ':' . $instance_id;
		return self::CVS . ':' . $instance_id;
	}

	/**
	 * 模擬新的請求（類別的 static 狀態不會跨請求保留）
	 */
	private function new_request(): void {
		if ( class_exists( 'WooMP_Island_Shipping' ) ) {
			$class = new ReflectionClass( 'WooMP_Island_Shipping' );
			foreach ( $class->getProperties( ReflectionProperty::IS_STATIC ) as $property ) {
				$property->setAccessible( true );
				$value = $property->getValue();
				$property->setValue( null, is_string( $value ) ? '' : false );
			}
		}
		wc_clear_notices();
	}

	/**
	 * 目前選到的運送方式 rate id
	 */
	private function chosen(): string {
		return (string) WC()->session->get( 'chosen_shipping_methods' )[0];
	}

	/**
	 * 刪除所有運送區域
	 */
	private function reset_zones(): void {
		$this->rate_ids = [];
		foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
			WC_Shipping_Zones::delete_zone( $zone['id'] );
		}
	}

	/**
	 * 顧客地址
	 *
	 * @param string $type     billing／shipping.
	 * @param string $postcode 郵遞區號.
	 * @param string $state    縣市.
	 */
	private function address_props( string $type, string $postcode, string $state ): array {
		return [
			$type . '_country'  => 'TW',
			$type . '_postcode' => $postcode,
			$type . '_state'    => $state,
			$type . '_city'     => '',
		];
	}

	/**
	 * 結帳表單
	 *
	 * @param string $rate_id  運送方式.
	 * @param string $store    門市（STORES 的 key）；空字串代表沒選.
	 * @param bool   $island   是否勾離島.
	 * @param string $postcode 前端填入的郵遞區號.
	 * @param string $state    前端填入的縣市.
	 */
	private function form( string $rate_id, string $store = '', bool $island = true, string $postcode = '', string $state = '' ): array {
		$form = [
			'billing_last_name'  => '王',
			'billing_first_name' => '小明',
			'shipping_method'    => [ $rate_id ],
			'CVSAddress'         => self::STORES[ $store ] ?? $store,
		] + $this->address_props( 'billing', $postcode, $state );
		if ( $island ) {
			$form['billing_island'] = '1';
		}
		return $form;
	}

	/**
	 * 依表單重算運費（WC_AJAX::update_order_review() 與 WC_Checkout::update_session() 的共同步驟）
	 *
	 * @param array $form 結帳表單.
	 * @return array{0: string, 1: int, 2: string} 運送區域、運費、選到的運送方式
	 */
	private function calculate( array $form ): array {
		WC()->session->set( 'chosen_shipping_methods', $form['shipping_method'] );
		WC()->customer->set_props(
			$this->address_props( 'billing', $form['billing_postcode'], $form['billing_state'] )
			+ $this->address_props( 'shipping', $form['billing_postcode'], $form['billing_state'] )
		);
		return $this->recalculate();
	}

	/**
	 * 沒帶表單的重算（調整數量、套用折價券）
	 *
	 * @return array{0: string, 1: int, 2: string}
	 */
	private function recalculate(): array {
		WC()->cart->calculate_shipping();
		WC()->cart->calculate_totals();
		$chosen = (string) ( WC()->session->get( 'chosen_shipping_methods' )[0] ?? '' );
		$zone   = '';
		foreach ( $this->rate_ids as $name => $ids ) {
			if ( in_array( $chosen, $ids, true ) ) {
				$zone = $name;
			}
		}
		return [ $zone, (int) WC()->cart->get_shipping_total(), (string) strtok( $chosen, ':' ) ];
	}

	/**
	 * 結帳頁背景更新
	 *
	 * @param array $form 結帳表單.
	 * @return array{0: string, 1: int, 2: string}
	 */
	private function refresh( array $form ): array {
		do_action( 'woocommerce_checkout_update_order_review', http_build_query( $form ) );
		return $this->calculate( $form );
	}

	/**
	 * 送出結帳（表單帶的是畫面上最後選到的運送方式）
	 *
	 * @param array $form 結帳表單.
	 * @return array{0: string, 1: int, 2: string}
	 */
	private function submit( array $form ): array {
		$form['shipping_method'] = WC()->session->get( 'chosen_shipping_methods' );
		$form['billing_island']  = isset( $form['billing_island'] ) ? 1 : 0;
		return $this->calculate( (array) apply_filters( 'woocommerce_checkout_posted_data', $form ) );
	}

	/**
	 * 背景更新後送出，兩段都要是預期的區域與運費
	 *
	 * @param string $zone 預期的運送區域.
	 * @param int    $fee  預期的運費.
	 * @param array  $form 結帳表單.
	 * @param string $method 預期的運送方式.
	 */
	private function assert_fee( string $zone, int $fee, array $form, string $method = self::CVS ): void {
		$expected = [ $zone, $fee, $method ];
		$this->assertSame( $expected, $this->refresh( $form ), '背景更新（下單前看到的金額）' );
		$this->assertSame( $expected, $this->submit( $form ), '送出結帳' );
	}

	// ------------------------------------------------------------------
	// 沒有 209 的商店
	// ------------------------------------------------------------------

	/**
	 * 沒有 209 的運送區域設定
	 */
	public function provide_zones_without_209(): array {
		$one   = static fn( array $codes ) => [ '離島' => [ $codes, 160, 200 ] ];
		$multi = [
			'金門' => [ [ '890', '891', '892', '893', '894', '896' ], 160, 200 ],
			'澎湖' => [ [ '880', '881', '882', '883', '884', '885' ], 140, 180 ],
			'連江' => [ [ '210', '211', '212' ], 220, 260 ],
		];
		return [
			'只設金門'           => [ $one( [ '890', '891', '892', '893' ] ), '金門', '離島', 160 ],
			'只設澎湖'           => [ $one( [ '880', '881' ] ), '澎湖', '離島', 160 ],
			'只設連江但沒有 209' => [ $one( [ '210', '211', '212' ] ), '連江', '離島', 160 ],
			'同一區，金門門市'   => [ $one( [ '210', '880', '890' ] ), '金門', '離島', 160 ],
			'同一區，澎湖門市'   => [ $one( [ '210', '880', '890' ] ), '澎湖', '離島', 160 ],
			'同一區，連江門市'   => [ $one( [ '210', '880', '890' ] ), '連江', '離島', 160 ],
			'分區，金門門市'     => [ $multi, '金門', '金門', 160 ],
			'分區，澎湖門市'     => [ $multi, '澎湖', '澎湖', 140 ],
			'分區，連江門市'     => [ $multi, '連江', '連江', 220 ],
			'範圍加上單一郵遞區號' => [ $one( [ '880...885', '890' ] ), '金門', '離島', 160 ],
		];
	}

	/**
	 * @testdox 沒有 209：勾離島並選離島門市，運費依門市縣市計算
	 * @dataProvider provide_zones_without_209
	 * @param array  $zones 運送區域.
	 * @param string $store 門市.
	 * @param string $zone  預期的運送區域.
	 * @param int    $fee   預期的運費.
	 */
	public function test_fee_follows_store_county( array $zones, string $store, string $zone, int $fee ): void {
		$this->create_zones( $zones );
		foreach ( [ 'onepage', 'twopage', 'onepage_v2' ] as $mode ) {
			$this->set_mode( $mode );
			$this->open_checkout();
			$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['本島'][ self::CVS ], '', false ) );
			$this->assert_fee( $zone, $fee, $this->form( $this->rate_ids['本島'][ self::CVS ], $store ) );
		}
	}

	/**
	 * @testdox 沒有 209：PayNow 超商門市也依門市縣市換運送區域
	 */
	public function test_paynow_store_county(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		foreach ( [ 'paynow_shipping_c2c_711', 'woomp_paynow_shipping_c2c_711_frozen' ] as $method_id ) {
			// PayNow 物流在測試環境沒有啟用，用同 id 的運送方式代替.
			add_filter(
				'woocommerce_shipping_zone_shipping_methods',
				static function ( $methods ) use ( $method_id ) {
					$method = new class( 9 ) extends WC_Shipping_Method {
						/**
						 * 固定運費
						 *
						 * @param array $package 包裹.
						 */
						public function calculate_shipping( $package = [] ) {
							$this->add_rate( [ 'id' => $this->id . ':9', 'label' => 'PayNow', 'cost' => 160 ] );
						}
					};

					$method->id       = $method_id;
					$method->supports = [ 'shipping-zones' ];
					$method->enabled  = 'yes';
					$methods[9]       = $method;
					return $methods;
				}
			);
			$this->open_checkout();
			$form                        = $this->form( $method_id . ':9' );
			$form['paynow_storeaddress'] = self::STORES['金門'];
			$this->refresh( $form );
			$this->assertSame( '890', WC()->cart->get_shipping_packages()[0]['destination']['postcode'] );
		}
	}

	/**
	 * @testdox 沒有 209：改選門市、取消離島、改宅配，都不留下前一個門市的結果
	 */
	public function test_no_stale_store_result(): void {
		$this->create_zones(
			[
				'金門' => [ [ '890' ], 160, 200 ],
				'澎湖' => [ [ '880' ], 140, 180 ],
				'連江' => [ [ '210' ], 220, 260 ],
			]
		);
		$start = $this->rate_ids['本島'][ self::CVS ];
		$steps = [
			[ '金門', 160, '金門', true, self::CVS ],
			[ '澎湖', 140, '澎湖', true, self::CVS ],
			[ '連江', 220, '連江', true, self::CVS ],
			[ '本島', 60, '本島', true, self::CVS ],
			[ '金門', 160, '金門', true, self::CVS ],
			[ '本島', 60, '金門', false, self::CVS ],
			[ '金門', 160, '金門', true, self::CVS ],
			[ '本島', 100, '金門', true, 'flat_rate' ],
		];
		$this->refresh( $this->form( $start ) );
		foreach ( $steps as $i => list( $zone, $fee, $store, $island, $method ) ) {
			// 畫面上只有目前區域的運送方式可以選.
			$current = strtok( WC()->session->get( 'chosen_shipping_methods' )[0], ':' ) === $method
				? WC()->session->get( 'chosen_shipping_methods' )[0]
				: $this->rate_ids['金門'][ $method ];
			$form    = $this->form( $current, $store, $island );
			$this->assertSame( [ $zone, $fee, $method ], $this->refresh( $form ), "第 {$i} 步背景更新" );
			$this->assertSame( [ $zone, $fee, $method ], $this->submit( $form ), "第 {$i} 步送出" );
		}
	}

	/**
	 * @testdox 沒有 209：調整數量等沒帶表單的重算維持離島運費；購物車清空後不再套用
	 */
	public function test_result_kept_until_cart_emptied(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$this->refresh( $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) );
		$product_id = current( WC()->cart->get_cart() )['product_id'];
		WC()->cart->set_quantity( (string) key( WC()->cart->get_cart() ), 3 );
		$this->assertSame( [ '金門', 160, self::CVS ], $this->recalculate() );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product_id );
		$this->assertSame( '', (string) WC()->cart->get_shipping_packages()[0]['destination']['postcode'] );
	}

	/**
	 * @testdox 只換計算用的包裹，不改顧客地址
	 */
	public function test_customer_address_untouched(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$this->assert_fee( '金門', 160, $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) );
		$this->assertSame( '', WC()->customer->get_shipping_postcode() );
		$this->assertSame( '', WC()->customer->get_shipping_state() );
		$this->assertSame( '', WC()->customer->get_billing_postcode() );
	}

	/**
	 * @testdox 同縣市分成不同運費區：依門市地址的鄉鎮判斷，與區域建立順序無關
	 */
	public function test_township_decides_zone(): void {
		$zones = [
			'馬公' => [ [ '880' ], 140, 200 ],
			'七美' => [ [ '883' ], 240, 300 ],
		];
		foreach ( [ $zones, array_reverse( $zones, true ) ] as $config ) {
			$this->reset_zones();
			$this->create_zones( $config );
			$start = $this->rate_ids['本島'][ self::CVS ];
			$this->assert_fee( '馬公', 140, $this->form( $start, '澎湖' ) );
			$this->assert_fee( '七美', 240, $this->form( $this->chosen(), '七美' ) );
			$this->assert_fee( '馬公', 140, $this->form( $this->chosen(), '澎湖' ) );
			// 看不出鄉鎮：用該縣市排序最前面的運送區域，不受上一個門市影響.
			$first = array_key_first( $config );
			$this->assert_fee( $first, $config[ $first ][1], $this->form( $this->chosen(), '不明' ) );
		}
	}

	/**
	 * @testdox 鄉鎮寫在只涵蓋離島的範圍裡也算有設定；涵蓋本島的範圍不算
	 */
	public function test_township_in_island_only_range(): void {
		$this->create_zones(
			[
				'馬公'   => [ [ '880' ], 140, 200 ],
				'其他島' => [ [ '881...885' ], 240, 300 ],
			]
		);
		$this->assert_fee( '其他島', 240, $this->form( $this->rate_ids['本島'][ self::CVS ], '七美' ) );

		$this->reset_zones();
		$this->create_zones(
			[
				'馬公' => [ [ '880' ], 140, 200 ],
				'全台' => [ [ '100...999' ], 70, 110 ],
			]
		);
		$this->assert_fee( '馬公', 140, $this->form( $this->rate_ids['本島'][ self::CVS ], '七美' ) );
	}

	/**
	 * @testdox 同區有兩個相同超商：換區時對應同名的方式，來回切換都一樣；沒有同名才用第一個
	 */
	public function test_same_title_method_kept(): void {
		$this->create_zones(
			[
				'金門' => [ [ '890' ], 160, 200 ],
				'澎湖' => [ [ '880' ], 140, 200 ],
			]
		);
		$big = $this->add_cvs( '本島', '大件', 120 );
		$this->add_cvs( '金門', '大件', 320 );
		$this->add_cvs( '澎湖', '離島大件', 280 );
		$this->open_checkout();

		$this->assert_fee( '金門', 320, $this->form( $big, '金門' ) );
		$this->assert_fee( '本島', 120, $this->form( $this->chosen(), '本島' ) );
		$this->assert_fee( '澎湖', 140, $this->form( $this->chosen(), '澎湖' ) );
	}

	/**
	 * @testdox 商品的運送類別不能用離島超商：不換成宅配，門市保留，背景更新與送出顯示同一則說明
	 */
	public function test_unavailable_shipping_class_is_explained(): void {
		$term_id = wp_insert_term( '大件', 'product_shipping_class' )['term_id'];
		$product = wc_get_product( current( WC()->cart->get_cart() )['product_id'] );
		$product->set_shipping_class_id( $term_id );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );

		$this->create_zones( [ '金門' => [ [ '890' ], null, 200 ] ] );
		$this->add_cvs( '金門', '金門超商', 160, [ 'class_available_' . $term_id => 'no' ] );
		$this->open_checkout();
		wc_clear_notices();

		$form = $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' );
		$this->new_request();
		$this->assertSame( [ '本島', 60, self::CVS ], $this->refresh( $form ), '不可默默改成宅配' );
		$notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
		$this->assertCount( 1, $notices );
		$this->assertSame( '離島超商：這筆訂單無法用「' . self::CVS . '」寄到金門縣，請改選其他運送方式或本島門市', $notices[0] );

		$this->new_request();
		$this->submit( $form );
		$errors = new WP_Error();
		do_action( 'woocommerce_after_checkout_validation', $form, $errors );
		$this->assertContains( $notices[0], $errors->get_error_messages( 'woomp_island_cvs' ) );

		// 改選本島門市或宅配後就沒有說明，也可以送出.
		foreach ( [ $this->form( $this->rate_ids['本島'][ self::CVS ], '本島' ), $this->form( $this->rate_ids['本島']['flat_rate'], '金門' ) ] as $ok ) {
			$this->new_request();
			$this->refresh( $ok );
			$this->assertSame( 0, wc_notice_count( 'error' ) );
			$this->new_request();
			$this->submit( $ok );
			$errors = new WP_Error();
			do_action( 'woocommerce_after_checkout_validation', $ok, $errors );
			$this->assertSame( [], $errors->get_error_messages( 'woomp_island_cvs' ) );
		}
		wc_clear_notices();
	}

	/**
	 * @testdox 商店「有免運就隱藏其他方式」、只有離島達到免運：擋下並說明，說明不提商品
	 */
	public function test_cvs_hidden_by_free_shipping_is_explained(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		foreach ( WC_Shipping_Zones::get_zones() as $data ) {
			if ( '金門' === $data['zone_name'] ) {
				( new WC_Shipping_Zone( $data['zone_id'] ) )->add_shipping_method( 'free_shipping' );
			}
		}
		$hide = static function ( $rates ) {
			$free = array_filter( $rates, static fn( $rate ) => 'free_shipping' === $rate->get_method_id() );
			return $free ? $free : $rates;
		};
		add_filter( 'woocommerce_package_rates', $hide, 100 );
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		$this->open_checkout();

		$form = $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' );
		$this->new_request();
		$this->assertSame( [ '本島', 60, self::CVS ], $this->refresh( $form ) );
		$notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( '這筆訂單無法用', $notices[0] );
		$this->assertStringNotContainsString( '商品', $notices[0] );

		$this->new_request();
		$this->submit( $form );
		$errors = new WP_Error();
		do_action( 'woocommerce_after_checkout_validation', $form, $errors );
		$this->assertSame( $notices, $errors->get_error_messages( 'woomp_island_cvs' ) );
		wc_clear_notices();
	}

	/**
	 * @testdox 暫存的門市只用在結帳頁：購物車頁、購物車頁的 AJAX、Store API 都不套用，回到結帳頁仍保留
	 */
	public function test_store_only_applies_on_checkout(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$checkout = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ] );
		$cart     = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '[woocommerce_cart]' ] );
		$block    = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '<!-- wp:woocommerce/checkout --><div></div><!-- /wp:woocommerce/checkout -->' ] );
		update_option( 'woocommerce_checkout_page_id', $checkout );
		// 其他 template_redirect 會送 header、轉址，測試裡只留這個類別的.
		remove_all_actions( 'template_redirect' );
		$this->set_mode( 'onepage_v2' );
		// WC 會把 is_checkout() 的頁面判斷快取整個請求，測試裡要換頁，改用 filter 提供.
		add_filter( 'woocommerce_is_checkout', static fn() => is_page( (int) get_option( 'woocommerce_checkout_page_id' ) ) );
		$island   = [ '金門', 160, self::CVS ];
		$mainland = [ '本島', 60, self::CVS ];
		$this->assertSame( $island, $this->refresh( $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) ) );

		$visit = function ( int $page_id ): array {
			$this->new_request();
			$this->go_to( get_permalink( $page_id ) );
			do_action( 'template_redirect' );
			return $this->recalculate();
		};
		$this->assertSame( $mainland, $visit( $cart ), '購物車頁' );
		$this->assertSame( $island, $visit( $checkout ), '回到結帳頁／重新整理' );
		$this->assertSame( $mainland, $visit( $block ), '區塊結帳頁' );
		update_option( 'woocommerce_checkout_page_id', $block );
		$this->assertSame( $mainland, $visit( $block ), '區塊結帳設為主要結帳頁' );
		update_option( 'woocommerce_checkout_page_id', $checkout );
		$this->assertSame( $island, $visit( $checkout ) );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->new_request();
		$_SERVER['HTTP_REFERER'] = get_permalink( $cart );
		$this->assertSame( $mainland, $this->recalculate(), '購物車頁快速付款' );
		$this->new_request();
		$_SERVER['HTTP_REFERER'] = get_permalink( $checkout );
		$this->assertSame( $island, $this->recalculate(), '結帳頁調整數量' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_SERVER['HTTP_REFERER'] );

		$this->new_request();
		$uri                    = $_SERVER['REQUEST_URI'] ?? '';
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';
		$this->assertSame( $mainland, $this->recalculate(), 'Store API' );
		$_SERVER['REQUEST_URI'] = $uri;
	}

	/**
	 * 結帳頁開著時，瀏覽器還會送出其他請求：佈景主題缺檔的 404、另一個分頁打開購物車。
	 *
	 * @testdox 結帳途中有 404、其他頁面或購物車頁的請求時，再換門市仍保留超商，不會變成宅配
	 */
	public function test_other_requests_do_not_drop_cvs(): void {
		$this->create_zones(
			[
				'金門' => [ [ '890' ], 160, 200 ],
				'澎湖' => [ [ '880' ], 140, 200 ],
			]
		);
		$checkout = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ] );
		$page     = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '關於我們' ] );
		$cart     = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '[woocommerce_cart]' ] );
		update_option( 'woocommerce_checkout_page_id', $checkout );
		remove_all_actions( 'template_redirect' );
		$this->set_mode( 'onepage' );
		add_filter( 'woocommerce_is_checkout', static fn() => is_page( (int) get_option( 'woocommerce_checkout_page_id' ) ) );

		$urls = [
			'缺檔'   => home_url( '/?page_id=99999999' ),
			'其他頁面' => get_permalink( $page ),
			'購物車頁' => get_permalink( $cart ),
		];
		foreach ( $urls as $name => $url ) {
			$this->new_request();
			$this->assertSame( [ '金門', 160, self::CVS ], $this->refresh( $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) ) );
			$chosen = $this->chosen();
			// 連續兩次：第一次之後記號不可消失.
			for ( $i = 0; $i < 2; $i++ ) {
				$this->new_request();
				$this->go_to( $url );
				$this->assertSame( '缺檔' === $name, is_404() );
				do_action( 'template_redirect' );
			}
			if ( '購物車頁' !== $name ) {
				$this->assertSame( $chosen, $this->chosen(), $name . '不可改動結帳中的選擇' );
			}
			// 結帳頁上還是金門的運送方式，改選澎湖門市.
			$this->new_request();
			$this->go_to( get_permalink( $checkout ) );
			$form = $this->form( $this->rate_ids['金門'][ self::CVS ], '澎湖' );
			$this->assertSame( [ '澎湖', 140, self::CVS ], $this->refresh( $form ), $name );
			$this->new_request();
			$form = $this->form( $this->rate_ids['澎湖'][ self::CVS ], '本島' );
			$this->assertSame( [ '本島', 60, self::CVS ], $this->refresh( $form ), $name );
		}
	}

	// ------------------------------------------------------------------
	// 維持原本結果
	// ------------------------------------------------------------------

	/**
	 * @testdox 沒選門市、地址看不出縣市、本島門市、沒勾離島：維持原本的運費
	 */
	public function test_unknown_store_unchanged(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$cvs = $this->rate_ids['本島'][ self::CVS ];
		$this->assert_fee( '本島', 60, $this->form( $cvs ) );
		$this->assert_fee( '本島', 60, $this->form( $cvs, '金城鎮民生路1號' ) );
		$this->assert_fee( '本島', 60, $this->form( $cvs, '本島' ) );
		$this->assert_fee( '本島', 60, $this->form( $cvs, '金門', false ) );
	}

	/**
	 * @testdox 離島區域沒有設定超商運送方式：不換區域，顧客仍可用原本的超商下單
	 */
	public function test_island_zone_without_cvs_unchanged(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], null, 200 ] ] );
		$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) );
	}

	/**
	 * @testdox 門市縣市沒有設定離島郵遞區號（含只用範圍、萬用字元，或完全沒設離島）：運費不變，送出仍照原規則擋下
	 */
	public function test_unconfigured_county_unchanged(): void {
		foreach ( [ [ '880' ], [ '890...896' ], [ '89*' ], [ '100...999' ], null ] as $codes ) {
			$this->reset_zones();
			$this->create_zones( null === $codes ? [] : [ '離島' => [ $codes, 160, 200 ] ] );
			$form = $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' );
			$this->assert_fee( '本島', 60, $form );
			$this->assertStringContainsString( '未配送至金門縣', ( new WooMP_Checkout() )->get_island_cvs_error( $form ) );
		}
	}

	/**
	 * @testdox 宅配照顧客填的地址計算
	 */
	public function test_home_delivery_unchanged(): void {
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$this->assert_fee( '金門', 200, $this->form( $this->rate_ids['本島']['flat_rate'], '', true, '890', '金門縣' ), 'flat_rate' );
	}

	/**
	 * @testdox default 模式不註冊，運費仍以顧客地址的運送區域為準
	 */
	public function test_default_mode_unchanged(): void {
		if ( ! class_exists( 'WooMP_Island_Shipping' ) ) {
			$this->markTestSkipped( '尚無 WooMP_Island_Shipping' );
		}
		remove_all_filters( 'woocommerce_cart_shipping_packages' );
		remove_all_actions( 'woocommerce_checkout_update_order_review' );
		remove_filter( 'woocommerce_checkout_posted_data', [ 'WooMP_Island_Shipping', 'capture_posted_data' ], 100 );
		$this->set_mode( 'default' );
		$this->assertFalse( has_filter( 'woocommerce_cart_shipping_packages' ) );
		$this->create_zones( [ '金門' => [ [ '890' ], 160, 200 ] ] );
		$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['本島'][ self::CVS ], '金門' ) );
	}

	/**
	 * @testdox 有 209、同一離島區域、縣市選單開啟（前端已填 209）：包裹與運費都不變
	 */
	public function test_209_same_zone_untouched(): void {
		$this->create_zones( [ '離島' => [ [ '209', '880', '890' ], 160, 200 ] ] );
		foreach ( [ '金門', '澎湖', '連江', '本島', '' ] as $store ) {
			$this->open_checkout();
			$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['本島'][ self::CVS ], '', false ) );
			$form = $this->form( $this->rate_ids['離島'][ self::CVS ], $store, true, '209', '連江縣' );
			$this->refresh( $form ); // 勾選後換到離島區域，WC 會切回第一個運送方式，顧客再選一次超商.
			$this->assert_fee( '離島', 160, $form );
			$destination = WC()->cart->get_shipping_packages()[0]['destination'];
			$this->assertSame( [ '209', '連江縣' ], [ $destination['postcode'], $destination['state'] ] );
		}
	}

	// ------------------------------------------------------------------
	// 有 209 的商店
	// ------------------------------------------------------------------

	/**
	 * @testdox 有 209：連江、金門分區且運費不同，運費依門市縣市，改選與取消都不留下前一個門市的結果
	 */
	public function test_209_separate_zones(): void {
		$this->create_zones(
			[
				'連江' => [ [ '209', '210' ], 200, 260 ],
				'金門' => [ [ '890' ], 160, 200 ],
			]
		);
		$form = $this->form( $this->rate_ids['連江'][ self::CVS ], '', true, '209', '連江縣' );
		$this->refresh( $form ); // 勾選離島，換到連江區域.
		$form['shipping_method'] = [ $this->rate_ids['連江'][ self::CVS ] ];
		foreach ( [
			'金門' => [ '金門', 160 ],
			'連江' => [ '連江', 200 ],
			'澎湖' => [ '連江', 200 ], // 沒設定澎湖，送出會被原規則擋下，運費不動.
			'本島' => [ '連江', 200 ], // 勾著離島卻選本島門市，照舊用離島運費.
		] as $store => list( $zone, $fee ) ) {
			// 每次都從金門門市改選過去.
			$form['CVSAddress'] = self::STORES['金門'];
			$this->assert_fee( '金門', 160, $form );
			$form['CVSAddress']      = self::STORES[ $store ];
			$form['shipping_method'] = WC()->session->get( 'chosen_shipping_methods' );
			$this->assert_fee( $zone, $fee, $form );
			$form['shipping_method'] = WC()->session->get( 'chosen_shipping_methods' );
		}

		$this->assert_fee( '金門', 160, [ 'CVSAddress' => self::STORES['金門'] ] + $form );
		$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['金門'][ self::CVS ], '金門', false, '110', '臺北市' ) );
	}

	/**
	 * @testdox 有 209：縣市選單關閉時前端不填郵遞區號，離島門市仍用離島的運費
	 */
	public function test_209_without_county_select(): void {
		$this->create_zones( [ '離島' => [ [ '209', '890' ], 160, 200 ] ] );
		foreach ( [ '金門', '連江' ] as $store ) {
			$this->open_checkout();
			$this->assert_fee( '離島', 160, $this->form( $this->rate_ids['本島'][ self::CVS ], $store ) );
			$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['離島'][ self::CVS ], '本島' ) );
			$this->assert_fee( '離島', 160, $this->form( $this->rate_ids['本島'][ self::CVS ], $store ) );
			$this->assert_fee( '本島', 60, $this->form( $this->rate_ids['離島'][ self::CVS ], $store, false ) );
		}
	}

	/**
	 * @testdox 有 209：南竿、北竿分區時依鄉鎮判斷
	 */
	public function test_209_township(): void {
		$this->create_zones(
			[
				'南竿' => [ [ '209' ], 200, 260 ],
				'北竿' => [ [ '210' ], 230, 290 ],
			]
		);
		$form = $this->form( $this->rate_ids['南竿'][ self::CVS ], '', true, '209', '連江縣' );
		$this->refresh( $form ); // 勾選離島，換到南竿區域.
		$form['CVSAddress'] = self::STORES['北竿'];
		$this->assert_fee( '北竿', 230, $form );
		$form['CVSAddress']      = self::STORES['連江'];
		$form['shipping_method'] = [ $this->chosen() ];
		$this->assert_fee( '南竿', 200, $form );
	}
}
