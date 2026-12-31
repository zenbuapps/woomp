# Woomp — WooCommerce 好用版擴充

## 專案概述

Woomp（好用版擴充 MorePower Addon for WooCommerce）是一個以**台灣市場**為核心的 WooCommerce 擴充外掛。將多家金流、物流與電子發票服務整合於單一外掛中，並透過設定驅動的模組系統進行管理。

- **授權**：GPL-2.0+
- **需求**：WooCommerce 7.1+、PHP 8.0+
- **主分支**：`master`
- **更新來源**：GitHub（`zenbuapps/woomp`），透過 Plugin Update Checker 自動更新

## 技術棧

| 層級       | 技術                                                                                                         | 版本                |
| ---------- | ------------------------------------------------------------------------------------------------------------ | ------------------- |
| 後端       | PHP、WordPress、WooCommerce                                                                                  | 8.0+ / 6.x / 7.1+   |
| HPOS       | WooCommerce High-Performance Order Storage（`woocommerce/src/Features/Orders/CustomOrdersTableController`）  | WC 7.1+，需宣告相容 |
| 前端       | jQuery、ES6 Modules（PayUni v3）、Tailwind CSS                                                               | —                   |
| 自動載入   | Composer PSR-4（`J7\Payuni\` → `includes/payuni/v3/`）、a7/autoload                                          | —                   |
| 程式碼風格 | WordPress Coding Standards（phpcs.xml）、短陣列語法 `[]`                                                     | —                   |
| 建置       | `node build.mjs`（archiver ZIP 打包）                                                                        | —                   |
| E2E 測試   | Playwright（TypeScript），位於 `tests/e2e/`                                                                  | —                   |
| 依賴套件   | `oberonlai/wp-metabox`、`dennykuo/invoice-porter`、`guzzlehttp/guzzle`、`yahnis-elsts/plugin-update-checker` | ^7.17.4 / ^5.3       |

## 目錄結構

```
woomp/
├── woomp.php                  # 外掛入口（版本 header）
├── init.php                   # 初始化、常數定義、子外掛載入
├── Compatibility.php          # 相容性處理
├── admin/                     # 後台功能類別
├── public/                    # 前台功能類別
├── includes/                  # 核心類別 + 子外掛模組
│   ├── class-woomp.php        # 主類別（Loader Pattern）
│   ├── payuni/                # PayUni 金流（v1 + v3）
│   ├── ry-woocommerce-tools/  # 綠界 / 藍新 / 速買配
│   ├── paynow-payment/        # 立吉富金流
│   ├── paynow-shipping/       # 立吉富物流
│   ├── paynow-einvoice/       # 立吉富電子發票
│   ├── line-pay-for-woo/      # LINE Pay
│   ├── woomp-ecpay-invoice/   # 綠界電子發票
│   └── woomp-ezpay-invoice/   # EZPAY 電子發票
├── tests/e2e/                 # Playwright E2E 測試
├── composer.json              # PHP 依賴
└── phpcs.xml                  # PHPCS 設定
```

## 測試環境

測試站台：https://local-test.powerhouse.tw/wp-admin
透過 wp-env（localhost:8888）+ Cloudflare Tunnel 提供對外連線。**若無法連線，請提請開發者啟動 wp-env 並開啟 Cloudflare Tunnel。**

登入憑證請參照專案根目錄的 `.env` 檔案（格式見 `.env.example`，不進版本控制）。

## 溝通慣例

- **註解 / 文件**：繁體中文
- **程式碼命名**：English
- **Commit 格式**：Conventional Commits（`feat:`, `fix:`, `chore:`, `test:` 等）

## Git 工作流程

- **主分支**：`master`
- **功能分支**：`feature/<名稱>`
- **發佈**：透過 GitHub Releases 發佈 ZIP 檔，經 Plugin Update Checker 自動更新

## 架構決策

### 設定驅動的模組載入
子外掛在 `init.php` 中根據 `get_option('wc_woomp_setting_*')` / `get_option('wc_woomp_enabled_*')` 的值條件式載入。每個金流服務商可從 WooCommerce > 設定 > 好用版擴充 獨立啟用或停用。

### 相容性工作只排一筆

`Compatibility::compatibility_action_scheduler()` 掛在 `init`，每個請求都會執行；`woomp_compatibility_action_scheduled` 要等工作執行完才更新。排程沒在執行時，只看這個標記會每個請求多排一筆，所以排入前要先查有沒有待執行或執行中的工作，並用 options 的鎖（`woomp_compatibility_schedule_lock`，60 秒）擋同時進來的請求。已累積的重複工作不主動刪除。測試見 `CompatibilityScheduleTest`。

### Loader Pattern
`Woomp_Loader`（`includes/class-woomp-loader.php`）集中管理 WordPress action/filter 的註冊。透過 `add_action()`/`add_filter()` 方法收集 Hook，再於 `run()` 中批次註冊。

### 金流閘道模式
所有金流閘道繼承 `WC_Payment_Gateway`（或 `WC_Payment_Gateway_CC`）。PayUni v1 使用 `PAYUNI\Gateways\AbstractGateway`。PayUni v3 使用 PSR-4 命名空間 `J7\Payuni\`，搭配 DTO/Infrastructure 分層架構。

ECPay（綠界）閘道基底 `RY_ECPay_Gateway_Base` 已實作後台退款（`supports[] = 'refunds'` + `process_refund()`）：信用卡類（`payment_type = Credit`）退款會同步呼叫綠界 `CreditDetail/DoAction` API，前置以 `QueryTradeInfo` 驗證交易狀態；非信用卡（ATM／超商代碼／超商條碼／WebATM）無線上退款 API，回傳 `WP_Error` 引導商家至綠界後台人工退款。

**退款 Action 採盲試降級序列**：綠界未公開 `DoAction` 的錯誤碼／錯誤訊息對照表，`QueryTradeInfo` 也不回關帳狀態，無法事先判斷交易階段（正式站實測失敗訊息為 `更新失敗.(error_amount_R)`，不含「未關帳」字樣）。官方已載明各狀態對應的 Action 且彼此互斥、狀態不符時只回失敗不產生副作用，故全額退款依序盲試 `R`（已關帳退刷）→ `N`（已授權未關帳放棄）→ `E`→`N`（已請款待關帳）；部分退款只有 `R` 可用（`N`／`E` 皆為全額語意）。`E` 成功但 `N` 失敗時交易停在「已授權未關帳」，會寫入 order note 要求商家至綠界後台人工收尾。

**綠界回應不可用 `parse_str()` 解析**：`QueryTradeInfo/V5` 回應的值完全不做 URL encode（中文、空白、字面 `+` 皆為原文），而 CheckMacValue 是用這些原始值簽的。`parse_str()` 會把字面 `+` 解成空白、把 `%xx` 解碼、把 key 的 `.`／空白換成 `_`，導致重算的驗章必定失敗（品名含 `+` 的訂單退款 100% 失效）。一律改用 `RY_ECPay_Gateway_Api::parse_response_body()`（`explode` 且不 urldecode）。測試中的綠界假回應同理**不可**用 `http_build_query()` 產生，否則測試全綠、正式站全滅。

### PayNow 回呼必須先驗來源

`/wc-api/paynow_payment(_offline)` 是公開網址，任何人都能 POST。三個 handler 取得訂單後一律先過 `PayNow_Payment_Response::is_authentic_callback()`：訂單付款方式為 `paynow-*`、`TotalPrice` 等於訂單金額、`PassCode = sha1(WebNo + OrderNo + TotalPrice + 交易密碼 + TranStatus)`（大小寫不拘，用 `hash_equals`）。官方文件中 ibon／FamiPort／icash 產生代碼時的 PassCode 不含 `TranStatus`（虛擬帳號文件寫含，但取號也一併容許不含），**只對非 S 接受**——取號回傳經過消費者瀏覽器，對 S 也接受就能拿來偽造付款完成。文件註明 `WebNo`「僅用信用卡交易時回傳」，所以回呼沒帶 `WebNo` 不拒絕，PassCode 改用站台設定的 WebNo 計算；有帶但不符才拒絕。驗證通過後還要過 `should_ignore_callback()`：S 只處理 `Woomp_Payment_Callback_Guard::can_mark_paid()` 的訂單（已取消／已退款收到合法 S 只寫訂單備註，不改狀態——`payment_complete()` 允許 cancelled → processing）；非 S 只處理 pending 訂單。找訂單優先用 `Note1`（下單時送的訂單 ID），沒帶才把 `OrderNo` 當 ID，兩者都必須 `get_order_number() === OrderNo`，否則拒絕。驗證失敗以 `error` 等級寫入 `paynow-payment` log（不受除錯開關影響）。

### PayNow 發票自動開立時機的第一項是空值

`wc_settings_tab_issue_at` 的下拉選單第一項是「請選擇」（空值＝不自動開立，和從沒存過相同）。不可改回以訂單狀態當第一項：沒存過設定的店家只是按儲存，就會存成 `pending`；區塊結帳下單時訂單由 `checkout-draft` 轉成 `pending`，客人還沒付款就開發票。選「等待付款」時設定頁顯示提醒（`paynow-einvoice-admin.js`），已存成 `pending` 的站值與行為不變。測試見 `PaynowInvoiceIssueAtSettingTest`。

### LINE Pay 回呼必須先驗來源

`/wc-api/wc_gateway_linepay_handler` 是公開 GET 網址：
- **confirm／cancel**：reserve 時 `WC_Gateway_LINEPay::issue_callback_token()` 產生一次性 token 放進 confirmUrl／cancelUrl，訂單 meta 只存 sha256（`_linepay_callback_token_hash`），回呼以 `verify_callback_token()` 比對。沒有雜湊的訂單（升級前 reserve 的）一律拒絕。不用 order key：order key 也出現在信件與感謝頁網址，用途太廣。
- **confirm 鎖**：`acquire_confirm_lock()` 用 `INSERT IGNORE` 進 options（不是 `add_option()`），逾時 120 秒後以條件 UPDATE 搶回。拿到鎖後重新讀訂單，已不是 reserved 就不呼叫 API；已付款訂單進錯誤分支也不可改回 pending／on-hold。
- **顧客退款**：必須登入、是訂單本人、nonce（`get_customer_refund_nonce_action()`）正確、仍在可退款狀態與 60 天內、尚未退過款；退款金額一律是訂單剩餘可退金額，不讀 `cancel_amount`。先呼叫 LINE Pay 退款 API，成功後才 `wc_create_refund( refund_payment: false )`。
- 回呼結束要 `exit`（`redirect_and_exit()`），否則 WC 的 wc-api 會 `status_header(200)` 蓋掉 302。測試用 `woomp_linepay_callback_exit` filter 關掉 exit。

### PayNow 物流回呼的驗證方式

`/wc-api/paynow_choose_cvs_callback` 和 `/wc-api/paynow_shipping_order_callback` 都是公開網址（issue #146），驗證都在 `PayNow_Shipping_Response`：

- **後台改門市**：門市地圖導回是跨站 POST，瀏覽器可能不帶登入 cookie，所以不靠 `current_user_can()` 或 nonce，改用一次性 token。`get_cvs_change_return_url()` 產生 `?cvs_token=`，transient 存「token 雜湊 → 訂單 ID」，有效 12 小時。網址只帶 token，訂單由 transient 決定，所以舊版的 `order_id` 參數一律被拒絕。用 `delete_transient()` 的回傳值判斷誰消耗了 token，重複請求只有一筆會通過。
- **結帳選門市**：不帶 token，也不會更新既有訂單。帶了 `cvs_token` 或 `order_id` 就一定走驗證，不可落回結帳流程。
- **貨態更新**：只接受有 `LogisticNumber` 的訂單。網址帶每站獨立的 `?token=`，帶錯一律拒絕。收到第一筆 token 正確的回呼後自動鎖定（`paynow_shipping_status_callback_token_required`），之後沒帶 token 也拒絕。
- **舊網址（沒帶 token、尚未鎖定）**：不信任回呼內容，先用 `query_order()`（`Get_Order_Info`）向 PayNow 查證。查到的 `PayNowLogisticCode` 和回呼相同才更新，且 `Detail_Status_Description`、`paymentno` 以查詢結果為準；不同回 403，查詢失敗回 503。同一物流單的相同貨態只處理一次（`_paynow_shipping_last_status_callback`），重放不會蓋掉商家手動改的訂單狀態。查詢可由匿名請求觸發，逾時固定 10 秒。查無物流單時 PayNow 仍回 200，`PayNowLogisticCode` 是空字串（正式站實測）。
- **設定頁**：網址透過 `paynow_shipping_settings` filter 加入。實際載入的設定頁是 `Woomp_Setting_Shipping`；`PayNow_Shipping_Settings_Tab` 沒有被任何地方載入，改它不會有效果。
- **Log**：`PayNow_Shipping::log()` 的 `error`／`warning` 不受除錯開關影響。Log 不可包含 token。

PayNow 物流回呼的規格文件在商家後台內，對外查不到，是否有簽章欄位尚未確認。PayNow 查詢結果是否可能比回呼慢（導致真實貨態被判為不符）也尚未用真實物流單確認；若發生，商家改用帶 token 的網址就不會走查證。

### 綠界物流貨態不讓訂單狀態倒退（issue #192）

`RY_ECPay_Shipping_Response` 依貨態碼改訂單狀態。配送中（`wmp-in-transit`）的觸發碼：超商 2068（7-ELEVEN 店到店賣家已到門市寄件）、2030、3024、3032；黑貓 3001、3006；郵局 3113。四個 callback（`shipping_transporting`／`at_cvs`／`out_cvs`／`completed`）都經過 `maybe_update_status()`，綠界通知延遲或重送時不改狀態：
- 配送中：訂單已是配送中、已到店、已離店、已完成、已取消、已退款、失敗時不改。已是配送中也略過，所以不會重複寄信、重複寫備註。
- 已到店：訂單已是已到店、已離店、已完成時不改。
- 已離店、已完成：只略過相同狀態，其他照舊。

`woomp_ecpay_shipping_status_blocked_from` filter（`$blocked, $new_status, $order, $ipn_info`）可調整清單。貨態 meta 與「shipping status from … to …」備註照舊每次更新。測試見 `EcpayShippingStatusTransitionTest`。

### 綠界取號：先存交易編號、沒有明確結果就查詢（issue #204）

`RY_ECPay_Shipping_Api::request_code()` 是所有取號的入口並回傳結果；`get_code()` 只是包一層，回傳值維持原樣（找不到訂單 `false`，其他 `null`）。

- **送出前先存 `MerchantTradeNo`** 到 `_woomp_ecpay_shipping_attempts`（狀態 `sending`／`success`／`failed`／`not_found`／`unknown`），所以逾時或程式中途斷掉也查得到。紀錄帶 `order_id`，複製訂單帶過去的不採用。
- 逾時、非 200、格式不對時用 `Helper/QueryLogisticsTradeInfo/V5` 查：查到就補存單號；**實測查無訂單是 HTTP 500 加 `0|找不到訂單`（文件沒寫）**，只有這個內容才算「確認沒建單」，其他錯誤一律是結果不明。查詢回應要驗 CheckMacValue，且不可 `parse_str()`。查詢的 `LogisticsType` 是 `CVS_UNIMARTC2C` 這種合併格式，要拆開。
- **再次取號前先釐清舊紀錄**：`sending`／`unknown`／`not_found`（10 分鐘內）都會再查一次，查到就補存、不另外建單。仍查不出來就不建單（批次、單張、自動取號都一樣），要用訂單動作 `woomp_ecpay_confirm_retry`（結果不明時才出現）由店家確認後繼續。
- 每張訂單有取號鎖（options `woomp_ecpay_shipping_lock_{訂單ID}`，120 秒），同時送出只有一個會建單。
- 失敗一律寫訂單備註。多件（`no_count`）中途結果不明就停止送出其餘幾件。

**批次**（`RY_ECPay_Shipping_Bulk`）：每次批次是一份工作，存在操作者自己的 user meta `woomp_ecpay_bulk_{id}`，每張處理完就存。送出批次的請求只處理 5 秒，其餘由訂單列表頁的 AJAX 接著做，所以不會因閘道逾時而沒有結果。已有單號的跳過；連續 3 張結果不明先暫停；超過 10 分鐘沒進度要按「繼續」。全部成功的結果顯示一次就刪，其他留到關閉或滿一天。中華郵政批次列印仍走 `get_code()`。測試見 `EcpayBulkShippingResultTest`。

### 綠界超商取貨到期提醒由店家填天數（issue #201）

綠界的貨態通知與查詢 API 都沒有取貨期限，所以由店家在「物流設定 > 綠界」填各超商取貨天數，外掛自己算。程式在 `RY_ECPay_Shipping_Pickup_Reminder`；`Woomp_Admin::set_ecpay_cvs_get_remind()`／`set_ecpay_cvs_get_expired()` 仍由 `wmp_cron_every_morning` 觸發，改呼叫它的 `send()`。

- **總開關 `RY_WT_ecpay_shipping_pickup_reminder` 預設關閉**，不可改成預設開啟：兩封信本身的 `enabled` 預設就是 yes，既有網站會突然開始寄。沒填天數（`RY_WT_ecpay_shipping_pickup_days_{711|711_freeze|family|hilife|okmart}`）的超商不算到期日也不寄，不可替店家填預設值。
- **到店當天算第 1 天**：到期日 = `UpdateStatusDate` 的日期 + 天數 − 1（官方範例 8/1 到店、最晚 8/7）。日期一律用 `Asia/Taipei`，寫入與讀取都是，不看網站時區。
- 到店貨態為 2063／2073／3018，加上 7-ELEVEN 重新配達 2098（只重算期限，不改訂單狀態）。
- 每個物流單的紀錄在 `_woomp_ecpay_pickup_parcels`；`ecpay_cvs_at_store_expired` 只是排程找訂單用的索引（還在門市的包裹中最早的到期日）。**只有索引、沒有紀錄的訂單不寄**，所以手動或舊程式寫入的 meta 不會觸發。
- 開啟時間記在 `RY_WT_ecpay_shipping_pickup_reminder_since`，更早到店的包裹（含重送通知）不處理。
- 到店後收到其他貨態且時間不早於到店，視為已離開門市（`left`）不再寄。不可只看訂單狀態：關閉「自動完成訂單」時，取貨後訂單仍停在已到店。比對 `UpdateStatusDate`，所以重送、晚到的通知不影響結果。
- 已寄紀錄在 `_woomp_ecpay_pickup_reminded`（類型 → 到期日），先記再寄，`trigger()` 回 false 才還原。
- `RY_ECPay_Shipping_Email_Customer_CVS_Get_Expired` 同時用於到期當天與 `ry-out-cvs`（逾期未取）；依訂單狀態換主旨、標題、內文。`overdue_subject`／`overdue_heading` 沒存過時沿用舊的 `subject`／`heading` 設定，因為以前這封信只在逾期未取時寄。
- 三種信共用樣板 `emails/customer-cvs-pickup-reminder.php`（含 plain），訂單編號、取貨門市、門市地址由 `get_email_details()` 提供，沒有值的整行不列。商品明細比照到店通知不列。

測試見 `EcpayPickupReminderTest`。

### 訂單列表的批次動作 filter 要保留傳入的動作

HPOS 的 `bulk_actions-woocommerce_page_wc-orders` 傳入的就是 WooCommerce 內建動作（改狀態、丟垃圾桶）。callback 一定要接收參數、加上自己的再回傳；`Paynow_Einvoice::paynow_register_paynow_actions()` 以前沒接參數，啟用 PayNow 發票後內建與其他外掛的批次動作全部不見。測試見 `PaynowBulkActionsTest`。

### 出貨信附上物流單號（issue #205）

「已出貨」（`WMP_Shipped`）與「配送中」（`RY_ECPay_Shipping_Email_Customer_CVS_Transporting`）共用 trait `Woomp_Email_Shipping_No`，各自的郵件設定有 `show_shipping_no` 開關，**預設關閉**；關閉或沒有單號時信件內容與以前逐字相同。單號由 `WooMP_Order_Public::get_ecpay_shipping_numbers()`／`get_manual_shipping_number()` 提供，和「我的帳號」訂單頁同一份來源，改一邊兩邊都會變。範本收到 `$shipping_numbers`（字串陣列，可能沒傳，要用 `empty()` 判斷）。佈景主題覆寫過 `customer-cvs-transporting.php` 時不會出現單號也不會出錯，設定頁會顯示提示。測試見 `ShippedEmailTrackingNoTest`。

### 綠界、ezPay 發票的開立與作廢時機沒選就不動作

`wc_woomp_{ecpay|ezpay}_invoice_issue_at`／`invalid_at` 的第一個選項是空值「請選擇」。以前第一項是「等待付款」「已退款」，沒存過設定的店家只要按一次儲存，就會變成付款前自動開立、退款時自動作廢。執行時 `Admin::init()` 讀設定不帶預設值，所以沒存過的網站本來就不會自動開立或作廢。這兩個欄位**不可加 `default`**：WooCommerce 安裝與更新時（`WC_Install::create_options()`）會把設定頁的 `default` 寫進資料庫，`invalid_mode` 的 `auto` 就是這樣被寫入的，加了就會讓沒設定過的網站開始自動作廢。測試見 `InvoiceTimingSettingTest`。

### 綠界電子發票明細必須加總等於 SalesAmount

綠界在明細加總和 `SalesAmount` 對不上時會回 `RtnCode 1200031`。`EcpayInvoiceHandler::build_invoice_items()` 的商品、運費、費用都列**含稅**金額，折扣行**不自己重算稅額**，一律用「訂單總額 − 已列出的明細」的差額（issue #137：以前用 `get_total_tax()` 算，那是折扣後的稅，而且含運費稅，只在 WC 沒開稅金時才剛好對）。多數台灣商店沒開 WC 稅金，所以稅相關的 bug 平常看不到，測試要開稅金才測得出來（`EcpayInvoiceItemsTest`）。

### 綠界作廢發票：備註是 HTML，提示視窗是純文字

`EcpayInvoiceHandler::invalid_invoice()` 回傳訂單備註用的 HTML，綠界回傳的文字先 `esc_html()`。後台提示視窗是 `alert()`，只能顯示純文字，所以由 `Ajax::to_plain_text()` 轉換後才送出；不可改成把這段 HTML 直接插進頁面。測試見 `EcpayInvoiceVoidMessageTest`。

### 綠界發票失敗原因：列出全部、視窗是純文字、備註要跳脫

原因都由 `EcpayInvoiceErrors` 處理：`translate()` 把 SDK 的英文錯誤（多個用 `<br>` 串接）逐一轉成中文，沒有對應的保留原文；`to_text()` 給提示視窗，`to_html()` 給訂單備註。

- **不可把 `WP_Error` 直接交給 `wp_send_json_success()`**：物件會變成 `{"errors":…}`，視窗只顯示「errors」。
- 送出前就停止的錯誤（沒填商家編號、HashKey、HashIV）也要寫訂單備註：批次改狀態觸發自動開立時沒有視窗，備註是唯一看得到原因的地方。綠界沒有「批次開立發票」的批次操作。
- SDK 的 `ECPay_INVOICE::check_extend_string()` 檢查統編、電話、載具等欄位後**不會擋下**（2022 年起就這樣），照舊送給綠界判斷；改成擋下會讓原本開得出來的訂單開不出來。檢查結果存在 `$last_errors`，綠界退回時（一次只說一個原因）才用來列出全部問題，而且只列 `REASONS` 有對應說明的。

測試見 `EcpayInvoiceErrorMessageTest`。

### 綠界電子發票：續訂／排程中改背景開立（issue #190）

訂閱續扣在 Action Scheduler 動作裡跑，訂單轉狀態時同步連綠界開票，加上同一個動作裡的其他工作，容易超過 AS 的 300 秒上限，扣款成功卻被標「失敗」。`WOOMPECPAYINVOICE\ShopOrder\Admin::issue_invoice()`（仍掛在 `woocommerce_order_status_{開立時機}`）遇到**續訂單**（`wcs_order_contains_renewal()`）、`wp_doing_cron()`、或正在執行 AS 動作時，改排 `woomp_ecpay_issue_invoice_async`（群組 `woomp`，參數 `[訂單ID]`），由 `issue_invoice_now()` 實際開票；前台結帳、後台手動改狀態照舊當下開票。

- AS 除了 WP-Cron 也會用 admin-ajax 非同步請求或 WP-CLI 執行，`wp_doing_cron()` 抓不到，所以用 `action_scheduler_begin_execute`／`after_execute`／`failed_execution` 記旗標。
- 同一訂單已有待執行的動作就不再排（`as_has_scheduled_action()`）；`issue_invoice_now()` 沿用 `_ecpay_invoice_status`／`_ecpay_invoice_number` 判斷，重複執行不會重複開票；找不到訂單直接 return。
- 背景 hook 不受開立模式限制一律掛上，避免排程後改成手動開立時 AS 因沒有 callback 把動作標失敗。
- Action Scheduler 不存在時退回當下開票。`woomp_ecpay_invoice_issue_in_background` filter（`$background, $order_id`）可覆寫判斷。測試見 `EcpayInvoiceAsyncIssueTest`。

### guzzle 只給 ezPay 電子發票使用，且會和同站外掛互相影響

只有 ezPay 電子發票（`dennykuo/invoice-porter`）用 guzzle，其他金流、物流、發票都是 `wp_remote_*`。`vendor/` 沒有加前綴，同站外掛誰後載入就用誰的 guzzle 類別（issue #181）：
- **不載入 guzzle 7 的 `functions_include.php`**：`init.php` 在載入 autoload 前先標記該檔案已載入，載完再拿掉標記。否則 Woomp 先載入、後面有外掛帶 guzzle 6 時，對方和 ezPay 都會 fatal。
- **invoice-porter 有直接改過**（`src/EzpayApi.php`），升級這個套件會蓋掉：`Result` 為空陣列的處理、`decryptPostData()`、以大寫 `POST` 送出（小寫在 guzzle 7.11 起 deprecated，guzzle 8 會送不出去）。
- **`psr/http-message` 維持 1.1**：2.0 的介面有回傳型別，可能和其他外掛的舊 PSR-7 實作衝突。
- 更新依賴時以 PHP 8.0 以下的 platform 解析，避免帶進需要 PHP 8.1 的子套件。測試見 `EzpayGuzzleCompatTest`。

### ezPay 電子發票以發票號碼判斷是否已開立

`_ezpay_invoice_status` 在 issue #148 修正前從未被寫入，正式站的舊訂單只有 `_ezpay_invoice_number`。所以 `Admin::invalid_invoice()`（自動作廢）一律看**發票號碼是否為空**，不看狀態欄位。狀態欄位現在仍會寫入（開立成功 `'1'`；作廢成功或 `LIB10005` 為 `'0'`），用來和 `specs/` 對齊，但流程不依賴它。作廢失敗時 `EzPayInvoiceHandler::invalid_invoice()` 回傳 ezPay 的錯誤訊息。測試透過 `woomp_ezpay_invoice_handler` filter 加上 `new EzPayInvoiceHandler( $fake )` 注入假 API（ezPay 套件用 Guzzle，`pre_http_request` 攔不到），見 `EzpayInvoiceAutoVoidTest`。

### ezPay 電子發票不重複開立（issue #202）

自動與手動開立都走 `EzPayInvoiceHandler::generate_invoice()`，保護在這裡，不在呼叫端：

- **鎖**：`InvoiceLock`（options `woomp_ezpay_invoice_lock_{訂單ID}`，`INSERT IGNORE`，180 秒，每次連線 ezPay 前延長）。有效時間必須大於 `EzPayClient` 最長的等待時間。行程中止殘留的鎖，過期一天後由別張訂單開立時順手刪除。不用 `GET_LOCK()`：叢集、連線代理不支援，斷線重連會默默失去鎖。拿不到鎖就不送；資料庫出錯也不送並寫訂單備註。作廢共用同一把鎖。
- **連線用 `EzPayClient`**，不直接用套件的 `EzpayInvoice`：套件沒有逾時，等待超過鎖的有效時間就會重複開立。逾時 60 秒、最多跟隨一次轉址，回應不是 ezPay 格式就丟例外。保護不放在 vendor，套件重裝也不受影響。
- **拿到鎖後直接讀資料庫**（`read_state()`，HPOS 讀 `wc_orders_meta`、否則讀 `postmeta`），不可改用 `WC_Order` 或快取判斷有沒有發票。
- **送出前先存紀錄**：`_woomp_ezpay_invoice_attempts`（自訂編號 → 狀態、時間、金額、商店代號、環境、訂單 ID），確認寫進資料庫才送。沒有明確結果（逾時、非 ezPay 格式、`KEY10014`／`INV10021`／`NOR10001`）就用 `invoice_search`（`SearchType=1`）查同一個編號：已開立就補記；查不出來標 `unknown` 並停止。
- **下次開立先查清楚** `sending`／`unknown` 的紀錄。只有 `INV20006`（查無發票資料）且送出超過 180 秒才算「確定沒有開立」，其他錯誤碼一律當結果不明。商店代號換過就無法查詢，也算不明。店家可用訂單動作 `woomp_ezpay_confirm_reissue` 解除，解除時仍會先查一次。
- **自訂編號不可改成固定值**：多個網站會共用同一個 ezPay 商店，固定編號會互撞，查回別站的發票。格式維持 `{前綴}{訂單ID}_{時間}`；超過 20 字時改用 36 進位時間並縮短前綴，不可從尾端截斷。
- 測試見 `EzpayInvoiceDuplicateTest`；兩個真實行程同時開立用 `wp eval-file tests/standalone/ezpay-invoice-concurrency.php`（只在測試站跑）。

### 綠界、PayNow 電子發票不重複開立

自動、手動、批次、背景開立都走 `Woomp_Invoice_Issuer::issue()`（`includes/class-woomp-invoice-issuer.php`），流程與 ezPay 相同：每張訂單一把鎖（共用 `InvoiceLock`）、拿到鎖後直接讀資料庫、送出前先存紀錄（`_woomp_{ecpay|paynow}_invoice_attempts`）、沒有明確結果就查詢，查不出來標 `unknown` 並停止，由訂單動作 `woomp_{ecpay|paynow}_confirm_reissue` 解除。作廢共用同一把鎖。各家只實作組資料、送出、查詢：

- **綠界**（`EcpayInvoiceIssuer`）：用 `Query/Issue` 查 `RelateNumber`，要比對編號與金額，`IIS_Invalid_Status=1` 是已作廢，`1000002` 才是確定沒有。同一編號重複送會回 `5070357` 且不會多開，所以確定沒有開立時**沿用同一個編號**重送，不必等待。以上與「錯誤回應是 HTTP 500 加上 `RtnCode`」都在測試平台實測過。
- **綠界一律用 `ECPay_Woo_EcpayInvoice`**，不可直接用 SDK 的 `EcpayInvoice`：SDK 的 curl 沒有逾時，等待超過鎖的有效時間就會重複開立。
- **PayNow**（`Paynow_Einvoice_Issuer`）：自訂編號固定是訂單編號（`get_order_number()`，不是訂單 ID）。官方手冊 V1.5 沒寫重複編號的行為，所以一律查詢：`Check_invoiceOrder` 找號碼 → `Invoice_Info` 確認有效且金額相符才補記；`Invoice_PatchData_Check` 回 `S_` 且送出超過 180 秒才算沒有開立。沒有測試帳號，尚未對真正的 PayNow 實測。
- 有效發票的判斷：綠界看號碼非空且狀態不是 `0`；PayNow 看 `_paynow_ei_issued` 為 `yes`，或有號碼且狀態不是 `no`。
- PayNow 批次逐筆開立，跳過已開立的並在通知列出；連續 3 張結果不明就停止。
- 測試見 `InvoiceDuplicateTest`（假平台 `tests/phpunit/support/FakeInvoicePlatform.php`）；真實行程並行用 `wp eval-file tests/standalone/invoice-concurrency.php`（只在測試站跑）。

### ezPay、綠界發票後台操作（HPOS、列表開立）

- HPOS 列表的欄位 callback 收到的是 **`WC_Order` 物件**，不是 ID；按鈕的 value 一律用 `$order->get_id()`。
- 訂單編輯頁的發票區塊在 `Field::set_metabox()`（`current_screen`）。HPOS 用 `Woomp_HPOS_Helper::get_editing_order_id()` 判斷，直接 `add_meta_box()`；**不可用 `ODS\Metabox`**，它的 `save()` 依賴全域 `$post`。傳統編輯頁維持用套件。
- 訂單列表沒有發票欄位，JS 只送訂單 ID。伺服器端由 `Woomp_Invoice_Data::merge()` 決定怎麼更新：沒有送類型就保留客人結帳填的資料，訂單沒有資料才寫入預設值；換了類型就清空其他類型的欄位（綠界看到統編就會開成公司發票）。舊版綠界外掛的資料，從列表開立時先用 `Admin::convert_legacy_invoice_data()` 轉換。
- 測試見 `InvoiceAdminHposTest`。

### ezPay 載具有新舊兩個名稱

「ezPay 電子發票載具」在 2025-03 改名為「雲端電子發票載具」，兩者都開成 `CarrierType` 2（買受人 Email）。舊設定、舊訂單與結帳頁預設值（`Checkout::set_invoice_field()`）仍有舊名稱，程式不改寫它們，兩個名稱都要能讀、能開票。設定頁的選項經 `Woomp_Invoice_Data::get_ezpay_carrier_options()`：已存的值照原順序排在前面，因為 WooCommerce 複選欄位只存畫面上選取的選項、並依選項順序存，少列或換順序都會讓「只按儲存」改掉結帳頁的選項或預設選項。訂單與訂閱編輯頁的載具不在設定裡時也要列出並選取，否則會停在第一項，按開立就送出錯的載具；綠界與 ezPay 共用 `Woomp_Invoice_Data::get_missing_carrier_option()`；開立程式不認得的名稱不補，補了會開成紙本。英文後台存下的 `Mobile Code` 等名稱在編輯頁由 `resolve_carrier()` 換成中文名稱，自動開立沒有換。這種選項的文字會多「（已停用）」，後台 JS 要用選項的值判斷，不可用文字。測試見 `EzpayCarrierOldNameTest`、`InvoiceDisabledCarrierTest`。

### 結帳頁改發票類型時，載具的值與畫面要一致

三家發票各自的結帳 JS 在改選公司／捐贈時會清空載具，改回個人時由 `restoreCarrier()`（立吉富為 `restoreCarrierType()`）還原：ezPay 還原改選前的載具；綠界與立吉富有提供雲端載具時一律回到雲端，沒有才還原改選前的。沒有改選前的載具就用第一個選項。對下拉選單 `.val()` 一個不存在的選項會變成沒有選取，送出時整個欄位不見，ezPay 就會開成紙本；而 selectWoo 只在觸發 `change` 時才更新畫面，所以改值後一定要 `trigger('change')`。E2E 見 `tests/e2e/tests/03-invoice/carrier-type-switch.spec.ts`。

### 發票資料只存目前發票類型的欄位

結帳頁與訂單編輯頁會連隱藏的欄位一起送出。綠界 `build_issue_request()` 只要有統編就開成公司發票，不看發票類型，所以客人填過統編再改回個人會開成公司發票。結帳存檔（綠界、立吉富）與編輯頁按 WooCommerce「更新」（綠界、ezPay）只存目前類型的欄位（`Woomp_Invoice_Data::keep_type_fields()`、`keep_edited_fields()`）；ezPay 結帳原本就有過濾。綠界公司發票例外保留客人選的載具：統編可搭配載具，而結帳頁更新（`updated_checkout`）後載具欄位會重新出現；改選公司時 JS 會先清空載具，所以客人沒選就不會送出。選捐贈時只送捐贈，不保留載具（綠界官方規格允許兩者同時送，最後一樣是捐贈）。原本沒有發票類型的訂單按「更新」時，沒改動的欄位也要保留。

**開立程式刻意沒有改**：修正前成立的綠界訂單可能同時有「個人」與統編。自動開立、訂單列表按開立、續訂單仍開成公司發票；編輯頁按「開立發票」或「更新發票資料」會照畫面上的類型並清掉統編（`merge()`）；只按 WooCommerce「更新」且類型沒變時維持原樣。要改變這些舊訂單的結果需先由站主決定。

區塊結帳沒有任何發票欄位，訂單不會有發票資料。測試見 `InvoiceTypeFieldsTest`。

### PayNow 電子發票不送買家地址

外掛不寄紙本發票，`Paynow_Einvoice::get_buyer_addr()` 預設回傳空字串（issue #150；以前送 `BRING` + 帳單地址，只是讓 PayNow 多存一份個資）。需要時用 `paynow_ei_send_buyer_address` filter 回 true 恢復。每列明細送出前經 `paynow_ei_invoice_data` filter（`$data, $order, $order_item`，值不含 `'` 前綴）；PayNow 的 csvStr **依位置解析**，`format_invoice_row()` 固定 17 欄的順序，filter 移除的欄位送空值、多加的忽略，逗號／換行換成空白。測試見 `PaynowEinvoiceBuyerDataTest`（攔 `pre_http_request` 解 csvStr）。

