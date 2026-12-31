<?php

namespace WOOMPECPAYINVOICE\ShopOrder;

use ODS\Metabox;

defined( 'ABSPATH' ) || exit;


class Field {


	private $metabox;

	public static function register() {
		$class = new self();
		\add_action( 'current_screen', [ $class, 'set_metabox' ] );
	}

	/**
	 * 建立發票資訊欄位
	 */
	public function set_metabox() {

		if ( ! \wc_string_to_bool( \get_option( 'wc_woomp_enabled_ecpay_invoice' ) ) ) {
			return;
		}

		$hpos_id = \Woomp_HPOS_Helper::get_editing_order_id();
		if ( ! isset( $_GET['post'] ) && ! $hpos_id ) {
			return;
		}

		$screen = \get_current_screen();

		$id              = $hpos_id ? $hpos_id : (int) $_GET['post'];
		$is_subscription = 'shop_subscription' === $screen->id || 'wc-orders--shop_subscription' === ( $_GET['page'] ?? '' );

		// 這裡比 WooCommerce 檢查 HPOS 編輯頁的權限更早執行。
		if ( $hpos_id && ! \Woomp_Invoice_Permission::can_edit_order( $id ) ) {
			return;
		}

		$order_or_subscription = $is_subscription ? \wcs_get_subscription( $id ) : \wc_get_order( $id );

		if ( ! $order_or_subscription ) {
			return;
		}

		$product_type         = '';
		$include_subscription = false;

		if ($order_or_subscription instanceof \WC_Order) {
			foreach ( $order_or_subscription->get_items() as $item ) {
				/**
				 * @var \WC_Order_Item_Product $item
				 */
				$product_type = \WC_Product_Factory::get_product_type( $item->get_product_id() );
				if ( strpos( $product_type, 'subscription' ) !== false ) {
					$include_subscription = true;
					break;
				}
			}

			if ( '0' === $order_or_subscription->get_total() && ! $include_subscription ) {
				return;
			}
		}

		if ( ! $order_or_subscription->get_meta( '_ecpay_invoice_data' ) ) {
			$order_or_subscription->update_meta_data( '_ecpay_invoice_data', [] );
			$order_or_subscription->save();
		}

		$ecpay_invoice_data = (array) $order_or_subscription->get_meta( '_ecpay_invoice_data' );

		$_invoice_type         = $ecpay_invoice_data['_invoice_type'] ?? '';
		$_invoice_individual   = $ecpay_invoice_data['_invoice_individual'] ?? '';
		$_invoice_carrier      = $ecpay_invoice_data['_invoice_carrier'] ?? '';
		$_invoice_company_name = $ecpay_invoice_data['_invoice_company_name'] ?? '';
		$_invoice_tax_id       = $ecpay_invoice_data['_invoice_tax_id'] ?? '';
		$_invoice_donate       = $ecpay_invoice_data['_invoice_donate'] ?? '';

		// output
		ob_start();

		printf(
		/*html*/'
		<p><strong>%1$s</strong></p>
		<select name="_invoice_type" style="display:block;width:100%%;margin-top:-8px;">
			<option value="individual" %2$s>%3$s</option>
			<option value="company" %4$s>%5$s</option>
			<option value="donate" %6$s>%7$s</option>
		</select>
		',
			\__( 'Invoice Type', 'woomp' ),
			\selected( $_invoice_type, 'individual', false ),
			\__( 'individual', 'woomp' ),
			\selected( $_invoice_type, 'company', false ),
			\__( 'company', 'woomp' ),
			\selected( $_invoice_type, 'donate', false ),
			\__( 'donate', 'woomp' )
		);

		// 顯示個人發票類型。公司與捐贈訂單也要輸出，店家改成個人時才選得到載具.
		if ( $_invoice_individual >= 0 || in_array( $_invoice_type, [ 'company', 'donate' ], true ) ) {
			$options             = '';
			$carrier_types       = \get_option( 'wc_woomp_ecpay_invoice_carrier_type' );
			$_invoice_individual = \Woomp_Invoice_Data::resolve_carrier( $_invoice_individual, $carrier_types );
			if ( $carrier_types ) {
				foreach ( $carrier_types as $key => $value ) {
					$options .= sprintf(
					/*html*/'
					<option value="%1$s" %2$s>%3$s</option>
					',
						$value,
					\selected( $_invoice_individual, $value, false ),
					$value
					);
				}
			}

			// 訂單上的載具已不在設定裡（商家後來停用）時也要列出。
			$options .= \Woomp_Invoice_Data::get_missing_carrier_option( $_invoice_individual, $carrier_types, \Woomp_Invoice_Data::ECPAY_CARRIERS );

			printf(
			/*html*/'
			<div id="invoiceIndividual" style="display:none">
				<p><strong>%1$s</strong></p>
				<select name="_invoice_individual" style="display:block;width:100%%;margin-top:-8px;">
					%2$s
				</select>
			</div>
			',
				\__( 'Individual Invoice Type', 'woomp' ),
			$options
			);
		}

		// 顯示載具編號
		printf(
		/*html*/'
		<div id="invoiceCarrier" style="display:none">
			<p><strong>%1$s</strong></p>
			<p><input type="text" name="_invoice_carrier" value="%2$s" style="margin-top:-10px;width:100%%;" /><p>
		</div>
		',
			\__( 'Carrier Number', 'woomp' ),
			\esc_attr( $_invoice_carrier )
		);

		// 顯示公司名稱
		printf(
		/*html*/'
		<div id="invoiceCompanyName" style="display:none">
			<p><strong>%1$s</strong></p>
			<p><input type="text" name="_invoice_company_name" value="%2$s" style="margin-top:-10px;width:100%%;" /><p>
		</div>
		',
			\__( 'Company Name', 'woomp' ),
			\esc_attr( $_invoice_company_name )
		);

		// 顯示統一編號
		printf(
		/*html*/'
		<div id="invoiceTaxId" style="display:none">
			<p><strong>%1$s</strong></p>
			<p><input type="text" name="_invoice_tax_id" value="%2$s" style="margin-top:-10px;width:100%%;" /><p>
		</div>
		',
			\__( 'TaxID', 'woomp' ),
			\esc_attr( $_invoice_tax_id )
		);

		// 顯示捐贈碼
		printf(
		/*html*/'
		<div id="invoiceDonate" style="display:none">
			<p><strong>%1$s</strong></p>
			<p><input type="text" name="_invoice_donate" value="%2$s" style="margin-top:-10px;width:100%%;" /><p>
		</div>
		',
			\__( 'Donate Number', 'woomp' ),
			\esc_attr( $_invoice_donate )
		);

		echo $this->get_invoice_button( $id, $is_subscription );

		$output = ob_get_clean();

		// HPOS 編輯頁不用 Metabox 套件：它儲存時依賴 post，HPOS 沒有。
		if ( $hpos_id ) {
			\add_action(
				'add_meta_boxes_' . $screen->id,
				static function () use ( $screen, $output ) {
					\add_meta_box(
						'ecpay_invoice',
						__( '綠界電子發票(好用版)', 'woomp' ),
						static function () use ( $output ) {
							echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						},
						$screen->id,
						'side',
						'default'
					);
				}
			);
			return;
		}

		$this->metabox = new Metabox(
			[
				'id'       => 'ecpay_invoice',
				'title'    => __( '綠界電子發票(好用版)', 'woomp' ),
				'screen'   => [ 'shop_order', 'shop_subscription' ],
				'context'  => 'side',
				'priority' => 'default',
			]
		);
		$this->metabox->addHtml(
			[
				'id'   => 'ecpay_invoice_section',
				'html' => $output,
			],
		);
	}

