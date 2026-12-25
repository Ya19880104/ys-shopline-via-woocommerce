# 契約測試（Contract tests）

鎖定 P0/P1 金流關鍵契約，防未來回歸。純 PHP standalone，**不需 PHPUnit、不需 WordPress、不需 Composer**。

## 執行（固定命令）

於外掛根目錄執行：

```sh
php tests/run.php                          # PHP 契約（後端）
php tests/regression-scan.php              # 付款關鍵機制靜態哨兵（亦已納入 run.php）
node tests/js/checkout-contract.test.js    # 前端契約（真實 JS 檔載入驗證）
```

dev-checkout 的真實 WooCommerce/HPOS 整合探針另以 `wp eval-file tests/integration/dev-checkout-v3.6.2.php`、`wp eval-file tests/integration/dev-checkout-v3.6.2-paid-ordering.php`、`wp --skip-plugins=yangsheep-checkout-optimizer,ys-paynow-shipping,ys-raq-addons,ys-webp-tools eval-file tests/integration/dev-checkout-v3.6.4-hpos.php` 與 `wp eval-file tests/integration/dev-checkout-v3.6.5-wcs-activation.php` 執行；其 SHOPLINE query/create 由 `pre_http_request` 固定回應或阻擋，不建立真交易，並在 `finally` 清除 fixture。再以環境變數傳入 fixture ID 執行對應 probe，跨 request 確認零殘留。v3.6.4 探針不建立 fixture，直接驗證 vendor Hub 路徑不是 WordPress 外掛 ID、SLP 主檔仍正確宣告 HPOS，並確認 dev-checkout 的 HPOS 保持啟用。v3.6.5 探針使用真實 WooCommerce Subscriptions 母訂單／訂閱物件，暫時移除相容 filter 重現舊缺口後立即恢復，驗證 `ys-confirming` 收款啟用、續扣排程與冪等，最後刪除全部 fixture。

- 全通過 → 印出 `RESULT: N PASS / 0 FAIL`、exit code `0`
- 任一失敗 → 印出 `FAIL | ...`、exit code `1`

### PR #2 真實 WooCommerce 驗收

`wp --user=1 eval-file tests/integration/dev-checkout-v3.6.11.php` 僅允許在 dev-checkout、管理員權限且 email 已停用時執行。使用真實 HPOS 訂單與 order-pay AJAX 入口，涵蓋分期期數／格式驗證、已付款與確認中守衛、失敗後付款方式還原、notice 透傳、訂單備註隱私及 HTML escaping。

SHOPLINE create 由 request-local stub 攔截，其他 HTTP 一律阻擋；不建立遠端交易。預設在 `finally` 刪除全部測試訂單。只有通過時設定 `YS_KEEP_FIXTURES=1` 才保留最後兩張訪客訂單，供持訂單 key 的感謝頁／重新付款頁驗收，不用於「我的帳戶」頁；完成瀏覽器驗收後，以 `YS_CLEANUP_IDS=id,id` 執行同一腳本，僅刪除帶本探針標記的訂單。付款設定不寫回資料庫，不修改商品、庫存或使用者。

### 退款紀錄遺失與排程

`wp --user=1 eval-file tests/integration/dev-checkout-refund-record.php [情境…]` 於 dev-checkout 重現「SHOPLINE 已退款、WooCommerce 刪掉退款紀錄」：每一次退款、通知與排程各自在獨立的 PHP 程序執行（資料庫鎖到程序結束才放開），SHOPLINE 由 `pre_http_request` 模擬並記住實際退出的金額，再與 WooCommerce 的退款、庫存比對。加上 `--require=tests/integration/legacy-order-storage.php` 可改用舊的訂單儲存方式。`tests/integration/dev-checkout-schedules.php` 以真的 Action Scheduler 驗證每張等待付款確認的訂單都有自己的排程。測試訂單、商品與排程在 `finally` 刪除；中斷時用 `dev-checkout-refund-record.php clean` 清除。

## 涵蓋範圍

- **退款紀錄**（[`YSRefundRecordContractTest.php`](YSRefundRecordContractTest.php)）
  - 退款成功後，退款資料與訂單鎖保留到 WooCommerce 走完退款流程；紀錄遺失後再按同一筆不呼叫 SHOPLINE、不同的退款先擋下、庫存只加一次、手動補登不重複補建、補建失敗如實回報。
  - 測試替身的 `as_schedule_single_action()` 與真的 Action Scheduler 一致：`$unique` 只比對 hook 與 group，執行中的工作也算。