設定「只傳開立發票必要欄位」（`wc_settings_tab_paynow_einvoice_minimal_buyer_data`，預設關閉，issue #159）開啟時，`buyer_phone`、`buyer_add` 在 filter 之後一律清空，優先於上面兩個 filter；判斷用 `Paynow_Einvoice::is_minimal_buyer_data()`。**站主實際看到的設定頁是 `Woomp_Setting_Invoice` 的「立吉富」區段**，`WC_Settings_Tab_PayNow_EInvoice`（`woocommerce_get_settings_pages` 那行被註解掉）沒有被載入，只改它站主看不到；兩邊選項 ID 相同，新增設定兩邊都要加。

### 電子發票後台操作要檢查訂單權限

`Woomp_Invoice_Permission`（`includes/class-woomp-invoice-permission.php`）在八個發票 AJAX（綠界、ezPay、PayNow）的 callback 之前（priority 1）檢查權限；新增發票 AJAX 要加進 `AJAX_ACTIONS`，批次與其他後台入口呼叫 `can_edit_order()`。只有 nonce 不夠：發票 nonce 在每個後台頁面都有，投稿者、作者也拿得到。**HPOS 不可只檢查 `edit_shop_order`**：佔位文章 `shop_order_placehold` 套用一般文章權限，會放行「編輯」角色、擋掉只有訂單權限的自訂角色，所以改查 `edit_shop_orders` + `edit_others_shop_orders`。自動開立、排程、金流回呼不經過這裡。測試見 `InvoicePermissionTest`。

