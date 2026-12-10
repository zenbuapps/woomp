<?php
/**
 * 綠界超商條碼信件改用 Code 39 圖片（issue #162）
 *
 * 以前用 Google 網路字型畫條碼，多數信箱不載入字型，只看得到文字。
 * 現在由 /wc-api/woomp_barcode/ 輸出 PNG，網址帶 HMAC 簽章。
 *
 * @package Woomp\Tests\Integration
 */

/**
 * 綠界超商條碼信件測試
 *
 * @covers Woomp_Barcode
 * @covers WooMP_Email
 * @group email
 * @group ecpay
 */
class EcpayBarcodeEmailTest extends WP_UnitTestCase {

	/**
	 * 綠界回傳的三段條碼（取自測試站實際格式）
	 */
	private const BARCODES = [
		'_ecpay_barcode_Barcode1' => '151216A1F',
		'_ecpay_barcode_Barcode2' => '6763635024591681',
		'_ecpay_barcode_Barcode3' => '121615000000550',
	];

	/**
	 * Code 39 標準對照表（測試自備一份，用來獨立解碼產出的圖片）
	 *
	 * 依序為「線、空、線、空、線、空、線、空、線」，1 = 寬、0 = 窄。
	 */
	private const DECODE_TABLE = [
		'000110100' => '0',
		'100100001' => '1',
		'001100001' => '2',
		'101100000' => '3',
		'000110001' => '4',
		'100110000' => '5',
		'001110000' => '6',
		'000100101' => '7',
		'100100100' => '8',
		'001100100' => '9',
		'100001001' => 'A',
		'001001001' => 'B',
		'101001000' => 'C',
		'000011001' => 'D',
		'100011000' => 'E',
		'001011000' => 'F',
		'010000101' => '-',
		'110000100' => '.',
		'011000100' => ' ',
		'010101000' => '$',
		'010100010' => '/',
		'010001010' => '+',
		'000101010' => '%',
		'010010100' => '*',
	];

	/**
	 * 測試訂單
	 *
	 * @var WC_Order|null
	 */
	private $order;

	/**
	 * 原本的 $_GET
	 *
	 * @var array
	 */
	private $original_get = [];

	/**
	 * 設定測試環境
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce 未載入' );
		}

		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			$this->markTestSkipped( '測試環境沒有 GD' );
		}

		$this->original_get = $_GET;

		$this->order = wc_create_order();
		$this->order->set_billing_email( 'barcode-162@example.com' );
		$this->order->set_payment_method( 'ry_ecpay_barcode' );
		$this->order->set_payment_method_title( '綠界超商條碼' );
		foreach ( self::BARCODES as $key => $code ) {
			$this->order->update_meta_data( $key, $code );
		}
		$this->order->update_meta_data( '_ecpay_barcode_ExpireDate', '2026-12-17 23:59:00' );
		$this->order->save();
	}

	/**
	 * 清理測試環境
	 */
	public function tear_down(): void {
		$_GET = $this->original_get;
		remove_all_filters( 'woomp_barcode_image_supported' );
		remove_all_filters( 'woomp_barcode_exit' );
		remove_all_filters( 'woomp_barcode_clean_output_buffers' );

		if ( $this->order instanceof WC_Order ) {
			$this->order->delete( true );
		}

		parent::tear_down();
	}

	/**
	 * @testdox 圖片端點註冊在 woocommerce_api_woomp_barcode
	 */
	public function test_endpoint_is_registered() {
		$this->assertNotFalse( has_action( 'woocommerce_api_woomp_barcode', [ 'Woomp_Barcode', 'serve' ] ) );
	}

