(function ($) {
	'use strict';

	class PaynowEinvoiceHandler {

		fieldsEnum = {
			issueType: 'paynow_ei_issue_type',
			carrierType: 'paynow_ei_carrier_type'
		};

		_paynow_ei_issue_type = 'b2c';
		_paynow_ei_carrier_type = '';
		_last_carrier_type = ''; // 改選公司或捐贈前的載具，改回個人時還原

		constructor() {
			this.attachEvents();
			// this.paynow_ei_issue_type = $('#paynow_ei_issue_type').val();
		}

		set paynow_ei_issue_type(value) {
			this._paynow_ei_issue_type = value;
			this.paynow_ei_carrier_type = ''; // 每次改變時，將載具類型改為預設的雲端載具

			if ('b2b' === value) {
				// 如果是開公司發票，則自動帶入公司名稱
				$('#paynow_ei_buyer_name').val($('#billing_company').val() ?? '');
			} else {
				// 如果是開個人發票，則自動帶入購買者姓名
				$('#paynow_ei_buyer_name').val(`${$('#billing_last_name').val() ?? ''}${$('#billing_first_name').val() ?? ''}`);
			}

			if ('b2c' === value) {
				this.restoreCarrierType();
				this.paynow_ei_carrier_type = $('#paynow_ei_carrier_type').val();
			}
		}

		set paynow_ei_carrier_type(value) {
			this._paynow_ei_carrier_type = value;
			this.changeFields();
		}

		/**
		 * 商家沒有提供雲端載具（空值選項）時，清空後沒有任何選項被選取，要還原成原本的載具，沒有就用第一個選項
		 */
		restoreCarrierType() {
			const $carrierType = $('#paynow_ei_carrier_type');
			if (null === $carrierType.val()) {
				$carrierType.val(this._last_carrier_type || $carrierType.find('option').first().val());
			}
		}

		changeFields() {
			const issue_type = this._paynow_ei_issue_type;
			const carrier_type = this._paynow_ei_carrier_type;

			const displayCarrierType = issue_type === 'b2c' ? 'show' : 'hide';
			$('#paynow_ei_carrier_type').closest('p')?.[displayCarrierType](); // 隱藏/顯示整個載具類型 show() / hide()
			if ('hide' === displayCarrierType) {
				this._last_carrier_type = $('#paynow_ei_carrier_type').val() || this._last_carrier_type;
				$('#paynow_ei_carrier_type').val('');
			}

			// 只有開公司發票時才需要顯示填寫，其他時候 buyer name 自動帶入購買者姓名
			const displayCompanyInfo = issue_type === 'b2b' ? 'show' : 'hide';
			$('#paynow_ei_buyer_name').closest('p')?.[displayCompanyInfo]();
			$('#paynow_ei_ubn').closest('p')?.[displayCompanyInfo]();
			if ('hide' === displayCompanyInfo) {
				$('#paynow_ei_buyer_name').val('');
				$('#paynow_ei_ubn').val('');
			}

			// 個人發票  且  非雲端載具才需要填寫"載具"欄位
			const displayCarrierNum = (issue_type === 'b2c' && carrier_type !== '') ? 'show' : 'hide';
			$('#paynow_ei_carrier_num').closest('p')?.[displayCarrierNum]();
			if ('hide' === displayCarrierNum) {
				$('#paynow_ei_carrier_num').val('');
			}



			// 只有發票類型為捐贈時才需要顯示填寫"捐贈給"欄位
			const displayDonateOrg = (issue_type === 'donate') ? 'show' : 'hide';
			$('#paynow_ei_donate_org').closest('p')?.[displayDonateOrg]();
			if ('hide' === displayDonateOrg) {
				$('#paynow_ei_donate_org').val('');
			}
		}

		attachEvents() {
			Object.values(this.fieldsEnum).forEach(
				(field) => {
					$(`#${field}`).on(
						'change',
						() => {
							// 後台沒有發票資料的訂閱：只選了載具時，發票類型一併改成個人發票，否則載具不會生效
							const $issueType = $('#paynow_ei_issue_type');
							if (field === this.fieldsEnum.carrierType && $(`#${field}`).val() && $issueType.val() === '') {
								$issueType.val('b2c');
							}
							this[`${field}`] = $(`#${field}`).val();
						}
					);
				}
			);
		}
	}

	$(document).ready(
		function () {
			new PaynowEinvoiceHandler();
		}
	);

})(jQuery);