### 結帳驗證不可依賴動態 `required`

`WC_Checkout::get_checkout_fields()` 會快取欄位，只要有其他外掛在 `woocommerce_checkout_init`（早於 `woocommerce_checkout_process`）讀過欄位，之後在 filter 裡依 `did_action('woocommerce_checkout_process')` 動態改 `required` 就不會生效；另外，沒勾「運送到不同地址」時，WC 會略過整組 shipping 欄位的驗證（issue #136）。因此：
- **必要的業務檢查**（例如超商門市必選）一律掛在 `woocommerce_after_checkout_validation`，直接讀 `$data`。參考 `RY_ECPay_Shipping::validate_cvs_store()`。
- **判斷「是否為結帳送出」**用 `RY_WT::is_checkout_submission()`（看 `woocommerce-process-checkout-nonce` 有沒有送上來），不要只靠 `did_action()`。
- **寫入門市也要看本次物流**：`woocommerce_checkout_create_order` 掛的是 `RY_ECPay_Shipping::save_checkout_cvs_info()`，本次不是綠界超取就不寫門市（issue #142：宅配訂單帶著殘留 `CVSStoreID` 時，運送地址會被換成門市地址）。`save_cvs_info()` 本身不檢查物流，因為後台改門市（`RY_ECPay_Shipping_Response::map_redirect()`）的資料沒有 `shipping_method`，會直接呼叫它。

