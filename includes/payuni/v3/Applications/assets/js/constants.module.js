/**
 * PayUni UNi Embed 常數定義
 *
 * @file constants.module.js
 * @description 定義 SDK 相關常數，包含錯誤代碼、事件類型、DOM 元素 ID 等
 */

/**
 * SDK 環境類型
 * @readonly
 * @enum {string}
 */
export const SDK_ENV = Object.freeze({
    /** 正式環境 */
    PROD: 'P',
    /** 測試環境 */
    SANDBOX: 'S'
});

/**
 * iframe 元素 ID 設定
 * @readonly
 * @type {Object}
 */
export const IFRAME_ELEMENTS = Object.freeze({
    /** 信用卡號輸入框 */
    CardNo: 'put_card_no',
    /** 信用卡有效期限輸入框 */
    CardExp: 'put_card_exp',
    /** 信用卡安全碼輸入框 */
    CardCvc: 'put_card_cvc',
    /** 記憶卡號類型核取方塊容器 */
    CardTokenType: 'put_token_type'
});

/**
 * SDK 事件類型
 * @readonly
 * @enum {string}
 */
export const SDK_EVENTS = Object.freeze({
    /** 使用 Token 類型事件（記憶卡號或約定信用卡） */
    USE_TOKEN_TYPE: 'useTokenType',
    /** 表單狀態更新事件 */
    STATUS_UPDATE: 'statusUpdate',
    /** iframe 載入完成事件 */
    LOADED: 'loaded'
});

/**
 * 交易結果狀態
 * @readonly
 * @enum {string}
 */
export const TRADE_STATUS = Object.freeze({
    /** 成功 */
    SUCCESS: 'SUCCESS',
    /** 失敗 */
    FAILURE: 'failure'
});

/**
 * Token 類型（UseTokenType）
 *
 * 數值必須與 PAYUNi 官方文件一致，並與後端 EUseTokenType enum、
 * token_get 送出的 UseTokenType 相同——前後端不一致時 PAYUNi 不會執行綁定，
 * 授權雖成功但回傳不含 CreditHash，導致後續無法幕後續扣。
 *
 * @see https://docs.payuni.com.tw/web/#/7/512
 * @readonly
 * @enum {number}
 */
export const TOKEN_TYPE = Object.freeze({
    /** 約定信用卡：可幕後扣款，消費者於付款頁可自行取消約定 */
    AGREED_CARD: 1,
    /** 記憶卡號 + 到期日：僅供下次結帳自動帶出卡號，不可幕後扣款 */
    REMEMBER_CARD: 2,
    /** 強制約定信用卡：可幕後扣款，消費者無法取消（定期定額適用） */
    FORCE_AGREED_CARD: 3
});

/**
 * 頁面情境（後端 localize 的 PAGE_CONTEXT）
 *
 * 只有 ORDER_PAY 會改變前端流程；其餘一律走一般結帳。
 * @readonly
 * @enum {string}
 */
export const PAGE_CONTEXT = Object.freeze({
    /** 一般結帳頁（form.checkout，經 wc-ajax checkout 建立訂單） */
    CHECKOUT: 'checkout',
    /** order-pay：訂閱換卡頁（?change_payment_method=）或付含訂閱的待付款訂單，以原生方式送出 form#order_review */
    ORDER_PAY: 'order-pay'
});

/**
 * WooCommerce 結帳表單選擇器
 * @readonly
 * @type {Object}
 */
export const WC_SELECTORS = Object.freeze({
    /** 結帳表單 */
    CHECKOUT_FORM: 'form.checkout',
    /** order-pay 表單（WCS 換卡頁 form-change-payment-method.php、WC 付款頁 form-pay.php） */
    ORDER_PAY_FORM: 'form#order_review',
    /** 下單按鈕 */
    PLACE_ORDER_BTN: '#place_order',
    /** PayUni 信用卡 V3 付款方式 */
    PAYUNI_CREDIT_V3: '#payment_method_payuni-credit-v3',
    /** PayUni 信用卡定期定額 V3 付款方式（UNi Embed 免跳轉，與信用卡 V3 共用前端流程） */
    PAYUNI_CREDIT_SUBSCRIPTION_V3: '#payment_method_payuni-credit-subscription-v3',
    /** 付款方式選項 */
    PAYMENT_METHODS: 'input[type="radio"][name="payment_method"]',
    /** 錯誤訊息區塊 */
    NOTICE_GROUP: '.woocommerce-NoticeGroup-updateOrderReview, .woocommerce-NoticeGroup-checkout',
    /** 記憶卡號核取方塊區域 */
    TOKEN_TYPE_CHECKBOX_AREA: '#token_type_checkbox_area',
    /** 記憶卡號核取方塊容器（SDK 會在此產生 checkbox） */
    TOKEN_TYPE_CONTAINER: '#put_token_type',
    /** 記憶卡號文字標籤 */
    TOKEN_TYPE_TEXT: '#token_type_text',
    /** SDK 產生的記憶卡號核取方塊（id 由 SDK 自動產生） */
    TOKEN_TYPE_CHECKBOX: '#type-checkbox'
});

/**
 * 預設 iframe 樣式
 * @readonly
 * @type {Object}
 */
export const DEFAULT_IFRAME_STYLE = Object.freeze({
    color: '#000000',
    errorColor: '#FF0000',
    fontSize: '14px',
    fontWeight: '400',
    lineHeight: '24px'
});
