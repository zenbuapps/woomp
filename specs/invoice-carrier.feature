Feature: 發票載具選擇與驗證
  As a 顧客
  I want 在結帳時選擇發票類型與載具
  So that 發票能依照我的需求正確開立

  Background:
    Given 至少一個電子發票模組已啟用

  Rule: 發票類型選擇（所有服務商共通）

    Scenario: 結帳頁面顯示三種發票類型
      Given 顧客進入結帳頁面
      And 購物車總額大於 0
      When 頁面載入完成
      Then 發票類型下拉選單顯示「個人」「公司」「捐贈」三個選項

    Scenario: 零元訂單不顯示發票欄位
      Given 購物車總額為 0
      And 商品非訂閱類型
      When 顧客進入結帳頁面
      Then 不顯示發票相關欄位

    Scenario: 訂閱商品零元訂單仍顯示發票欄位
      Given 購物車總額為 0
      And 商品為訂閱類型（product_type 包含 subscription）
      When 顧客進入結帳頁面
      Then 發票相關欄位仍然顯示

  Rule: 個人發票載具選擇

    Scenario: 選擇個人發票時顯示載具類型
      Given 顧客在結帳頁面
      When 選擇發票類型為「個人」
      Then 顯示載具類型下拉選單
      And 隱藏統一編號欄位
      And 隱藏捐贈碼欄位

    Scenario: 綠界的載具類型選項
      Given 使用綠界電子發票模組
      When 選擇發票類型為「個人」
      Then 載具類型包含「雲端發票」「手機條碼」「自然人憑證」「紙本發票」
      # 選項來源：wc_woomp_ecpay_invoice_carrier_type

    Scenario: EZPAY 的載具類型選項
      Given 使用 EZPAY 電子發票模組
      When 選擇發票類型為「個人」
      Then 載具類型包含「手機條碼」「自然人憑證」「ezPay 電子發票載具」「雲端電子發票載具」

    Scenario: 立吉富的載具類型選項
      Given 使用立吉富電子發票模組
      When 選擇發票類型為「個人」
      Then 載具類型可包含「雲端載具」「手機條碼」「自然人憑證」「悠遊卡」
      # 各選項可從設定個別啟用/停用

    Scenario: PayUni v3 的載具類型選項
      Given 使用 PayUni v3 金流
      When 付款頁面載入
      Then 載具類型可選「手機條碼(3J0002)」「自然人憑證(CQ0001)」「會員載具(amego)」「捐贈碼(Donate)」「公司發票(Company)」

  Rule: 載具編號欄位顯示邏輯

    Scenario: 選擇手機條碼或自然人憑證時顯示載具編號
      When 選擇載具類型為「手機條碼」
      Then 顯示載具編號輸入欄位

    Scenario: 選擇手機條碼或自然人憑證時顯示載具編號（自然人憑證）
      When 選擇載具類型為「自然人憑證」
      Then 顯示載具編號輸入欄位

    Scenario: 選擇雲端發票時隱藏載具編號
      When 選擇載具類型為「雲端發票」
      Then 隱藏載具編號輸入欄位

    Scenario: 選擇紙本發票時隱藏載具編號（綠界）
      Given 使用綠界電子發票
      When 選擇載具類型為「紙本發票」
      Then 隱藏載具編號輸入欄位

  Rule: 從公司或捐贈改回個人時，畫面上的載具與實際送出的值一致

    Scenario: EZPAY 還原改選前的載具
      Given 使用 EZPAY 電子發票
      And 選擇載具類型為「手機條碼」
      When 發票類型改為「公司」再改回「個人」
      Then 畫面顯示「手機條碼」，送出的載具類型也是「手機條碼」
      And 顯示載具編號輸入欄位
      # 沒有改選前的載具時使用第一個選項

    Scenario: 綠界與立吉富預設為雲端載具
      Given 使用綠界或立吉富電子發票
      And 商家有提供雲端載具
      When 發票類型改為「公司」再改回「個人」
      Then 畫面顯示雲端載具，送出的也是雲端載具
      And 隱藏載具編號輸入欄位

    Scenario: 綠界與立吉富沒有提供雲端載具時還原改選前的載具
      Given 使用綠界或立吉富電子發票
      And 商家提供的載具只有「手機條碼」與「自然人憑證」
      When 發票類型改為「公司」再改回「個人」
      Then 畫面顯示改選前的載具，送出的也是同一個載具
      And 顯示載具編號輸入欄位

  Rule: 訂單只保存目前發票類型的欄位

    Scenario Outline: 結帳時切換過發票類型（綠界、EZPAY、立吉富相同）
      Given 顧客選「<先選>」並填好欄位
      When 顧客改選「<後選>」並送出訂單
      Then 訂單只保存「<後選>」用到的欄位
      And 以「<後選>」開立發票

      Examples:
        | 先選 | 後選 |
        | 公司 | 個人 |
        | 公司 | 捐贈 |
        | 捐贈 | 個人 |
        | 捐贈 | 公司 |
        | 個人 | 公司 |

    Scenario: 綠界公司發票保留客人選的載具
      Given 顧客選「公司」並填好統一編號
      And 結帳頁更新後載具欄位重新出現
      When 顧客選「手機條碼」、填好號碼並送出訂單
      Then 以統一編號加手機條碼開立，不列印
      # 顧客沒有選載具時，不會送出改選公司前留下的載具

    Scenario: 訂單沒有發票類型但有統一編號（自訂結帳頁或匯入）
      When 管理員在訂單編輯頁只按「更新」
      Then 統一編號與公司名稱都保留

    Scenario: 訂單編輯頁更改發票類型後按 WooCommerce 的「更新」
      Given 管理員在訂單編輯頁把發票類型從「公司」改成「個人」
      When 按「更新」
      Then 訂單不再保存統一編號與公司名稱

    Scenario: 舊訂單同時有「個人」與統一編號（綠界）
      Given 修正前成立的訂單，發票類型為「個人」但仍有統一編號
      When 自動開立，或在訂單列表按「開立發票」
      Then 維持以統一編號開成公司發票
      When 在訂單編輯頁按「開立發票」
      Then 開成畫面上顯示的個人發票，並清掉統一編號

  Rule: 公司發票欄位顯示

    Scenario: 選擇公司發票時顯示統編與公司名稱
      When 選擇發票類型為「公司」
      Then 顯示統一編號輸入欄位
      And 顯示公司名稱輸入欄位
      And 隱藏載具類型欄位
      And 隱藏捐贈碼欄位

  Rule: 捐贈發票欄位顯示

    Scenario: 選擇捐贈發票時顯示捐贈碼
      When 選擇發票類型為「捐贈」
      Then 顯示捐贈碼下拉選單（綠界/EZPAY）或選擇欄位（立吉富）
      And 隱藏載具類型欄位
      And 隱藏統一編號欄位

    Scenario: 捐贈機構列表預設值
      Given 未設定捐贈機構清單
      When 顯示捐贈碼選項
      Then 預設顯示「伊甸社會福利基金會（25885）」

    Scenario: 自訂捐贈機構列表
      Given 設定捐贈機構為「919|創世基金會」
      When 顯示捐贈碼選項
      Then 選項包含「創世基金會（919）」

  Rule: 手機條碼驗證

    Scenario: 有效的手機條碼格式
      Given 選擇載具類型為「手機條碼」
      When 輸入載具編號「/ABC+123」
      Then 驗證通過
      # 正則：/^\/[A-Za-z0-9+-\.]{7}$/

    Scenario: 無效的手機條碼 — 缺少斜線開頭
      Given 選擇載具類型為「手機條碼」
      When 輸入載具編號「ABC12345」
      Then 驗證失敗
      And 顯示錯誤「請輸入第 1 碼為「/」，後 7 碼為大寫英文、數字、「+」、「-」或「.」」

    Scenario: 無效的手機條碼 — 長度不足
      Given 選擇載具類型為「手機條碼」
      When 輸入載具編號「/ABC」
      Then 驗證失敗

  Rule: 自然人憑證驗證

    Scenario: 有效的自然人憑證格式
      Given 選擇載具類型為「自然人憑證」
      When 輸入載具編號「AB12345678901234」
      Then 驗證通過
      # 正則：/^[A-Z]{2}\d{14}$/

    Scenario: 無效的自然人憑證 — 小寫英文
      Given 選擇載具類型為「自然人憑證」
      When 輸入載具編號「ab12345678901234」
      Then 驗證失敗
      And 顯示錯誤「請輸入前 2 位大寫英文與 14 位數字自然人憑證號碼」

  Rule: 統一編號驗證

    Scenario: 有效的統一編號
      Given 選擇發票類型為「公司」
      When 輸入統一編號「12345678」
      Then 驗證通過
      # 正則：/^\d{8}$/

    Scenario: 無效的統一編號 — 非 8 位數字
      Given 選擇發票類型為「公司」
      When 輸入統一編號「1234567」
      Then 驗證失敗
      And 顯示錯誤「請輸入 8 位數字組成統一編號」

  Rule: 公司名稱驗證

    Scenario: 公司名稱為空
      Given 選擇發票類型為「公司」
      When 公司名稱欄位為空
      Then 驗證失敗
      And 顯示錯誤「公司名稱為必填欄位」

  Rule: 捐贈碼驗證

    Scenario: 有效的捐贈碼
      Given 選擇發票類型為「捐贈」
      When 輸入捐贈碼「25885」
      Then 驗證通過
      # 正則：/^\d{3,7}$/

    Scenario: 無效的捐贈碼 — 位數不足
      Given 選擇發票類型為「捐贈」
      When 輸入捐贈碼「12」
      Then 驗證失敗
      And 顯示錯誤「請輸入 3~7 位數字」

  Rule: 立吉富載具驗證

    Scenario: 立吉富個人發票選擇非雲端載具但未填編號
      Given 使用立吉富電子發票
      And 選擇索取方式為「個人」
      And 載具類型不為空（非雲端）
      When 載具編號為空
      Then 驗證失敗
      And 顯示錯誤「Please input the carrier number」

    Scenario: 立吉富公司發票未填公司名稱或統編
      Given 使用立吉富電子發票
      And 選擇索取方式為「公司」
      When 公司名稱或統一編號為空
      Then 驗證失敗
      And 顯示錯誤「Please input the company name and Unified Business NO」

  Rule: EZPAY 自動帶入公司名稱

    Scenario: 輸入統一編號後自動查詢公司名稱
      Given 使用 EZPAY 電子發票
      And 選擇發票類型為「公司」
      When 顧客在統一編號欄位輸入「12345678」並移出焦點
      Then 前端呼叫 https://company.g0v.ronny.tw/api/show/12345678
      And 若查詢到公司名稱，自動填入公司名稱欄位

  Rule: 後台訂單 Metabox 發票資料編輯

    Scenario: 綠界 Metabox 顯示發票資訊並可編輯
      Given 管理員在訂單編輯頁
      And 綠界電子發票已啟用
      When 查看「綠界電子發票(好用版)」metabox
      Then 顯示發票類型下拉（個人/公司/捐贈）
      And 根據類型顯示對應子欄位
      And 提供「開立發票」或「作廢發票」按鈕
      And 提供「更新發票資料」按鈕（僅在欄位被修改時啟用）

    Scenario: 訂單或訂閱的載具已被商家停用（綠界與 EZPAY）
      Given 訂單的載具類型為「自然人憑證」
      And 設定的載具類型只有「手機條碼」
      When 管理員查看訂單或訂閱編輯頁的發票 metabox
      Then 載具類型仍選取「自然人憑證（已停用）」
      And 顯示載具編號輸入欄位
      And 直接按開立或更新，載具類型仍是「自然人憑證」

    Scenario: EZPAY Metabox 已開立發票時欄位唯讀
      Given 管理員在訂單編輯頁
      And 訂單已開立 EZPAY 發票
      When 查看「藍新 ezPay 電子發票」metabox
      Then 所有欄位顯示為唯讀（灰色背景，pointer-events:none）
      And 僅顯示「作廢發票」按鈕

  Rule: 訂閱訂單發票資料更新

    Scenario: 訂閱訂單的 Metabox 僅允許更新資料
      Given 管理員在訂閱編輯頁（shop_subscription）
      When 查看發票 metabox
      Then 顯示「更新訂閱發票資料」按鈕
      And 不顯示「開立發票」或「作廢發票」按鈕

  Rule: 我的帳號頁面顯示發票號碼

    Scenario: 綠界發票號碼顯示在訂單列表
      Given 顧客訂單已開立綠界發票
      When 顧客查看「我的帳號 > 訂單」頁面
      Then 訂單列表的「Invoice number」欄位顯示發票號碼

    Scenario: EZPAY 發票號碼顯示在訂單列表
      Given 顧客訂單已開立 EZPAY 發票
      When 顧客查看「我的帳號 > 訂單」頁面
      Then 訂單列表的「Invoice number」欄位顯示發票號碼

  Rule: PayUni v3 載具整合

    Scenario: PayUni v3 會員載具不需填載具內容
      Given 使用 PayUni v3 金流
      When 選擇載具類型為「會員載具(amego)」
      Then 不需填寫 CarrierInfo
      And InvBuyerName 必填

    Scenario: PayUni v3 手機條碼需填載具內容
      Given 使用 PayUni v3 金流
      When 選擇載具類型為「手機條碼(3J0002)」
      Then 需填寫 CarrierInfo（手機條碼）
      And InvBuyerName 必填

    Scenario: PayUni v3 捐贈不需填買方名稱
      Given 使用 PayUni v3 金流
      When 選擇載具類型為「捐贈碼(Donate)」
      Then 需填寫 CarrierInfo（捐贈碼）
      And 隱藏 InvBuyerName 欄位
