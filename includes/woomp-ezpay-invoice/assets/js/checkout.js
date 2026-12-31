(function ($) {
	$( document ).ready(
		function ($) {
			$( document.body ).on(
				"updated_checkout",
				function () {
					var total       = woomp_ezpay_invoice_params.cart_total;
					var productType = woomp_ezpay_invoice_params.product_type;

					if (total === "0" && ! productType.includes( "subscription" )) {
						$( "#ezpay-invoice-type_field,#ezpay-individual-invoice_field" ).hide();
					} else {
						$( "#ezpay-invoice-type_field,#ezpay-individual-invoice_field" ).show();
					}
				}
			);

			$(
				"#ezpay-donate-number,#ezpay-invoice-type,#ezpay-individual-invoice"
			).selectWoo();

			// 當頁面載入，藏起所有表格額外欄位
			carrierNumberCheck();
			$( "#ezpay-taxid-number_field" ).hide();
			$( "#ezpay-donate-number_field" ).hide();
			$( "#ezpay-company-name_field" ).hide();
			$( "#ezpay-billing_company_field" ).hide();

			// 改選公司或捐贈前的載具，改回個人時還原
			var lastCarrier = $( "#ezpay-individual-invoice" ).val();

			// 當發票類型改變，顯示對應的數值
			$( "#ezpay-invoice-type" ).change(
				function () {
					var selection = $( "#ezpay-invoice-type" ).val();

					// 發票類型為個人，顯示載具類別區塊
					if (selection == "individual") {
						$( "#ezpay-individual-invoice_field" ).show();
						restoreCarrier();
						$( "#ezpay-taxid-number_field" ).hide();
						$( "#ezpay-donate-number_field" ).hide();
						$( "#ezpay-company-name_field" ).hide();
					}

					// 發票類型為公司，顯示統編區塊
					else if (selection == "company") {
						$( "#ezpay-individual-invoice_field" ).hide();
						clearCarrier();
						$( "#ezpay-carrier-number_field" ).hide();
						$( "#ezpay-taxid-number_field" ).show();
						$( "#ezpay-donate-number_field" ).hide();
						$( "#ezpay-company-name_field" ).show();
					}

					// 發票類型為捐贈，顯示捐贈碼區塊
					else {
						$( "#ezpay-individual-invoice_field" ).hide();
						clearCarrier();
						$( "#ezpay-carrier-number_field" ).hide();
						$( "#ezpay-taxid-number_field" ).hide();
						$( "#ezpay-donate-number_field" ).show();
						$( "#ezpay-company-name_field" ).hide();
					}
				}
			);

			// 發票類型為個人，且選擇為自然人憑證或手機條碼
			$( "#ezpay-individual-invoice" ).change(
				function () {
					var individualOption = $(
						"#ezpay-individual-invoice option:selected"
					).text();
					if (individualOption == "自然人憑證" || individualOption == "手機條碼") {
							$( "#ezpay-carrier-number_field" ).show();
					} else {
						$( "#ezpay-carrier-number_field" ).hide();
					}
				}
			);

			// 自動帶入公司抬頭
			function get_company(taxId) {
					$.ajax(
						{
							url: "https://company.g0v.ronny.tw/api/show/" + taxId,
							type: "GET",
							dataType: "json",
							success: function (data) {
								if (data.data.公司名稱) {
									$( "#ezpay-company-name" ).val( data.data.公司名稱 );
								}
							},
						}
					);
			}
			$( "#ezpay-taxid-number" ).on(
				"focusout",
				function () {
					get_company( $( this ).val() );
				}
			);

			$( "#ezpay-invoice-type,#ezpay-individual-invoice" ).selectWoo(
				{
					minimumResultsForSearch: Infinity,
				}
			);

			/**
			 * 記住目前的載具並清空，公司與捐贈發票不送載具
			 */
			function clearCarrier() {
				lastCarrier = $( "#ezpay-individual-invoice" ).val() || lastCarrier;
				$( "#ezpay-individual-invoice" ).val( "" );
			}

			/**
			 * 回到個人發票時還原載具，沒有就用第一個選項
			 *
			 * 一定要觸發 change：只改值不會更新畫面上的選項文字與載具號碼欄。
			 */
			function restoreCarrier() {
				var $carrier = $( "#ezpay-individual-invoice" );
				if ( ! $carrier.val()) {
					$carrier.val( lastCarrier || $carrier.find( "option" ).first().val() );
				}
				$carrier.trigger( "change" );
			}

			/**
			 * 檢查載具欄位要不要顯示
			 */
			function carrierNumberCheck() {
					const individualInvoiceValue = $( "#ezpay-individual-invoice" ).val();
					const SHOW_CONDITION         = ["自然人憑證", "手機條碼"];
				if (SHOW_CONDITION.includes( individualInvoiceValue )) {
					$( "#ezpay-carrier-number_field" ).show();
				} else {
					$( "#ezpay-carrier-number_field" ).hide();
				}
			}
		}
	);
})( jQuery );
