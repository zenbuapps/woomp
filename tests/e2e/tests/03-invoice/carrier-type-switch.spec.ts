import { test, expect } from '@playwright/test';
import { addToCartAndCheckout } from '../../helpers/cart.helper';
import { waitForCheckoutUpdate } from '../../helpers/checkout.helper';

/**
 * 結帳頁把發票從「公司」改回「個人」後，畫面上的載具必須和實際送出的值一致。
 * 以前 ezPay 送出的是空值，發票會以紙本開立。
 */
const VENDORS = [
  { name: '綠界', type: '#invoice-type', carrier: '#individual-invoice', individual: 'individual', company: 'company', cloud: '雲端發票' },
  { name: 'ezPay', type: '#ezpay-invoice-type', carrier: '#ezpay-individual-invoice', individual: 'individual', company: 'company', cloud: null },
  { name: '立吉富', type: '#paynow_ei_issue_type', carrier: '#paynow_ei_carrier_type', individual: 'b2c', company: 'b2b', cloud: '' },
];

test.describe('切換發票類型後的載具 @invoice', () => {
  for (const vendor of VENDORS) {
    test(`${vendor.name}：公司改回個人，畫面與送出的載具一致 @P1`, async ({ page }) => {
      await addToCartAndCheckout(page);
      await waitForCheckoutUpdate(page);
      const carrier = page.locator(vendor.carrier);
      test.skip(!(await carrier.count()), `${vendor.name}電子發票未啟用`);

      const values = await carrier.locator('option').evaluateAll(els => els.map(el => (el as HTMLOptionElement).value));
      const chosen = values[values.length - 1];
      await carrier.selectOption(chosen, { force: true });
      await page.locator(vendor.type).selectOption(vendor.company, { force: true });
      await page.locator(vendor.type).selectOption(vendor.individual, { force: true });

      const state = await carrier.evaluate(el => {
        const select = el as HTMLSelectElement;
        const rendered = select.closest('p')?.querySelector('.select2-selection__rendered');
        const selected = select.selectedOptions[0]?.text ?? '';
        return {
          submitted: new FormData(select.form!).get(select.name),
          selected,
          shown: rendered ? rendered.getAttribute('title') || rendered.textContent?.trim() : selected,
        };
      });
      // 綠界與立吉富有提供雲端載具時回到雲端，其他情況回到改選前的載具
      const expected = vendor.cloud !== null && values.includes(vendor.cloud) ? vendor.cloud : chosen;
      expect(state.submitted).toBe(expected);
      expect(state.shown).toBe(state.selected);
    });
  }
});