	/**
	 * @testdox HTML 信件：三段條碼都是帶有效簽章的圖片，下方保留文字號碼與訂單頁連結，不再載入 Google 字型
	 */
	public function test_html_email_contains_signed_barcode_images() {
		$html = $this->render_payment_info( false );

		$this->assertStringNotContainsString( 'fonts.googleapis.com', $html );
		$this->assertStringNotContainsString( 'free3of9', $html );

		preg_match_all( '/<img\b[^>]*\bsrc="([^"]+)"[^>]*>/', $html, $matches );
		$this->assertCount( 3, $matches[1], '三段條碼各一張圖片' );

		foreach ( array_values( self::BARCODES ) as $index => $code ) {
			$query = $this->get_query( html_entity_decode( $matches[1][ $index ] ) );

			$this->assertSame( $code, $query['code'] );
			$this->assertTrue( Woomp_Barcode::verify( $query['code'], $query['sig'] ), "{$code} 的簽章應有效" );
			$this->assertStringContainsString( 'alt="' . $code . '"', $matches[0][ $index ] );
			$this->assertStringContainsString( '>' . $code . '</div>', $html, '圖片下方保留文字號碼' );
		}

		$this->assert_order_link( $html );
	}

	/**
	 * @testdox 純文字信件：列出三段號碼、繳費期限與訂單頁網址，不含 HTML
	 */
	public function test_plain_text_email() {
		$text = $this->render_payment_info( true );

		$this->assertSame( strip_tags( $text ), $text );
		foreach ( self::BARCODES as $code ) {
			$this->assertStringContainsString( ': ' . $code, $text );
		}
		$this->assertStringContainsString( $this->order->get_checkout_order_received_url(), $text );
	}

	/**
	 * @testdox 主機沒有 GD 時信件只顯示文字號碼，不產生圖片也不出錯
	 */
	public function test_falls_back_to_text_without_gd() {
		add_filter( 'woomp_barcode_image_supported', '__return_false' );

		$html = $this->render_payment_info( false );

		$this->assertStringNotContainsString( '<img', $html );
		foreach ( self::BARCODES as $code ) {
			$this->assertStringContainsString( '>' . $code . '</div>', $html );
		}
		$this->assert_order_link( $html );
		$this->assertSame( '', Woomp_Barcode::get_image_url( '151216A1F' ) );
		$this->assertFalse( Woomp_Barcode::render_png( '151216A1F' ) );
	}

	/**
	 * @testdox 號碼缺漏或含 Code 39 不支援的字元時不產生圖片
	 */
	public function test_invalid_code_has_no_image() {
		$this->order->update_meta_data( '_ecpay_barcode_Barcode3', '' );
		$this->order->update_meta_data( '_ecpay_barcode_Barcode2', 'abc<b>' );
		$this->order->save();

		$html = $this->render_payment_info( false );

		preg_match_all( '/<img\b/', $html, $matches );
		$this->assertCount( 1, $matches[0] );
		$this->assertStringNotContainsString( '<b>', $html, '號碼要跳脫' );
	}

	/**
	 * @testdox 不是訂單保留通知信或不是超商條碼時不輸出付款資訊
	 */
	public function test_other_emails_are_untouched() {
		$this->assertSame( '', $this->render_payment_info( false, 'customer_processing_order' ) );

		$this->order->set_payment_method( 'cod' );
		$this->order->save();
		$this->assertSame( '', $this->render_payment_info( false ) );
	}

	/**
	 * @testdox PNG 內容為 *號碼*（起訖字元與號碼之間沒有空白），白底黑線，左右留靜區
	 */
	public function test_png_encodes_start_stop_without_spaces() {
		foreach ( [ '151216A1F', '6763635024591681', '121615000000550', '12-AB. $/+%' ] as $code ) {
			$png = Woomp_Barcode::render_png( $code );
			$this->assertIsString( $png );
			$this->assertSame( "\x89PNG", substr( $png, 0, 4 ) );

			$image = imagecreatefromstring( $png );
			$this->assertNotFalse( $image );

			$size = Woomp_Barcode::get_display_size( $code );
			$this->assertSame( $size['width'] * 2, imagesx( $image ), '圖片是顯示尺寸的 2 倍' );
			$this->assertSame( $size['height'] * 2, imagesy( $image ) );

			$runs = $this->get_runs( $image, (int) ( imagesy( $image ) / 2 ) );

			// 靜區：前後各 10 個窄線寬（2px）。
			$this->assertFalse( $runs[0]['bar'] );
			$this->assertSame( 20, $runs[0]['width'] );
			$last = $runs[ count( $runs ) - 1 ];
			$this->assertFalse( $last['bar'] );
			$this->assertSame( 20, $last['width'] );

			$this->assertSame( '*' . $code . '*', $this->decode_runs( array_slice( $runs, 1, -1 ) ) );
		}
	}