**離島超商規則**：只有 `onepage`／`twopage`／`onepage_v2` 模式會由 Woomp 管理離島（提供勾選欄位，並依運送區域的離島郵遞區號判斷能不能送）；`default` 模式一律放行，以 WC 運送區域設定為準（`WooMP_Checkout::get_island_cvs_error()`）。

**離島超商運費以門市縣市為準**（`WooMP_Island_Shipping`，只在上述三個模式註冊）：沒有設定 209 的商店（或縣市下拉選單關閉時），勾離島後前端填不出郵遞區號，運費會算成本島；有 209 時固定填 209，門市在別的離島縣市會用到連江的運費。勾了離島且選好離島門市時，在 `woocommerce_cart_shipping_packages` 把包裹目的地換成門市所在地的郵遞區號：
- 只改計算用的包裹，不改顧客資料、訂單地址，也不改擋單規則。還沒選門市、地址看不出縣市、該縣市沒設定單一郵遞區號（只有範圍或萬用字元）、那個區域沒有設定同一種超商時，一律維持原結果，不可猜。
- 門市記在 WC session（`woomp_island_cvs_stores`），因為調整數量、套折價券的重算沒有帶結帳表單；每次背景更新與送出都整筆重寫，不留前一個門市。
- **選哪個郵遞區號**（`get_store_postcode()`）：看得出鄉鎮、且該鄉鎮有設定（單一郵遞區號，或完全落在 209–219／880–899 的範圍、萬用字元）就用鄉鎮的；否則用該縣市在「運送區域」排序最前面的區域所設定的，同一區取最小的。
- **只在傳統結帳頁生效**（`is_checkout_request()`）：背景更新、送出、結帳頁本身、從結帳頁發出的 AJAX（看 referer）。購物車頁、購物車頁快速付款、區塊結帳（Store API）不套用，但記下的門市不清掉。`leave_checkout()` 只在購物車頁與區塊結帳頁重算；不可改成「所有非結帳頁」，結帳途中的 404 請求（缺檔的 CSS、圖片）也會進 WordPress，重算會改掉剛選好的超商。重新整理結帳頁時由 `restoreIsland` 補回離島勾選，否則運費會變回本島。
- **離島區域有設定這種超商、但這筆訂單不能用**（運送類別不提供，或商店「有免運就隱藏其他方式」且只有離島達到免運）：不換區域，背景更新顯示說明、送出時以同一則說明擋下，不可默默改成宅配。用 WC 實際算出的運費判斷（`has_rate()`），說明文字不可寫成商品的問題。`onepage_v2` 關閉「先選運送方式」時運送方式在手機的收合摘要裡，說明出現時由 `woomp-checkout-v2.js` 展開一次；說明還在時不重複展開，顧客手動收合要能維持。
- 換區域時 WC 會切回新區域第一個運送方式，前端會跟著清掉門市，所以用 `woocommerce_shipping_chosen_method` 保留同一種運送方式：先對應後台名稱相同的，沒有就用第一個。
- 門市所在地與目前目的地屬於同一個運送區域時完全不動，所以 209 與其他離島設在同一區、有開縣市選單的商店不受影響。勾著離島卻選本島門市時照舊。測試見 `IslandCvsShippingFeeTest`。

