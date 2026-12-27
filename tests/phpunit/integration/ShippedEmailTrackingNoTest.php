<?php
/**
 * 出貨信附上物流單號整合測試（issue #205）
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @group email
 * @group shipping
 */
class ShippedEmailTrackingNoTest extends WP_UnitTestCase {

	/** @var WC_Order[] */
	private $orders = [];

	/** @var string[] 測試建立的佈景主題範本 */
	private $theme_files = [];

	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'RY_ECPay_Shipping' ) ) {
			$this->markTestSkipped( 'ry-woocommerce-tools 未載入' );
		}
		reset_phpmailer_instance();
	}

	public function tearDown(): void {
		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}
		foreach ( $this->theme_files as $file ) {
			unlink( $file );
		}
		$this->orders      = [];
		$this->theme_files = [];
		wp_set_template_globals();
		wc_clear_template_cache();
		reset_phpmailer_instance();
		parent::tearDown();
	}

	public function provide_emails(): array {
		$cases = [];
		foreach ( [ 'wmp-shipped' => 'WMP_Shipped', 'wmp-in-transit' => 'RY_ECPay_Shipping_Email_Customer_CVS_Transporting' ] as $status => $class ) {
			foreach ( [ 'html', 'plain' ] as $type ) {
				$cases[ "$status $type" ] = [ $class, $status, $type ];
			}
		}
		return $cases;
	}

	/** 重新建立信件物件，讓設定生效 */
	private function email( string $class, array $settings = [] ): WC_Email {
		$ids = [
			'WMP_Shipped' => 'wmp_shipped',
			'RY_ECPay_Shipping_Email_Customer_CVS_Transporting' => 'ry_ecpay_shipping_customer_cvs_transporting',
		];
		update_option( 'woocommerce_' . $ids[ $class ] . '_settings', $settings );
		WC()->mailer();
		return new $class();
	}

	private function order( array $meta = [] ): WC_Order {
		$order = wc_create_order();
		$order->set_billing_email( 'customer@example.com' );
		$order->set_billing_first_name( '小明' );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$this->orders[] = $order;
		return wc_get_order( $order->get_id() );
	}

	private function content( WC_Email $email, WC_Order $order, string $type ): string {
		$email->object = $order;
		return 'html' === $type ? $email->get_content_html() : $email->get_content_plain();
	}

	private function all_numbers(): array {
		return [
			'_ecpay_shipping_info' => [
				'1' => [
					'ID'           => '1',
					'PaymentNo'    => 'D8877360',
					'ValidationNo' => '2846',
				],
				'2' => [
					'ID'          => '2',
					'PaymentNo'   => '',
					'BookingNote' => '100832485852',
				],
				'3' => [ 'ID' => '3' ],
			],
			'wmp_shipping_no'      => 'MANUAL<b>1</b>',
		];
	}

	/** @dataProvider provide_emails */
	public function test_預設關閉且內容與沒有單號的訂單相同( string $class, string $status, string $type ) {
		$email = $this->email( $class );
		$this->assertSame( 'no', $email->form_fields['show_shipping_no']['default'] );
		$this->assertSame( 'no', $email->get_option( 'show_shipping_no' ) );
		$this->assertStringContainsString( '信寄出後不會補上單號', $email->form_fields['show_shipping_no']['description'] );
		$this->assertStringNotContainsString( '覆寫', $email->form_fields['show_shipping_no']['description'] );

		$order   = $this->order( $this->all_numbers() );
		$content = $this->content( $email, $order, $type );
		$this->assertStringContainsString( '您訂購的商品已出貨。', $content );
		$this->assertStringNotContainsString( '物流單號', $content );
		$this->assertStringNotContainsString( 'D8877360', $content );

		// 開啟但沒有單號，內容與關閉時逐字相同。
		$order->delete_meta_data( '_ecpay_shipping_info' );
		$order->delete_meta_data( 'wmp_shipping_no' );
		$this->assertSame( $content, $this->content( $this->email( $class, [ 'show_shipping_no' => 'yes' ] ), $order, $type ) );
	}

	/** @dataProvider provide_emails */
	public function test_開啟後列出所有單號並跳脫( string $class, string $status, string $type ) {
		$email   = $this->email( $class, [ 'show_shipping_no' => 'yes' ] );
		$content = $this->content( $email, $this->order( $this->all_numbers() ), $type );
		$this->assertStringContainsString( '物流單號：D8877360 2846、100832485852、MANUAL&lt;b&gt;1&lt;/b&gt;', $content );
		$this->assertSame( 1, substr_count( $content, '物流單號' ) );
	}

	/** @dataProvider provide_emails */
	public function test_沒有可用單號時整行不顯示( string $class, string $status, string $type ) {
		$email = $this->email( $class, [ 'show_shipping_no' => 'yes' ] );
		foreach ( [ [], [ '_ecpay_shipping_info' => [ '3' => [ 'ID' => '3' ] ] ], [ '_ecpay_shipping_info' => 'broken' ], [ 'wmp_shipping_no' => ' ' ] ] as $meta ) {
			$this->assertStringNotContainsString( '物流單號', $this->content( $email, $this->order( $meta ), $type ) );
		}
	}

	/** @dataProvider provide_emails */
	public function test_改狀態時寄出的信含單號( string $class, string $status, string $type ) {
		$email                           = $this->email( $class, [ 'show_shipping_no' => 'yes', 'email_type' => $type ] );
		$original                        = WC()->mailer()->emails[ $class ] ?? null;
		WC()->mailer()->emails[ $class ] = $email;

		$order = $this->order( [ 'wmp_shipping_no' => 'MANUAL1' ] );
		$order->update_status( $status );
		WC()->mailer()->emails[ $class ] = $original;

		$found = false;
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			if ( false !== strpos( $mail['body'], '物流單號：MANUAL1' ) ) {
				$found = true;
				$this->assertSame( 'customer@example.com', $mail['to'][0][0] );
			}
		}
		$this->assertTrue( $found );
	}

	/** @dataProvider provide_emails */
	public function test_佈景主題覆寫的舊範本不出錯並提示( string $class, string $status, string $type ) {
		global $wp_stylesheet_path;
		wp_set_template_globals();
		wc_clear_template_cache();
		$name = 'customer-cvs-transporting.php';

		// 測試用佈景主題資料夾不可寫，改指到暫存資料夾。
		$wp_stylesheet_path = get_temp_dir() . 'woomp-theme-' . wp_generate_password( 8, false );
		$file               = $wp_stylesheet_path . '/woocommerce/emails/' . ( 'plain' === $type ? 'plain/' : '' ) . $name;
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, "<?php echo '舊範本' . \$order->get_id();" );
		$this->theme_files[] = $file;

		$email = $this->email( $class, [ 'show_shipping_no' => 'yes' ] );
		$order = $this->order( $this->all_numbers() );
		$this->assertStringContainsString( '佈景主題覆寫了這封信的範本', $email->form_fields['show_shipping_no']['description'] );
		$this->assertSame( '舊範本' . $order->get_id(), $this->content( $email, $order, $type ) );
	}

	public function test_其他程式沒有傳入單號時範本不出錯() {
		$html = wc_get_template_html(
			'emails/customer-cvs-transporting.php',
			[
				'order'              => $this->order( $this->all_numbers() ),
				'email_heading'      => '',
				'additional_content' => '',
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this->email( 'WMP_Shipped' ),
			],
			'',
			RY_WT_PLUGIN_DIR . 'templates/'
		);
		$this->assertStringNotContainsString( '物流單號', $html );
	}

	public function test_開關緊接在啟用下面() {
		$keys = array_keys( $this->email( 'WMP_Shipped' )->form_fields );
		$this->assertSame( [ 'enabled', 'show_shipping_no', 'subject' ], array_slice( $keys, 0, 3 ) );
	}
}