- **付款成功狀態設定**（[`integration/dev-checkout-issue8.php`](integration/dev-checkout-issue8.php)）
  - 於 dev-checkout 以 `wp --user=1 eval-file` 執行。使用真實 WooCommerce／HPOS、站內 REST 驗章與攔截的查詢結果，比對分期訂單由 webhook、回站、同步先入帳時的最終狀態，以及確認中收斂、續扣、付款日期、庫存和重送冪等。停寄 Email，設定只在測試 request 內覆寫，測試訂單及商品於結束時刪除。

- **`YSTradeStatus`**（[`YSTradeStatusContractTest.php`](YSTradeStatusContractTest.php)）
  - 狀態分類器 `is_terminal_safe` / `is_paid` / `is_customer_pending` / `is_in_flight`（不分大小寫）。
  - `select_representative_trade_id`：terminal-safe 忽略、已收款／顧客處理中／在途 active、多筆 active 回空、distinct tradeOrderId 去重、未知狀態與 **malformed（非陣列／缺 `tradeOrderId`／缺 `status`）一律 fail-closed 回 `''`**。
- **`YSSessionDTO`**（[`YSSessionDTOContractTest.php`](YSSessionDTOContractTest.php)）
  - `from_response` 一律經 selector 產生交易 ID；**root `tradeOrderId` 不得繞過**；root 與 selector 不一致時 selector 勝；無 `paymentDetails`／malformed → `null`；缺 `sessionId` 拋例外。
- **`YSApiError`**（[`YSApiErrorContractTest.php`](YSApiErrorContractTest.php)）
  - 建立交易回應三態分類；明確 rejected allowlist 與 unknown 相鄰碼；缺 `tradeOrderId`、未知狀態及 malformed 回應皆 fail-closed。
  - unknown 診斷只保留 request ID、HTTP status、錯誤碼／訊息、response key 名稱與 `tradeOrderId`／`nextAction` 存在性；`YSApiException → WP_Error → gateway log` 必須保留同一份安全 context，且不得記錄 token 或原始 response body。
  - `1005` 只有明確包含 `Customer not found` 才能視為 stale customer identity；其他 validation `1005` 不得觸發本地資料失效。
- **`YSGatewayBase`**（[`YSGatewayOutcomeContractTest.php`](YSGatewayOutcomeContractTest.php)）
  - 含 transport unknown 真實影片等價路徑：第一次只建立一筆交易、轉入中立確認頁；立即重送在 API 前 fail-closed，reference 不變。
  - LINE Pay／Apple Pay unknown 後收到 exact `CUSTOMER_ACTION` webhook 時，能以 reference fallback 找回尚無本地 trade ID 的訂單、立即回到 prior-trade resolver；金額不符仍維持確認鎖。
  - customer-pending 解鎖後，若 prior-trade 的重查失敗，resolver 必須保留 trade、執行 query-cancel-query 後 fail-closed、不得建立新交易，並回傳 checkout／order-pay 共用的「請稍候約 1 分鐘」中立訊息。
  - 一般付款 rejected／accepted／unknown 消費契約；在途轉 `on-hold`；已收款完成入帳；缺交易 ID 寫入 indeterminate marker。
  - Apple Pay 建立交易不可用空的純 server paySession 模擬：`referenceMerchant.StoreWebsite` 由瀏覽器 SHOPLINE SDK paySession 提供；`'{}'` 必然被 SHOPLINE 拒絕，只能用真實瀏覽器／裝置覆蓋 create 段，不得把此測試限制誤判成產品回歸。
- **訂閱續扣**（[`YSSubscriptionRenewalContractTest.php`](YSSubscriptionRenewalContractTest.php)）
  - timeout 與 `1001`／`4003` unknown 不 fallback；`4450`／`4900` 明確拒絕才換卡；同卡不重試；既存交易 pre-create guard；`90011_` reference-prefix 反例；跨期 meta 排除；續扣成功與 webhook／狀態同步共用 order-scoped completion lock，重送不得重跑付款完成 hooks。
- **首購訂閱啟用**（[`YSSubscriptionActivationContractTest.php`](YSSubscriptionActivationContractTest.php)）
  - WCS 原生完成判斷不得被覆寫；只有已有 `date_paid` 的 `ys-confirming → processing/completed/自訂付款完成狀態` 可補認列為首次付款。未付款、其他來源狀態與非付款目的狀態維持 false；續扣不進 confirmation 的既有契約維持不變。
