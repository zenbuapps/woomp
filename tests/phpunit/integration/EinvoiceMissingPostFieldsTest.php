<?php
/**
 * 電子發票：POST 欄位未送出時不可出現 Undefined array key warning（issue #186）
 *
 * 綠界、ezPay 後台開立／更新發票，以及立吉富結帳儲存發票欄位時，
 * 以前直接讀 `$_POST[ $key ]`，欄位沒送出就會有 warning。驗證：
 * - 欄位缺少時以空字串處理（phpunit.xml.dist 會把 warning 轉成例外，缺欄位就會失敗）
 * - 存入訂單的 meta 與修正前相同：有值時照舊 sanitize，缺少的欄位存空字串
 *   （修正前 `sanitize_text_field( null )` 也是空字串）
 *
 * @package Woomp\Tests\Integration
 */

final class EinvoiceMissingPostFieldsTest extends WP_UnitTestCase {

	/**
	 * 測試前的 $_POST。
	 *
	 * @var array<string,mixed>
	 */
	private $original_post;

	public function set_up(): void {
		parent::set_up();
		$this->original_post = $_POST;
	}

	public function tear_down(): void {
		$_POST = $this->original_post;
		parent::tear_down();
	}

	private function create_order(): WC_Order {
		$order = wc_create_order();
		$order->save();
		return $order;
	}

	public function test_ecpay_update_invoice_data_with_missing_fields(): void {
		if ( ! class_exists( '\WOOMPECPAYINVOICE\ShopOrder\Ajax' ) ) {
			$this->markTestSkipped( '綠界電子發票模組未載入' );
		}
		$order = $this->create_order();
		$_POST = [
			'orderId'         => (string) $order->get_id(),
			'_invoice_type'   => 'individual',
			'_invoice_carrier' => '/ABC+123',
		];

		$ajax = new \WOOMPECPAYINVOICE\ShopOrder\Ajax();
		$this->assertTrue( $ajax->update_invoice_data() );

		$saved = wc_get_order( $order->get_id() )->get_meta( '_ecpay_invoice_data' );
		$this->assertSame(
			[
				'_invoice_type'         => 'individual',
				'_invoice_individual'   => '',
				'_invoice_carrier'      => '/ABC+123',
				'_invoice_company_name' => '',
				'_invoice_tax_id'       => '',
				'_invoice_donate'       => '',
			],
			$saved
		);
	}

	public function test_ecpay_update_invoice_data_with_all_fields_is_unchanged(): void {
		if ( ! class_exists( '\WOOMPECPAYINVOICE\ShopOrder\Ajax' ) ) {
			$this->markTestSkipped( '綠界電子發票模組未載入' );
		}
		$order = $this->create_order();
		$_POST = [
			'orderId'               => (string) $order->get_id(),
			'_invoice_type'         => 'company',
			'_invoice_individual'   => ' 雲端發票 ',
			'_invoice_carrier'      => '',
			'_invoice_company_name' => '<b>測試公司</b>',
			'_invoice_tax_id'       => '12345678',
			'_invoice_donate'       => '168001',
		];

		$ajax = new \WOOMPECPAYINVOICE\ShopOrder\Ajax();
		$this->assertTrue( $ajax->update_invoice_data() );

		$saved = wc_get_order( $order->get_id() )->get_meta( '_ecpay_invoice_data' );
		$this->assertSame(
			[
				'_invoice_type'         => 'company',
				'_invoice_individual'   => '雲端發票',
				'_invoice_carrier'      => '',
				'_invoice_company_name' => '測試公司',
				'_invoice_tax_id'       => '12345678',
				'_invoice_donate'       => '168001',
			],
			$saved
		);
	}