### 新版一頁式結帳（`onepage_v2`，issue #194）

`wc_woomp_setting_mode` 新增 `onepage_v2`，舊站升級後維持原模式，不會自動切換。程式在 `WooMP_Checkout_V2`（`public/class-woomp-checkout-v2.php`），只有選這個模式時才掛 hook。

- **購物車頁轉址**：`onepage`／`onepage_v2` 在 `template_redirect` 以 `wp_safe_redirect()` 轉到結帳頁（`WooMP_Checkout::should_redirect_cart_to_checkout()`：只轉 GET／HEAD、非後台／AJAX／REST／cron、購物車非空、購物車頁 ≠ 結帳頁）；`wp_head` 的 JS 轉址保留當備援。可用 `woomp_redirect_cart_to_checkout` filter 關閉。
- **樣板**：`wc_get_template` priority 100（舊版攔截在 99）把 `checkout/form-checkout.php`、`payment.php`、`review-order.php` 換成 `woocommerce/checkout-v2/`；order-pay 不換。WC fragments 仍是 `.woocommerce-checkout-review-order-table` 與 `.woocommerce-checkout-payment`，版面沒有 `#order_review`。`woomp-checkout.js` 看到 `checkoutLayout === 'v2'` 時不搬移元素。
- **第三方 hook 一律照原名呼叫**：`woocommerce_checkout_before/after_customer_details`、`checkout_billing`／`checkout_shipping`、`before/after_checkout_billing_form`、`before/after_order_notes`、`review_order_before/after_shipping`、`review_order_before/after_order_total`、`checkout_order_review`（暫時拿掉 WC 預設的 `woocommerce_order_review`／`woocommerce_checkout_payment` 避免重複輸出）、`review_order_before/after_submit`、`order_button_html` filter。`CheckoutV2Test` 的渲染測試檢查每個 hook 恰好觸發一次。
- **數量 ±／移除**：`wc-ajax=woomp_checkout_cart_qty`，驗 nonce（`woomp_checkout_cart_qty`）、走 `woocommerce_update_cart_validation`、依庫存上限夾值；續訂／升降級／重新訂閱品項與 sold individually 商品鎖數量（`woomp_checkout_v2_item_qty_locked` filter）。
- **先選運送方式**（`wc_woomp_setting_onepage_v2_ship_first`，預設關）：順序為聯絡 → 運送 → 地址 → 發票備註 → 付款。運送類型由 `get_shipping_kind()` 判斷（`local_pickup*`→pickup、`ry_ecpay_shipping_cvs*`／含 `cvs`→cvs，其餘 home；`woomp_checkout_v2_shipping_kind` filter）。門市自取／超商時 `relax_address_fields()`（`woocommerce_checkout_fields` priority 100000，晚於 RY 的 9999 與 Woomp 的 10000）把地址欄位改非必填，讀 POST 的 `shipping_method`，沒有才看 session。超商門市必選仍由 `validate_cvs_store()` 檢查。
- **離島勾選框放在「聯絡資訊」**（issue #214）：`billing_island` 不可放回 `ADDRESS_KEYS`，選超商／自取時「收件地址」整塊隱藏，離島門市會因為沒得勾而送不出訂單；也不可放進 `.woomp-co__ship`（背景更新會重畫）。不需要選運送方式時才移到隱藏的地址步驟。勾選離島後運送區域改變，WC 會切回該區第一個運送方式、門市要重選，各模式都一樣。
- **WC 版本**：外掛最低支援 WC 7.1，本機 wp-env 是 WC 11。版型用到新版 WC 才有的 API 要加 `method_exists`（`WC_Cart::get_item_product_name()` 是 11.4 才有，staging 的 WC 9.9.8 上曾 fatal）。
- **佈景主題**：Blocksy 等主題會把 `form.checkout` 設成 grid、在 `checkout_before/after_customer_details` 與 `before/after_order_review` 包外框、用 `appearance: none` 自繪核取方塊。CSS 已固定表單為 block、卡片間距用相鄰選擇器，不依賴主題樣式；改 CSS 後要在 staging（Blocksy）看過。
- **已知**：`includes/woomp-ecpay-invoice/src/templates/Checkout.php` 選公司發票時有 `Undefined array key "individual-invoice"` warning，任何模式都會發生，與本模式無關。