	/**
	 * @testdox 網址會編碼 + / $ % 空白，解析後簽章仍有效
	 */
	public function test_image_url_round_trip_with_special_characters() {
		$code  = '12-AB. $/+%';
		$query = $this->get_query( Woomp_Barcode::get_image_url( $code ) );

		$this->assertSame( $code, $query['code'] );
		$this->assertTrue( Woomp_Barcode::verify( $query['code'], $query['sig'] ) );
	}

	/**
	 * @testdox 號碼格式與簽章驗證
	 */
	public function test_code_validation_and_signature() {
		$this->assertTrue( Woomp_Barcode::is_valid_code( '151216A1F' ) );
		$this->assertFalse( Woomp_Barcode::is_valid_code( '' ) );
		$this->assertFalse( Woomp_Barcode::is_valid_code( 'abc' ), 'Code 39 只有大寫' );
		$this->assertFalse( Woomp_Barcode::is_valid_code( '*123*' ), '起訖字元由外掛加上' );
		$this->assertFalse( Woomp_Barcode::is_valid_code( str_repeat( '1', Woomp_Barcode::MAX_LENGTH + 1 ) ) );
		$this->assertFalse( Woomp_Barcode::is_valid_code( [ '123' ] ) );

		$signature = Woomp_Barcode::sign( '151216A1F' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $signature );
		$this->assertTrue( Woomp_Barcode::verify( '151216A1F', $signature ) );
		$this->assertFalse( Woomp_Barcode::verify( '151216A1E', $signature ), '換號碼要重簽' );
		$this->assertFalse( Woomp_Barcode::verify( '151216A1F', substr( $signature, 0, 31 ) ) );
		$this->assertFalse( Woomp_Barcode::verify( '151216A1F', strtoupper( $signature ) ) );
	}

	/**
	 * @testdox 端點：簽章錯誤、缺參數或參數為陣列一律 403，不產生圖片
	 */
	public function test_serve_rejects_invalid_requests() {
		$valid = Woomp_Barcode::sign( '151216A1F' );

		$cases = [
			'簽章錯誤'     => [
				'code' => '151216A1F',
				'sig'  => str_repeat( '0', 32 ),
			],
			'號碼被改'     => [
				'code' => '151216A1E',
				'sig'  => $valid,
			],
			'沒帶簽章'     => [ 'code' => '151216A1F' ],
			'沒帶參數'     => [],
			'參數為陣列'   => [
				'code' => [ '151216A1F' ],
				'sig'  => [ $valid ],
			],
			'不支援的字元' => [
				'code' => 'abc',
				'sig'  => Woomp_Barcode::sign( 'abc' ),
			],
		];

		foreach ( $cases as $label => $get ) {
			$this->assertSame( '403', $this->serve( $get ), $label );
		}
	}

	/**
	 * @testdox 端點：簽章正確時輸出 PNG；主機沒有 GD 時回 503
	 */
	public function test_serve_outputs_png_for_signed_code() {
		$get = [
			'code' => '151216A1F',
			'sig'  => Woomp_Barcode::sign( '151216A1F' ),
		];

		$this->assertSame( Woomp_Barcode::render_png( '151216A1F' ), $this->serve( $get ) );

		add_filter( 'woomp_barcode_image_supported', '__return_false' );
		$this->assertSame( '503', $this->serve( $get ) );
	}

