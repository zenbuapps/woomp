<?php
/**
 * 新版一頁式結帳（issue #194）
 *
 * 結帳流程設定（wc_woomp_setting_mode）選「新版一頁式結帳」（onepage_v2）才啟用；其他模式完全不受影響。
 *
 * 版面：桌機兩欄（左：填資料、付款方式、送出；右：sticky 訂單摘要），手機一欄、頂端可收合的訂單摘要。
 * 所有外掛掛在結帳頁的 hook 都照原本名稱呼叫，只是換位置排版（見 woocommerce/checkout-v2/）。
 *
 * 子選項「先選運送方式」（wc_woomp_setting_onepage_v2_ship_first）：
 * 聯絡資訊 → 運送方式 → 收件地址（只有宅配）→ 發票與備註 → 付款。
 *
 * @package Woomp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WooMP_Checkout_V2' ) ) {

	/**
	 * 新版一頁式結帳
	 */
	final class WooMP_Checkout_V2 {

		/**
		 * 結帳流程設定的選項值
		 */
		public const MODE = 'onepage_v2';

		/**
		 * 「先選運送方式」子選項
		 */
		public const SHIP_FIRST_OPTION = 'wc_woomp_setting_onepage_v2_ship_first';

		/**
		 * 數量調整的 wc-ajax endpoint 與 nonce action
		 */
		public const QTY_ACTION = 'woomp_checkout_cart_qty';

		/**
		 * 換成新版的 WooCommerce 版型 => woocommerce/checkout-v2/ 底下的檔名
		 */
		private const TEMPLATES = [
			'checkout/form-checkout.php' => 'form-checkout.php',
			'checkout/payment.php'       => 'payment.php',
			'checkout/review-order.php'  => 'review-order.php',
		];

		/**
		 * 收件地址欄位（「先選運送方式」時放在第 3 步，其餘帳單欄位放在「聯絡資訊」）
		 *
		 * 不含「寄送到離島區域」（billing_island）：選超商或門市自取時整個「收件地址」會隱藏，
		 * 但離島門市與離島運費仍要靠它勾選，所以留在「聯絡資訊」最後（issue #214）。
		 */
		private const ADDRESS_KEYS = [ 'billing_postcode', 'billing_state', 'billing_city', 'billing_address_1', 'billing_address_2' ];

		/**
		 * 註冊 hook（只在新版模式下註冊，其他模式完全不受影響）
		 *
		 * @return void
		 */
		public static function init(): void {
			if ( ! self::is_enabled() ) {
				return;
			}

			add_filter( 'wc_get_template', [ __CLASS__, 'locate_template' ], 100, 2 );
			add_action( 'wp', [ __CLASS__, 'remove_legacy_blocks' ] );
			add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 30 );
			add_action( 'wc_ajax_' . self::QTY_ACTION, [ __CLASS__, 'ajax_set_cart_item_qty' ] );
			add_filter( 'body_class', [ __CLASS__, 'body_class' ] );

			if ( self::is_ship_first() ) {
				add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'relax_address_fields' ], 100000 );
				add_filter( 'woocommerce_update_order_review_fragments', [ __CLASS__, 'shipping_methods_fragment' ], 5 );
				add_filter( 'woocommerce_cart_shipping_method_full_label', [ __CLASS__, 'shipping_method_label' ], 20, 2 );
			}
		}

		/**
		 * 是否啟用新版一頁式結帳
		 *
		 * @return bool
		 */
		public static function is_enabled(): bool {
			return self::MODE === get_option( 'wc_woomp_setting_mode' );
		}

		/**
		 * 是否啟用「先選運送方式」
		 *
		 * @return bool
		 */
		public static function is_ship_first(): bool {
			return self::is_enabled() && 'yes' === get_option( self::SHIP_FIRST_OPTION, 'no' );
		}

		/**
		 * 換成新版版型（woocommerce/checkout-v2/）
		 *
		 * 優先序 100，在 Woomp 舊版型（99）之後。order-pay 頁不換：它的付款區用 form-pay.php，不靠這三個版型。
		 *
		 * @param string $template      版型路徑.
		 * @param string $template_name 版型名稱.
		 * @return string
		 */
		public static function locate_template( $template, $template_name ) {
			if ( ! isset( self::TEMPLATES[ $template_name ] ) ) {
				return $template;
			}
			if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
				return $template;
			}
			$file = WOOMP_PLUGIN_DIR . 'woocommerce/checkout-v2/' . self::TEMPLATES[ $template_name ];
			return file_exists( $file ) ? $file : $template;
		}

		/**
		 * 拿掉新版不需要的區塊：結帳頁上方的購物車表格（商品、數量在訂單摘要裡）、上方的折價券列（改放進摘要）
		 *
		 * @return void
		 */
		public static function remove_legacy_blocks(): void {
			if ( ! self::is_checkout_page() ) {
				return;
			}
			remove_action( 'woocommerce_before_checkout_form', 'woocommerce_checkout_coupon_form', 10 );
		}

		/**
		 * 結帳頁 body 加上 class，方便佈景主題調整
		 *
		 * @param array $classes Body classes.
		 * @return array
		 */
		public static function body_class( $classes ) {
			if ( self::is_checkout_page() ) {
				$classes[] = 'woomp-checkout-v2';
			}
			return $classes;
		}

		/**
		 * 目前是否為結帳頁（不含 order-pay、order-received 等 endpoint）
		 *
		 * @return bool
		 */
		private static function is_checkout_page(): bool {
			return function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url();
		}

		/**
		 * 載入樣式與腳本
		 *
		 * @return void
		 */
		public static function enqueue_assets(): void {
			if ( ! self::is_checkout_page() ) {
				return;
			}
			wp_enqueue_style( 'woomp-checkout-v2', WOOMP_PLUGIN_URL . 'public/css/woomp-checkout-v2.css', [], self::asset_version( 'public/css/woomp-checkout-v2.css' ) );
			wp_enqueue_script( 'woomp-checkout-v2', WOOMP_PLUGIN_URL . 'public/js/woomp-checkout-v2.js', [ 'jquery', 'wc-checkout' ], self::asset_version( 'public/js/woomp-checkout-v2.js' ), true );
			wp_localize_script(
				'woomp-checkout-v2',
				'woompCheckoutV2',
				[
					'qtyUrl'    => WC_AJAX::get_endpoint( self::QTY_ACTION ),
					'qtyNonce'  => wp_create_nonce( self::QTY_ACTION ),
					'shipFirst' => self::is_ship_first() ? '1' : '',
					'i18n'      => [
						'show'     => __( '顯示訂單摘要', 'woomp' ),
						'hide'     => __( '收起訂單摘要', 'woomp' ),
						'qtyError' => __( '數量更新失敗，請重新整理頁面。', 'woomp' ),
					],
				]
			);
		}

		/**
		 * 靜態檔版本：外掛版本加檔案修改時間，更新外掛後瀏覽器不會拿到舊的快取
		 *
		 * @param string $relative_path 相對外掛根目錄的路徑.
		 * @return string
		 */
		private static function asset_version( string $relative_path ): string {
			$version = defined( 'WOOMP_VERSION' ) ? WOOMP_VERSION : '1';
			$mtime   = @filemtime( WOOMP_PLUGIN_DIR . $relative_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return $mtime ? $version . '.' . $mtime : $version;
		}

		// ------------------------------------------------------------------
		// 訂單摘要：數量加減、移除
		// ------------------------------------------------------------------

		/**
		 * 購物車項目是否不可改數量（訂閱續訂、升降級、重新訂閱）
		 *
		 * @param array $cart_item 購物車項目.
		 * @return bool
		 */
		public static function is_item_qty_locked( array $cart_item ): bool {
			$locked = isset( $cart_item['subscription_renewal'] ) || isset( $cart_item['subscription_switch'] ) || isset( $cart_item['subscription_resubscribe'] );
			if ( ! $locked && isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ) {
				$locked = $cart_item['data']->is_sold_individually();
			}
			/**
			 * 訂單摘要裡這個項目是否不可改數量。
			 *
			 * @param bool  $locked    是否不可改.
			 * @param array $cart_item 購物車項目.
			 */
			return (bool) apply_filters( 'woomp_checkout_v2_item_qty_locked', $locked, $cart_item );
		}

		/**
		 * 購物車項目可購買的最大數量（0 表示不限）
		 *
		 * @param WC_Product $product 商品.
		 * @return int
		 */
		public static function get_item_max_qty( WC_Product $product ): int {
			$max = (int) apply_filters( 'woocommerce_quantity_input_max', $product->get_max_purchase_quantity(), $product );
			return max( 0, $max );
		}

		/**
		 * wc-ajax：調整訂單摘要裡的數量（qty = 0 為移除）
		 *
		 * 只能改目前 session 購物車裡的項目；需要 nonce。改完重算金額，前端再觸發 update_checkout。
		 *
		 * @return void
		 */
		public static function ajax_set_cart_item_qty(): void {
			if ( ! check_ajax_referer( self::QTY_ACTION, 'security', false ) ) {
				wp_send_json_error( [ 'message' => __( '頁面已過期，請重新整理後再試。', 'woomp' ) ], 403 );
			}

			$cart = function_exists( 'WC' ) ? WC()->cart : null;
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- 上面已驗 nonce.
			$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
			$qty = isset( $_POST['qty'] ) && is_numeric( $_POST['qty'] ) ? (int) $_POST['qty'] : -1;
			// phpcs:enable

			$item = ( $cart && '' !== $key ) ? $cart->get_cart_item( $key ) : [];
			if ( ! $item || $qty < 0 ) {
				wp_send_json_error( [ 'message' => __( '找不到這個商品，請重新整理頁面。', 'woomp' ) ], 400 );
			}

			if ( 0 === $qty ) {
				$cart->remove_cart_item( $key );
			} else {
				/** @var WC_Product $product */
				$product = $item['data'];
				if ( self::is_item_qty_locked( $item ) ) {
					$qty = (int) $item['quantity'];
				}
				$max = self::get_item_max_qty( $product );
				if ( $max > 0 ) {
					$qty = min( $qty, $max );
				}
				if ( $qty !== (int) $item['quantity'] ) {
					// 跟 WooCommerce 購物車表單一樣，讓其他外掛有機會擋下（例如最小購買量）。
					$passed = apply_filters( 'woocommerce_update_cart_validation', true, $key, $item, $qty );
					if ( ! $passed ) {
						$message = self::pop_error_notices();
						wp_send_json_error( [ 'message' => '' !== $message ? $message : __( '無法更新數量。', 'woomp' ) ], 400 );
					}
					$cart->set_quantity( $key, $qty, true );
				}
			}

			$cart->calculate_totals();
			wp_send_json_success( [ 'empty' => $cart->is_empty() ] );
		}

		/**
		 * 取出並清掉錯誤通知（純文字）
		 *
		 * @return string
		 */
		private static function pop_error_notices(): string {
			$messages = [];
			foreach ( wc_get_notices( 'error' ) as $notice ) {
				$messages[] = wp_strip_all_tags( is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice );
			}
			wc_clear_notices();
			return trim( implode( ' ', array_filter( $messages ) ) );
		}

		// ------------------------------------------------------------------
		// 先選運送方式
		// ------------------------------------------------------------------

		/**
		 * 收件地址欄位（帳單欄位中屬於地址的部分）
		 *
		 * @return string[]
		 */
		public static function get_address_keys(): array {
			/**
			 * 「先選運送方式」時，放在「收件地址」步驟的帳單欄位。
			 *
			 * @param string[] $keys 欄位 key.
			 */
			return (array) apply_filters( 'woomp_checkout_v2_address_keys', self::ADDRESS_KEYS );
		}

		/**
		 * 依運送方式 id 分類
		 *
		 * @param string $rate_id 運送方式 id（例如 flat_rate:1、ry_ecpay_shipping_cvs_711:3）.
		 * @return string home／pickup／cvs
		 */
		public static function get_shipping_kind( string $rate_id ): string {
			$method_id = (string) strtok( $rate_id, ':' );
			if ( preg_match( '/cvs|c2c/i', $method_id ) ) {
				$kind = 'cvs';
			} elseif ( in_array( $method_id, [ 'local_pickup', 'pickup_location' ], true ) ) {
				$kind = 'pickup';
			} else {
				$kind = 'home';
			}
			/**
			 * 運送方式屬於宅配（home）、門市自取（pickup）或超商（cvs）。只有 home 需要收件地址。
			 *
			 * @param string $kind    home／pickup／cvs.
			 * @param string $rate_id 運送方式 id.
			 */
			return (string) apply_filters( 'woomp_checkout_v2_shipping_kind', $kind, $rate_id );
		}

		/**
		 * 這次選的運送方式分類（送出結帳、背景更新時用表單上的值，其餘用 session）
		 *
		 * @return string[]
		 */
		public static function get_chosen_shipping_kinds(): array {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- 只讀值決定欄位是否必填，WooCommerce 會驗 nonce.
			if ( isset( $_POST['shipping_method'] ) ) {
				$chosen = (array) wc_clean( wp_unslash( $_POST['shipping_method'] ) );
			} else {
				$chosen = ( function_exists( 'WC' ) && WC()->session ) ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
			}
			// phpcs:enable
			$kinds = [];
			foreach ( $chosen as $rate_id ) {
				if ( is_string( $rate_id ) && '' !== $rate_id ) {
					$kinds[] = self::get_shipping_kind( $rate_id );
				}
			}
			return $kinds;
		}

		/**
		 * 選門市自取或超商時，收件地址改不必填（伺服器端檢查）
		 *
		 * 優先序 100000：在 Woomp 的 set_shipping_field（10000）、RY 的 add_cvs_info（9999）之後。
		 * 只有全部都不是宅配才放寬；有任何一個宅配就照原本設定。
		 *
		 * @param array $fields 結帳欄位.
		 * @return array
		 */
		public static function relax_address_fields( $fields ) {
			if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
				return $fields;
			}
			$kinds = self::get_chosen_shipping_kinds();
			if ( ! $kinds || in_array( 'home', $kinds, true ) ) {
				return $fields;
			}
			foreach ( self::get_address_keys() as $key ) {
				if ( isset( $fields['billing'][ $key ] ) ) {
					$fields['billing'][ $key ]['required'] = false;
				}
			}
			// 門市自取不會用到運送地址；超商的取件人與門市欄位由 RY 管理，不動。
			if ( ! in_array( 'cvs', $kinds, true ) && isset( $fields['shipping'] ) && is_array( $fields['shipping'] ) ) {
				foreach ( $fields['shipping'] as $key => $field ) {
					$fields['shipping'][ $key ]['required'] = false;
				}
			}
			return $fields;
		}

		/**
		 * 輸出運送方式區塊（「先選運送方式」第 2 步；背景更新時整塊重畫）
		 *
		 * 呼叫順序與 WooCommerce 原本放在訂單摘要表格裡的一樣，超商選店按鈕（woocommerce_review_order_after_shipping）照常運作。
		 *
		 * @return void
		 */
		public static function render_shipping_methods(): void {
			$cart  = function_exists( 'WC' ) ? WC()->cart : null;
			$needs = $cart && $cart->needs_shipping() && $cart->show_shipping();
			$kinds = [];
			if ( $needs ) {
				foreach ( WC()->shipping()->get_packages() as $package ) {
					foreach ( array_keys( (array) ( $package['rates'] ?? [] ) ) as $rate_id ) {
						$kinds[ (string) $rate_id ] = self::get_shipping_kind( (string) $rate_id );
					}
				}
			}
			// data-kinds：前端依伺服器的分類（含 woomp_checkout_v2_shipping_kind filter）切換地址區塊.
			echo '<div class="woomp-co__ship" data-needs="' . ( $needs ? '1' : '0' ) . '" data-kinds="' . esc_attr( (string) wp_json_encode( (object) $kinds ) ) . '">';
			if ( $needs ) {
				echo '<table class="woomp-co__ship-table"><tbody>';
				do_action( 'woocommerce_review_order_before_shipping' );
				wc_cart_totals_shipping_html();
				do_action( 'woocommerce_review_order_after_shipping' );
				echo '</tbody></table>';
				echo '<p class="woomp-co__ship-note" data-for="pickup">' . esc_html__( '門市自取不用填地址，下單後我們會通知您取貨時間與地點。', 'woomp' ) . '</p>';
				echo '<p class="woomp-co__ship-note" data-for="cvs">' . esc_html__( '超商取貨不用填地址：請按「選擇超商門市」選好門市，取件人使用上方的姓名與電話。', 'woomp' ) . '</p>';
			}
			echo '</div>';
		}

		/**
		 * 運送方式卡片上的名稱：拿掉「名稱: 金額」的冒號，金額另外包一層靠右；不收運費的顯示「免費」
		 *
		 * 只改結帳頁（含背景更新），購物車頁等其他地方不變。
		 *
		 * @param string           $label  原本的標籤 HTML.
		 * @param WC_Shipping_Rate $method 運送方式.
		 * @return string
		 */
		public static function shipping_method_label( $label, $method ) {
			if ( ! ( $method instanceof WC_Shipping_Rate ) || ! ( self::is_checkout_page() || self::is_update_order_review() ) ) {
				return $label;
			}
			$title  = (string) $method->get_label();
			$prefix = '/^' . preg_quote( $title, '/' ) . '(?::\s*)?/u';
			// 其他外掛先改過標籤、開頭已不是名稱時不動，避免名稱重複或吃掉別人加的內容.
			if ( '' === $title || ! preg_match( $prefix, $label ) ) {
				return $label;
			}
			$rest = trim( (string) preg_replace( $prefix, '', $label, 1 ) );
			$cost = (float) $method->get_cost() + (float) array_sum( array_map( 'floatval', (array) $method->get_taxes() ) );
			if ( $cost > 0 ) {
				return esc_html( $title ) . ' <span class="woomp-ship-price">' . $rest . '</span>';
			}
			// 不收運費：WooCommerce 原本只有名稱，其他外掛附加的說明保留.
			return esc_html( $title ) . ( '' !== $rest ? ' ' . $rest : '' ) . ' <span class="woomp-ship-price">' . esc_html__( '免費', 'woomp' ) . '</span>';
		}

		/**
		 * 目前是否為結帳頁的背景更新（wc-ajax=update_order_review）
		 *
		 * @return bool
		 */
		private static function is_update_order_review(): bool {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷請求類型.
			return wp_doing_ajax() && isset( $_GET['wc-ajax'] ) && 'update_order_review' === sanitize_key( wp_unslash( $_GET['wc-ajax'] ) );
		}

		/**
		 * 背景更新時重畫運送方式區塊
		 *
		 * 優先序 5：要在 RY 的 shipping_choose_cvs_info（10）之前，RY 讀的超商地圖參數是重畫時才產生的。
		 *
		 * @param array $fragments Fragments.
		 * @return array
		 */
		public static function shipping_methods_fragment( $fragments ) {
			ob_start();
			self::render_shipping_methods();
			$fragments['.woomp-co__ship'] = ob_get_clean();
			return $fragments;
		}

		/**
		 * 訂單摘要裡的運費（「先選運送方式」時，運送方式選項在左邊，摘要只顯示金額）
		 *
		 * @return string HTML
		 */
		public static function get_summary_shipping_html(): string {
			if ( ! wc_get_chosen_shipping_method_ids() ) {
				return '—';
			}
			$cart = WC()->cart;
			if ( (float) $cart->get_shipping_total() > 0 ) {
				return wp_kses_post( $cart->get_cart_shipping_total() );
			}
			return esc_html__( '免運', 'woomp' );
		}

		/**
		 * 執行 action，但暫時拿掉 WooCommerce 自己輸出表單的 callback（WC_Checkout::checkout_form_billing／shipping）
		 *
		 * 「先選運送方式」把帳單／運送表單拆開自己輸出，其他外掛掛在同一個 action 的 callback 仍要照跑。
		 *
		 * @param string $hook   Action 名稱.
		 * @param string $method WC_Checkout 的方法名稱.
		 * @return void
		 */
		public static function do_action_without_core_form( string $hook, string $method ): void {
			$callback = [ WC()->checkout(), $method ];
			$priority = has_action( $hook, $callback );
			if ( false !== $priority ) {
				remove_action( $hook, $callback, $priority );
			}
			do_action( $hook );
			if ( false !== $priority ) {
				add_action( $hook, $callback, $priority );
			}
		}

		/**
		 * 把帳單欄位拆成「聯絡資訊」和「收件地址」
		 *
		 * @param array $billing 帳單欄位.
		 * @return array{0: array, 1: array} [ 聯絡資訊, 收件地址 ]
		 */
		public static function split_billing_fields( array $billing ): array {
			$address = array_intersect_key( $billing, array_flip( self::get_address_keys() ) );
			$contact = array_diff_key( $billing, $address );
			return [ $contact, $address ];
		}
	}
}

WooMP_Checkout_V2::init();
