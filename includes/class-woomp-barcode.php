<?php
/**
 * Code 39 條碼圖片
 *
 * 綠界超商條碼的訂單保留通知信以前用 Google 網路字型（Libre Barcode 39 Text）畫條碼，
 * 多數信箱不載入外部字型，只會顯示文字，顧客到超商無法刷（issue #162）。
 * 改由外掛產生 Code 39 PNG，信件以 <img> 引用。
 *
 * 圖片網址為 /wc-api/woomp_barcode/?code=…&sig=…，簽章是以站台 AUTH 金鑰算的 HMAC，
 * 只有站台自己簽過的號碼才能產生圖片，避免被當成任意條碼產生器。
 *
 * @package Woomp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Woomp_Barcode' ) ) {
	/**
	 * Code 39 條碼圖片（GD）
	 */
	final class Woomp_Barcode {

		/** WooCommerce API 名稱（/wc-api/woomp_barcode/） */
		public const API_REQUEST = 'woomp_barcode';

		/** 號碼長度上限（綠界超商條碼最長 16 碼），限制圖片寬度 */
		public const MAX_LENGTH = 32;

		/** 圖片中窄線寬度（px）；以 2 倍解析度輸出，信件中以一半寬度顯示 */
		private const MODULE_PX = 2;

		/** 寬線為窄線的倍數（Code 39 規範 2～3 倍，取 3 倍最好刷） */
		private const WIDE_RATIO = 3;

		/** 左右靜區寬度（窄線倍數，規範至少 10 倍） */
		private const QUIET_MODULES = 10;

		/** 圖片高度（px，顯示高度為一半） */
		private const HEIGHT_PX = 100;

		/** 簽章版本前綴 */
		private const SIGNATURE_CONTEXT = 'woomp-barcode-v1|';

		/**
		 * Code 39 字元對照表：依序為「線、空、線、空、線、空、線、空、線」，n = 窄、w = 寬
		 */
		private const PATTERNS = [
			'0' => 'nnnwwnwnn',
			'1' => 'wnnwnnnnw',
			'2' => 'nnwwnnnnw',
			'3' => 'wnwwnnnnn',
			'4' => 'nnnwwnnnw',
			'5' => 'wnnwwnnnn',
			'6' => 'nnwwwnnnn',
			'7' => 'nnnwnnwnw',
			'8' => 'wnnwnnwnn',
			'9' => 'nnwwnnwnn',
			'A' => 'wnnnnwnnw',
			'B' => 'nnwnnwnnw',
			'C' => 'wnwnnwnnn',
			'D' => 'nnnnwwnnw',
			'E' => 'wnnnwwnnn',
			'F' => 'nnwnwwnnn',
			'G' => 'nnnnnwwnw',
			'H' => 'wnnnnwwnn',
			'I' => 'nnwnnwwnn',
			'J' => 'nnnnwwwnn',
			'K' => 'wnnnnnnww',
			'L' => 'nnwnnnnww',
			'M' => 'wnwnnnnwn',
			'N' => 'nnnnwnnww',
			'O' => 'wnnnwnnwn',
			'P' => 'nnwnwnnwn',
			'Q' => 'nnnnnnwww',
			'R' => 'wnnnnnwwn',
			'S' => 'nnwnnnwwn',
			'T' => 'nnnnwnwwn',
			'U' => 'wwnnnnnnw',
			'V' => 'nwwnnnnnw',
			'W' => 'wwwnnnnnn',
			'X' => 'nwnnwnnnw',
			'Y' => 'wwnnwnnnn',
			'Z' => 'nwwnwnnnn',
			'-' => 'nwnnnnwnw',
			'.' => 'wwnnnnwnn',
			' ' => 'nwwnnnwnn',
			'$' => 'nwnwnwnnn',
			'/' => 'nwnwnnnwn',
			'+' => 'nwnnnwnwn',
			'%' => 'nnnwnwnwn',
			'*' => 'nwnnwnwnn',
		];

		/**
		 * 註冊圖片端點
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'woocommerce_api_' . self::API_REQUEST, [ __CLASS__, 'serve' ] );
		}

		/**
		 * 主機是否能產生 PNG（需要 GD）
		 *
		 * @return bool
		 */
		public static function is_supported() {
			$supported = true;
			foreach ( [ 'imagecreate', 'imagecolorallocate', 'imagefilledrectangle', 'imagepng' ] as $gd_function ) {
				$supported = $supported && function_exists( $gd_function );
			}

			/**
			 * 是否產生條碼圖片。回傳 false 時信件只顯示文字號碼。
			 *
			 * @param bool $supported 主機有 GD 時為 true。
			 */
			return (bool) apply_filters( 'woomp_barcode_image_supported', $supported );
		}

		/**
		 * 號碼是否能以 Code 39（非 Full ASCII）表示
		 *
		 * @param mixed $code 號碼。
		 * @return bool
		 */
		public static function is_valid_code( $code ) {
			if ( ! is_string( $code ) || '' === $code || strlen( $code ) > self::MAX_LENGTH ) {
				return false;
			}

			return 1 === preg_match( '/^[0-9A-Z\-. $\/+%]+$/', $code );
		}

		/**
		 * 號碼簽章
		 *
		 * @param string $code 號碼。
		 * @return string
		 */
		public static function sign( $code ) {
			return substr( hash_hmac( 'sha256', self::SIGNATURE_CONTEXT . $code, wp_salt( 'auth' ) ), 0, 32 );
		}

		/**
		 * 驗證號碼簽章
		 *
		 * @param mixed $code      號碼。
		 * @param mixed $signature 簽章。
		 * @return bool
		 */
		public static function verify( $code, $signature ) {
			if ( ! self::is_valid_code( $code ) || ! is_string( $signature ) || 32 !== strlen( $signature ) ) {
				return false;
			}

			return hash_equals( self::sign( $code ), $signature );
		}

		/**
		 * 條碼圖片網址；主機不支援或號碼不合法時回傳空字串
		 *
		 * @param string $code 號碼（不含起訖字元 *）。
		 * @return string
		 */
		public static function get_image_url( $code ) {
			if ( ! self::is_supported() || ! self::is_valid_code( $code ) || ! function_exists( 'WC' ) ) {
				return '';
			}

			// 號碼可能含 + / $ % 空白，一律編碼後再放進網址。
			return add_query_arg(
				[
					'code' => rawurlencode( $code ),
					'sig'  => self::sign( $code ),
				],
				WC()->api_request_url( self::API_REQUEST )
			);
		}

		/**
		 * 信件中顯示的尺寸（CSS px）
		 *
		 * @param string $code 號碼。
		 * @return array{width:int,height:int}
		 */
		public static function get_display_size( $code ) {
			if ( ! self::is_valid_code( $code ) ) {
				return [
					'width'  => 0,
					'height' => 0,
				];
			}

			return [
				'width'  => (int) ( self::get_total_modules( $code ) * self::MODULE_PX / 2 ),
				'height' => (int) ( self::HEIGHT_PX / 2 ),
			];
		}

		/**
		 * 產生 Code 39 PNG（內容自動加上起訖字元 *，前後留靜區，白底黑線）
		 *
		 * @param string $code 號碼（不含起訖字元 *）。
		 * @return string|false PNG 二進位內容；號碼不合法或主機不支援時回傳 false。
		 */
		public static function render_png( $code ) {
			if ( ! self::is_supported() || ! self::is_valid_code( $code ) ) {
				return false;
			}

			$width = self::get_total_modules( $code ) * self::MODULE_PX;
			$image = imagecreate( $width, self::HEIGHT_PX );
			if ( false === $image ) {
				return false;
			}

			// imagecreate() 的第一個顏色即為背景色。
			imagecolorallocate( $image, 255, 255, 255 );
			$black = imagecolorallocate( $image, 0, 0, 0 );

			$x = self::QUIET_MODULES * self::MODULE_PX;
			foreach ( self::get_elements( $code ) as $element ) {
				$element_width = $element['modules'] * self::MODULE_PX;
				if ( $element['bar'] ) {
					imagefilledrectangle( $image, $x, 0, $x + $element_width - 1, self::HEIGHT_PX - 1, $black );
				}
				$x += $element_width;
			}

			ob_start();
			$ok  = imagepng( $image, null, 9 );
			$png = ob_get_clean();

			return ( $ok && is_string( $png ) && '' !== $png ) ? $png : false;
		}

		/**
		 * /wc-api/woomp_barcode/ 端點：驗證簽章後輸出 PNG
		 *
		 * @return void
		 */
		public static function serve() {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 公開圖片網址，以 HMAC 簽章驗證。
			$code      = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wp_unslash( $_GET['code'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 下一行以白名單驗證。
			$signature = isset( $_GET['sig'] ) && is_string( $_GET['sig'] ) ? sanitize_key( wp_unslash( $_GET['sig'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			if ( ! self::verify( $code, $signature ) ) {
				self::send_error( 403 );
				return;
			}

			if ( ! self::is_supported() ) {
				self::send_error( 503 );
				return;
			}

			$png = self::render_png( $code );
			if ( false === $png ) {
				self::send_error( 500 );
				return;
			}

			// WooCommerce 的 wc-api 會先開 output buffer，結束時丟掉；這裡自己輸出後結束請求。
			self::clean_output_buffers();
			if ( ! headers_sent() ) {
				status_header( 200 );
				header( 'Content-Type: image/png' );
				header( 'Content-Length: ' . strlen( $png ) );
				// 同一組號碼與簽章的內容固定不變，允許信箱圖片代理與瀏覽器長期快取。
				header( 'Cache-Control: public, max-age=31536000, immutable' );
				header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + YEAR_IN_SECONDS ) . ' GMT' );
				header_remove( 'Pragma' );
				header( 'X-Content-Type-Options: nosniff' );
				header( 'X-Robots-Tag: noindex' );
			}
			echo $png; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PNG 二進位內容。
			self::terminate();
		}

		/**
		 * 回傳錯誤狀態（不輸出圖片）
		 *
		 * @param int $status HTTP 狀態碼。
		 * @return void
		 */
		private static function send_error( $status ) {
			self::clean_output_buffers();
			if ( ! headers_sent() ) {
				status_header( $status );
				nocache_headers();
				header( 'Content-Type: text/plain; charset=utf-8' );
				header( 'X-Robots-Tag: noindex' );
			}
			echo esc_html( (string) $status );
			self::terminate();
		}

		/**
		 * 清掉尚未送出的輸出（例如 wc-api 開的 buffer），避免混進 PNG
		 *
		 * @return void
		 */
		private static function clean_output_buffers() {
			/**
			 * 是否清除既有的 output buffer。測試時回傳 false 以便擷取輸出。
			 *
			 * @param bool $clean 預設 true。
			 */
			if ( ! apply_filters( 'woomp_barcode_clean_output_buffers', true ) ) {
				return;
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
		}

		/**
		 * 結束請求；測試時可用 woomp_barcode_exit filter 關掉
		 *
		 * @return void
		 */
		private static function terminate() {
			/**
			 * 輸出條碼圖片或錯誤後是否結束請求。
			 *
			 * @param bool $exit 預設 true。
			 */
			if ( apply_filters( 'woomp_barcode_exit', true ) ) {
				exit;
			}
		}

		/**
		 * 條碼總寬度（窄線單位，含左右靜區）
		 *
		 * @param string $code 號碼。
		 * @return int
		 */
		private static function get_total_modules( $code ) {
			$modules = self::QUIET_MODULES * 2;
			foreach ( self::get_elements( $code ) as $element ) {
				$modules += $element['modules'];
			}

			return $modules;
		}

		/**
		 * 依序列出每一條線與空白（不含靜區）
		 *
		 * @param string $code 號碼（不含起訖字元 *）。
		 * @return array<int, array{bar:bool, modules:int}>
		 */
		private static function get_elements( $code ) {
			$characters = str_split( '*' . $code . '*' );
			$last_index = count( $characters ) - 1;
			$elements   = [];

			foreach ( $characters as $index => $character ) {
				$pattern = self::PATTERNS[ $character ];
				for ( $i = 0; $i < 9; $i++ ) {
					$elements[] = [
						'bar'     => 0 === $i % 2,
						'modules' => 'w' === $pattern[ $i ] ? self::WIDE_RATIO : 1,
					];
				}
				// 字元之間以一個窄空白分隔。
				if ( $index < $last_index ) {
					$elements[] = [
						'bar'     => false,
						'modules' => 1,
					];
				}
			}

			return $elements;
		}
	}

	Woomp_Barcode::init();
}