	/**
	 * 信件附上訂單頁連結（供圖片被擋時出示或列印）
	 *
	 * @param string $html 信件內容。
	 * @return void
	 */
	private function assert_order_link( $html ) {
		$this->assertSame( 1, preg_match( '/<a href="([^"]+)"[^>]*>訂單頁面<\/a>/', $html, $match ) );
		$this->assertSame( $this->order->get_checkout_order_received_url(), html_entity_decode( $match[1] ) );
	}

	/**
	 * 執行 WooMP_Email::add_payment_info() 並取得輸出
	 *
	 * @param bool   $plain_text 是否為純文字信件。
	 * @param string $email_id   信件 ID。
	 * @return string
	 */
	private function render_payment_info( $plain_text, $email_id = 'customer_on_hold_order' ) {
		$email     = new stdClass();
		$email->id = $email_id;
		$order     = wc_get_order( $this->order->get_id() );

		ob_start();
		( new WooMP_Email() )->add_payment_info( $order, false, $plain_text, $email );
		return (string) ob_get_clean();
	}

	/**
	 * 呼叫圖片端點並取得輸出
	 *
	 * @param array $get 模擬的 $_GET。
	 * @return string
	 */
	private function serve( array $get ) {
		add_filter( 'woomp_barcode_exit', '__return_false' );
		add_filter( 'woomp_barcode_clean_output_buffers', '__return_false' );
		$_GET = $get;

		ob_start();
		Woomp_Barcode::serve();
		return (string) ob_get_clean();
	}

	/**
	 * 解析網址的查詢參數
	 *
	 * @param string $url 網址。
	 * @return array
	 */
	private function get_query( $url ) {
		$query = [];
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * 讀取一列像素，轉成連續的線／空白寬度
	 *
	 * @param GdImage|resource $image 圖片。
	 * @param int              $y     列。
	 * @return array<int, array{bar:bool, width:int}>
	 */
	private function get_runs( $image, $y ) {
		$runs = [];
		for ( $x = 0, $width = imagesx( $image ); $x < $width; $x++ ) {
			$rgb = imagecolorsforindex( $image, imagecolorat( $image, $x, $y ) );
			$this->assertContains( [ $rgb['red'], $rgb['green'], $rgb['blue'] ], [ [ 0, 0, 0 ], [ 255, 255, 255 ] ], '只能有純黑與純白' );

			$bar = 0 === $rgb['red'];
			if ( $runs && $runs[ count( $runs ) - 1 ]['bar'] === $bar ) {
				++$runs[ count( $runs ) - 1 ]['width'];
			} else {
				$runs[] = [
					'bar'   => $bar,
					'width' => 1,
				];
			}
		}
		return $runs;
	}

	/**
	 * 把線／空白寬度解回字元（每字元 9 個元素，字元之間一個窄空白）
	 *
	 * @param array<int, array{bar:bool, width:int}> $runs 不含靜區的線與空白。
	 * @return string
	 */
	private function decode_runs( array $runs ) {
		$narrow = min( array_column( $runs, 'width' ) );
		$text   = '';

		for ( $i = 0, $count = count( $runs ); $i < $count; $i += 10 ) {
			$pattern = '';
			for ( $j = 0; $j < 9; $j++ ) {
				$this->assertArrayHasKey( $i + $j, $runs, '字元的線條數不足' );
				$pattern .= $runs[ $i + $j ]['width'] > $narrow ? '1' : '0';
			}
			$this->assertArrayHasKey( $pattern, self::DECODE_TABLE, "無法辨識的圖樣 {$pattern}" );
			$text .= self::DECODE_TABLE[ $pattern ];

			if ( isset( $runs[ $i + 9 ] ) ) {
				$this->assertFalse( $runs[ $i + 9 ]['bar'] );
				$this->assertSame( $narrow, $runs[ $i + 9 ]['width'], '字元之間是一個窄空白' );
			}
		}

		return $text;
	}
}