### 綠界超商條碼信件用 Code 39 圖片

`customer_on_hold_order` 信件（`WooMP_Email`）的超商條碼由 `Woomp_Barcode`（`includes/class-woomp-barcode.php`）以 GD 產生 PNG（issue #162；以前用 Google 網路字型，多數信箱不載入，只剩文字）。圖片網址是 `/wc-api/woomp_barcode/?code=&sig=`，`sig` 是以 `wp_salt('auth')` 算的 HMAC 前 32 碼，簽章不符一律 403，不能拿來產生任意條碼。內容為 `*號碼*`（起訖字元由外掛加，中間沒有空白），白底黑線，左右各留 10 個窄線寬的靜區，以 2 倍解析度輸出、信件中以一半寬度顯示。主機沒有 GD，或 `woomp_barcode_image_supported` filter 回 false 時，信件只顯示文字號碼。圖片下方一律保留文字號碼與訂單頁連結。更換 AUTH 金鑰後，舊信件的圖片會變成 403，只剩文字號碼與連結。訂單頁樣板 `order-ecpay-payment-info-barcode.php` 沒有改。測試見 `EcpayBarcodeEmailTest`（自備 Code 39 對照表解碼 PNG）。

### PayUni V3 定期定額換卡（issue #147）

入口是 `PaymentMethodChange`（`includes/payuni/v3/Domains/Subscription/`），客戶在「我的帳號 → 訂閱 → 更改付款」用 V3 UNi Embed 重新綁卡：只授權 5 元（`UseTokenType=3`）取得 CreditHash，2 分鐘後排程釋放這 5 元（見下方「5 元釋放」），**絕不扣每期金額**。

- **WCS 會先改付款方式、再歸零 total**：`change_payment_method_via_pay_shortcode()` 在呼叫 `process_payment()` **之前**就 `update_payment_method()`，3D 失敗或客戶中途離開，訂閱會停在 V3 卻沒有 token。所以 V3 對 `woocommerce_subscriptions_update_payment_via_pay_shortcode` 回 false（延後更新，閘道需 support `subscription_payment_method_delayed_change`），綁卡成功後 `complete()` 才自己呼叫 `update_payment_method()`。WCS 只在 `_wcsnonce` 有效時把訂閱 total 歸零，**不可依金額判斷是不是換卡**：`CreditSubscriptionV3::process_payment()` 收到 `wcs_is_subscription()` 物件就一律走 `PaymentMethodChange::start()`。
- **訂閱物件絕不 `payment_complete()`、絕不進 `woomp_copy_order()`**：`payment_complete()` 會把該訂閱「待付款的續訂單」用 5 元標成已付款。`TradeHandler::update_order_status()` 收到訂閱物件直接 `error` log 後 return（縱深防禦）。
- **MerTradeNo 為 `{訂閱ID}-C{n}`、notify 先分流**：同一編號重送 PayUni 回 IFTRADE01006，所以每次嘗試燒新號（`_payuni_change_seq`），`_payuni_change_attempts` 只留最近 10 筆。`Bootstrap::handle_notify()` 解密後先交 `route_notify()`，格式符合才進換卡流程，不走訂單流程。偽造一律拒絕並寫 `error` log：MerTradeNo 不在該訂閱 attempts、MerID 不符、SUCCESS 但 `TradeAmt` 不是 5。舊 attempt 的 SUCCESS 只排程取消 5 元、不綁定；同一 TradeNo 重複通知只處理一次。
- **續扣 token 優先序**（`SubscriptionHandler::get_card_hash()`，每層驗證 token 存在、屬於訂單客戶、閘道符合）：訂閱綁定的 `_payuni_token_id` → 續訂單自己的 → 客戶預設 token（只收 V3 訂閱閘道）→ 最新 V3 訂閱 token → `payuni-credit-v3` token → V1 token（最後手段，寫 `warning`）。以前客戶預設 V1 token 會搶先，換卡完全沒效果。`CreditSubscriptionV3::find_saved_token_id()` 也不再 fallback 到 V1，否則 0 元首購會拿 V1 token 直接完成而沒重新綁卡。首購／續訂單付款成功後 `TradeHandler::bind_token_to_subscriptions()` 把 token 綁到訂閱。換卡暫存 meta（`_payuni_change_*`、`_payuni_mer_trade_no`）由 `wc_subscriptions_renewal_order_data` filter 剝掉，不複製到續訂單。
- **換卡頁只顯示 V3**：`SubscriptionBootstrap::conditional_payment_gateways()` 在換卡頁（order-pay 且為換卡請求）保留 V3、移除 V1（V1 綁卡走 PayUni 停用中的幕後授權 API）；`woomp_payuni_allow_v1_change_payment` filter（預設 false）為逃生口。一般結帳空購物車仍過濾訂閱閘道。
- **前端 order-pay 模式**：換卡頁購物車是空的，`Bootstrap::enqueue_checkout_scripts()` 在換卡情境強制 `USE_TOKEN_TYPE=3` 並 localize `PAGE_CONTEXT='order-pay'`（購物車空會變 2，不回 CreditHash）。前端不會觸發 `updated_checkout`，改在 DOM ready 初始化 iframe；送出時 `getTradeResult()` 後把 `sdk_token_tmp` 寫進 `form#order_review`，以 `HTMLFormElement.prototype.submit.call()` 原生送出（避開 `name="submit"` 衝突與 WC submit handler），**不可**呼叫 `ApiService.submitCheckout()`（會用購物車建新訂單）。送出後鎖住按鈕防連點重複綁卡。3D 網址是外部網域，`wp_safe_redirect()` 會擋，故 `allowed_redirect_hosts` 只在本次請求對 `payuni.com.tw` 放行。
- **5 元釋放（`AuthorizationRelease`，零元首購共用）**：商店多半自動請款（sandbox 授權約 3 秒即 `CloseStatus=2`），已請款的 `trade/cancel` 必回 CANCEL03001。所以先 `trade/query`：未請款→取消授權；已請款→退款（`trade/close` CloseType=2，5 元）；請款申請中／處理中（1/7）→**仍先取消授權**（正式商店的 1 可能停到隔天；#147 以前同樣狀態直接取消是成功的，issue #163），取消與退款都不成立才重試；取消回已請款→改退款。重試依 `RETRY_DELAYS` 退避（10 分、30 分、1、3、6、12 小時，之後每天一次 ×3，共 10 次、約 4 天），用完才轉 `manual`；`manual` 是最終狀態，升級前已轉人工的舊單不會自動補做。查到金額不是 5 元一律不動（排程只帶 TradeNo）。每個 TradeNo 一筆 option `woomp_payuni_auth_release_{TradeNo}`，以 INSERT IGNORE／條件 UPDATE 取得處理權；送退款前先記 `refund_sent`，結果不明時只查詢不重送。排程參數仍只有 TradeNo（相容舊排程），寫備註的對象 ID 存在 option。HttpClient 遇外層錯誤碼會驗章解密內層，例外（`PayuniApiException`）帶出 PayUni 真正訊息；取消／退款內層非 SUCCESS 也算失敗。
- **3D 導回**：ReturnURL 一律送出（PayUni 商店可能強制 3D，沒帶就停在 PayUni 結果頁），換卡指向 `wc-api/payuni_change_payment_return?subscription_id=`，303 導向訂閱檢視頁（跨站 POST 不帶 Lax 登入 cookie，直接回 my-account 會看到登入頁）。導向目標只由伺服器決定；POST 內容須通過與 notify 相同的驗章且屬於該訂閱的 attempt 才交給 `handle_notify()`。3D 等待中擋下 WCS 的「付款方式已變更」（`woocommerce_add_success`，只擋 WCS 的三種訊息一次），檢視頁帶 `payuni_change` 時由 `add_status_notice()` 依最新 attempt 提示處理中／已變更／未變更。
- **3D 導回來源與 5 元對帳（issue #149）**：導回路徑呼叫 `handle_notify( ..., 'return' )`，備註來源寫「3D 導回」；背景通知與導回都會補做「同時更新所有訂閱」（`'sync' !== $source`）。`PaymentMethodChangeReconciler`：`start()` 在**送出請求前**就排 `woomp_payuni_change_payment_reconcile`（參數 `[訂閱ID, MerTradeNo, 第幾次]`，預設 30 分鐘，`woomp_payuni_change_payment_reconcile_delay` 可調），涵蓋 3D 結果通知漏收且顧客沒回來、同步請求逾時但 PayUni 已授權。attempt 已有 `trade_nos`（已排過釋放）就不查詢；否則以 MerTradeNo 查 `trade/query`，TradeStatus=1 且 5 元 → `schedule_cancel_authorization()` 交給 `AuthorizationRelease`（靠它的冪等，晚到的通知再排一次也不會重複取消）。對帳**不綁卡、不動 attempt／pending**（查詢結果沒有 CreditHash，晚到的通知仍要能綁定）。`QUERY03001` 或 TradeStatus 2/3/4 → 結束；0/9/8、DataSource=B 或查詢失敗 → 每小時重查，共 3 次；最後仍是 8／B／查詢失敗 → error log + 訂閱備註轉人工，0/9 視為 3D 沒完成。
- **Log 遮罩**：`LogMaskUtils` 遮罩 CreditHash、Card6No 等；`process_notify()` 的解密結果 log 在來源遮罩，`Bootstrap::log_handler` 寫檔前再遮罩一次。`TradeHandler::build_order_note_html()` 的訂單備註不寫 CreditHash（`NOTE_EXCLUDED_KEYS`，不分大小寫）。

