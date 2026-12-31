<?php
/**
 * 離島超商運費：依門市所在縣市決定運送區域
 *
 * 選超商取貨時地址欄位是隱藏的，運送郵遞區號不代表實際送達地點：
 * - 勾「寄送到離島區域」時，前端固定把縣市選單設成 209（連江）。商店沒開放連江時選單會變成空的，
 *   郵遞區號也跟著變空，WooCommerce 就比對到本島運送區域，少收離島運費。
 * - 沒開「縣市／鄉鎮市下拉式選單」時，前端不會填郵遞區號，結果相同。
 *
 * 所以勾了離島、也選好離島門市時，在伺服器端計算運費前把包裹的目的地換成門市所在地的郵遞區號。
 * 還沒選門市、門市地址判斷不出離島縣市、該縣市沒有設定郵遞區號、或那個運送區域沒有這種超商時，維持原本的結果。
 * 只改計算用的包裹，不改顧客資料、訂單地址，也不改能不能送的判斷（WooMP_Checkout::get_island_cvs_error()）。
 *
 * @package Woomp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WooMP_Island_Shipping' ) ) {

	/**
	 * 離島超商運費
	 */
	final class WooMP_Island_Shipping {

		/**
		 * 這次結帳選的離島門市：包裹 key => [ 門市縣市, 運送方式 id, 門市地址 ]（WC session）
		 *
		 * 存在 session，調整數量、套用折價券等沒帶結帳表單的重算才會得到同一個運送區域。
		 */
		private const SESSION_KEY = 'woomp_island_cvs_stores';

		/**
		 * 結帳頁目前的運費是否換過運送區域（WC session）：true／LEFT／null
		 */
		private const MOVED_KEY = 'woomp_island_cvs_moved';

		/**
		 * 換過區，但購物車頁或區塊結帳已把運費換回來；結帳頁的畫面還停在換過的運送方式
		 */
		private const LEFT = 'left';

		/**
		 * 各離島鄉鎮的郵遞區號
		 */
		private const POSTCODES = [
			'金門縣' => [
				'金沙鎮' => '890',
				'金湖鎮' => '891',
				'金寧鄉' => '892',
				'金城鎮' => '893',
				'烈嶼鄉' => '894',
				'烏坵鄉' => '896',
			],
			'澎湖縣' => [
				'馬公市' => '880',
				'西嶼鄉' => '881',
				'望安鄉' => '882',
				'七美鄉' => '883',
				'白沙鄉' => '884',
				'湖西鄉' => '885',
			],
			'連江縣' => [
				'南竿鄉' => '209',
				'北竿鄉' => '210',
				'莒光鄉' => '211',
				'東引鄉' => '212',
			],
		];

		/**
		 * 這次請求開始前，運送區域是否由這裡換過
		 *
		 * @var bool
		 */
		private static $was_moved = false;

		/**
		 * 運送區域由這裡換過（或換回來）時，保留原本選的運送方式
		 *
		 * @var bool
		 */
		private static $keep_method = false;

		/**
		 * 這次請求已收到結帳表單
		 *
		 * @var bool
		 */
		private static $captured = false;

		/**
		 * 這次請求是背景更新（update_order_review）
		 *
		 * @var bool
		 */
		private static $reviewing = false;

		/**
		 * 正在試算換區後的運費，避免重複進入
		 *
		 * @var bool
		 */
		private static $checking = false;

		/**
		 * 這筆訂單不能用這種超商寄到所選離島時的說明
		 *
		 * @var string
		 */
		private static $blocked = '';

		/**
		 * 註冊 hook（只有 Woomp 管理離島運送的結帳模式）
		 *
		 * @return void
		 */
		public static function init(): void {
			if ( ! WooMP_Checkout::is_woomp_checkout_mode() ) {
				return;
			}
			add_action( 'woocommerce_checkout_update_order_review', [ __CLASS__, 'capture_order_review' ], 5 );
			add_filter( 'woocommerce_checkout_posted_data', [ __CLASS__, 'capture_posted_data' ], 100 );
			add_action( 'woocommerce_cart_emptied', [ __CLASS__, 'forget' ] );
			add_filter( 'woocommerce_cart_shipping_packages', [ __CLASS__, 'set_package_destination' ], 20 );
			add_action( 'template_redirect', [ __CLASS__, 'leave_checkout' ], 1 );
			add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_checkout' ], 10, 2 );
			add_filter( 'woocommerce_shipping_chosen_method', [ __CLASS__, 'keep_chosen_method' ], 20, 3 );
		}

		/**
		 * 背景更新（update_order_review）：記下表單上的選擇
		 *
		 * @param string|mixed $post_data 序列化的結帳表單.
		 * @return void
		 */
		public static function capture_order_review( $post_data ): void {
			$data = [];
			if ( is_string( $post_data ) ) {
				parse_str( $post_data, $data );
			}
			self::$reviewing = true;
			self::remember( $data );
		}

		/**
		 * 送出結帳：記下表單上的選擇（之後 WC_Checkout 才重算運費），不改資料
		 *
		 * @param array $data WC_Checkout::get_posted_data() 的結果.
		 * @return array
		 */
		public static function capture_posted_data( $data ) {
			if ( is_array( $data ) ) {
				self::remember( $data );
			}
			return $data;
		}

		/**
		 * 清掉記下的選擇
		 *
		 * @return void
		 */
		public static function forget(): void {
			if ( function_exists( 'WC' ) && WC()->session ) {
				WC()->session->set( self::SESSION_KEY, null );
				WC()->session->set( self::MOVED_KEY, null );
			}
		}

		/**
		 * 勾了離島時，記下各包裹選的離島門市在哪個縣市；其他情況一律清掉，不留前一個門市的結果
		 *
		 * @param array $data 結帳表單.
		 * @return void
		 */
		private static function remember( array $data ): void {
			if ( ! function_exists( 'WC' ) || ! WC()->session ) {
				return;
			}
			self::$captured = true;
			self::$blocked  = '';
			$stores         = [];
			if ( ! empty( $data['billing_island'] ) ) {
				foreach ( (array) ( $data['shipping_method'] ?? [] ) as $key => $rate_id ) {
					$address = is_string( $rate_id ) ? self::get_store_address( $rate_id, $data ) : '';
					$county  = WooMP_Checkout::get_island_county( $address );
					if ( '' !== $county ) {
						$stores[ $key ] = [ $county, $rate_id, $address ];
					}
				}
			}
			self::$was_moved = (bool) WC()->session->get( self::MOVED_KEY );
			WC()->session->set( self::MOVED_KEY, null );
			WC()->session->set( self::SESSION_KEY, $stores ? $stores : null );
		}

		/**
		 * 取得這個運送方式選的門市地址
		 *
		 * 綠界與 PayNow 在結帳頁就選好門市；其他運送方式回傳空字串（藍新、速買配結帳時還不知道門市）。
		 *
		 * @param string $rate_id 運送方式 id.
		 * @param array  $data    結帳表單.
		 * @return string
		 */
		private static function get_store_address( string $rate_id, array $data ): string {
			$field = '';
			if ( str_starts_with( $rate_id, 'ry_ecpay_shipping_cvs' ) ) {
				$field = 'CVSAddress';
			} elseif ( str_starts_with( $rate_id, 'paynow_shipping_c2c' ) || str_starts_with( $rate_id, 'woomp_paynow_shipping_c2c' ) ) {
				$field = 'paynow_storeaddress';
			}
			$address = '' !== $field ? ( $data[ $field ] ?? '' ) : '';
			return is_string( $address ) ? sanitize_text_field( $address ) : '';
		}

		/**
		 * 這次計算是否要套用記下的門市
		 *
		 * 門市只屬於傳統結帳頁：背景更新、送出、結帳頁本身，以及從結帳頁發出的 AJAX（調整數量、折價券）。
		 * 購物車頁、購物車頁的快速付款、區塊結帳（Store API）都沒有「寄送到離島區域」與門市欄位，不可帶到。
		 *
		 * @return bool
		 */
		private static function is_checkout_request(): bool {
			if ( self::$captured ) {
				return true;
			}
			if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || WC()->is_rest_api_request() ) {
				return false;
			}
			if ( wp_doing_ajax() ) {
				$page_id = url_to_postid( (string) wp_get_raw_referer() );
				if ( $page_id <= 0 || has_block( 'woocommerce/checkout', $page_id ) ) {
					return false;
				}
				$content = (string) get_post_field( 'post_content', $page_id );
				return wc_get_page_id( 'checkout' ) === $page_id || has_shortcode( $content, 'woocommerce_checkout' );
			}
			// 還不知道是哪一頁時先維持原狀，由 leave_checkout() 處理.
			if ( ! did_action( 'template_redirect' ) ) {
				return true;
			}
			return is_checkout() && ! has_block( 'woocommerce/checkout', get_queried_object_id() );
		}

		/**
		 * 打開購物車頁、區塊購物車或區塊結帳頁時，把離島門市的運費換回來
		 *
		 * 只處理會顯示運費的頁面：結帳途中瀏覽器還會送出其他請求（例如佈景主題缺檔的 404），
		 * 跟著重算會改掉結帳頁剛存好的選擇。
		 * 記下的門市不清掉，回到結帳頁（含重新整理、從門市地圖導回）仍然有效。
		 *
		 * @return void
		 */
		public static function leave_checkout(): void {
			if ( ! WC()->session || ! WC()->cart || true !== WC()->session->get( self::MOVED_KEY ) || ! is_page() || self::is_checkout_request() ) {
				return;
			}
			$page_id = get_queried_object_id();
			$content = (string) get_post_field( 'post_content', $page_id );
			if ( wc_get_page_id( 'cart' ) === $page_id || has_shortcode( $content, 'woocommerce_cart' )
				|| has_block( 'woocommerce/cart', $content ) || has_block( 'woocommerce/checkout', $content ) ) {
				WC()->cart->calculate_totals();
			}
		}

		/**
		 * 重新整理結帳頁時，是否要補回「寄送到離島區域」的勾選
		 *
		 * 門市由表單 POST 保留，勾選狀態不會；沒補回的話離島運費會變回本島。
		 *
		 * @return bool
		 */
		public static function should_restore_checkbox(): bool {
			if ( ! WooMP_Checkout::is_woomp_checkout_mode() || ! WC()->session || ! WC()->session->get( self::MOVED_KEY ) ) {
				return false;
			}
			$stores = WC()->session->get( self::SESSION_KEY );
			foreach ( [ 'CVSAddress', 'paynow_storeaddress' ] as $field ) {
				$address = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$county  = WooMP_Checkout::get_island_county( $address );
				if ( '' !== $county && is_array( $stores ) && in_array( $county, array_column( $stores, 0 ), true ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * 門市要用哪個郵遞區號計算運費
		 *
		 * 1. 該縣市沒有設定任何單一郵遞區號：回傳空字串，維持原本結果。
		 * 2. 看得出門市的鄉鎮，且該鄉鎮有設定（單一郵遞區號，或只涵蓋離島的範圍／萬用字元）：用鄉鎮的郵遞區號。
		 * 3. 其他：用該縣市排序最前面的運送區域所設定的郵遞區號，同一區取最小的。
		 *
		 * @param string $county  門市縣市.
		 * @param string $address 門市地址.
		 * @return string
		 */
		private static function get_store_postcode( string $county, string $address ): string {
			$codes    = self::POSTCODES[ $county ] ?? [];
			$town     = '';
			$literals = [];
			$ranges   = [];
			foreach ( $codes as $name => $code ) {
				if ( str_contains( $address, $county . $name ) ) {
					$town = $code;
				}
			}
			// get_zones() 的順序就是後台「運送區域」的排序，也是 WooCommerce 比對區域的順序.
			foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
				$in_zone = [];
				foreach ( $zone['zone_locations'] as $location ) {
					if ( 'postcode' !== $location->type ) {
						continue;
					}
					$code = trim( (string) $location->code );
					if ( in_array( $code, $codes, true ) ) {
						$in_zone[] = $code;
					} elseif ( preg_match( '/^(\d{3})\.\.\.(\d{3})$/', $code, $match ) ) {
						$ranges[] = [ (int) $match[1], (int) $match[2] ];
					} elseif ( preg_match( '/^(\d{2})\*$/', $code, $match ) ) {
						$ranges[] = [ (int) ( $match[1] . '0' ), (int) ( $match[1] . '9' ) ];
					}
				}
				sort( $in_zone );
				$literals = array_merge( $literals, $in_zone );
			}
			if ( ! $literals || '' === $town || in_array( $town, $literals, true ) ) {
				return $literals && '' !== $town ? $town : ( $literals[0] ?? '' );
			}
			foreach ( $ranges as list( $min, $max ) ) {
				// 209–219、880–899 沒有本島的郵遞區號；範圍超出時多半是本島設定，不當成離島.
				$island_only = ( $min >= 209 && $max <= 219 ) || ( $min >= 880 && $max <= 899 );
				if ( $island_only && $min <= (int) $town && (int) $town <= $max ) {
					return $town;
				}
			}
			return $literals[0];
		}

		/**
		 * 計算運費前，把選了離島門市的包裹換成門市所在地的郵遞區號
		 *
		 * @param array $packages 運送包裹.
		 * @return array
		 */
		public static function set_package_destination( $packages ) {
			if ( self::$checking ) {
				return $packages;
			}
			self::$keep_method = false;
			if ( ! is_array( $packages ) || ! function_exists( 'WC' ) || ! WC()->session ) {
				return $packages;
			}
			$stores = WC()->session->get( self::SESSION_KEY );
			if ( ! is_array( $stores ) || ! self::is_checkout_request() ) {
				$stores = [];
				if ( true === WC()->session->get( self::MOVED_KEY ) ) {
					self::$was_moved = true;
					WC()->session->set( self::MOVED_KEY, self::LEFT );
				}
			}
			$moved = false;

			// 有 209 的商店，前端已經填好離島郵遞區號，維持原本的行為.
			if ( $stores && in_array( '209', array_map( 'strval', ( new WooMP_Checkout() )->get_postcodes() ), true ) ) {
				$stores = [];
			}

			foreach ( $packages as $key => $package ) {
				if ( ! isset( $stores[ $key ] ) || 'TW' !== ( $package['destination']['country'] ?? '' ) ) {
					continue;
				}
				list( $county, $rate_id, $address ) = $stores[ $key ];
				$postcode                           = self::get_store_postcode( $county, $address );
				if ( '' === $postcode ) {
					continue;
				}
				$target                            = $package;
				$target['destination']['postcode'] = $postcode;
				$target['destination']['state']    = $county;
				$target['destination']['city']     = '';
				$method_id                         = (string) strtok( $rate_id, ':' );
				$zone                              = WC_Shipping_Zones::get_zone_matching_package( $target );
				// 本來就算在同一個運送區域時完全不動；那個區域沒有設定這種超商時也不動，否則顧客選不到超商.
				if ( $zone->get_id() === WC_Shipping_Zones::get_zone_matching_package( $package )->get_id()
					|| ! in_array( $method_id, wp_list_pluck( $zone->get_shipping_methods( true ), 'id' ), true ) ) {
					continue;
				}
				// 有設定，但這筆訂單不能用（例如運送類別不提供、有免運就隱藏其他方式）：換過去會變成宅配，改成留在原地並擋下說明.
				if ( ! self::has_rate( $target, $key, $method_id ) ) {
					self::block( $county, $rate_id );
					continue;
				}
				$packages[ $key ] = $target;
				$moved            = true;
			}

			self::$keep_method = $moved || self::$was_moved;
			// 訂閱商品會有好幾個購物車輪流計算，只記有換過的；清除由 remember() 處理.
			if ( $moved ) {
				WC()->session->set( self::MOVED_KEY, true );
			}
			return $packages;
		}

		/**
		 * 換到門市的運送區域後，是否還有同一種運送方式可用
		 *
		 * 用 WooCommerce 實際算出來的運費判斷，其他外掛隱藏運送方式時也適用。
		 * 算出來的結果 WooCommerce 會快取，接著正式計算時不會重算。
		 *
		 * @param array      $package   換過目的地的包裹.
		 * @param int|string $key       包裹 key.
		 * @param string     $method_id 運送方式 method id.
		 * @return bool
		 */
		private static function has_rate( array $package, $key, string $method_id ): bool {
			self::$checking = true;
			try {
				$result = WC()->shipping()->calculate_shipping_for_package( $package, $key );
			} finally {
				self::$checking = false;
			}
			foreach ( is_array( $result ) ? $result['rates'] : [] as $rate ) {
				if ( $rate instanceof WC_Shipping_Rate && $rate->get_method_id() === $method_id ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * 這筆訂單不能用這種超商寄到所選離島：記下說明，背景更新時顯示，送出時擋下
		 *
		 * 原因不一定是商品，也可能是商店「有免運就隱藏其他方式」，所以說明不寫是哪一種。
		 *
		 * @param string $county  門市縣市.
		 * @param string $rate_id 顧客選的運送方式 id.
		 * @return void
		 */
		private static function block( string $county, string $rate_id ): void {
			$title         = self::get_method_title( $rate_id );
			self::$blocked = sprintf(
				'離島超商：這筆訂單無法用%s寄到%s，請改選其他運送方式或本島門市',
				'' !== $title ? '「' . esc_html( $title ) . '」' : '這種超商',
				$county
			);
			if ( self::$reviewing && ! wc_has_notice( self::$blocked, 'error' ) ) {
				wc_add_notice( self::$blocked, 'error', [ 'id' => 'woomp_island_cvs' ] );
			}
		}

		/**
		 * 送出結帳時，用同一則說明擋下
		 *
		 * @param array    $data   結帳表單.
		 * @param WP_Error $errors 錯誤.
		 * @return void
		 */
		public static function validate_checkout( $data, $errors ): void {
			if ( '' !== self::$blocked && $errors instanceof WP_Error ) {
				$errors->add( 'woomp_island_cvs', self::$blocked, [ 'id' => 'woomp_island_cvs' ] ); // id 供前端在問題解決後移除訊息.
			}
		}

		/**
		 * 後台設定的運送方式名稱
		 *
		 * @param string $rate_id 運送方式 id.
		 * @return string
		 */
		private static function get_method_title( string $rate_id ): string {
			$method = WC_Shipping_Zones::get_shipping_method( absint( explode( ':', $rate_id )[1] ?? 0 ) );
			return $method ? trim( wp_strip_all_tags( (string) $method->get_title() ) ) : '';
		}

		/**
		 * 運送區域改變後，保留顧客選的運送方式
		 *
		 * WooCommerce 在運送區域改變時會切回新區域的第一個運送方式，前端接著會清掉已選的門市。
		 * 區域是門市決定的，門市若又被清掉，顧客會一直重選，所以改選新區域裡同一種運送方式：
		 * 先找名稱相同的，沒有就用第一個；連同一種都沒有才照原本的預設。
		 *
		 * @param string       $default_method 預設的運送方式 id.
		 * @param array        $rates          新區域的運送方式.
		 * @param string|mixed $chosen         原本選的運送方式 id.
		 * @return string
		 */
		public static function keep_chosen_method( $default_method, $rates, $chosen = '' ) {
			if ( ! self::$keep_method || ! is_string( $chosen ) || ! is_array( $rates ) ) {
				return $default_method;
			}
			if ( isset( $rates[ $chosen ] ) ) {
				return $chosen;
			}
			$method_id = strtok( $chosen, ':' );
			$title     = self::get_method_title( $chosen );
			$first     = '';
			foreach ( $rates as $rate_id => $rate ) {
				if ( ! $rate instanceof WC_Shipping_Rate || $rate->get_method_id() !== $method_id ) {
					continue;
				}
				if ( '' !== $title && self::get_method_title( (string) $rate_id ) === $title ) {
					return (string) $rate_id;
				}
				$first = '' === $first ? (string) $rate_id : $first;
			}
			return '' === $first ? $default_method : $first;
		}
	}
}

WooMP_Island_Shipping::init();