	public function test_ezpay_update_invoice_data_with_missing_fields(): void {
		if ( ! class_exists( '\WOOMPEZPAYINVOICE\ShopOrder\Ajax' ) ) {
			$this->markTestSkipped( 'ezPay 電子發票模組未載入' );
		}
		$order = $this->create_order();
		$_POST = [
			'orderId'                   => (string) $order->get_id(),
			'_ezpay_invoice_type'       => 'individual',
			'_ezpay_invoice_individual' => '手機條碼',
			'_ezpay_invoice_carrier'    => '/ABC+123',
		];

		$ajax = new \WOOMPEZPAYINVOICE\ShopOrder\Ajax();
		$this->assertTrue( $ajax->update_invoice_data() );

		$saved = wc_get_order( $order->get_id() )->get_meta( '_ezpay_invoice_data' );
		$this->assertSame(
			[
				'_ezpay_invoice_type'         => 'individual',
				'_ezpay_invoice_individual'   => '手機條碼',
				'_ezpay_invoice_carrier'      => '/ABC+123',
				'_ezpay_invoice_company_name' => '',
				'_ezpay_invoice_tax_id'       => '',
				'_ezpay_invoice_donate'       => '',
			],
			$saved
		);
	}

	public function test_ajax_update_without_order_id_fails_without_warning(): void {
		if ( ! class_exists( '\WOOMPEZPAYINVOICE\ShopOrder\Ajax' ) || ! class_exists( '\WOOMPECPAYINVOICE\ShopOrder\Ajax' ) ) {
			$this->markTestSkipped( '電子發票模組未載入' );
		}
		$_POST = [];

		$this->assertFalse( ( new \WOOMPECPAYINVOICE\ShopOrder\Ajax() )->update_invoice_data() );
		$this->assertFalse( ( new \WOOMPEZPAYINVOICE\ShopOrder\Ajax() )->update_invoice_data() );
	}

	public function test_paynow_checkout_without_einvoice_fields(): void {
		if ( ! class_exists( 'Paynow_Einvoice' ) ) {
			$this->markTestSkipped( 'PayNow 電子發票模組未載入' );
		}
		$order = $this->create_order();
		$_POST = [];

		$einvoice = new Paynow_Einvoice();
		$einvoice->paynow_validate_einvoice_fields();
		$this->assertSame( 0, wc_notice_count( 'error' ) );

		$einvoice->paynow_update_order_einvoice_data( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		// 修正前：sanitize_text_field( null ) 為空字串，載具類型一律寫入，其餘空值略過。
		$this->assertTrue( $order->meta_exists( '_paynow_ei_carrier_type' ) );
		$this->assertSame( '', $order->get_meta( '_paynow_ei_carrier_type' ) );
		foreach ( [ 'issue_type', 'buyer_name', 'ubn', 'carrier_num', 'donate_org' ] as $field ) {
			$this->assertFalse( $order->meta_exists( "_paynow_ei_{$field}" ), "_paynow_ei_{$field} 不應寫入" );
		}
	}

	public function test_paynow_checkout_with_einvoice_fields_is_unchanged(): void {
		if ( ! class_exists( 'Paynow_Einvoice' ) ) {
			$this->markTestSkipped( 'PayNow 電子發票模組未載入' );
		}
		$order = $this->create_order();
		$_POST = [
			'paynow_ei_issue_type'   => 'b2b',
			'paynow_ei_carrier_type' => 'ei_carrier_type_mobile_code',
			'paynow_ei_buyer_name'   => '測試公司',
			'paynow_ei_ubn'          => '12345678',
		];

		$einvoice = new Paynow_Einvoice();
		$einvoice->paynow_validate_einvoice_fields();
		$this->assertSame( 0, wc_notice_count( 'error' ) );

		$einvoice->paynow_update_order_einvoice_data( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'b2b', $order->get_meta( '_paynow_ei_issue_type' ) );
		$this->assertSame( 'ei_carrier_type_mobile_code', $order->get_meta( '_paynow_ei_carrier_type' ) );
		$this->assertSame( '測試公司', $order->get_meta( '_paynow_ei_buyer_name' ) );
		$this->assertSame( '12345678', $order->get_meta( '_paynow_ei_ubn' ) );
		$this->assertFalse( $order->meta_exists( '_paynow_ei_carrier_num' ) );
	}

	public function test_paynow_b2b_without_buyer_fields_adds_notice(): void {
		if ( ! class_exists( 'Paynow_Einvoice' ) ) {
			$this->markTestSkipped( 'PayNow 電子發票模組未載入' );
		}
		$_POST = [ 'paynow_ei_issue_type' => 'b2b' ];

		( new Paynow_Einvoice() )->paynow_validate_einvoice_fields();
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		wc_clear_notices();
	}
}