**已知缺口**：(1) 對帳只釋放 5 元、不補綁卡：3D 結果通知漏收且顧客沒回來時，付款方式維持原樣，訂閱檢視頁會一直顯示「處理中」直到下一次換卡；(2) `schedule_cancel_once()` 的去重仍非原子，同步結果、導回、webhook 與對帳同時到時可能排兩次釋放，但 `AuthorizationRelease` 以 option 狀態冪等，第二次不會再呼叫 PayUni；(3) `_payuni_v3_resp` 訂單 meta 仍存完整解密結果（含 CreditHash）。

### PayUni V3 定期定額：order-pay 補付訂閱母單（issue #173）

客人從「請完成付款」連結補付待付款母單時，WCS 正常會把購物車重建後導到結帳頁（那條路一直正常）；沒導走、停在 order-pay 頁時購物車是空的。

- **閘道顯示**：`SubscriptionBootstrap::get_order_pay_subscription_order()`＝結帳頁 + order-pay endpoint + **不是**換卡請求 + 訂單含訂閱（`wcs_order_contains_subscription()` 的 parent／renewal／resubscribe／switch，或品項商品類型為 subscription／variable-subscription；WCS 未啟用時只看商品類型）。符合時 `conditional_payment_gateways()` 把 V3 放回（V3 本來就要在可用閘道裡，不會憑空加）；**V1 照舊依購物車過濾**。換卡頁、一般結帳不變。
- **前端**：同一判斷讓 `enqueue_checkout_scripts()` 送 `PAGE_CONTEXT='order-pay'`、`USE_TOKEN_TYPE=3`，沿用換卡頁的原生送出 `form#order_review`（WC 付款頁 form-pay.php 的 `woocommerce_pay`／`woocommerce-pay-nonce` 一併送出，由 WC `pay_action` 處理）。
- **SDK Token**：order-pay 不會觸發 `woocommerce_checkout_order_processed`，改由 `Bootstrap::save_order_pay_tmp_data()`（`woocommerce_before_pay_action`，WC 已驗 nonce 與 order key）把 POST 的 `sdk_token_tmp` 存到訂單，並清掉舊的「使用已存卡片」暫存。
- **訂閱付款方式切換**（`OrderPaySubscriptionSwitch`）：WCS 只在結帳頁建立訂閱時設定付款方式，order-pay 付母單不會改。`mark()` 在 before_pay_action 對「選 V3 定期定額的訂閱母單」留旗標 `_payuni_order_pay_switch_subscription`（改選其他付款方式時清掉）；`TradeHandler` 付款成功、token 綁定後呼叫 `maybe_switch()`：用 `WC_Subscriptions_Change_Payment_Gateway::update_payment_method()` 改成 V3、綁這次 token、`set_requires_manual_renewal(false)`，訂閱與母單各一則備註（舊付款方式 → V3）。旗標處理一次就刪；訂閱已是 V3 且非手動續訂時不改、不寫備註。付款失敗、換卡、續訂單、一般結帳都不經過。判斷手動續訂用 `get_requires_manual_renewal()`，不用 `is_manual()`（後者在 WCS 判定為複製站或閘道沒啟用時一律為 true，本地站就是複製站）。
- **限制**：同時啟用「信用卡 v3」與「定期定額 v3」時兩者輸出相同的 `#put_card_no` 容器 ID，SDK 只綁第一個（隱藏的信用卡 v3），一般結帳與 order-pay 都一樣，建議擇一啟用。

### PayUni V1 定期定額：付款成功綁卡、續扣找卡（issue #196）

V1（`payuni-credit-subscription`）以前付款成功只把卡設成預設，不綁訂閱；續扣 `Request::get_card_hash()` 第一層用 `get_customer_default_token()`（不分閘道），客人有舊閘道 `cwtpfw` 的預設卡時永遠不成立，一律落到「最新一筆 V1 卡」。

- **為什麼會有兩張預設卡**：WC 的 `set_users_default()`（`set_default(true)` + `save()` 也會呼叫）只處理**已註冊閘道**的 token（`get_tokens()` 以 `get_payment_gateway_ids()` 過濾），cwtpfw 外掛停用後它的預設標記清不掉，`get_customer_default_token()` 卻照樣讀得到。
- **付款成功**（`Response::complete_paid_order()`）：卡是 V1 定期定額閘道、屬於訂單客人時呼叫 `adopt_subscription_token()`：`set_gateway_default_token()` 只在同一客人、同一閘道內設唯一預設（直接用 data store `set_default_status()`，不呼叫 `set_users_default()`，**其他閘道的預設標記一律不動**），再把卡綁到母單／續約單所屬訂閱的 **`_payuni_v1_bound_token_id`**（`Response::BOUND_TOKEN_META`）。**刻意不用 `_payuni_token_id`**：既有訂閱上可能早就有這個 key（staging #32832 就有），續扣若讀它，舊訂閱的扣款卡片會改變；V3 也繼續用 `_payuni_token_id`，兩者互不干擾。訂閱上的 `_payuni_token_id` 一律不讀不改。新卡由 `save_card_token()` 建立後同樣處理。其他閘道的 token 維持原本 `set_default(true)` + `save()`。
- **續扣找卡**（`Request::find_renewal_card_token()`）：訂閱 `_payuni_v1_bound_token_id` 綁定的卡（同客人、V1 閘道）→ V1 閘道內的預設卡 → 最新一筆 V1 卡。沒有新 key 的舊訂閱從第 2 層開始，與以前相同；唯一差別是「cwtpfw 與 V1 都是預設」時改用 V1 預設卡（以前落到最新一筆）。
- 沒有 WCS 時 `get_card_hash()` 照舊回空字串、綁訂閱略過。測試見 `PayuniV1SubscriptionTokenBindingTest`（含 WCS 排程續扣 hook 送出的 CreditHash 解密比對）。

### 已取消的訂閱改回啟用中要補回日期（issue #222）

WCS 不允許「已取消 → 啟用中」，是好用版用 `woocommerce_can_subscription_be_updated_to_active` 放行的，所以日期也要自己還原（`ReactivationSchedule`，`admin/resources/shop_subscription/`）。WCS 取消時會刪掉下次付款日與試用結束日，並把結束日期改成取消當下。

- **取消前先記日期**：`woocommerce_subscription_pre_update_status`，從 active／on-hold／pending 轉到 cancelled／pending-cancel 時存 `_woomp_dates_before_cancellation`（UTC）；`ended` 是 WCS 會寫入的結束日期，用來判斷取消後有沒有人改過。待取消 → 已取消只更新 `ended`。已取消 → 待取消（取消後款項才入帳）改記新的付款日，但到期日沿用舊紀錄：WCS 會先把結束日期清成 0，那不是無期限；試用結束日也沿用。**取消當下試用還沒結束的**，WCS 重算時沒算到試用、會提早扣款，正確的首次扣款日又無法確定（WCS 正常情況會依入帳時間把試用往後延），所以付款日不填，紀錄帶 `reason => paid_in_trial`。恢復成功、或用 WCS 原本功能從待取消恢復後就刪，不複製到續訂單。寫入用「先刪再 `add_meta_data()`」，`update_meta_data()` 對已從資料庫刪掉的那筆會寫不進去。
- **已指定的日期優先於紀錄**（`get_dates()`）：恢復前（`update_dates()`、REST）或恢復事件中（`cancelled_to_active`，含用另一個物件改的）指定的日期照指定的，一律以重新從資料庫讀出的值判斷。日期沒變又沒有提醒時不寫備註。
- **下次付款日**：原本的付款日在 2 小時以後就沿用；否則用 WCS 的 `calculate_date( 'next_payment' )`，從最後一次付款照週期往後推到 2 小時以後（試用後首期、同步扣款從原本的付款日推）。取消期間跨過的付款日不補扣。
- **在 clone 上計算**，算出未來的日期才 `update_dates()`。過去的付款日不可寫進正式的訂閱，以免被排程後立刻扣款。WCS 的 `set_*_date()` 不轉型，要傳 `WC_DateTime`。
- **沒有紀錄的（更新前就取消）一律不推算付款日**，由管理員填：提前續訂、店家手動延後、商品後來改期數都算不出來，推算會提早扣款。到期日只有 WCS 存的 `end_date_pre_cancellation` 可信時才補（經過待取消、不早於取消日期、不是取消後才入帳）；不可信就保留取消時的結束日期並在提醒寫明，不可清成無期限。
- **算不出來就不填**：到期日已過、到期日前沒有下一期、2 小時內、沒有紀錄。原因存 `_woomp_reactivated_without_next_payment`，編輯頁提醒到管理員填好；下次付款日填成未來的日期時由 `forget_missing_reason()`（`woocommerce_subscription_date_updated`）刪掉，否則日後扣完最後一期會誤報。付款日無法確定的（`UNSURE_REASONS`）在管理員填好前再取消、恢復，原因會跟著紀錄走，仍不推算。付款日由金流端控制的只提醒一次：管理員在列表恢復時當場提醒；其他情況（客人自己恢復、編輯頁送出）存 `_woomp_reactivated_notice_once`，編輯頁顯示一次就刪。取消日期一定清掉，否則管理員改日期會被 WCS 擋下。
- **已有重新訂購的訂閱**（`_woomp_reactivated_with_resubscribe`）：備註與編輯頁寫明兩筆都可能扣款，其中一筆停掉後就不再提醒。兩個方向都查：由這筆重新訂購出去的，以及這筆是從哪一筆重新訂購來的；提醒出現在被恢復的那一筆。
- **傳統訂單表開同步時**，WC 不會把刪除的 meta 同步到 HPOS，`save_records()` 會另外刪掉那邊的紀錄。
- **備註只寫存檔後重新讀出的值**，和要寫入的不同就當成補回失敗。重讀前要先 `clear_cached_data()`：WCS 5.9.1 在 HPOS 下只寫日期時不清快取，會讀到舊值。
- **狀態事件裡不可對傳進來的 `$subscription` 呼叫 `save()`**：WCS 5.9.1 的 `status_transition()` 等所有事件跑完才清掉轉換旗標，事件中存檔會讓整輪事件重跑（自己存就無限重跑，信件與其他外掛動作也重複）；7.2.1 一開始就清，所以只在舊版出事。日期用 `update_dates()`／`delete_date()`（只寫日期），meta 用另外 `new \WC_Subscription( $id )` 讀出的物件存，再 `$subscription->read_meta_data( true )` 同步。
- **同一次變更只處理一次**：`handle_status_updated()` 用 `$handled` 標記，擋其他外掛存檔造成的重跑；下一次改狀態（`pre_update_status` 或其他轉換）時清除，丟例外也會解除。改這段要用 WCS 5.9.1 和 7.2.1 都跑過測試。
- **編輯頁的過去日期**：WCS 把日期選擇器的 `minDate` 設成現在，jQuery UI 會把過去的日期顯示成今天，但送出的隱藏欄位 `{類型}_timestamp_utc` 沒變。`show_stored_past_dates()` 用隱藏欄位把顯示改回來，所有訂閱編輯頁都套用，只改顯示。
- 只處理這一次轉換的那一筆，不掃描、不批次補其他訂閱。測試見 `SubscriptionReactivationDatesTest`（需要真的 WCS）。