	/**
	 * 建立發票開立按鈕
	 *
	 * @param int  $order_id 訂單ID
	 * @param bool $is_subscription 是否為訂閱的編輯內頁
	 * @return string
	 */
	private function get_invoice_button( $order_id, $is_subscription = false ): string {

		$order = \wc_get_order( $order_id );

		if ($is_subscription) {
			return sprintf(
				/*html*/'
				<button class="button save_order button-primary" id="btnUpdateInvoiceData" type="button" value="%1$s">%2$s</button>
				',
					$order_id,
					'更新訂閱發票資料'
			);
		}

		ob_start();

		echo '<div style="display:flex;justify-content:space-between;margin-top:0.5rem;">';

		// 產生按鈕，傳送 order id 給ajax js
		if ( empty( $order->get_meta( '_ecpay_invoice_number' ) ) ) {
			printf(
					/*html*/'
					<button class="button btnGenerateInvoice" type="button" value="%1$s">開立發票</button>
					',
						$order_id
				);

			printf(
				/*html*/'
				<button class="button save_order button-primary" id="btnUpdateInvoiceData" type="button" value="%1$s" disabled>%2$s</button>
				',
					$order_id,
					'更新發票資料'
			);
		} else {
			printf(
			/*html*/'
			<button class="button btnInvalidInvoice" type="button" value="%1$s">%2$s</button>
			',
				$order_id,
				'作廢發票'
			);
		}

		echo '</div>';

		return ob_get_clean();
	}
}

Field::register();
