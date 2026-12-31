import { test, expect } from '@playwright/test';
import { addToCartAndCheckout } from '../../helpers/cart.helper';
import {
  fillBillingFields,
  selectPayuniPayment,
  selectInstallment,
  clickPlaceOrder,
  verifyOrderReceived,
  verifyErrorDisplayed,
  waitForCheckoutUpdate,
} from '../../helpers/checkout.helper';
import { waitForIframes, fillNewCard } from '../../helpers/iframe.helper';
import { selectCarrierPreset } from '../../helpers/carrier.helper';
import { extractOrderIdFromUrl } from '../../helpers/admin.helper';
import {
  pollOrderStatus,
  waitAndCheckOrderStatus,
  getOrderNotes,
} from '../../helpers/wc-api.helper';
import { CARDS, PRODUCT_INSTALLMENT } from '../../fixtures/test-data';

/**
 * PayUni V3 付款矩陣（8 案例）
 *
 * 維度：分期/不分期 × 載具/無載具 × 成功/失敗
 *
 * 設計決策：
 * - 全部使用 PRODUCT_INSTALLMENT（虛擬商品 $1500），避免實體商品的運費計算 AJAX 干擾 PayUni SDK iframe
 * - 成功案例：一次付清用 visa，分期用 visaInstallment
 * - 失敗案例：統一使用「非分期卡 + 分期請求」，兩種卡品牌的失敗時機不同
 *   - M5/M6 用 JCB 非分期卡：PayUni 付款欄位（SDK）直接擋下，不會送出結帳，也不建立訂單
 *   - M7/M8 用 Visa 非分期卡：SDK 放行，送出後由 PayUni 授權失敗，訂單會建立並維持 pending
 *
 * 驗證策略：
 * - 成功：WC REST API 輪詢 60s，期望 processing/completed + order note 含 "Webhook"
 * - 付款欄位擋下（M5/M6）：結帳頁顯示「此卡片不支援此分期交易」、停留在結帳頁、沒有送出結帳請求
 * - 授權失敗（M7/M8）：等滿 60s 後確認仍為 pending + order note 含 "信用卡付款失敗"
 */

const WEBHOOK_TIMEOUT = 60_000;
const POLL_INTERVAL = 5_000;
const SUCCESS_STATUSES = ['processing', 'completed'];

// ── 共用結帳流程 ────────────────────────────────

interface CheckoutOptions {
  productUrl: string;
  card: { number: string; expiry: string; cvc: string };
  installment?: number;
  withCarrier?: boolean;
}

/** 填好結帳頁並按下「下單購買」，不等待結果 */
async function submitCheckoutForm(
  page: Parameters<typeof fillBillingFields>[0],
  opts: CheckoutOptions,
): Promise<void> {
  await addToCartAndCheckout(page, opts.productUrl);
  await fillBillingFields(page);
  await waitForCheckoutUpdate(page);
  await selectPayuniPayment(page);

  if (opts.installment) {
    await selectInstallment(page, opts.installment);
  }

  if (opts.withCarrier) {
    await selectCarrierPreset(page, 'mobile');
  }

  await fillNewCard(page, opts.card);
  await clickPlaceOrder(page);
}

async function checkout(
  page: Parameters<typeof fillBillingFields>[0],
  opts: CheckoutOptions,
): Promise<string> {
  await submitCheckoutForm(page, opts);
  await verifyOrderReceived(page);

  return extractOrderIdFromUrl(page.url());
}

// ── 共用驗證 ────────────────────────────────────

async function verifySuccess(orderId: string): Promise<void> {
  const finalStatus = await pollOrderStatus(orderId, {
    expectedStatuses: SUCCESS_STATUSES,
    timeout: WEBHOOK_TIMEOUT,
    interval: POLL_INTERVAL,
  });
  expect(SUCCESS_STATUSES).toContain(finalStatus);

  const notes = await getOrderNotes(orderId);
  const hasWebhookNote = notes.some((n) => n.note.includes('Webhook'));
  expect(hasWebhookNote).toBeTruthy();
}

async function verifyFailure(orderId: string): Promise<void> {
  await waitAndCheckOrderStatus(orderId, {
    expectedStatus: 'pending',
    waitTime: WEBHOOK_TIMEOUT,
  });

  const notes = await getOrderNotes(orderId);
  const hasFailureNote = notes.some((n) => n.note.includes('信用卡付款失敗'));
  expect(hasFailureNote).toBeTruthy();
}

/**
 * 驗證付款欄位（SDK）直接擋下不支援分期的卡：
 * 訂單只會由 wc-ajax=checkout 建立，所以沒有送出這個請求就代表沒有建立訂單。
 */
async function verifyCardRejectedBeforeOrder(
  page: Parameters<typeof fillBillingFields>[0],
  opts: CheckoutOptions,
): Promise<void> {
  const checkoutRequests: string[] = [];
  page.on('request', (req) => {
    if (req.method() === 'POST' && new URL(req.url()).searchParams.get('wc-ajax') === 'checkout') {
      checkoutRequests.push(req.url());
    }
  });

  await submitCheckoutForm(page, opts);
  await verifyErrorDisplayed(page, '此卡片不支援此分期交易');

  // 錯誤顯示後再等一下，確認沒有接著送出結帳
  await page.waitForTimeout(3_000);
  expect(checkoutRequests).toEqual([]);
  expect(page.url()).not.toContain('order-received');
}

// ── 測試矩陣 ────────────────────────────────────

test.describe('PayUni V3 付款矩陣 @payuni @P0', () => {

  // ── 成功案例 ──────────────────────────────────

  test('M1 @P0 一次付清+無載具 → 訂單成功 @success @no-installment', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visa,
    });
    await verifySuccess(orderId);
  });

  test('M2 @P0 一次付清+有載具 → 訂單成功 @success @no-installment @carrier', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visa,
      withCarrier: true,
    });
    await verifySuccess(orderId);
  });

  test('M3 @P0 分期+無載具 → 訂單成功 @success @installment', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visaInstallment,
      installment: 3,
    });
    await verifySuccess(orderId);
  });

  test('M4 @P0 分期+有載具 → 訂單成功 @success @installment @carrier', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visaInstallment,
      installment: 3,
      withCarrier: true,
    });
    await verifySuccess(orderId);
  });

  // ── 失敗案例 ──────────────────────────────────

  test('M5 @P0 JCB非分期卡+分期請求+無載具 → 付款欄位擋下，不建立訂單 @failure @jcb', async ({ page }) => {
    await verifyCardRejectedBeforeOrder(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.jcb,
      installment: 3,
    });
  });

  test('M6 @P0 JCB非分期卡+分期請求+有載具 → 付款欄位擋下，不建立訂單 @failure @jcb @carrier', async ({ page }) => {
    await verifyCardRejectedBeforeOrder(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.jcb,
      installment: 3,
      withCarrier: true,
    });
  });

  test('M7 @P0 分期+無載具 → 付款失敗（非分期卡），訂單維持 pending @failure @installment', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visa,
      installment: 3,
    });
    await verifyFailure(orderId);
  });

  test('M8 @P0 分期+有載具 → 付款失敗（非分期卡），訂單維持 pending @failure @installment @carrier', async ({ page }) => {
    const orderId = await checkout(page, {
      productUrl: PRODUCT_INSTALLMENT.addToCartUrl,
      card: CARDS.visa,
      installment: 3,
      withCarrier: true,
    });
    await verifyFailure(orderId);
  });
});