### 最低 PHP 8.0，PayUni enum 分兩份

`woomp.php` 宣告 `Requires PHP: 8.0`。PHP 8.0 讀到 8.1 以上的語法會整頁 500（enum 曾讓 8.0 的結帳頁、付款通知、退款、補查、續扣全掛），wp-env 用較新的 PHP 測不出來，由 `Php80CompatibilityTest` 以 PHP 8.0 規則檢查所有會打包的 PHP 檔。

- `EMode`、`EUseTokenType`、`ECreditTokenType`、`EOrderStatus`：PHP 8.1 以上由 `v3/Shared/Enums/` 的檔案載入 `includes/payuni/enums-php81/` 的原生 enum（這個目錄對 PHP 8.0 是語法錯誤，不可直接 require）；PHP 8.0 用同名檔案裡繼承 `BackedEnumPolyfill` 的類別。兩邊的項目與方法必須一致，測試會比對。
- 外掛內部一律寫 `EMode::PROD()`，不寫 `EMode::PROD`：PHP 8.0 的常數不能放物件，`EMode::PROD` 在 8.0 不存在（刻意不定義成字串，否則 `===` 永遠不成立，正式環境會被當成測試環境）。8.1 以上外部程式的 `EMode::PROD`、`->value`、`from()`、`tryFrom()` 照舊可用。
- PUC 不會把 `Requires PHP` 交給 WordPress（`requires_php` 是 null），PHP 7.x 網站仍看得到更新；後台手動更新會被 WordPress 檢查 zip 標頭擋下，背景自動更新的路徑不檢查。

### HPOS 相容性

WooCommerce 7.1 起引入高效能訂單儲存（HPOS），訂單資料改存於專屬資料表而非 `wp_postmeta`。本外掛已完整宣告並實作 HPOS 相容。

**宣告相容**：在 `woomp.php` 的 `before_woocommerce_init` hook 中呼叫 `FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)`。

**`Woomp_HPOS_Helper` 輔助類別**主要方法：
- `get_order( $post_id )` — 回傳 `WC_Order` 物件
- `get_order_meta( $order_or_id, $key, $single )` — 讀取訂單 meta
- `update_order_meta( $order_or_id, $key, $value )` — 寫入並自動 `save()`
- `delete_order_meta( $order_or_id, $key )` — 刪除訂單 meta

**訂單 Meta 操作原則**：禁止直接使用 `get_post_meta` / `update_post_meta`，一律透過 `WC_Order` 物件 API。

**Hook 遷移原則**：
- `save_post_shop_order` 已全面改為 `woocommerce_process_shop_order_meta`
- 掛 `save_post` 寫訂單資料一定要先確認自己的表單有送出（nonce＋權限＋欄位存在）：傳統訂單表下，改狀態、續訂、排程、REST、批次操作都會觸發 `save_post`；HPOS 開啟同步時，在裡面呼叫 `$order->save()` 還會無限遞迴。`InoviceManagement::save_meta_box()` 以前沒檢查，會清空 PayNow 的統編、抬頭、載具，公司發票開成個人發票。nonce 綁訂單 ID，同一次請求連帶儲存的母單、續訂單才不會被寫入。測試見 `PaynowInvoiceDataKeptTest`
- 後台編輯頁的欄位一律掛 `woocommerce_process_shop_order_meta`（訂閱也是走這個事件；傳統訂單表與 HPOS 都只在編輯頁真的送出時觸發一次），不要掛 `save_post`：HPOS 開啟同步時，在 `save_post` 裡再存同一筆會無限迴圈，連取消訂閱都會卡住；沒開同步時則根本不觸發，值存不進去。HPOS 傳進來的訂單物件之後還會被 WC、WCS 存檔，要改同一個物件，不要另外讀一份。`InoviceManagement::save_meta_box()` 另以訂單 ID 防重入（`try`／`finally`）。測試見 `PaynowInvoiceSaveLoopTest`（走 WC 真正的編輯頁存檔流程，並限制 `save_post` 次數）
- HPOS 沒開同步時，文章表裡只有佔位文章，`current_user_can( 'edit_post', $id )` 查到的是一般文章的權限：訂單主管會被擋、「編輯」角色反而會過。後台存訂單資料要和 WC 編輯頁同標準（`InoviceManagement::can_edit()`：`edit_shop_orders` 加上 `edit_post` 或 `manage_woocommerce`）
- 後台下拉選單目前的值不在選項裡時（店家停用載具、移除捐贈單位、還沒設定過），瀏覽器會自動選第一個，不改欄位存檔也會改掉資料。`InoviceManagement::with_current_value()` 把目前的值補成「（已停用）」或「未設定」的選項；結帳頁的 `get_einvoice_fields()` 不受影響
- 測試要在 `WP_DEBUG` 為 true 時跑：WordPress 官方映像的 `error_reporting` 預設不含棄用警告，`WP_DEBUG` 為 false 時會漏掉
- 後台訂單列表欄位、批次操作、Meta Box 均採用 HPOS 雙重註冊（傳統 post 型 + `woocommerce_shop_order_list_table_*` hook 並存）

## 常用指令

```bash
# 安裝 PHP 依賴
composer install

# 建置發佈用 ZIP
npm run build

# 執行 PHPCS 程式碼檢查
vendor/bin/phpcs

# 啟動 / 停止 wp-env 測試環境
npx @wordpress/env start
npx @wordpress/env stop
```

### PHPUnit 整合測試（快速參考）

```bash
# 煙霧測試（最快，適合 pre-commit）
npx @wordpress/env run tests-cli -- bash -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --testsuite smoke'

# HPOS 完整測試
npx @wordpress/env run tests-cli -- bash -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox --testsuite hpos'

# 全部整合測試
npx @wordpress/env run tests-cli -- bash -c 'cd /var/www/html/wp-content/plugins/woomp && WP_TESTS_DIR=/wordpress-phpunit vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml.dist --no-coverage --testdox'
```

完整 testsuite / group / 輸出格式選項，見 `.claude/skills/woomp/references/testing.md`。

### E2E 測試（Playwright，快速參考）

```bash
cd tests/e2e
npm run test:happy-flow   # 核心 happy flow（最常用）
npm run test:p0           # 最高優先 @P0
npm run test:headed       # 有頭模式 debug
npm run report            # 開啟最後一次 HTML 報告
```

完整 npm scripts 與 Playwright CLI 組合，見 `.claude/skills/woomp/references/testing.md`。

## 相關文件指引

| 文件                                             | 用途                                              |
| ------------------------------------------------ | ------------------------------------------------- |
| `.claude/rules/wordpress-php.md`                 | WordPress / PHP 編碼規範（自動套用於 `**/*.php`） |
| `.claude/skills/payuni-embed/SKILL.md`           | PAYUNi Embed 支付整合知識                         |
| `.claude/skills/woomp/SKILL.md`                  | Woomp 專案開發完整指引                            |
| `.claude/skills/woomp/references/testing.md`     | PHPUnit + E2E 測試指令完整參考                    |