- **庫存扣減**（[`YSStockReductionContractTest.php`](YSStockReductionContractTest.php)）
  - 信用卡 nextAction 與 ATM 必須使用 `wc_maybe_reduce_stock_levels()`，且不得直接呼叫 `wc_reduce_stock_levels()`，確保 WooCommerce 同步維護訂單層庫存旗標。
- **分期 SDK config**（[`YSInstallmentSdkConfigContractTest.php`](YSInstallmentSdkConfigContractTest.php)）
  - 會員分期 `get_sdk_config()` 啟用可選 bindCard（switch visible、default off）以相容現行 SHOPLINE SDK 的既有卡渲染；訪客不啟用、bind-only 防禦情境不留下強制綁卡設定；`installmentCounts` 行為不受影響。
- **分期後端路由**（[`YSInstallmentRoutingContractTest.php`](YSInstallmentRoutingContractTest.php)）
  - 直接執行真實 `YSGatewayBase::prepare_payment_data()`：分期 `new`／缺 mode → `Regular`、`new_save` → `CardBindPayment`＋`savePaymentInstrument`、`saved` → `QuickPayment`＋`paymentCustomerId`。另鎖定一般信用卡與訂閱路由不變。
- **前端契約**（[`js/checkout-contract.test.js`](js/checkout-contract.test.js)，Node 直跑、零依賴，vm sandbox 載入**真實** `assets/js/ys-shopline-checkout.js`）
  - `GATEWAY_CONFIG` 能力分離（`supportsSavedCards`／`supportsBindCard`）；**最終 SDK options**（`buildSdkOptions`）：分期會員啟用 optional bindCard 並保留 `customerToken`，訪客不啟用；主卡／訂閱與 bind-only amount 回歸。
  - **前端實際產生的 mode**（`getPaymentInstrumentSelection`，checkout 與 order-pay 共用）：分期既有卡→`saved`、新卡 SDK 自製開關 off→`new`／active→`new_save`；`createPayment()` 前的 selection snapshot 可跨 SDK DOM 替換保留，明確 SDK instrument ID 可覆寫 snapshot；主卡／訂閱與非卡 gateway 回歸。
  - 呼叫點契約（原始碼斷言）：order-pay 走共用 selection、`renderPayment` 走 `buildSdkOptions`、舊 `bind-card-enabled`／`isBindCardEnabled` 已移除。
- **failed 回補**（[`YSFailedRestockContractTest.php`](YSFailedRestockContractTest.php)）
  - **未實收** SHOPLINE 訂單轉入 `failed` 時必須呼叫 `wc_maybe_increase_stock_levels()`（pending／on-hold／自訂狀態起點、含 `ys_shopline_` 前綴 legacy gateway）；**已付款（`date_paid` 非空）訂單轉 failed 一律不得回補**（款在貨放＝超賣；不以 old_status 判斷）；**非 SHOPLINE 金流、空 payment method、非 failed 轉換一律不得觸發**。
- **付款確認政策**（[`YSConfirmationPolicyContractTest.php`](YSConfirmationPolicyContractTest.php)）
  - paid／customer-pending／in-flight／terminal／unknown 分類；信用卡／錢包與中租的累積查詢階段；LINE Pay 首次補查保留 120 秒；時間經過永不單獨構成 terminal。
- **付款確認生命週期**（[`YSPaymentConfirmationContractTest.php`](YSPaymentConfirmationContractTest.php)）
  - `wc-ys-confirming` 註冊與 order-pay 鎖、精確 attempt envelope、Action Scheduler、strict trade/session 查詢、paid／terminal／customer-pending 三種收斂、stale/malformed/mismatch fail-closed、MySQL convergence lock、paid-history 恢復、客戶＋管理員通知冪等、最終人工審核及每小時 safety-net。
- **晚到 webhook paid-history 防護**（[`YSWebhookPaidHistoryContractTest.php`](YSWebhookPaidHistoryContractTest.php)）
  - 訂單已有 `date_paid` 時，晚到 AUTHORIZED／PROCESSING／CUSTOMER_ACTION／FAILED／CANCELLED／EXPIRED 不得覆寫訂單狀態或已付款 meta。
- **人工／排程同步 paid-history 防護**（[`YSStatusSyncPaidHistoryContractTest.php`](YSStatusSyncPaidHistoryContractTest.php)）
  - 八種 gateway 已付款後收到晚到 `PROCESSING` 不得降級；其他非 paid 狀態不得覆寫 paid meta；webhook-first／query-first 皆只完成一次；部分退款不降 Woo 狀態，完整退款仍可進 `refunded`。
  - 活躍 LINE Pay attempt 會在 create API 前阻擋信用卡、分期、訂閱、ATM、街口、Apple Pay、LINE Pay 與中租等所有替代 gateway。ATM 雖非即時扣款，舊 LINE Pay 仍可能晚到成功，不能作為繞過確認鎖的例外。
- **order-pay 中立提示**（[`YSOrderPayNoticeContractTest.php`](YSOrderPayNoticeContractTest.php)）
  - 精確 terminal confirmation history 才在 WooCommerce 標準付款表單顯示「付款確認未完成」；一般 pending 不顯示，且不得重複輸出付款按鈕。
- **錢包回站狀態**（[`YSRedirectReturnContractTest.php`](YSRedirectReturnContractTest.php)）
  - LINE Pay 回站第一輪仍為 `CUSTOMER_ACTION` 時，真實 redirect handler 必須把 exact attempt 轉入 `ys-confirming` 並排程收斂，不得露出一般 pending 重付 UI。
- **Customer identity 邊界**（[`YSCustomerIdentityContractTest.php`](YSCustomerIdentityContractTest.php)）
  - LINE Pay／Apple Pay／街口／ATM／中租在 new/new_save/saved/缺 mode 下皆固定 `Regular` 且不帶 `paymentCustomerId`；一般信用卡相容路徑保留。
  - wallet SDK 與付款 payload 組裝都不得查詢或建立 card customer identity；SDK `sdkOptions` 與 PHP `ys_shopline_payment_data` filter 執行後仍須重新套用能力邊界。精確 stale ID 可重建一次，generic `1005` 與晚到舊 ID 不得清除目前 mapping；create 被拒只送一次，不自動重建第二筆交易。
- **管理員設定入口**（[`YSAdminMenuContractTest.php`](YSAdminMenuContractTest.php)）
  - 舊版獨立頂層 endpoint `ys_shopline_payment` 與電商工具箱子選單 `ys-shopline-payment` 必須同時註冊、共用設定 callback 與 `manage_options` 權限；Hub Client 2.0.5 必須中央註冊 `電商工具箱`，並將系統資訊／聯絡我們固定在最後。legacy hook 必須載入既有管理員資產，無關頁面不得載入。
- **Hub Client HPOS ownership**（[`YSPluginHubHposContractTest.php`](YSPluginHubHposContractTest.php)）
  - vendor library 不得以自身 `__FILE__` 宣告 WooCommerce feature compatibility；HPOS 宣告必須由 SLP 主檔以 `YS_SHOPLINE_PLUGIN_FILE` 擁有，避免 `Invalid plugin file` error log。
- **分期期數清單**（[`YSInstallmentCountAllowlistContractTest.php`](YSInstallmentCountAllowlistContractTest.php)）
  - 執行真實 `YSGatewayBase::process_payment()` 與 `YSCreditInstallment::prepare_payment_data()`：店家啟用的期數照常送出；不在設定內、金額未達分期最低金額或店家清空設定時，請求在建立交易前以 `rejected` 擋下、顯示一則錯誤提示，且不寫訂單的期數與付款狀態。付款請求本身也不得帶未啟用的期數。一次付清不受影響。
  - 混入文字、小數、負數、空字串與陣列均拒絕，不得隱性轉成其他期數或一次付清。
- **付款失敗提示**（[`YSFailedOrderNoticeContractTest.php`](YSFailedOrderNoticeContractTest.php)）
  - 感謝頁與訂單頁的提示只顯示訂單上記錄的付款錯誤訊息；沒有記錄時不顯示錯誤明細，且任何情況下都不查詢訂單備註。
- **Production 回歸哨兵**（[`regression-scan.php`](regression-scan.php)）
  - 鎖定 mount health、存卡能力、tri-state、prior-trade、indeterminate、庫存、分期／訂閱、strict selector、paid-history、confirmation lock、safety-net、order-pay 與通知等付款關鍵機制；亦檢查 pre-create guard 仍位於 reference 生成之前，並阻止已撤回的 v3.5.38 註解回流。

## 出貨排除

測試與內部 RD 僅版控、**不隨 release 出貨**：`.gitattributes` 將 `tests/`、`docs/`、`.gitattributes` 與 `.gitignore` 標記為 `export-ignore`；正式包必須由 release tag 執行 `git archive`，並在上傳前檢查 zip 不含上述項目。
