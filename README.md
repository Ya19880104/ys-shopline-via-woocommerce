# YS Shopline via WooCommerce

整合 Shopline Payments 金流至 WooCommerce 的外掛，支援 HPOS 和 WooCommerce Subscriptions。

## 版本資訊

- **目前版本**：3.6.14
- **PHP 需求**：>= 8.1
- **WordPress 需求**：>= 6.0
- **WooCommerce 需求**：最低 7.0；已測試至 10.4（不是最高支援版本限制）

## 支援的付款方式

| 付款方式 | Gateway ID | 說明 |
|----------|-----------|------|
| 信用卡 | `ys_shopline_credit` | 信用卡一次付清 |
| 信用卡分期 | `ys_shopline_credit_installment` | 信用卡分期付款 |
| 信用卡訂閱 | `ys_shopline_credit_subscription` | 訂閱制付款，整合 WC Subscriptions |
| ATM 虛擬帳號 | `ys_shopline_atm` | ATM 轉帳付款（可設繳費期限） |
| JKOPay | `ys_shopline_jkopay` | 街口支付 |
| Apple Pay | `ys_shopline_applepay` | Apple Pay |
| LINE Pay | `ys_shopline_linepay` | LINE Pay |
| Chailease BNPL | `ys_shopline_bnpl` | 中租零卡分期（可設付款期限） |

## 主要功能

- **HPOS 相容**：完全支援 WooCommerce High-Performance Order Storage
- **Block Checkout**：已停用（目前僅支援傳統結帳頁）
- **訂閱支援**：與 WooCommerce Subscriptions 整合
- **儲存卡管理**：My Account 頁面管理已儲存的付款工具
- **Webhook 整合**：自動接收 Shopline 付款狀態通知
- **狀態同步**：自動和手動訂單狀態同步
- **沙盒模式**：支援測試環境切換

## 安裝方式

1. 上傳外掛至 `wp-content/plugins/` 目錄
2. 在 WordPress 後台啟用外掛
3. 前往 **WooCommerce > 設定 > 付款** 設定各付款方式
4. 前往 **電商工具箱 > SHOPLINE 金流** 設定共用憑證；沒有工具箱整合時，使用獨立的 **SHOPLINE 金流** 選單。直接網址為 `/wp-admin/admin.php?page=ys-shopline-payment`。

## 設定說明

### API 金鑰設定

在上述 **SHOPLINE 金流** 設定頁中，分別填寫測試／正式環境憑證：

- **測試模式**：啟用後使用沙盒環境
- **Merchant ID**：該環境的商家識別碼。
- **API Key**：伺服器端呼叫付款／查詢 API 使用。
- **Client Key**：前端 SHOPLINE SDK 使用，不能以 API Key 代替。
- **Webhook Sign Key**：該環境、該 Webhook URL 專屬的通知驗章金鑰，不是 API Key。

請在 [SHOPLINE Payments 後台](https://login.shoplinepayments.com/) 的「設定 > 開發者管理」取得／設定憑證。沙盒與正式憑證不可混用；切換測試模式後，SDK、API 與通知驗章會使用對應環境的欄位。不要把憑證貼在 issue、截圖或公開 log 中。

### Webhook 設定

在 SHOPLINE 商家後台登記設定頁顯示的 HTTPS URL，預設為：

```
https://your-domain.com/wc-api/ys_shopline_webhook
```

`https://your-domain.com/wp-json/ys-shopline/v1/webhook` 也是可用的 REST 入口；WC API 另相容 `ys-shopline-webhook` 別名。三個入口最後使用相同處理器。**選一個登記即可**，不要為同一站重複登記；更換 URL 時，必須在外掛中更新該 URL 對應的 Sign Key。每個 URL 有自己的 Sign Key，詳見 [官方通知設定](https://docs.shoplinepayments.com/api/event/)。

請讓此入口可公開接受 POST，不被登入驗證、維護模式、頁面快取或 WAF 阻擋。使用原始 JSON body 加上 `timestamp`／`sign` headers 做 HMAC-SHA256 驗章，外掛檢查時間差不超過 5 分鐘，主機時鐘須正確。驗章通過不等於訂單已付款，仍需通過交易歸屬與資料核對。外掛未提供全域 event-ID 去重資料庫、IP allowlist 或限流服務，不能把這些寫成既有保證。

處理的通知包括：

- 付款：`trade.succeeded`、`trade.failed`、`trade.expired`、`trade.processing`、`trade.customer_action`、`trade.cancelled`；另相容 `trade.authorized`、`trade.captured` 及手動 capture/cancel 的成功事件。
- 退款：`trade.refund.succeeded`、`trade.refund.failed`。
- 卡片：`customer.instrument.binded`、`customer.instrument.updated`、`customer.instrument.unbinded`，以及程式保留的舊版事件別名。

`session.succeeded` 不是本外掛的訂單付款完成入口。事件清單與 payload 請以 [官方通知電文](https://docs.shoplinepayments.com/api/event/model/) 為準；官方預設訂閱全部事件，若需調整清單請聯絡 SHOPLINE 串接窗口。

### 付款、退款與訂閱

> 原始付款資料核對與精確訂閱綁卡自 3.6.12 起提供；舊訂單若缺少原始請求證據，會保留資料並交由管理員核對。

- 顧客回到 return URL、API 回 HTTP 200、`AUTHORIZED` 或 `PROCESSING`，都不能單獨當作已付款。必須由可信的付款結果核對交易、完整 reference、付款方式、原始實送金額／幣別與目前訂單後，才完成 WooCommerce 訂單。資料不符或舊資料缺少原始請求時轉人工核對，不要求顧客再付款。
- 非同步確認與排程依既有付款生命週期處理；真正未完成的流程不會只因經過時間就當作付款失敗。管理員可於訂單與「SLP 審核」查看需處理事項。
- 退款建立 API 的 HTTP 200 只代表請求結果，仍以退款 `SUCCEEDED` 確認入帳；處理中保留快照，由查詢／通知確認後補建 WooCommerce 退款，不重送退款 API。退款成功後，外掛會記住這筆退款，直到 WooCommerce 確定留下退款紀錄；紀錄遺失時只補回紀錄，不會再退一次。
- 會員卡庫與訂閱綁定分開。會員預設卡變更或通用綁卡通知不會替所有待綁訂閱指定卡；只有原始付款請求所記錄的訂閱，才能由相符付款結果補綁。已有綁定卡不被晚到通知覆寫。未能確認綁定的續扣暫停待核對，不直接使用會員預設卡；原本「綁定卡明確拒付後可嘗試不同預設卡」的 fallback 政策維持不變。

## 開發者資訊

測試命令與限制請參考 [tests/README.md](tests/README.md)，付款設計背景請參考 [付款確認生命週期](docs/RD-v3.6.0-payment-confirmation-lifecycle.md)。歷史 review 文件記載當時候選版本的判定，不代表目前版本的 Release 狀態。

---

## 變更紀錄

### 3.6.14 - 2026-12-25

**SHOPLINE 已退款、WooCommerce 卻沒有留下退款紀錄時，不會再退第二次；每張等待確認的訂單都有自己的排程。**

- SHOPLINE 退款成功後，WooCommerce 還要處理庫存、訂單狀態與其他外掛的掛鉤，任何一個丟出例外，WooCommerce 都會刪除剛建立的退款紀錄。過去外掛這時已經清除退款資料，再按一次「退款」就會送出另一筆真的退款。現在改為 WooCommerce 走完退款流程、確定留下紀錄後才清除。
- 紀錄遺失後再按同一筆退款：只補回 WooCommerce 的退款紀錄，不呼叫 SHOPLINE，訂單備註會註明沒有再送一次。沒有人再按時由排程自動補回；補不回來就列入「SLP 審核」並保留原因。
- 紀錄補回之前，同一張訂單的其他 SHOPLINE 退款會先擋下並說明原因。補回時庫存只加一次；店家用「手動退款」補登同一筆時不會重複補建。
- 退款已送到 SHOPLINE、但網站沒有收到回應時（連線逾時、PHP 被主機中斷）：過去 30 秒後的自動確認會收到「1001 訂單已存在」，外掛誤判為退款失敗並解除鎖定，再按一次就會多退一筆。現在會保持鎖定，等 SHOPLINE 通知自動補上紀錄；6 小時仍沒有結果就轉人工核對，紅色提示會說明如何解除。
- SHOPLINE 回覆「系統異常」「通路逾時」這類不確定有沒有退款的錯誤時，過去也會誤判為退款失敗並解除鎖定。現在只有明確說沒有退款的錯誤才會解除，其他都保持鎖定；轉人工核對後，解除鎖定之前再按退款也不會送出。
- 退款送出前就先排好自動確認。送出後還不知道結果，PHP 就被主機中斷時，不再留下沒有加回庫存、也沒有改訂單狀態的退款紀錄。
- 訂單曾經結案過退款的人工核對，之後為了付款的人工核對再按一次結案時，不會把進行中的退款一起解除鎖定。
- 訂單正在處理退款時收到的 SHOPLINE 通知，會請 SHOPLINE 稍後再送一次，不再漏掉。
- 兩個人同時按同一筆退款，或補回紀錄的同時又按一次：送出前會再核對一次可退金額，已經改變就不送出，請店家重新整理訂單。
- 中租零卡不支援部分退款：過去退款金額在一半以上時沒有擋下，現在只要不是全額都會先擋下並說明。
- PHP 需求的標示更正為 8.1。建立付款的程式早已需要 PHP 8.1，標示沒有跟著改；PHP 8.0 的網站會停在原本的版本，請先升級 PHP。
- WooCommerce 還在處理退款時，通知與排程不再把尚未完成的暫存退款當成最終紀錄。
- 「訂單付款資訊」會分開顯示「退款確認中」與「SHOPLINE 已經退款，WooCommerce 還沒有這筆退款紀錄」，後者提供「立即補回退款紀錄」；補建失敗時如實顯示，不再顯示成功。
- 付款確認、退款確認與新訂單通知重試的排程，過去同一時間只排得進一筆：其他訂單與下一階段的查詢會被略過，退款還會誤報「自動確認排程建立失敗」。現在每張訂單各自排程。
- 每小時同步與顧客重新整理頁面的查詢，不再用掉排程的查詢次數。結果一直不明時，一般付款與退款在 6 小時後、中租零卡付款在 24 小時後才轉人工核對（過去約 2～4 小時就會通知），退款的人工核對備註也只寫一次，不再每小時重複。

### 3.6.13 - 2026-11-18

- 修正 #8。付款首次確認後，各入帳流程均套用「訂單狀態 - 付款成功」設定；信用卡分期由 webhook 或顧客回站先處理時，結果一致。
- 保留 WooCommerce 的付款完成流程及已付款防重複機制。已付款訂單維持原有狀態，可由商家核對後調整。
- 未設定或設定值已失效時，使用 WooCommerce 的付款完成結果。「付款確認中」僅供入帳確認流程使用。

### 3.6.12 - 2026-11-14

**付款結果核對、舊交易通知防護與訂閱綁卡歸屬修正。**

- 舊交易的失敗、取消與過期通知必須符合目前交易及完整 reference，才可改變訂單；不會誤取消新交易。
- 各自動入帳入口共用原始請求、遠端金額／幣別與目前訂單核對。不符或證據不足時保留資料、停止自動入帳與再次付款，於後台提示人工核對。零元訂閱綁卡保留明確授權金額例外。
- 綁卡通知不再把同一張卡寫入會員所有空白訂閱；只有對應原始請求的訂閱可補綁，既有卡不被晚到事件覆寫。未綁定的續扣先暫停待核對；已綁定卡明確拒付後的既有換卡政策不變。
- 更正商家設定入口、Client Key、Webhook URL 與 Sign Key 對應，以及付款／退款判定文件。
- 本版不包含尚未提交的 FB 外部瀏覽器相容功能。

### 3.6.11 - 2026-10-07

**信用卡分期只接受店家啟用的期數；付款失敗提示不再引用訂單備註。**

- 信用卡分期：送出付款時，伺服器端會以閘道設定的「分期期數」與「分期最低金額」核對顧客選擇的期數。不在設定內的期數會在建立交易前擋下並請顧客重新選擇，不會送往 SHOPLINE。一次付清與店家已啟用的期數不受影響；中租零卡分期原本就有相同的核對。
- 分期期數格式不正確（例如負數、小數、混入文字或陣列）時同樣拒絕付款請求，避免被轉成其他期數或一次付清。
- 付款失敗提示（感謝頁與「我的帳戶」訂單頁）：只顯示外掛記錄在該訂單上的付款錯誤訊息；沒有記錄時顯示通用說明與「立即付款」按鈕。過去沒有記錄時，會從最近的訂單備註找出含「付款失敗」字樣的內容來顯示，現在不再讀取訂單備註。
- 付款請求的其他內容、狀態同步、ATM 配號、退款與訂閱流程不變。

### 3.6.10 - 2026-10-03

**修正分期付款成功後，後台訂單付款資訊未顯示期數（GitHub issue #1）。**

- 在既有「SHOPLINE 訂單付款資訊」區塊的付款方式下方顯示「分期期數」，讀取信用卡分期或中租零卡分期已儲存於該訂單的期數；舊訂單已有資料即可顯示，不需重新付款或呼叫 SHOPLINE API。
- 僅顯示目前分期付款方式的有效期數。一般信用卡、ATM、LINE Pay、Apple Pay、街口與信用卡訂閱不會因殘留的分期資料而誤顯示期數；信用卡分期重新選擇一次付清時清除前次期數。
- 維持原有區塊位置與表格設計；付款請求、狀態同步、ATM 配號、退款及訂閱流程不變。

### 3.6.9 - 2026-08-30

**修正 ATM 從「訂單付款頁」重試時，付款請求不會送出、顧客拿不到虛擬帳號。**

SHOPLINE 回報：虛擬帳號這個付款方式，沒有執行 `payment.pay()`，因此金流端未請求付款、未配號。

根因：訂單付款頁的處理依 `remote_outcome` 分流，**缺值一律保守擋下**。`YSGatewayBase` 的 `handle_next_action()` 一直都回傳這個鍵，只有 ATM 的覆寫版沒有。於是顧客從訂單付款頁重試 ATM 時，交易明明已在 SHOPLINE 端建立，前端卻收到「付款結果確認中」的失敗，SDK 的付款程序從不執行、虛擬帳號從不產生，再試又被既存交易保護擋住。此路徑與瀏覽器中斷無關，必定重現。

- ATM 的 `nextAction` 回應補回 `remote_outcome` 與 `failureUrl` 兩個鍵，與 `YSGatewayBase` 一致。**這是補上既有機制的缺漏，不新增任何機制**；訂單狀態流程、通知信、庫存與既有的重複付款保護皆不變動。
- 沙盒實測：修正前交易停在 `CREATED`、無虛擬帳號；修正後 SDK 正常導向收銀台，交易進入 `CUSTOMER_ACTION` 並完成配號。

> 補充實測紀錄：曾評估以 `confirm.autoConfirm = true` 讓 SHOPLINE 伺服器端直接配號、擺脫瀏覽器依賴。沙盒實測結果為**參數被靜默忽略**（送出 `true`，交易查詢回傳 `autoConfirm` 為 `false`、狀態仍 `CREATED`、無虛擬帳號），故未採用。同批實測反向證實虛擬帳號確實由 `payment.pay()` 觸發。

### 3.6.8 - 2026-08-16

**加密退款查詢節奏，並提供後台「立即查詢退款結果」按鈕。**

- 退款自動查詢節奏由 `30 秒／2／10 分鐘／1／6 小時` 改為 `30 秒／1／3／5／10 分鐘／1／6 小時`，前段更密集，絕大多數退款可在商家仍停留於後台時就完成確認。
- 訂單付款資訊區塊在退款確認中時，會顯示狀態說明（已送出 API、尚未收到確認結果、退款參考編號、最後回報狀態）與「立即查詢退款結果」按鈕；查詢採 AJAX，確認成功或失敗後自動重新載入頁面，讓訂單狀態、退款單與金額一次反映到 WooCommerce 原生畫面。
- 手動查詢**不會推進自動排程階段**，商家多按幾次也不會縮短系統自動確認的總時窗；查詢期間以訂單鎖序列化，不會與排程或 webhook 互相干擾。
- 每小時同步新增退款安全網：以「有進行中退款」為條件挑單，補救 Action Scheduler 失效或事件遺失的情況（退款訂單多為處理中／已完成，不在原本的付款掃描範圍內）。
- 在途訂單備註改為明確說明「退款請求已送出 API，但尚未收到確認結果」，並列出自動查詢節奏與手動查詢位置。

### 3.6.7 - 2026-08-16

**退款改為以 SHOPLINE 最終狀態收斂，避免 WooCommerce 提前顯示已退款。**

- SHOPLINE 建立退款回 HTTP 200 後不再直接視為完成；新增 `SUCCEEDED／in-flight／failed／unknown` 分類與退款查詢 API，只有明確 `SUCCEEDED` 才保留或補建 WooCommerce 退款。
- 退款仍在處理或結果未知時，讓 WooCommerce 刪除暫存退款，同時保存金額、原因、品項退款、稅額與回補庫存決策；以固定 reference、idempotency key、訂單鎖與 30 秒／2 分鐘／10 分鐘／1 小時／6 小時排程持續確認。同步階段只做一次立即查詢，不會阻塞後台操作。
- 排程或 webhook 確認成功後，使用 `refund_payment => false` 按原始快照只補建一次本地退款，不會再次呼叫 SHOPLINE；遠端成功但本地補登失敗時改列人工審核並保留稽核資料。
- 中租 zingala 銀角零卡的部分退款會在 API 前以中文訊息擋下；信用卡部分退款維持支援。
- 付款尚未完成結算的訂單改為在 API 前擋下並說明原因（SHOPLINE 對未結算交易只回通用的 `1008 Status error`）；付款最終失敗的訂單會自動回到等待付款，不需要退款。
- 退款 webhook 與查詢結果必須精確核對退款編號、參考編號、付款交易、金額及幣別。排程失敗、回應不符或逾時未決會在訂單頁與訂單列表顯示紅色人工審核提示，管理員結案時會保留歷程並解除 active attempt。

### 3.6.6 - 2026-08-15

**修正非同步付款確認後未寄出商家「新訂單」通知。**

- SHOPLINE 信用卡走 3DS／非同步確認時，訂單狀態流為 `pending → 付款確認中 → 處理中`。WooCommerce 的「新訂單」通知只監聽 `pending／failed／cancelled` 轉入已付款狀態，因此由「付款確認中」轉入時不會觸發，商家收不到新訂單信（顧客信、發票、訂單資料皆正常）。
- 將 `付款確認中 → 處理中／已完成` 接入 WooCommerce 原生 transactional email 流程，並以原生 `WC_Email_New_Order` 寄送，保留商家既有的啟用開關、收件人、主旨與模板設定；同時相容延後寄送（deferred email）。
- 寄送前重新讀取訂單，必須同時具備付款日期與 SHOPLINE 已付款證據（付款狀態或確認歷程）才寄出；人工把未收款的確認中訂單改為處理中不會誤寄。
- 以訂單層級 MySQL 鎖搭配 WooCommerce 原生 `_new_order_email_sent` 旗標防止 webhook、排程查詢與回站同時收斂造成重複寄送；寄送失敗最多重試三次，郵件停用或未設收件人則不重試、也不會日後自動補寄。
- 不回補歷史訂單；付款狀態、庫存、發票、訂閱與顧客郵件行為皆未變更。
### 3.6.5 - 2026-08-09

**修正 3DS 非同步確認完成後，首購訂閱仍停在 pending。**

- WooCommerce Subscriptions 原生只把 `pending`／`on-hold`／`failed` 轉入付款完成狀態視為首次付款；母訂單經 `ys-confirming → processing/completed` 時因此未啟用關聯訂閱。現在透過 WCS 6.9+ 提供的 `wcs_is_subscription_order_completed` 相容 filter，僅在舊狀態為 `ys-confirming`、新狀態是 WooCommerce 付款完成狀態且父訂單已有 `date_paid` 時，交回 WCS 原生啟用流程。
- 不把 `ys-confirming` 加入 `woocommerce_valid_order_statuses_for_payment`，確認期間仍禁止重新付款；也不直接呼叫訂閱 `payment_complete()`，保留 WCS 對 ended、cancelled、active 與續扣排程的原生保護。
- `enter_confirmation()` 原有 renewal 排除維持不變，因此修正只涵蓋首購／母訂單，不改續扣交易流程。WooCommerce 將訂單人工改為 `processing` 本來就會寫入 `date_paid` 並視為已收款，本版維持該原生語意。
- 新增 standalone 契約與 dev-checkout 真實 WCS/HPOS 探針，覆蓋舊行為重現、非同步啟用、下一次續扣排程、重送冪等、非付款目的狀態與管理員 processing 語意。

### 3.6.4 - 2026-07-27

**修正 vendor Hub Client 重複宣告 HPOS 造成 WooCommerce error log 污染。**

- bundled Hub Client 升級至 `2.0.5`，移除 library 內以 vendor `__FILE__` 呼叫 `FeaturesUtil::declare_compatibility()` 的無效宣告，避免 WooCommerce 將非外掛主檔判定為 `Invalid plugin file`。
- HPOS 相容性仍由 SHOPLINE 主外掛以 `YS_SHOPLINE_PLUGIN_FILE` 正確宣告，付款、訂單與 HPOS 功能語意不變。
- 保留 Hub Client 的資料表 activation hook 與 `plugins_loaded` schema fallback；本次不改資料庫初始化流程。

### 3.6.3 - 2026-07-25

**恢復 SHOPLINE Payment 舊版獨立後台入口，並保留電商工具箱整合。**

- bundled Hub Client 升級至 `2.0.4`：中央註冊的 `ys-toolbox` 統一顯示為「電商工具箱」（`dashicons-store`、位置 56），晚期排序會固定將「系統資訊」「聯絡我們」放在最後，並沿用共用的 HTTPS-only Hub URL override（`YS_CART_HUB_URL`／`ys_cart_hub_url`，無效值回退正式站）。
- 恢復 v2.4.4 以前的獨立頂層入口 `admin.php?page=ys_shopline_payment`（`SHOPLINE 金流`），並移至 WooCommerce 區段後、`電商工具箱` 上方；同時保留 v2.4.5 起的電商工具箱子選單 `admin.php?page=ys-shopline-payment`。
- 共用 `ys-toolbox` 已由同站舊版 Hub Client 先註冊時，仍將其「YS Plugin」顯示名稱與頁面標題校正回「電商工具箱」；不改 slug、callback 或既有子選單。
- 兩個 endpoint 共用同一個設定頁 callback、`manage_options` 權限與 option group；不複製設定、不改設定鍵，也不影響付款流程。
- 舊版頂層 endpoint 重新載入原有 color picker 管理員資產，並新增可重跑管理員選單契約防止後續整合再次移除相容入口。
- 設定頁既有粉紫品牌配色與版面維持不變；本版只調整入口位置及共用工具箱排序。

### 3.6.2 - 2026-07-20

**修正錢包回站短暫顯示「等待付款」與跨 gateway customer ID 洩漏。**

- LINE Pay／Apple Pay 等非 ATM 付款完成導轉回商店後，若第一輪 SHOPLINE 查詢仍為 `CREATED`／`CUSTOMER_ACTION`，訂單改進入 `wc-ys-confirming`，感謝頁顯示中立的「付款確認中」並鎖定重付；paid webhook／排程查詢仍以 exact attempt 收斂，付款完成後自動轉為已付款狀態。初次 create 的 nextAction、顧客取消後既有 prior-trade resolver 與 ATM 離線待繳流程不變。
- 修正共用 `Regular` fallback 未檢查 gateway 能力：會員只要有本地信用卡 token，就會讓 LINE Pay／Apple Pay／街口／ATM／中租請求誤帶 `paymentCustomerId`。現在 `customerToken`、customer identity 建立／查詢、綁卡／快捷路由及 `paymentCustomerId` 僅限信用卡、信用卡分期與信用卡訂閱；非卡 gateway 即使收到舊快取、第三方 filter 或異常 mode，也會在前後端最終輸出邊界固定回一般付款。
- 對精確 `1005 + Customer not found` 增加安全自癒：只失效該請求實際使用且仍相符的 user customer mapping 與 instruments cache，避免晚到請求刪除並行重建的新 ID；customer-token 階段會重建一次並重取 token，create-trade 階段只清理後安全退回重試，**不自動建立第二筆交易**。其他 `1005` 不清資料，WC tokens 與訂閱 meta 保留供稽核。
- 付款完成入口改共用 order-scoped completion lock，涵蓋 webhook、回站查詢、人工／排程同步、立即成功與訂閱續扣；以 `date_paid` 作為不可逆 paid history，避免晚到 `PROCESSING` 把 ATM 等已完成訂單降回 `on-hold`，也避免查詢與 webhook 交錯時重跑 WooCommerce 付款完成 hooks。完整退款仍可正常轉入 `refunded`。
- LINE Pay／Apple Pay 的第一個自動補查維持 120 秒；這是原付款 attempt 的確認窗，不是 ATM 專屬鎖。確認中會在建立交易前一致阻擋全部替代付款方式（含 ATM），僅在 exact paid／terminal／customer-action 收斂後恢復既有安全切換流程。
- 新增回站生命週期、五種非卡 gateway 四種 mode、信用卡相容路徑、stale customer 重建、generic `1005` 負向與並行替換保護等可重跑契約。

### 3.6.1 - 2026-07-19

**強化 Apple Pay／LINE Pay 確認鎖的即時收斂，並補齊建立交易 unknown 診斷。**

- 修補一個可確認的降害缺口：訂單已進入 indeterminate 確認鎖、但本地尚無 trade ID 時，v3.6.0 的 `trade.customer_action` webhook 只用 trade ID 找訂單，無法即時收斂，必須等待排程查詢。此缺口不是 ATM 專屬鎖；客戶案件最初如何進入 unknown 仍須以當時 SHOPLINE log 判定，不把尚未取得的證據寫成既定根因。
- `trade.customer_action` 對確認中訂單新增 reference fallback，並交由付款確認服務做 exact-attempt 核對；`referenceOrderId`、trade ID、SHOPLINE payment method、金額與幣別完全相符時，立即清除確認鎖、保留 trade ID 並回到 `pending`，讓下一次付款進入既有 `resolve_prior_trade()` 的取消／重查／歸檔流程後安全切換 ATM。
- 建立交易被分類為 unknown 時，單筆 WooCommerce ERROR log 現在包含 request ID、HTTP status、SHOPLINE error/payment message、response key 清單，以及有無 `tradeOrderId`／`nextAction`；只記結構與錯誤資訊，不記 paySession、token 或完整 response body。
- 解鎖不等於無條件放行：prior-trade resolver 若查不到剛接管的交易，仍保留 trade 並 fail-closed，checkout 與 order-pay 顯示中立的稍後重試訊息，不建立第二筆交易。
- mismatch、malformed、已有付款歷史或收斂鎖忙碌皆維持 fail-closed；沒有放寬 `AUTHORIZED`／`PROCESSING`／未知狀態的重付限制，也未修改 ATM、前端、訂閱或一般信用卡付款流程。
- 新增可重跑契約，覆蓋 LINE Pay／Apple Pay exact `CUSTOMER_ACTION`、unknown 診斷資料、無本地 trade ID 的 reference fallback、金額不符維持確認鎖，以及解鎖後遠端重查失敗不得建立新交易。

### 3.6.0 - 2026-07-17

**新增付款結果確認生命週期，將「尚未確認」與一般待付款／保留狀態明確分離。**

- 新增 WooCommerce 自訂狀態 `wc-ys-confirming`（後台／客戶顯示「付款確認中」）。信用卡、分期、Apple Pay、LINE Pay、街口與中租遇到 `AUTHORIZED`／`PROCESSING`／`PENDING`，或 create/query 回應不明時，會進入此狀態並鎖定重新付款；不視為已付款、不觸發出貨。
- 付款 attempt 以精確 `referenceOrderId`、trade/session ID、SHOPLINE payment method、實送金額與幣別識別。排程查詢、每小時 safety-net、redirect 與 webhook 共用同一套嚴格收斂規則；mismatch、malformed、多筆 active 或未知狀態一律 fail-closed。
- 信用卡／錢包於約 2m、5m、15m、30m、1h、3h、6h查詢；中租於約 5m、15m、1h、6h、24h查詢。時間經過只會觸發查詢，**不會單憑逾時宣告失敗**；最終仍不明則保留鎖定並進入後台「SLP審核」待辦。
- 自動查詢達上限時，除後台紅色待辦、訂單 note 與 log 外，會依 reference 冪等寄送一封「需立即核對」管理員通知；只通知商店管理員，不向顧客宣告成功或失敗。
- 明確已付款結果在訂單級 MySQL named lock 內執行一次 `payment_complete()`；明確 FAILED／EXPIRED／CANCELLED 才退回 `pending`、依 WooCommerce 標準旗標釋放庫存並重新開放付款。客戶與商店管理員各收一封中立通知，依 reference 冪等，不宣稱「未扣款」。
- 終態退回後，感謝頁、我的訂單與 `order-pay` 付款表單均顯示「付款確認未完成」中立提示；`order-pay` 直接使用原生付款按鈕，不重複插入第二個付款命令。
- unknown 後若查得 `CREATED`／`CUSTOMER_ACTION`，會回到既有 prior-trade resolver：保留 trade ID，下一次付款先取消／重查／棄用，維持 Apple Pay／LINE Pay 關閉後換方式的安全流程；ATM 已取得虛擬帳號的離線待繳流程不變。
- 已有 `date_paid` 的訂單不會被晚到 AUTHORIZED／PROCESSING／CUSTOMER_ACTION／FAILED／CANCELLED／EXPIRED webhook 改回未付款或釋放庫存；若競態造成已付款訂單停在確認中，會清除不一致鎖並恢復 paid 狀態，不重跑付款完成 hook。
- WooCommerce Subscriptions 續扣維持 v3.5.36 的獨立 fail-closed 流程；新增 attempt／confirmation meta 全數排除 renewal 複製，避免上一期鎖定資料污染下一期。
- 新增 RD、實作計畫與版控測試：狀態分類、排程、HPOS CRUD、strict session/webhook、customer-pending 收斂、通知冪等、paid-history、convergence lock、續扣 meta 隔離、後台人工審核可見性及付款關鍵機制靜態回歸哨兵。

### 3.5.39 - 2026-07-17

**修正會員信用卡分期的新卡／存卡／既有卡三條付款路徑。**

- v3.5.38 依文件假設 `customerToken` 足以讓分期 SDK 顯示既有卡；測試站現行 SHOPLINE SDK 實測不成立，必須同時提供 `paymentInstrument.bindCard.enable=true` 才會渲染既有卡列表。因此分期改為顯示可選的儲存開關，且 `defaultSwitchStatus=false`、`mustAccept=false`，新卡預設仍不儲存。
- 前端在 `createPayment()` **之前**保存付款工具選擇，避免 SDK 建立 paySession 時替換 DOM，導致既有卡在 checkout／order-pay 被誤判成新卡。SDK 若明確回傳 `paymentInstrumentId`，仍以 SDK 回傳為最高優先。
- SHOPLINE 現行儲存開關是 CSS-module 自製控制項，沒有原生 checkbox；移除「看到儲存文字就視為已勾選」的錯誤 fallback，改為僅認 `checkbox_*` 內的 `active_*` 狀態。未勾選不再誤送 `CardBindPayment`。
- 分期後端三態固定為：`new → Regular`、`new_save → CardBindPayment`、`saved → QuickPayment`；一般信用卡與訂閱路由不變。
- 新增／擴充 PHP 與 Node 契約，鎖定 SDK options、SDK 自製開關、DOM snapshot、checkout／order-pay 共用選卡與後端三態路由。

測試站 sandbox 實機驗證：分期 `saved`／`new`／`new_save` 三路、主信用卡 saved、order-pay saved、零元試用初始訂閱與 `Recurring` renewal 均成功；另重跑 HPOS 庫存 failed 回補、冪等、已付款 guard 與非 SHOPLINE scope。

### 3.5.38 - 2026-07-17

**修正會員信用卡分期「新卡不儲存」必然失敗（User authorization verification failed）。**

- 根因：分期 SDK 對登入會員啟用 `paymentInstrument.bindCard`，但顧客選「新卡不儲存」時後端送 `paymentBehavior=Regular` → SDK／API 不一致，SHOPLINE 拒絕（客戶站 #1933、#1934、#1936、#1937、#1938、#1942 六筆異常訂單共同條件）。此組合自 v3.5.13 起即存在。
- 修正＝分期回歸 SHOPLINE 官方「一般付款」定位（官方規格：分期不顯示儲存卡片選項；會員既有卡列表僅需 `customerToken`）：
  - **前端能力分離（覆核修正）**：`GATEWAY_CONFIG` 拆為 `supportsSavedCards`（可顯示既有卡）與 `supportsBindCard`（可綁新卡）——分期＝`supportsSavedCards:true`＋`supportsBindCard:false`。SDK options 組裝抽出為 `buildSdkOptions()` 並設**最終能力閘門**：只有 `supportsBindCard` 的 gateway 允許 `paymentInstrument.bindCard`；後端設定、前端預設重建及 `sdkOptions` deep merge 任一來源誤傳，皆於最終 options 剝除。`customerToken` 照常傳遞供既有卡列表。
  - **既有卡偵測改依 `supportsSavedCards`**（不再依 bindCard 狀態）——分期會員選既有卡仍正確產生 `mode=saved` → QuickPayment；`isSaveCardRequested` 對不支援綁卡的 gateway 一律 false（分期永不產生 `new_save`）。移除已無消費者的 `isBindCardEnabled()` 與容器 `bind-card-enabled` 旗標。
  - **後端**：分期 SDK 設定移除 `paymentInstrument.bindCard` 與 `forceSaveCard`、保留 `customerToken`；分期路由改為 **既有卡（saved）→ QuickPayment、其餘（new／new_save／未帶 mode）一律 Regular**。升級後須清除頁面/CDN/最佳化外掛的舊 JS 快取，確保瀏覽器載入 v3.5.38 能力分離版本。
- 一般信用卡與訂閱**不變更**（一般信用卡顧客仍可自選是否儲存新卡、訂閱維持 CardBind 流程），僅納入回歸測試。
- 新增版控契約測試：PHP（分期 SDK 設定於會員／訪客／bind-only 情境一律不含 `paymentInstrument`／`forceSaveCard`；直接執行真實 `prepare_payment_data()` 鎖定分期 `new`／`new_save`／缺 mode → Regular、`saved` → QuickPayment，並覆蓋主卡／訂閱回歸）＋ **Node 前端契約 `node tests/js/checkout-contract.test.js`**（載入真實前端檔驗證：最終 SDK options、前端實際產生的 mode——含 checkout 與 order-pay 共用呼叫點、主卡／訂閱回歸）。

**修正獨立安裝（無第三方回補外掛）時，付款失敗訂單庫存永久卡住。**

- WooCommerce core 只在 `cancelled`／`pending` 狀態轉換掛庫存回補（`wc_maybe_increase_stock_levels`），`failed` 不掛；但本外掛自身會把訂單轉為 `failed`（redirect 失敗、webhook `trade.failed`／`trade.expired`、每小時狀態同步、訂閱續扣失敗、後台手動）。v3.5.37 修正旗標後，獨立安裝下 failed 訂單的預扣庫存仍無人回補。
- 於 `YSStatusManager::handle_order_status_change`（既有 `woocommerce_order_status_changed` 監聽、既有 `is_shopline_order()` 把關）新增：**未實收訂單轉入 `failed` 時呼叫 `wc_maybe_increase_stock_levels()`**。單一掛點統一涵蓋所有 failed 轉換路徑；**僅限 SHOPLINE 金流訂單，不全域掛 hook、不影響其他金流**；旗標把關維持冪等（未扣過＝no-op、第三方已回補＝no-op、失敗後重新付款會由標準入口重新扣庫存）。
- **已付款 guard（覆核修正）**：已實收訂單（`date_paid` 非空，例如 processing 被後台手動轉 failed）**不回補**——款項仍在而庫存放出＝超賣風險，回補應由退款／取消流程決定（轉 `cancelled` 時仍由 WooCommerce core 標準回補）。判斷用 `date_paid` 而非 `is_paid()`（訂單已轉 failed 時後者恆為 false）。
- 新增版控契約測試：未付款 failed（pending／on-hold／自訂狀態）觸發回補、**已付款 failed 不回補（不以 old_status 判斷）**、非 SHOPLINE／空 method／非 failed 不觸發。

### 3.5.37 - 2026-07-16

**修正付款未完成時訂單庫存旗標缺失，導致失敗／取消訂單無法回補庫存。**

- 信用卡 3DS／其他 nextAction 付款及 ATM 虛擬帳號改用 WooCommerce 標準 `wc_maybe_reduce_stock_levels()`，扣庫存時同步建立訂單層 `_order_stock_reduced` 旗標。
- 付款失敗或取消時，WooCommerce／第三方結帳強化可依標準旗標執行 `wc_maybe_increase_stock_levels()`；既有 `on-hold` 與成功付款路徑維持冪等，不會重複扣庫存。
- 新增版控契約測試，鎖定 SHOPLINE 兩條 nextAction 路徑不得再直接呼叫 `wc_reduce_stock_levels()`。

### 3.5.36 - 2026-07-15

**小範圍風險修正（承 v3.5.35／v3.5.36 多輪 CODEX／Claude 覆核）**

- **🔴 API 錯誤三態＋不明付款封鎖（防雙扣）**：`process_payment()` 遇 API 錯誤不再一律當「未受理」。新增 `Utils\YSApiError` 分類器：僅「明確 rejected allowlist」（建立前參數/驗簽/權限/設定錯誤，或銀行拒絕、卡片失效、定期付款無法完成等明確終止結果）視為 rejected，**其餘（timeout／空回應／JSON 解析失敗，以及 1001 交易已存在／4003 通路 timeout／4458 processing／1018 未知原因等業務碼）一律 unknown**。所有 return 改帶 `remote_outcome`（`accepted`／`rejected`／`unknown`，消費端完整 switch、未知值 fail-closed）取代原 bool `accepted`。unknown 時標記訂單 `_ys_shopline_indeterminate_ref` 並在**主結帳與 order-pay 產生新 referenceOrderId/冪等鍵前封鎖再建交易**，避免「遠端已建交易但我方未收到→下次用新鍵建第二筆」的雙扣。
- **不明付款收斂（全金流）**：webhook `trade.succeeded/captured` 新增 exact-indeterminate-reference 路徑——以精確 referenceOrderId 命中封鎖訂單、核對 gateway＋金額＋幣別後接管交易入帳（不再僅限 ATM reference fallback）；`trade.failed/expired` 以 exact reference 解除封鎖、允許重試。另加 `query_session` 正向接管：查得 `paymentDetails.tradeOrderId` 才接管，查不到不放行（官方將 paymentDetails 定義為選填）。
- **重新付款失敗回復語意**：依 `remote_outcome` 完整分流——`rejected` 才完整還原付款方式 **ID＋title**（含清空、含同 ID 不同 title）並以頁內 failure 呈現原因；`unknown` 不還原（可能已建交易，還原會孤兒化）改顯示「確認中、勿重複付款」；`accepted` 原樣回傳。
- **訂閱首扣 meta 僅在明確受理時寫**：`YSCreditSubscription` 改以 `remote_outcome === 'accepted'` 為條件（不再用 `result==='success'`／`accepted!==false`，避免 rejected 的 success+redirect 或 unknown 誤寫綁卡 meta）；order-not-found 分支補三態。
- **同末四碼自動選卡點錯風險**：卡片唯一性改依 **distinct SHOPLINE instrument ID**（`$token->get_token()`）而非 WC token 筆數；PHP 僅在唯一時送 `default_card_last4`。前端 `_tryAutoSelectDefaultCard` 再加一層：**只在 SDK 實際渲染出恰好一個 last4 相符 item 時才自動點選**（本地 token 不等於 SDK 渲染），撞號則不點、改手選。
- **abandoned-paid 三分類＋backfill＋可結案**：`guard_abandoned_trade_paid` 依 `already_paid` 三分——`duplicate_paid`（現行已付款＝重複收款→退舊）／`abandoned_paid_current_exists`（棄用實收、現行另有交易，**其狀態未查證、要求人工核對，不宣稱待付款**，舊交易才是實收→勿盲退）／`paid_no_current_trade`（棄用唯一收款、未入帳）；冪等改「本筆已建 review data 才跳過」，使 v3.5.35 僅寫 paid-list 的舊事件（如 #11824）能 backfill 補上旗標；持久化 `_ys_shopline_manual_review` 後台可追蹤（訂單列表「SLP審核」欄🔴／✔＋編輯頁告警），「訂單動作→標記已結案」（`_ys_shopline_manual_review_resolved`）；一律不自動 `payment_complete`。
- **覆核二輪 P0 加固**：① 成功回應**缺 `tradeOrderId`（契約必填）一律 unknown＋標記封鎖**（nextAction/CREATED 亦然），杜絕「無 marker、無 trade ID→下次遞增 reference 建第二筆」的繞過。② `query_session` 正向接管改**核對 session root（`referenceId`＋`amount`＋幣別）並只接管 paymentDetails 中「已收款」那筆**（不選第一筆，杜絕 `[FAILED old, SUCCEEDED new]` 選到 old_failed 後誤放行；paymentDetails 元素僅含 tradeOrderId/status/paymentMethod，reference/amount 在 root）。③ 移除「任何 `TRADE_ORDER_ID` 即清 marker」的泛化（舊失敗交易 meta 不再誤清；解除封鎖僅靠 is_paid 或 webhook exact convergence）。④ webhook 接管前的方式核對改比對 **marker 存的期望 SHOPLINE payment method vs webhook payload `payment.paymentMethod`**（非本地 WC gateway）。
- **覆核三輪：接管全面 fail-closed（杜絕 fail-open 漏接管）**：① `query_session` 正向接管改為 **session root 必須完整且完全相符**（`referenceId`＋`amount`＋幣別任一缺失或不符即不接管，取代「有值才比、缺值放行」）；paid detail 必須 **`paymentMethod` 與期望 SHOPLINE method 相符**（官方列為必填，缺失視為不符）；依 **distinct tradeOrderId 去重後恰好一筆已收款才接管**，零筆或多筆（雙付款異常）一律維持封鎖。② webhook 接管：**payload 缺 `payment.paymentMethod` 視為 malformed → 拒絕**（不再僅憑 reference／金額／幣別就清 marker 入帳）。③ 抽出單一共用嚴格 selector `Utils\YSTradeStatus::select_representative_trade_id()`（唯一已收款 > 唯一顧客處理中 > 留空），**`YSSessionDTO::from_response` 狀態同步不再盲取 `paymentDetails[0]`**（同修 `[FAILED old, SUCCEEDED new]` 誤選舊失敗筆），resolver 與狀態同步共用同一規則、不再各行其是。
- **覆核四輪：selector 納入在途/未知＋marker 保存實送 envelope**：① 共用 selector 改為 **忽略 terminal-safe、其餘可辨識狀態（已收款／顧客處理中／在途 `PROCESSING`·`AUTHORIZED`·`PENDING`）皆算 active、未知或空狀態一律 fail-closed 回空、去重後恰好一筆 active 才回**——修正原本只看「已收款／顧客處理中」而**忽略在途與未知交易**，導致每小時狀態同步（`YSSessionDTO`→`YSStatusManager`）誤寫較低風險或已付款交易、遮蔽另一筆仍可能收款的交易（後續重付或第二筆 capture 形成未告警的重複收款）。單筆在途會被回傳供狀態同步追蹤，接管入帳仍由 `is_paid()` 把關。② **indeterminate marker 改保存「實際送給 SHOPLINE 的 request envelope」** — `mark_indeterminate()` 接收 `$payment_data`，記錄實送 `referenceOrderId`／`amount.value`／`currency`／`confirm.paymentMethod`，不再用 Woo 訂單總額與 gateway method 重算。修正**零元訂閱回歸**：CardBind 實送 `amount=10100` 但 marker 記 `0`，導致 unknown 後 `query_session`／paid webhook 金額核對永遠失敗、訂單持續鎖定。
- **覆核五輪：selector 對 malformed 明細 fail-closed＋DTO root 不得繞過**：① 共用 selector 對 **malformed 明細（非陣列／缺 `tradeOrderId`／缺 `status`）一律回空**，**唯一允許忽略（continue）的是「欄位完整且 terminal-safe」**——杜絕「另一筆無法識別但仍在途的交易」被靜默略過後、resolver 誤接管較低風險那筆並清 marker（`[SUCCEEDED paid-a, PROCESSING 缺 tradeOrderId]` 原會接管 paid-a）。② `YSSessionDTO::from_response` **一律經共用 selector 從 `paymentDetails` 產生交易 ID，root `tradeOrderId` 不再優先繞過安全判斷**——原本「root 有值就用、root 空才跑 selector」會讓多筆 active／malformed 時用 root 遮蔽 selector 的 fail-closed，把較低風險或錯的那筆寫進訂單 meta。
- **排程續扣納入同一三態防雙扣契約**：`process_subscription_payment()` 不再把所有 `WP_Error` 當成可換卡重試；只有明確 `rejected` 才能從訂閱綁定卡 fallback 到使用者預設卡。timeout／空回應／解析失敗、成功樣回應缺 `tradeOrderId`、未知狀態一律保存實送 reference／金額／幣別／方式為 indeterminate，停止第二張卡與後續新 reference；`PROCESSING`／`PENDING`／`AUTHORIZED` 等在途狀態保留交易並轉 `on-hold`。官方明列的銀行拒絕與定期付款 `4900`～`4902` 納入明確 rejected，避免正常拒絕被誤鎖。
- **續扣前次交易與跨期 meta 隔離**：每次排程扣款在建立新交易前先收斂 indeterminate 與本期既存 trade；已收款完成訂單、終態才放行重試、在途／未知／查詢失敗均阻擋。依 WooCommerce Subscriptions 的 opt-out 複製機制，新增 `wcs_renewal_order_meta_query` 排除交易 ID、reference、狀態、review、indeterminate 等 order-scoped meta，只保留 subscription-scoped customer／instrument；並以 `{renewal_order_id}_` reference 前綴辨識及清除既有跨期殘留。
- **query_session 正向收斂完成入帳**：嚴格核對後確認唯一已收款交易時，除寫入 trade/status 與清 marker，也立即呼叫 `payment_complete()`；排程續扣不再依賴不存在的前端 redirect handler 才完成訂單。
- **版控契約測試**：新增 standalone selector／DTO／API 三態／訂閱續扣整合測試，固定命令 `php tests/run.php`；測試涵蓋 timeout 與業務碼 `1001`／`4003` unknown 不 fallback、缺 trade ID 封鎖、`4450`／`4900` 明確拒絕才換卡、同卡不重試、`90011_` 不誤判為訂單 `9001_` reference 前綴、退款／空白／未知前次狀態、既存 in-flight/indeterminate pre-create guard、跨期 meta 排除。`tests/` 由 `.gitattributes export-ignore` 排除，不進 release zip。

### 3.5.35 - 2026-07-14

**修正 order-pay（重新付款）頁取消 Apple Pay／3DS／授權視窗後無法換其他付款方式**

故障模式（客戶站實錄）：顧客在重新付款頁按下付款後關閉 Apple Pay／3DS 視窗，交易停在 CREATED／CUSTOMER_ACTION（官方文件：未付款交易可能長達 6 小時才 EXPIRED）；既存交易保護只放行 FAILED／EXPIRED／CANCELLED，導致切換任何付款方式都被擋，且錯誤原因滯留 session、前端只看到通用錯誤。另外切換付款方式後 SDK 掛載未完成時按付款會直接 alert 斷頭。

- **前次交易統一解決（resolve_prior_trade）**：CREATED／CUSTOMER_ACTION（顧客端未完成＝無授權、無款項在途）先 best-effort 取消（VA 跳過，實測不支援）→**一律重查取權威狀態，依重查結果嚴格分類**：PAID→導付款結果頁；TERMINAL→乾淨放行；仍 CREATED／CUSTOMER_ACTION→棄用舊交易放行（歸檔 `_ys_shopline_abandoned_trade_ids`＋⚠️ note）；**PROCESSING／AUTHORIZED／未知／重查失敗一律 blocked，不棄用、不改任何 meta**（Review P1-1 fail-closed，杜絕款項在途時誤放行造成重複扣款）。實測 SHOPLINE 取消 API 僅支援已授權交易，對顧客未完成家族一律拒絕（VA「not support cancel」、LinePay「can not cancel」），故此家族靠「重查仍未完成」判定棄用。主結帳同單重試共用同一邏輯（`check_prior_trade_status` 改為轉接層），一併解決主結帳「關視窗後卡既存交易至過期（最長 6 小時）」死鎖。
- **歸檔交易 webhook 防護（Review P1-2）**：被棄用的舊交易若顧客事後仍完成付款，其 paid／captured webhook（trade.succeeded／trade.captured）在入口即以 referenceOrderId 反推訂單、比對歸檔清單攔截：**不觸發 payment_complete、不覆寫現行交易 meta**，改記 🔴 重複收款警示 note＋ERROR log、將該筆記入 `_ys_shopline_abandoned_trade_paid_ids` 供人工退款。修正歸檔清單原本 write-only（舊 ATM 事後入帳覆寫現行交易、舊卡／LinePay 事後成功被靜默丟棄）。
- **P0 付款方式延後提交＋失敗回復**：`ajax_pay_for_order` 過去先儲存新付款方式再判斷舊交易，失敗的變更嘗試會污染 payment method，進而把其他金流的有效交易誤當 ATM 清掉（產生兩筆可付款交易＝重複收款風險）。改為前次交易解決成功後才改寫付款方式，付款未成立即回復原方式。
- **移除 ATM 盲目清理出口**：改由 `resolve_prior_trade` 統一取消／清理；ATM 同方式重用前以遠端實況驗證交易確為 VirtualAccount 且待顧客付款（`verify_reusable_offline_trade`），本地 meta 不再單獨信任。
- **訂單級付款互斥**：`ajax_pay_for_order` 以 MySQL `GET_LOCK`（每訂單一鎖）序列化 cancel→query→create 鏈，雙分頁／連點併發只允許一條，其餘回覆「另一筆付款請求正在處理中」。
- **order-pay 等待 SDK 掛載**：付款當下改以 `isMountHealthy(gatewayId)` 判定（instance 存在＋容器 iframe／內容健在，Review P2：instance 在但 iframe 已被結帳更新替換脫離 DOM 時也算不健康），不健康則輪詢等待掛載完成後自動續行（共用 DEFER 常數；5 秒未健康 `forceRemount` 自癒一次、20 秒硬逾時才報錯；等待期間鎖定付款鈕、切換金流即中止等待）。
- **信用卡已存卡快速結帳健康判斷（Review P1-3）**：`isMountHealthy()` 對 CreditCard 原本只認 PCI iframe，但**會員已存卡**情境 SDK 渲染的是 saved-card 列表（class 含 `shoplinepayments_item_`，無 iframe）→ 被誤判不健康 → 主結帳 placeOrder 走 `isCheckoutBusy→deferPlaceOrder→` 5 秒 `forceRemount →` 紅字「付款元件重新載入中」，等於擋掉已存卡快速結帳（wecoware 客戶站實錯）。改為「iframe 或 saved-card 列表任一存在」皆健康，只有容器空／只剩 loading spinner／DOM 被替換才 defer/remount。此判斷三處共用（onUpdatedCheckout／doMount／isCheckoutBusy＋order-pay），一併修好主結帳與 order-pay。
- **錯誤訊息透傳**：`ajax_pay_for_order` 失敗時把 WC session error notices 收攏為純文字 `messages` 回傳並清空（原因不再滯留 session）；前端 order-pay 全面以頁內 WooCommerce notice 取代 `alert()`（自動 sanitize＋escape，支援多行）。
- **共用狀態分類器**：新增 `Utils\YSTradeStatus`（TERMINAL_SAFE／PAID_RISK／CUSTOMER_PENDING），`YSStatusManager` 常數改為別名，取消閉環與前次交易解決共用單一事實來源。

### 3.5.34 - 2026-07-11

**修正快速付款（自動填入）在結帳更新期間送單導致 3DS 未啟動、交易卡在 CREATED**

正式站故障模式：自動填入觸發的 WooCommerce 結帳更新（`update_checkout`）在使用者按下單前後落地，替換付款區 DOM 並換掉 SDK instance，導致後端已建立 SHOPLINE 交易、前端卻無法執行 `payment.pay(nextAction)`（3DS 永不啟動），交易停在 CREATED 直到約 1 小時後 EXPIRED；期間同單重試被既存交易保護阻擋。

- **結帳更新沉澱 gate**：`placeOrder` 入口以實體狀態（更新事件在途 / wc-ajax 請求在途 / SDK 掛載健康）判斷可否起跑；未就緒則鎖定下單按鈕並自動等待沉澱（最多 5 秒）後續行，把「等幾秒再按就不會錯」自動化。
- **掛載健康判斷分金流家族（`isMountHealthy`，三處共用）**：只有卡片家族（信用卡/分期/訂閱，`paymentMethod=CreditCard`）的 SDK 渲染 PCI iframe，健康＝iframe 存在；ATM / LINE Pay / Apple Pay / JKO / BNPL 只渲染 DIV/按鈕，健康＝instance 存在＋容器在 DOM＋SDK 已渲染內容——對非卡金流要求 iframe 會讓 gate 永遠 busy 而完全無法下單（首版實測 regression，已修並回歸各金流）。
- **逾時＝fail-closed 檢查點（非開閘）**：等待到 5 秒檢查點時，仍有實體在途證據（wc-ajax XHR 在飛 / 更新事件在 grace 期內）＝慢而未壞 → 不清狀態、不放行，續等真正的完成信號（20 秒硬上限後停止並提示重整，不自動送單）；只有「無任何在途證據且掛載本體壞死」才走 `forceRemount`（中止在途請求、狀態機歸零後重掛，脫離 state 卡在 loading 的死局）。
- **wc-ajax 在途以真實 jqXHR 集合追蹤**：折價券、第三方加購/移除等 cart 突變只在自己的 AJAX 成功後才觸發 `update_checkout`，事件 flag 看不到前置請求；以全域 ajaxSend/ajaxComplete 維護在途 jqXHR 集合並以 `readyState` 過濾自癒（不用會漂移、需逾時清零的裸計數器）。
- **提交期間凍結生命週期**：`updated_checkout` 於提交中不再清除 instance、不重掛、不解除提交鎖（解鎖只留 `checkout_error`）；被略過的更新在失敗解鎖後補做重掛。
- **nextAction 沿用原 instance**：建立 paySession 的 SDK instance 以參數一路傳遞至 `processNextAction`（主結帳 + pay-for-order 皆改），不再於回應後從全域 map 重查。
- **instance 遺失時導向訂單付款頁**：訂單與交易已建立卻無 instance 可用時，導向 pay-for-order 頁讓訂單可見並重掛重試（原本僅顯示「請重新整理」，訂單隱形）。
- **腳本單例守衛**（防衛性）：結帳頁腳本被外部區塊重繪機制重複執行時，只允許第一份存活，避免多套 closure 互搶掛載。
- **取消失敗改以遠端實況分級**：本地 meta 已終態時跳過 cancel API；取消失敗（1008 僅為通用 Status error，另有 6001/6002/6401 等）一律**查詢交易實際狀態**再定級——遠端已終態＝warning 無風險；遠端已收款＝ERROR＋「立即退款」備註；遠端進行中＝ERROR＋後台核對備註；查詢失敗＝ERROR＋無法確認風險備註。
- **取消結果追蹤閉環**：取消 API 回 200 但狀態非終態（官方：可能 PROCESSING）或取消失敗但遠端仍進行中時，**排程單次 followup**（2 分鐘後首查、之後每 5 分鐘、最多 5 次）主動確認最終結果——已取消訂單不在 pending/on-hold 的 cron 掃描範圍，沒有這條路徑付款狀態會永久停住；`trade.cancelled` webhook 對已取消訂單也改為補寫付款狀態 meta（不動訂單狀態），雙路收斂。
- **下單按鈕共用鎖（window 級引用計數）**：defer 與 YS 結帳優化外掛共用 `window.__ysPlaceOrderLocks` 引用計數——「各自記取得前狀態」在雙持有情境仍會互解（A 持鎖期間 B 取鎖，A 先釋放會 enable 掉 B 的鎖），改為 count 歸零才考慮 enable、尊重首位取鎖時的外部 disable；`resetAllSubmitLocks()` 對 `#place_order` 僅在無人持鎖時 enable。
- **取消追蹤斷鏈補齊**：取消失敗且首查也失敗時同樣排程 followup（不再寫備註即斷）；followup 執行時 API 暫時不可用改為重排下一次；`wp_schedule_single_event` 失敗留 ERROR。
- **取消終態集合補齊**：安全終態納入 REFUNDED（款項已退回）；已收款風險納入 PARTIALLY_REFUND（部分退款＝仍有款項在店家側），避免重試耗盡後誤報。
- **舊 ATM 入帳 fallback 核對**：referenceOrderId fallback 命中後，入帳前核對 gateway 歸屬＋`paymentMethod === VirtualAccount`（此 fallback 僅服務舊 ATM 帳號入帳）＋金額＋幣別；金額讀取採**官方 `trade.succeeded` 電文欄位 `payment.paidAmount`（備援 `order.amount`）**，未帶金額或幣別、或任一不符即拒絕自動入帳（fail-closed，留 ERROR 與訂單備註）——官方格式 7 案例測試矩陣全數通過。
- **取消流程終態集合全面套用**：本地跳過檢查（cancel 前）與取消 API 即時回應分類與 followup 使用同一組 `TRADE_TERMINAL_SAFE` / `TRADE_PAID_RISK` 集合——已退款交易不再呼叫取消 API；即時回應為安全終態直接收斂、為已收款立即示警，不再延後兩分鐘等 followup 分類。

### 3.5.33 - 2026-07-01

**修正「已授權待確認」感謝頁標題寫死為分期，未跟隨付款方式**

- 一次付清信用卡訂單在 hitrust 3DS 中間態時，感謝頁綠色標章原本一律顯示「分期付款授權成功，等待銀行確認」，即使實際為一次付清。
- `YSOrderDisplay::render_authorized_pending_notice` 改為依 WC gateway 動態選標題：
  - 信用卡分期 / 中租零卡 → 「分期付款授權成功，等待銀行確認」
  - 一次付清信用卡 / 訂閱 → 「信用卡授權成功，等待銀行確認」
  - 其餘 → 「付款授權成功，等待銀行確認」

### 3.5.32 - 2026-06-23

**修正 SDK initData.paymentInstrument 參數異常 (4208)：移除 textType**

- v3.5.30 / v3.5.31 在 `bindCard.protocol` 內新增的 `textType`，在 `switchVisible:true`（顯示勾選框）+ 有 `customerToken` 的情境下會觸發 SDK 錯誤 4208「initData.paymentInstrument 參數異常」，導致信用卡結帳無法載入。
- 三處（訂閱 / 一般信用卡 / bind-only）皆移除 `textType`。原始可正常綁卡的設定本來就沒有 `textType`，移除不影響綁卡。
- 保留關鍵修法：`bindCard.enable:true`（訂閱 / bind-only 強制；一般信用卡對登入用戶開放）與 `mustAccept:false`。

### 3.5.31 - 2026-06-23

**一般信用卡：儲存卡片選項對所有登入用戶開放（與 customerToken 解耦）**

- **問題**：一般信用卡 gateway 的「儲存卡片」勾選框原本綁在 `customerToken` 是否存在。首次顧客若 `customer/token` API 尚未成功，看不到勾選框 → 無法儲存卡片。
- `YSCreditCard::get_sdk_config`：閘門改為「是否登入」（`get_current_user_id()`）。登入用戶一律顯示勾選框（`switchVisible:true`、預設不勾、用戶自選），新增 `textType`。
- `customerToken` 仍照舊用於顯示既有卡列表；「能否儲存新卡」僅取決於是否登入。
- 訪客（未登入）不送 `paymentInstrument` → 不顯示勾選框，無法儲存卡片（維持原樣）。

### 3.5.30 - 2026-06-23

**修正訂閱 / 綁卡的 SDK bindCard.enable，讓 SHOPLINE 真正建立 paymentInstrument**

- **根因**：SLP 客服確認，SHOPLINE 以 SDK 的 `paymentInstrument.bindCard.enable` 為準；即使 Server API 帶 `savePaymentInstrument:true`，若 SDK `enable=false` 仍不綁卡並回 `savePaymentInstrument:false`。
- 訂閱 gateway 原本 `enable` 綁在「是否有 customerToken」，導致**首次訂閱顧客（無既有 token）** 被送 `enable=false` → 卡片永遠綁不上 → 訂閱無法續扣。
- `YSCreditSubscription::get_sdk_config`：`bindCard.enable` 改為一律 `true`（與 customerToken 解耦），`mustAccept` 改 `false`，新增 `textType`。
- `YSGatewayBase::get_sdk_config`（新增付款方式 / 訂閱變更付款 / $0 試用 bind-only）：`mustAccept` 改 `false`，新增 `textType`（`enable` 本就為 `true`）。
- 一般信用卡（非訂閱）儲存卡片維持不變：仍由顧客自行勾選（`switchVisible:true`、預設關閉）。

### 3.5.27 - 2026-05-21

**Guard admin phone notice from checkout filters**

- Stop the SHOPLINE settings page from calling `WC()->checkout()->get_checkout_fields()` while rendering the phone notice.
- Read billing phone availability from WooCommerce address fields instead, avoiding fragile `woocommerce_checkout_fields` callbacks in wp-admin.
- Add a regression test that simulates a third-party checkout field filter failure and confirms the settings notice still renders.

### 3.5.26 - 2026-05-19

**Unify SHOPLINE admin box spacing**

- Remove the postbox content padding from both SHOPLINE admin payment boxes.
- Use the same no-inner-frame table styling for order payment info and subscription card binding.
- Remove the duplicate inline order payment heading so both boxes use only the WooCommerce postbox title.

### 3.5.25 - 2026-05-19

**Unify subscription card box styling**

- Remove the extra inner `widefat` border from the subscription-bound card table.
- Keep the subscription-bound card table visually aligned with WooCommerce admin postbox tables.

### 3.5.24 - 2026-05-19

**Move subscription card binding to its own admin box**

- Render the subscription-bound card table as an independent WooCommerce admin meta box.
- Keep the subscription card box on subscription edit screens only, between the order data area and order items.
- Keep regular order payment summaries out of subscription edit screens.

### 3.5.23 - 2026-05-19

**Minimize card BIN storage and logs**

- Redact card BIN/IIN fields such as `bin`, `cardBin`, and `issuerBin` in SHOPLINE API debug logs and general logger context.
- Remove card BIN/IIN fields from stored `_ys_shopline_payment_detail` snapshots before saving order meta.
- Sanitize legacy payment detail snapshots on read so admin/frontend displays never consume BIN fields.
- Keep card display limited to last4 and keep recurring payments using `paymentInstrumentId`.

### 3.5.22 - 2026-05-19

**Minimize admin order payment panels**

- Move the SHOPLINE order payment summary into a low-priority order meta box so it appears below the order items section.
- Reduce the order payment summary to payment method, payment status, and payment identifier only.
- Keep customer saved-card lists only on `wp-admin > Users > Edit User`.
- Render subscription-bound card details only on subscription edit screens, below order data and above order items.
- Keep the admin order render path local-only; it does not call the SHOPLINE API or force card sync.

### 3.5.21 - 2026-05-19

**Restore admin order payment panel**

- Add a SHOPLINE payment meta box to WooCommerce order and subscription edit screens, including HPOS screens.
- Show the customer's local saved cards, default/expired status, and masked SHOPLINE instrument IDs.
- Show subscription card bindings, next payment date, and whether the bound card still exists locally.
- Show order payment details for SHOPLINE credit card, subscription, ATM, JKOPay, Apple Pay, LINE Pay, and Chailease BNPL records from local order meta.
- Keep the order edit render path local-only; it does not call the SHOPLINE API or force card sync.
- Add `tests/admin-order-payment-box-static.php` to lock the order/subscription admin panel.

### 3.5.20 - 2026-05-19

**Add admin user card overview**

- Add a SHOPLINE payment section to `wp-admin > Users > Edit User`.
- Show local WooCommerce saved cards, default/expired status, token IDs, and masked SHOPLINE instrument IDs.
- Show SHOPLINE WooCommerce Subscriptions bindings and flag subscriptions whose instrument ID has no local saved card.
- Show recent local SHOPLINE payment records for the user.
- Add a manual admin-only card sync button; opening the user edit page reads local data only and does not call the SHOPLINE API.
- Add `tests/admin-user-cards-static.php` to lock the admin display, permission, nonce, and performance boundaries.

### 3.5.19 - 2026-05-11

**Fix Chailease BNPL installment count**

- Pass configured BNPL `installmentCounts` into the SHOPLINE SDK.
- Send the selected BNPL count from checkout and pay-for-order as `ys_shopline_bnpl_installment`.
- Create BNPL trades with `confirm.paymentMethodOptions.installments.count`, not legacy `confirm.installment`.
- If only one BNPL count is configured, use it as a backend fallback when the frontend does not post a count.
- Add `tests/bnpl-installment-static.php` to lock the 36-period BNPL flow.

### 3.5.18 - 2026-05-09

**重新打包 3.5.17（程式碼相同，修正打包格式）**

- 3.5.17 zip 因使用 PowerShell `Compress-Archive` 打包，路徑分隔符為反斜線，Linux 解壓後檔名變成 literal `\` 而非資料夾，且檔名包含版本號導致 WordPress 建立巢狀資料夾。
- 本版 zip 改用 Python `zipfile` 打包（正斜線路徑），檔名 `ys-shopline-via-woocommerce.zip` 不帶版本號，符合 WordPress plugin 安裝慣例。
- 程式碼與 3.5.17 完全相同，無新功能、無 bug fix。
- 已撤回 3.5.17 release，請改用本版。

### 3.5.17 - 2026-05-09 [已撤回]

**付款方式 ICON 本機化與後台開關**

- 新增「啟用付款方式 ICON」後台設定，預設開啟，可關閉所有付款方式圖示。
- ATM、街口支付、LINE Pay、zingala 圖示改為外掛內建 WebP，避免結帳頁依賴外部圖片 URL。
- 信用卡、分期、訂閱保留 Visa / Mastercard / JCB 本機圖示，並一併受 ICON 開關控制。
- Apple Pay 補回外掛內建 SVG 圖示，並一併受 ICON 開關控制。
- 新增 `tests/gateway-icons-static.php` regression test，鎖定本機資產與開關行為。

### 3.5.16 - 2026-05-07

**修正 ATM 保留/等待付款訂單的前端顯示與變更付款方式流程**

- ATM 已取得虛擬帳號時，`pending` / `on-hold` 感謝頁與訂單頁都顯示「等待轉帳」與 ATM 繳費資訊。
- 離線付款且已有繳費資訊時，按鈕改為「變更付款方式」；未取得離線付款資訊時保留「立即付款」。
- 允許 ATM `on-hold` 訂單進入 WooCommerce order-pay，讓保留狀態也能變更付款方式。
- 變更付款方式送出前會清除舊 ATM 虛擬帳號、舊 trade id 與付款狀態 meta，避免新付款流程仍被舊離線付款資訊干擾。
- 新增 `tests/offline-payment-display-static.php` 靜態 regression test。

### 3.5.15 - 2026-05-05

**修正 redirect return 雙重觸發導致重複完成訂單 / 重複備註**

- `YSRedirectHandler` 在 `SUCCEEDED/SUCCESS/CAPTURED` 分支加入 payment completion claim lock。
- `YSWebhookHandler` 的 `trade.succeeded` / `trade.captured` 也使用同一把 lock，避免 webhook 與 redirect return 同時完成同一筆訂單。
- 完成付款前會寫入 `_ys_shopline_payment_complete_lock`，立即重新讀取訂單確認 lock owner，並再次檢查 `is_paid()`。
- 只有取得 lock 且 fresh order 尚未付款的 request 會執行 `payment_complete()` 與新增「SHOPLINE 付款已確認」備註。
- 針對 SHOPLINE 信用卡 / 分期在 3DS 後可能延遲回傳或使用者重整 return URL 的情境，避免同一筆訂單被兩個 PHP request 同時完成。
- 新增 `tests/redirect-double-fire-static.php` 靜態 regression test。

### 3.5.14 - 2026-05-02

**修正 SHOPLINE gateway 註冊開關與 WooCommerce 啟閉狀態責任邊界**

- 外掛設定頁的各付款方式開關改為只控制是否註冊到 WooCommerce payment gateways。
- 註冊後實際是否在結帳、加卡、重新付款流程可用，改由 WooCommerce 原生付款方式 `enabled` / `is_available()` 判定。
- `ys_shopline_enabled` 總開關關閉時不再註冊任何 SHOPLINE gateway。
- 直接 AJAX 入口補上 WooCommerce enabled / availability 檢查，避免關閉的付款方式仍可被前端流程呼叫。

#### 升級指南（自動 migration）

升級到 3.5.14 時，外掛會自動執行一次性 migration（`plugins_loaded` priority 5）：

1. 將舊版 `ys_shopline_{gateway}_enabled` option 同步到 WooCommerce 原生 `woocommerce_{gateway_id}_settings` 的 `enabled` key。
2. 完成後寫入 `ys_shopline_db_version = 3.5.14`，後續不再重跑。
3. 已被使用者主動設定的 `enabled` 值不會被覆蓋（只在 settings 沒設過 `enabled` 時寫入）。

升級後可至「**WooCommerce > 設定 > 付款**」確認各 SHOPLINE 付款方式的啟用狀態與排序。日常啟閉與排序由此頁面管理，外掛設定頁僅控制是否「註冊」進來。

#### 總開關注意事項

`ys_shopline_enabled` 全局關閉時：
- 所有 SHOPLINE gateway **不會註冊**到 WooCommerce。
- ⚠️ 既有訂單退款、訂閱續扣（Recurring）會失敗，因為依賴 `WC()->payment_gateways->payment_gateways()` 取得 gateway 實例。
- 請在沒有未完結 SHOPLINE 訂單與 active 訂閱時才關閉，或先用 WooCommerce > Payments 個別停用即可。

### 3.5.13 - 2026-04-29

**修正 saved card + 信用卡分期資料流**

#### 根因

信用卡分期應使用 SHOPLINE `CreditCard` SDK 搭配 `installmentCounts`，不是 `ChaileaseBNPL`。`ChaileaseBNPL` 是中租零卡 / BNPL 路徑，切換後只會顯示期數選擇，不會渲染信用卡或已儲存卡 UI。

#### 修法

- 分期 gateway 保持 `paymentMethod: CreditCard`，並傳入 `installmentCounts`。
- 分期重新啟用 `customerToken + paymentInstrument.bindCard`，讓 SDK 可顯示已儲存卡與新卡儲存選項。
- 前端送出 `ys_shopline_payment_instrument_mode`：`saved` / `new` / `new_save` / `regular`。
- 後端依模式決定 API：
  - `saved`：`QuickPayment + paymentCustomerId + paymentMethodOptions.installments.count`，不送 `savePaymentInstrument`。
  - `new_save`：`CardBindPayment + savePaymentInstrument:true + paymentMethodOptions.installments.count`。
  - `new`：`Regular + paymentMethodOptions.installments.count`。
- 已驗證 sandbox saved-card 分期成功：`referenceOrderId=1311_1`，`CreditCard + QuickPayment + installments.count=3`，SHOPLINE 回 `SUCCEEDED`。

#### 注意

舊測試中 `1018 Business error` 經 SHOPLINE 回覆確認為 sandbox 端設定/行為問題；插件端避免再把既有卡誤送成 `CardBindPayment + savePaymentInstrument:true`。

### 3.5.12 - 2026-04-29

**分期 saved-card 停用策略一致性修補**

- 前端 `ys_shopline_credit_installment` 改為 `supportsBindCard:false`，避免後續 fallback 邏輯把分期誤判為可綁卡 gateway。
- 分期 SDK config 明確移除 `customerToken` / `paymentInstrument` / `forceSaveCard`，確保分期只走新卡輸入，不顯示既有卡或儲存卡 UI。
- 靜態 regression test 改為驗證 v3.5.11 的新產品策略：分期不混用 bindCard / saved card。
- README 修正 Block Checkout 目前為停用狀態，避免交付文件與程式行為不一致。

### 3.5.11 - 2026-04-29

**分期不混用綁卡 + PROCESSING/AUTHORIZED 中間態 + ICON 本地化 + 分期期數送單筆修正**

#### Codex 部分（先 push）
- 信用卡分期被建成一次付清的資料流修正：SDK 回傳分期期數送到後端 `ys_shopline_installment`，後端建立交易時保留 `confirm.installment`（修「送單筆而非分期」bug）
- 重新付款頁的 SDK config 用訂單金額判斷 `installmentCounts`（pay-for-order 頁 cart 為空問題）
- Redirect return 遇 `CREATED`/`PROCESSING` 短暫 polling 3×2 秒重查交易狀態
- `get_installment_context_total()` helper 抽取（從 cart / order 統一抓金額）

#### 本次補充（Claude 部分）

#### A. 分期 gateway 強制 disable bindCard / customerToken / saved card UI

**問題**：v3.5.10 之前分期 gateway 同時啟用 bindCard，但 SHOPLINE 規格將「分期」歸類為**一般收款**，「綁卡/快捷/定期」是另一獨立場景，兩者混用造成：
- #1290 / #1291 撞 1018 Business error / CONFIRM_FAILED（user 選 saved card → SDK 不暴露 instrumentId → 後端誤走 CardBindPayment → SHOPLINE 拒絕重綁同卡）
- 分期下誤觸發 v3.5.10 BIND_CARD_NOT_PERSISTED 警告
- 分期下 v3.5.8 default 卡 auto-select 邏輯誤跑

**修法**：
- `YSCreditInstallment::get_sdk_config`：`unset($config['customerToken'])`，不再注入 `paymentInstrument.bindCard`
- `YSGatewayBase::prepare_payment_data`：對 `ys_shopline_credit_installment` 強制 `$use_bind_card = false`
- 分期一律走 `Regular` paymentBehavior，跟業界標竿（Stripe/綠界/藍新）對齊

**影響**：
- 一般信用卡（`ys_shopline_credit`）saved card 流程**完全不變**
- 訂閱 gateway（`ys_shopline_credit_subscription`）的 bindCard 完全保留
- 只有分期 gateway 行為改變：UI 不顯示 saved cards，使用者一律「使用新卡」填卡

#### B. PROCESSING/AUTHORIZED 中間態處理 + 感謝頁綠標

**問題**：v3.3.3 起就存在的 UX bug — 高額信用卡 / 分期走 hitrust 3DS 後 SHOPLINE 進 `status=PROCESSING + subStatus=AUTHORIZED` 中間態（卡片已授權，等待 capture/settle 1-3 分鐘），`YSRedirectHandler` 只認 `SUCCEEDED` → 訂單卡 pending → 感謝頁顯示「付款尚未完成」。

**修法**：
- `YSRedirectHandler::check_and_update_order` 加 `subStatus` 讀取 + 中間態分支
  ```php
  || ( 'PROCESSING' === $status && in_array( $sub_status, ['AUTHORIZED', 'CAPTURING'], true ) )
  ```
  → 訂單設 `on-hold` + meta `PAYMENT_AUTHORIZED_PENDING=yes` + order note
- `YSOrderDisplay::display_payment_status_notice` 加綠章「**已授權，等待金流回傳確認**」
  - 友善訊息「您的卡片已成功授權，金額已預留。SHOPLINE 通常在 1-3 分鐘內完成最終確認，您將收到通知信。」
- 後續 webhook trade.succeeded 觸發時 `payment_complete()` 自動清除中間態

#### C. 信用卡 brand ICON 本地化

**問題**：`YSCreditCard::get_icon` / `YSCreditInstallment::get_icon` 用 `WC()->plugin_url()/assets/images/icons/credit-cards/*.svg`，但 WC 6+ 已移除這些 icon，造成圖示破損。

**修法**：
- 改用插件自帶的 `assets/images/visa.svg / mastercard.svg / jcb.svg`（已存在）
- 透過 `YS_SHOPLINE_PLUGIN_URL`（自帶 https）載入
- 移除 `use WC_HTTPS;` 匿用 import

#### D. Codex P2 webhook race 修正

Codex 提出：v3.5.10 在 `YSWebhookHandler::handle_trade_succeeded` 路徑也呼叫 `maybe_note_bind_card_not_persisted` 會產生 race condition：
- SHOPLINE 兩個 webhook 非同時到（trade.succeeded 先 / customer.instrument.binded 後）
- 第一個來時就標 BIND_CARD_NOT_PERSISTED 警告
- 第二個來時雖建 token，但 admin notes 已留錯誤警告

**修法**：webhook 路徑**不寫** warning，改成只在 redirect handler（同步 GET response 已有完整資料）寫。webhook 流程由 trade.succeeded 自然觸發 sync_payment_token。

#### E. 採納 Codex working tree 重構

- 抽 `YSRedirectHandler::maybe_note_bind_card_not_persisted()` 為 public static method（冪等 + 型別防衛 + `is_bool/is_scalar` 處理 non-scalar `savePaymentInstrument`）
- 加 meta keys：`BIND_CARD_ATTEMPTED` / `BIND_CARD_NOT_PERSISTED` / `PAYMENT_AUTHORIZED_PENDING`
- 不再覆寫 `PAYMENT_STATUS=SUCCEEDED_BIND_NOT_PERSISTED`，改用獨立 meta 保留 SHOPLINE 原始狀態
- 統一魔法字串 → constant

#### F. 不影響的部分
- 一般 CC + saved card 下單 ✓ 不變
- 一般 CC + 新卡 + 勾儲存 ✓ 不變
- 訂閱（CardBind / Recurring / change-payment）✓ 完全不變
- 刪卡 / 新增卡 / unbind API ✓ 不變

#### G. polling + on-hold + webhook 三層中間機制
SHOPLINE PROCESSING 中間態處理鏈：
1. **redirect handler 短期 polling**（codex，max 6 秒）— 快速 settle 直接 SUCCEEDED
2. **on-hold + 綠章 fallback**（claude）— polling timeout 還在 PROCESSING/AUTHORIZED 走此路徑
3. **webhook trade.succeeded** — payment_complete + 清除 PAYMENT_AUTHORIZED_PENDING meta

涵蓋從 sandbox 立即 settle 到 hitrust 4 分鐘 settle 全光譜。

### 3.5.10 - 2026-04-25

**新卡儲存失敗的明確警告（CardBindPayment silent fail 偵測）**

#### 問題（v3.5.9 實測 #1270）
登入用戶用新卡 + 勾儲存下單 NT$95：
- 我們**正確發送**：`paymentBehavior=CardBindPayment` + `savePaymentInstrument=true`
- SHOPLINE 第一次回（CREATED）：**降級** `paymentBehavior=Regular`
- SHOPLINE 第二次回（SUCCEEDED）：`savePaymentInstrument=false` + **沒有 paymentInstrumentId**
- 訂單付款成功 → `processing`，但 **WC 沒建 token**
- 管理員只看 order notes 完全不知為何沒儲卡 → **silent fail**

根因（最常見）：**SHOPLINE sandbox non-3D 流程不支援 CardBindPayment**（amount 去末兩位為奇數會走 non-3D 直接成功）。生產環境少見此降級，但其他可能：
1. 卡片不支援 binding（issuer 限制）
2. 商家帳號未開通 binding 功能
3. 金額/風控未觸發 3DS

#### 修正
**Step 1 - process_payment 階段標記**（`YSGatewayBase.php`）：
```php
if ( 'CardBindPayment' === $payment_behavior && empty( $payment_instrument_id ) && $user_id ) {
    $order->update_meta_data( YSOrderMeta::BIND_CARD_ATTEMPTED, 'yes' );
}
```

**Step 2 - redirect handler 收到 SHOPLINE response 後判斷**（`YSRedirectHandler.php`）：
- 若 `paymentInstrumentId` 為空 **且** order meta `BIND_CARD_ATTEMPTED=yes`
  → 寫 order note 警告 + meta `BIND_CARD_NOT_PERSISTED=yes`
  → log warning（含 SHOPLINE response 的 savePaymentInstrument flag 與降級後的 paymentBehavior）

**Step 3 - webhook-first 時序補強**（`YSWebhookHandler.php`）：
- 若 webhook 先把訂單標成已付款，也會走同一個 warning helper
- `_ys_shopline_payment_status` 保留 SHOPLINE 原始付款狀態（例如 `SUCCEEDED`），不再用警告狀態覆蓋付款狀態

#### 管理員體驗
之前：訂單 processing，沒 token，沒任何訂單備註說明 → 完全黑箱
現在：訂單 processing，沒 token，**訂單備註明確說「使用者勾了儲存卡片但 SHOPLINE 未建 paymentInstrument，可能原因 X/Y/Z，下次需重新輸入」** → 透明

#### 不變的部分
- 本筆訂單付款已 SUCCEEDED 不變（純付款功能正常）
- QuickPayment（既有卡）流程不受影響（不會誤報，因為 `BIND_CARD_ATTEMPTED` 只標 CardBindPayment）
- 訂閱續扣不受影響（subscription 走 Recurring）

#### 沙盒測試小提醒
要驗證綁卡功能，請用 **3 倍數金額（NT$300/NT$600/NT$900）** 觸發 3DS flow → 走 CardBind 才會建 instrument。

### 3.5.9 - 2026-04-25

**Codex review 殘留 sanitize gap 補齊 + 訂閱 fallback 設計決策說明**

#### P2 sanitizeErrorMessage 覆蓋盲區（3 處補齊）

v3.5.7 引入 `ShoplineCheckout.sanitizeErrorMessage()` 並在 `showFormError` 入口統一遮罩；但有三條路徑沒走這條主流程，仍直接顯示 SHOPLINE SDK 原文 error message（含 customer / instrument / trade ID 明文）。本版補齊：

| 路徑 | 檔案 | 修法 |
|---|---|---|
| Pay-for-order `createPayment.error` 的 `alert()` | checkout.js L1463 | `alert(window.ShoplineCheckout.sanitizeErrorMessage(...))` |
| Pay-for-order `createPayment.catch` 的 `alert()` | checkout.js L1540 | 同上 |
| `AddPaymentMethodHandler.showError()` | checkout.js L1883 | 入口呼叫 `window.ShoplineCheckout.sanitizeErrorMessage` + 加 offset() 防衛 |
| 主 plugin 3DS inline page `showError()` | ys-shopline-via-woocommerce.php L537/547/556 | inline JS 自帶 `sanitizeMsg()` 函數（同邏輯複製，因 inline 在獨立 page 沒 ShoplineCheckout 全域） |

實際效果：所有失敗顯示路徑現在統一遮罩成 `customer [*末6] instrument [*末6]` 格式。

#### P3 一般 CC 結帳「後續定期扣款」誤導文案隱藏

啟用 `customerToken` / `savePaymentInstrument` 後，SHOPLINE SDK 會在 footer 自動顯示
「**SHOPLINE Payments 將依本次交易所使用之付款資訊，進行後續定期扣款**」字樣。
- 訂閱訂單：文案正確
- 一般單次訂單：**誤導**（使用者誤以為會被自動扣後續款項）

新增 `_hideMisleadingRecurringHint(gatewayId)`：
- 僅對非 `ys_shopline_credit_subscription` gateway 觸發
- Poll 最多 3 秒等 SDK render
- Text-based 找出 leaf element 含「後續定期扣款」→ `.hide()`
- 用 text 不用 class（SDK class 是 CSS-in-JS hash，不穩定）

#### 📘 P1 設計決策註記（codex review 提及，**非 bug**，於此明確說明）

##### 訂閱續扣 fallback 行為
**檔案**：`src/Gateways/YSCreditSubscription.php` L223-295
**行為**：當訂閱續扣的 `paymentInstrumentId` 失效或扣款失敗時，會 fallback 到使用者**目前的 default token** 重試。
**設計理由**：v3.4.15-18 刻意實作此 fallback，目的是降低訂閱因卡片過期/被刪而中斷續扣的比例。
**潛在影響**：使用者若於 My Account 換 default 卡，**既有訂閱續扣會跟著換成新 default 卡**。
**管理員建議**：教育使用者「My Account 預設卡 = 訂閱續扣 fallback 卡」；或在客戶服務 SOP 加上「換預設卡會影響既有訂閱」提醒。
若需改為「續扣失敗就停止，不 fallback」嚴格模式，可在 admin setting 加開關（未來版本）。

##### change-payment hook 同樣 fallback default
**檔案**：`src/Gateways/YSCreditCard.php` L77-91
**行為**：訂閱變更付款方式時，先讀 parent order meta，若無則 fallback 用使用者目前 default token 寫入 subscription meta。
**設計理由**：parent order 沒寫 SHOPLINE instrument 是極少數情境（多為手動建單或 API 建單），fallback 確保訂閱仍能續扣。
**潛在影響**：與上述同步——使用者換 default 卡會影響既有訂閱。

> **共同緩解**：兩個 fallback 路徑都會寫 order/subscription note 記錄使用了哪張 instrument，管理員可從備註追蹤。

### 3.5.8 - 2026-04-25

**Review #2 + #3 強化：error 遮罩 context-aware + SDK 預設卡 auto-select**

#### #2 sanitizeErrorMessage context-aware
v3.5.7 用 `\b\d{18,}\b` 遮 18 位以上連續數字，理論上可能誤傷訂單號/流水號等非敏感長數字。改為 **context-aware** — 只對 SHOPLINE 識別碼欄位相鄰的 10 位以上數字遮罩：

```js
var KEYS = 'customer|instrument|paymentInstrument|paymentCustomer|tradeOrder|channelDeal';
var re = new RegExp('\\b(' + KEYS + ')(Id)?(\\s*[:=]\\s*|\\s*\\[\\s*)(\\d{10,})(\\s*\\])?', 'gi');
```

對應真實 SHOPLINE error 格式：
- `customer [123...] instrument [456...] invalid` → `customer [*末6] instrument [*末6] invalid` ✓
- `customerId: 123...` → `customerId: *末6` ✓
- `交易編號 20231234567890123456`（自訂訂單號）→ **不動** ✓

#### #3 SDK 預設卡 auto-select
SHOPLINE SDK 本身沒 `setDefaultInstrument()` API，render saved cards 後**不自動 select**。使用者必須手動點，UX 痛點。

**做法**：
1. 後端 `YSGatewayBase::payment_scripts()` 新增 `default_card_last4` 到 `ys_shopline_params`
   ```php
   $tokens = WC_Payment_Tokens::get_customer_tokens( get_current_user_id(), $this->id );
   foreach ( $tokens as $token ) {
       if ( $token->is_default() ) $default_card_last4 = $token->get_last4();
   }
   ```
2. 前端 `_tryAutoSelectDefaultCard()`：SDK instance stored 後觸發
   - Poll `[class*="shoplinepayments_item_"]` 最多 3 秒
   - 找到 `innerText` 含 `last4` 的 card element
   - Dispatch 完整 pointer 序列 `pointerdown/up + mousedown/up + click`（React event delegation 認 native events）

**Best-effort 保守設計**：
- 訪客 / 無預設卡 → silent return
- SDK 沒渲染 / 找不到對應 card → 3 秒後放棄，使用者仍可手動選
- 失敗不 break 現有流程

#### 三層 ID 遮罩架構
| 層 | 實作 | 時機 |
|---|---|---|
| 1 後端 Log | `YSLogger::log()` + `YSShoplineRequester::redact_sensitive()` | 寫 wc-logs 時 |
| 2 SDK error | `ShoplineCheckout.sanitizeErrorMessage()` (v3.5.8 context-aware) | 顯示給使用者前 |
| 3 Network | URL hash + `[REDACTED]` token | API request/response |

### 3.5.7 - 2026-04-25

**SDK error message ID 遮罩 + 失敗後 auto-scroll + 解鎖所有 submit lock**

#### 新增 3 個修正

##### 1. 前端 error message 遮罩
使用者 pay-for-order 重試時被 SHOPLINE 擋下，紅框訊息明文顯示 29 位 customer/instrument ID。後端 log 有 `sensitive_last6` 遮罩，但前端使用者可見的 message 來自 **SDK `payResult.error.message`**，沒過後端 `humanize_error_message`。

新增 `ShoplineCheckout.sanitizeErrorMessage()`：
```js
return msg.replace(/\b(\d{18,})\b/g, function (m) {
    return '*' + m.slice(-6);
});
```
`showFormError` 入口自動 sanitize，使用者現在只看到 `customer [*829361] instrument [*997970] invalid`。

##### 2. 失敗後 auto-scroll 到紅框位置
原本 scroll 滾到 form 頂，但訂單明細很長時 notice 可能在頁面中間看不到。改為：
- 滾到 **剛插入的 `.woocommerce-NoticeGroup-checkout` notice offset**
- 偏移 80 px 留出視覺空間
- Notice 不存在才 fallback 到 form 頂

##### 3. 解鎖所有 handler 的 submit lock
新增 `ShoplineCheckout.resetAllSubmitLocks($form)`：
- Reset `ShoplineCheckout._isSubmitting`
- Reset `PayForOrderHandler._isSubmitting`（若存在）
- Reset `AddPaymentMethodHandler._isSubmitting`（若存在）
- Re-enable `#place_order` + `button[type="submit"]` 的 `disabled` / `disabled` class

過去 bug：processNextAction 的 error / catch 分支只在 ShoplineCheckout 空間 reset，但使用者可能從 PayForOrderHandler 入口觸發 → PayForOrderHandler 的 `_isSubmitting` 仍是 `true` → 紅框看得到但按鈕按不下去，必須重整頁面才能重試。

三條失敗路徑（pay().error / catch(e) / 未來新增）都會呼叫此 reset。

### 3.5.6 - 2026-04-25

#### 問題
使用者 pay-for-order 重試時被 SHOPLINE 擋下，紅框訊息實例：
```
付款失敗：customer [10282601157350923963645829361] instrument
[20232604247494483690177997970] invalid
```
兩個 29 位數字是 **customer ID + instrument ID 明文**。後端 log 已用 `sensitive_last6` 遮成 `*末6`，但前端使用者可見的 error message 來自 **SDK `payResult.error.message` 直接回的字串**，完全沒經過後端 `humanize_error_message`。Support 截圖 / 客服對話會外洩識別碼。

#### 修正
`ShoplineCheckout.showFormError()` 前置統一 sanitize：
```js
sanitizeErrorMessage: function (msg) {
    if (typeof msg !== 'string') return msg;
    return msg.replace(/\b(\d{18,})\b/g, function (m) {
        return '*' + m.slice(-6);
    });
}
```

18 位以上連續數字（SHOPLINE 的 customer/instrument/trade IDs 均為 29 位）→ `*末6`，與後端 log 遮罩格式一致。

修正後顯示：
```
付款失敗：customer [*829361] instrument [*997970] invalid
```

#### 防禦層
加在 `showFormError` 入口 → 任何呼叫點（主結帳、pay-for-order、add-payment-method）自動 sanitize，不必每處個別處理。

### 3.5.6 - 2026-04-25

**Pay-for-order 頁 `processNextAction` / `showFormError` form selector 硬編碼修正**

#### 問題（v3.5.5 部署後浮現）
v3.5.5 把「3DS/Confirm decline」的使用者導到 pay-for-order 頁重試。使用者**在 pay-for-order 頁再次失敗**時：

1. Console 炸 `TypeError: Cannot read properties of undefined (reading 'top')` @ `showFormError:1053`
2. 錯誤訊息完全沒顯示（`$form.prepend(...)` 對空 jQuery collection 無效）
3. 畫面卡住無法操作（`$form.removeClass('processing').unblock()` 一樣 no-op，#order_review 的 blockUI overlay 沒移除）

根因：
- `showFormError` 硬寫 `var $form = $('form.checkout')`
- `processNextAction` 也硬寫同樣 selector
- pay-for-order 頁 form 是 `#order_review`；add-payment-method 頁是 `form#add_payment_method` → 都找不到 `form.checkout` → `$form.offset()` 返 `undefined` → 讀 `.top` 炸

#### 修正
兩個函數都加 fallback chain：
```js
var $form = $('form.checkout');
if (!$form.length) { $form = $('#order_review'); }
if (!$form.length) { $form = $('form#add_payment_method'); }
```

`showFormError` 再加最後 fallback：`.woocommerce-notices-wrapper, main, body`，且 `offset()` 存在性檢查：
```js
var offset = $form.offset();
var scrollTarget = (offset && typeof offset.top === 'number') ? Math.max(0, offset.top - 100) : 0;
```

#### 影響三個頁面 UX 都修正
| 頁面 | form selector | v3.5.5 以前行為 | v3.5.6 |
|---|---|---|---|
| 主結帳 | `form.checkout` | 正常 | 正常 |
| Pay-for-order | `#order_review` | **炸 TypeError + 卡住** | 顯示紅框 + 可操作 |
| Add-payment-method | `form#add_payment_method` | 同上潛在風險 | 同上修復 |

### 3.5.5 - 2026-04-25

**3DS / Confirm 失敗時自動導向 pay-for-order，不再停在結帳頁**

#### 問題
使用者真實情境（沙盒 error 4463 / 4454 / issuer decline 等）：
1. 結帳頁填卡送出 → 後端 `process_payment` 呼叫 SHOPLINE API → API 回 `nextAction: Confirm`
2. WC 訂單已建立（customer_id/billing/tradeOrderId meta 全部寫入，庫存已扣）
3. 前端 SDK `payment.pay(nextAction)` 執行 3DS → 被 issuing bank decline
4. v3.5.4 行為：`pay().error` → 只在結帳頁顯示紅框「付款失敗：...」→ **使用者停在結帳頁**
5. **但訂單實際已產生**，使用者必須重整才看得到 pending 訂單

這違反 v3.4.14 為 `WP_Error`（API 連線失敗）分支定下的 UX 原則：「訂單已建立 → 必須導向 pay-for-order 頁讓訂單可見 + 支援重試」。

#### 修正

**後端** `YSGatewayBase::handle_next_action` 回應新增 `failureUrl` 欄位：
```php
return array(
    'result'     => 'success',
    'nextAction' => $response['nextAction'],
    'returnUrl'  => $this->get_return_url( $order ),
    'failureUrl' => $order->get_checkout_payment_url(),  // v3.5.5 新增
    'orderId'    => $order->get_id(),
);
```

**前端** `processNextAction` 新增 4th 參數 `failureUrl`：
- `pay().error` 分支 → 顯示錯誤 1.5 秒 → `window.location.href = failureUrl`
- `catch (e)` exception 分支 → 同樣 redirect
- `submitCheckoutAjax` 呼叫時傳 `response.failureUrl`
- **Pay-for-order 頁本身呼叫 processNextAction 不傳 failureUrl**（已在目的地，錯誤原地顯示即可）
- AddPaymentMethod 頁同理，不影響

#### UX 對齊
現在**三條失敗路徑都導向 pay-for-order**：
| 失敗情境 | 版本 | 行為 |
|---|---|---|
| API 連線失敗（`is_wp_error`）| v3.4.14 | → pay-for-order |
| `process_payment` 未預期狀態 | v3.4.14 | → pay-for-order |
| **3DS / Confirm 被 decline** | **v3.5.5** | **→ pay-for-order** |

訂單備註 + PAYMENT_STATUS meta 繼續運作，管理員可完整追蹤。

### 3.5.4 - 2026-04-24

**F9 延伸：3DS 內嵌頁 raw log 清理 + API Requester log 遮罩強化**

v3.5.2 F9 只清到 `placeOrder.pay()` / Pay-for-order / AddPaymentMethod；第二輪瀏覽器實測 devtools 又抓到兩處殘留：

#### 🔒 3DS 內嵌頁（主 plugin inline JS）
- `console.log('3DS Page Loaded', { nextAction: nextAction, ... })` 完整印 `nextAction`（含 customerToken/payToken）
- `SDK initialized: <result object>` 印 SDK 內部結構
- `pay() result: <payResult object>` 印 payResult 原文

三處改為 meta-only log（`nextActionType` / `nextActionKeys` / `hasError`），與主結帳頁 F2/F9 策略一致。

#### 🔒 `processNextAction` 殘留 `nextAction: nextAction` 行
checkout.js L922 仍保留完整輸出 nextAction，移除。

#### 🛡️ `YSShoplineRequester::redact_sensitive_data()` 新增兩組遮罩 bucket
| Bucket | 欄位 | 遮罩方式 |
|--------|------|---------|
| `sensitive_last6` | `instrumentId` / `paymentInstrumentId` / `customerId` / `paymentCustomerId` / `referenceCustomerId` / `tradeOrderId` / `channelDealId` | `*{末6碼}`（長度 ≤ 6 改 `***`） |
| URL | `url` / `returnUrl` | `[URL_REDACTED:{sha256前8}]`（避免 returnUrl 帶的 cart session 外洩） |

原本 `sensitive_full` 只遮 `apiKey` / `signKey` / `cvv` / `cardNumber`，這組識別碼會被完整寫進 API request/response log；生產 debug.log 被支援人員截圖時會曝露顧客 ID 對應 / 交易 ID，雖非 PCI 敏感，但仍屬可追蹤 PII。

#### 🧪 實機驗證
- 對方 agent：訂閱 #1256 續扣 `processing` + Recurring API `SUCCEEDED`
- 1251–1255 共 5 筆（含 2 訂閱 + 3 信用卡 + 1 沙盒刻意 decline 測試卡）全部流程正常
- `php -l` 全 34 檔、`node --check` checkout.js + blocks.js 通過

### 3.5.2 - 2026-04-24

**Codex review 第二輪 8 項 findings 修完**

#### 🔒 F1 runId/domVersion guard（state machine 補強）

雖然 v3.5.0 state machine 測試通過，但 `updated_checkout` 在 `ShoplinePayments()` in-flight 時可能讓舊 async result 被接受為 current instance。

v3.5.2 新增：
- `domVersion` 計數器：`onUpdatedCheckout` 每次 +1
- `activeRuns[gatewayId] = { runId, domVersion, el: containerEl }`
- `isRunValid()`：驗證 runId 還是當前 active、domVersion 沒變、container 還在 document

守衛點：`fetchSdkConfig` 前後、`ShoplinePayments()` 前後、`paymentInstances` 寫入前。

#### 🔒 F2 移除 raw paySession console log

`placeOrder` 裡 `console.log('createPayment result:', result)` / `paySession value:` 會在瀏覽器 devtools / support screenshot 暴露付款 session material。v3.5.2 改只 log keys / length / type，移除所有 raw 值。

#### 🚫 F3 停用 `YSBlocksSupport::init()`

v3.5.1 只移除 compatibility 宣告，但仍呼叫 Blocks init 註冊 `canMakePayment=false` 的空殼。v3.5.2 註解掉 init 呼叫與 use import，類別檔保留供未來啟用。

#### 🚫 F4 Redirect fallback 不建 placeholder token

原先 card normalizer 失敗時用 `visa/0000/當前年` 建 token 避免 fatal，但會在 My Account 留誤導性 saved card。v3.5.2 改為 **skip token creation**，`return` 直接跳出；交易 meta 仍正常寫入不影響付款。

#### 🛡️ F5 / F6 Webhook / AddPaymentMethod is_scalar guard

原先對 `card_info['last']` / `['brand']` 直接 `(string)` cast，若 SHOPLINE 傳 array-valued 欄位會觸發 `Array to string conversion` warning，strict handler 可能升級成 exception。v3.5.2 改用 `is_scalar()` guard，非 scalar 記 `(non-scalar)`。

#### 📝 F7 Logger message 內插 ID 改走 context

`YSLogger::log()` 只遮罩 context array，直接內插進 message 的 ID 會繞過集中遮罩。v3.5.2 修正 Webhook 兩處內插訊息改走 context（`trade_order_id` / `order_id` / `subscription_id`）。

#### 💀 F8 刪除死碼 `handle_pay_redirect` / `render_pay_page`

主 plugin 從 v3.4.7 起在 priority 5 處理 `ys_shopline_pay` query 並 exit，gateway base 的 handle_pay_redirect 已走不到。該死碼包含寫死 `amount: 0`（違反 v3.4.11 10100 規則）+ raw result console log，保留會有未來復活舊 bug 風險。v3.5.2 整段移除（約 130 行）。

#### 🔒 F9 Pay-for-order / AddPaymentMethod / pay() 殘留 raw console log 清理

Review 第二輪再補抓到主流程之外還有殘留：
- `placeOrder.pay()` 返回 raw payResult（含 SDK 內部 token）
- Pay-for-order `createPayment result` / WC response / AJAX response 都 log 完整物件
- AddPaymentMethod SDK result / AJAX response / pay result 全是 raw
- WC AJAX error 路徑記 `xhr.responseText`

v3.5.2 全部改為 meta-only log（keys / length / hasError / type / status code），不再洩漏物件原文。

### 3.5.1 - 2026-04-24

**訂單 audit trail + Card normalizer 共用 + Logger 集中遮罩 + 移除 Blocks 宣告**

#### 🔎 訂單 audit trail（每筆訂單都有金流狀態記錄）

先前情境：訂單建立後沒有任何 order note，管理員無法追查發生什麼事。v3.5.1 補齊：

| 時機 | 新增 note |
|------|------|
| WC 建單成功 | `Shopline 金流：訂單已由 WooCommerce 建立（gateway=X，金額=NT$Y）` |
| WCS 訂閱建立 | `Shopline 金流：訂閱已建立（gateway=X），等待首次扣款` |
| `process_payment` 進入 | `Shopline 金流：開始處理付款（gateway=X）` |
| 重複提交（已付款）| `偵測到重複提交，訂單已處於狀態 {status}，直接導向感謝頁` |
| 既有 tradeOrderId 查詢 | `偵測到既存交易（X），查詢前次狀態中...` / `前次交易已終態，允許重新建立交易` |
| `paySession` 遺失 | `付款失敗 — paySession 資料遺失（前端 SDK 未正確回傳）` |
| `paySession` JSON 解析失敗 | `付款失敗 — paySession 格式錯誤（{error}）` |
| API 未設定 | `付款失敗 — gateway API 未設定（商家後台 API 金鑰缺失）` |
| `handle_next_action`（3DS/redirect）| `SHOPLINE 已受理交易（tradeOrderId=X），下一步=confirm/redirect，等待使用者完成驗證` |

新增 meta：`PAYMENT_STATUS` 記 `MISSING_PAY_SESSION` / `INVALID_PAY_SESSION` / `API_NOT_CONFIGURED` / `ERROR` 等。

#### 🧩 #4 Card payload normalizer 共用（Codex review）

新增 `YSCustomer::normalize_card_payload()` 靜態方法：
- `instrumentCard` 必須 array
- `brand` / `last` / `expireMonth` / `expireYear` 必須 is_scalar
- `expireYear` 2 位自動補 `20` 前綴（SHOPLINE 回 `30` → `2030`）
- `expireMonth` 1 位自動補 `0` 前綴
- `last4` 必須 1-4 位數字，否則回 false

套用位置：
- `YSCustomer::create_wc_token_from_instrument`
- `YSRedirectHandler::sync_payment_token`
- `YSWebhookHandler::handle_payment_instrument_created`

Redirect / Webhook 的 token->save() 也擴展到 `catch \Throwable`。

#### 🔒 #5 Logger 集中遮罩（Codex review）

`YSLogger::log()` 進入點遞迴 sanitize context：

| 欄位類型 | 遮罩方式 |
|---------|---------|
| `customerToken` / `payToken` / `apiKey` / `clientKey` / `signKey` / `cardNumber` / `cvv` / `cvc` / `pan` / `password` / `secret` | `[REDACTED]` |
| `paySession` / `pay_session_raw` / `raw_card_info` / `raw_instrument` / `instrumentCard` | `#` + SHA256 前 8 字 fingerprint |
| `instrument_id` / `payment_instrument_id` / `customer_id` / `paymentCustomerId` / `trade_order_id` / `tradeOrderId` / `channelDealId` | `*` + 末 6 碼 |

已遮罩過的值（`*` 開頭或含 `[REDACTED]`）會保留原值，不重複遮罩。

不再依賴各呼叫端自己記得套用遮罩 → 安全一致性保證。

#### 🚫 #6 移除 Blocks cart_checkout_blocks 宣告（Codex review）

原先 `declare_compatibility('cart_checkout_blocks', ...)` 但 gateway `canMakePayment()` 回 false，API contract 不一致。移除 compatible 宣告對齊實際能力。若未來完整支援 Blocks 再重新宣告。

### 3.5.0 - 2026-04-24

**結帳 JS 重寫：單一 state machine + 80ms debounce**

#### 背景

v3.4.19/20 為了修多 gateway 切換 race 累積了多層守衛（`sdkInitializing` / `sdkGeneration` / `ajaxGeneration` / `$container.data` 雙層 flag），守衛互相干擾導致 SDK mount 中途被 cancel → `ERR_CONNECTION_CLOSED` + SDK 卡在 loading 不顯示。

#### 重寫範圍

**只動** `assets/js/ys-shopline-checkout.js` 裡 `ShoplineCheckout` 的 state 管理段。完全不動：
- Token 儲存 / 同步邏輯（YSCustomer）
- Gateway `process_payment` / 各 gateway PHP
- Webhook / RedirectHandler / AddPaymentMethodHandler PHP
- Admin 設定頁
- `placeOrder` / Block 支援 / `ajax_add_payment_method` JS

#### 新設計

| 元素 | 說明 |
|------|------|
| `gatewayState[gw]` | 單一狀態：`idle` / `loading` / `mounted` |
| `requestMount(gw)` | 80ms debounce，吸收 WC 連發 events |
| `doMount(gw)` | 狀態機 + iframe-check（DOM 已活就不重 mount）|
| `unmountOthers(gw)` | 切換時清其他 gateway container |
| `fetchSdkConfig(gw)` | AJAX wrapped in Promise |

#### 移除內容

- `sdkInitializing` / `$container.data('sdk-initializing' \| 'sdk-initialized')`
- `sdkGeneration` / `ajaxGeneration` / `myGeneration` 計數器
- `clearAllInstances` / `clearConflictingInstances` 繁複函式
- `activeGateway` 追蹤變數（改以 `getSelectedGateway()` 即時查詢）

程式行數 1767 → 1690（-77 行）。

#### 相容性

- `initSDK()` 保留為 alias → `requestMount()`（供 PayForOrderHandler 等呼叫）
- `refreshGateway()` 改用 state machine
- `paymentInstances` 保留為 SDK instance 存儲

### 3.4.20 - 2026-04-23

**v3.4.19 續修：lock 要嚴格，clear 時不能重置 sdkInitializing**

- 問題：v3.4.19 generation guard 修了 **stale AJAX response**，但沒修 **並行 mount**
- 情境：隨機切換 10 次中約 2 次出現 8 iframes（雙重渲染）
- 根因：`clearAllInstances` / `clearConflictingInstances` 執行時會把 `sdkInitializing[gateway]=false`。若有 SDK mount 正在進行，第二個 `initSDK` 看到 false → 並行進入 mount → 兩個 `await ShoplinePayments()` 同時跑 → iframe 疊加
- 修正：
  - `clearAllInstances` / `clearConflictingInstances` **不再重置** `sdkInitializing`
  - 讓當前 mount 跑完，由 `await ShoplinePayments()` 之後的 generation guard 判斷 stale → return
  - Stale path 新增 `$container.empty()` 清掉可能已 mount 的 iframe，避免殘留

### 3.4.19 - 2026-04-23

**修多個付款方式切換後 SDK 重複渲染的 race condition**

- 問題：切換多個付款方式（或 cart update 時）偶發「同一個 gateway 裡出現兩組卡號/姓名/有效期/安全碼表單」
- 根因：
  1. initSDK AJAX response 抵達時，若期間發生 `clearAllInstances` / `clearConflictingInstances`（generation 被 bump），舊 response 仍 fall through 進入 renderPayment（原 stale guard 只在 `await ShoplinePayments` 之後檢查）
  2. clearAllInstances 未呼叫 `$container.empty()` → SDK iframe 遺留 DOM
- 修正：
  - AJAX success/error callback 先比對 `ajaxGeneration` (initSDK 時捕捉)，不符合直接丟棄
  - renderPayment 進入時再檢查一次 (double-defense)
  - `clearAllInstances` 主動 `$container.empty()` 清 SDK iframe
  - `clearConflictingInstances` 改為無條件清 DOM + state（不再要求 `paymentInstances` 已寫入）

### 3.4.18 - 2026-04-23

**v3.4.17 續修：bind-only 情境必須 `mustAccept=true` 才能真正鎖住 checkbox**

- 問題：v3.4.16/17 只設 `forceSaveCard=true` → JS 默認 `mustAccept: false` → SHOPLINE SDK 仍顯示 checkbox（可取消）
- 根因：SDK 的 `switchVisible: false` 會被 `mustAccept: false` 無效化
- 修正：把 PHP `is_add_payment_method` 分支的 `paymentInstrument + mustAccept=true` 結構擴到整個 `bind_only_mode`
  - 新增付款方式頁：`paymentInstrument + unset customerToken`
  - 訂閱變更付款方式：`paymentInstrument`（保留 customerToken 讓使用者選已綁卡）
  - $0 訂閱試用：同上

### 3.4.17 - 2026-04-23

**v3.4.16 hotfix：AJAX SDK config 需要 is_change_payment_method flag 才能觸發 bind-only**

- v3.4.16 首版只在 PHP 檢查 `$_GET['change_payment_method']`，但 SDK config 走 AJAX POST 請求不會帶 GET 參數
- 結果訂閱 `$order->get_total()` 返回週期金額 101（非實際要扣金額）→ 不進 bind-only → `forceSaveCard` 保持 false
- 修正：JS 偵測 URL 有 `change_payment_method` 時，AJAX body 帶 `is_change_payment_method=1`；PHP 對應檢查 `$_POST['is_change_payment_method']`
- 實機驗證（訂閱 #1221）：SDK Config log `bind_only_mode:"yes", force_save_card:"yes"` ✓；checkbox 文字灰階化不可取消 ✓

### 3.4.16 - 2026-04-23

**訂閱變更付款方式強制儲存新卡（與結帳訂閱行為對齊）**

- 問題：v3.4.15 變更付款方式表單的「我同意記錄本次付款資訊」checkbox 可不勾選 → 新卡不被 tokenize → 續扣取不到 instrument_id
- 與 `YSCreditSubscription::payment_fields()` 的 `data-force-save="true"` 首次結帳行為不一致
- 修正：`YSGatewayBase::get_sdk_config` 的 bind-only 情境（訂閱變更付款方式 / 新增付款方式 / $0 訂閱試用）一律設 `forceSaveCard=true`
- JS 端原本就已支援 `serverConfig.forceSaveCard`（`switchVisible=!forceSave` 隱藏 switch、`defaultSwitchStatus=forceSave` 預設勾選）
- 結果：bind-only 情境下使用新卡必定儲存，不給使用者選擇不存的機會

### 3.4.15 - 2026-04-23

**訂閱續扣 bound-then-default retry + 變更付款方式可行 + log 敏感欄位遮罩**

#### 🔄 續扣重試邏輯（P0）

改寫 `YSCreditSubscription::process_subscription_payment`：
1. **綁定卡優先**：從 subscription meta 讀 `_ys_shopline_payment_instrument_id` 扣款
2. **綁定卡失敗**：若使用者 WC default token 不同卡，改用預設卡重試（WP_Error 或 FAILED 都算失敗）
3. **meta 空**：直接用使用者預設卡
4. **每次嘗試都寫訂單備註**供管理員稽核（嘗試哪張卡 / 失敗原因 / fallback 結果 / 最終狀態）
5. **retry 用獨立冪等鍵**（`reference_order_id-{instrument末6碼}`），避免被 SHOPLINE 冪等擋下

舊函式 `get_subscription_instrument_id` 拆為：
- `get_bound_subscription_instrument_id( $order )` — 只讀 subscription meta
- `get_user_default_instrument_id( $user_id )` — 只讀使用者預設 token

新增 helper：
- `try_recurring_charge( $order, $amount, $customer_id, $instrument_id )` — 單次扣款
- `is_charge_success( $response )` — 判斷是否算成功（SUCCEEDED/CAPTURED/CREATED/AUTHORIZED）

#### 🔑 訂閱變更付款方式（P0）

`YSCreditCard::supports` 加入：
- `subscription_payment_method_change`
- `subscription_payment_method_change_customer`
- `subscription_payment_method_change_admin`

新增 hook `woocommerce_subscription_payment_method_updated_to_ys_shopline_credit`，在付款方式被改為 SHOPLINE 信用卡時：
- 從 parent order meta 抓 instrument_id（或 user default token 補位）
- 回寫到 subscription meta
- 加 subscription note：`訂閱付款方式已從 {old} 改為 SHOPLINE 信用卡（末 6 碼 X），續扣將使用此卡`

`YSGatewayBase::get_sdk_config` 的 SDK 初始化邏輯修正：
- AJAX 與 pay-for-order 直渲染兩條分支：偵測 `$order->get_total() <= 0` 時自動切 bind-only 模式
- 修正訂閱 change_payment_method 情境下 SDK 初始化報 `amount is required (1004)` 的 bug
- 解決原本「該訂閱的付款方式無法變更」錯誤訊息

#### 🧪 實機驗證（[REDACTED_TEST_SITE]）

- 訂閱 #1230（active、`ys_shopline_credit_subscription`）→「變更付款」按鈕進入 pay-for-order 表單
- SDK 成功載入（amount=10100 CardBind 綁卡模式）
- 選擇已綁 JCB 0200 → 送出 → 訂閱 meta `_ys_shopline_payment_instrument_id` 實際更新（`*515066` → `*797062`）
- 下次續扣會用新卡執行

#### 🔒 Log 敏感欄位遮罩（P1）

- `YSGatewayBase` 兩處（L691 invalid JSON log、L703 PaySession received debug log）：
  - 移除 `raw_value` / `preview`（原記錄 paySession 前 100 字元明文）
  - 改記 `hash`（SHA256 前 8 字符，足以除錯不同 paySession，但不洩漏內容）
- `YSWebhookHandler::handle_customer_instrument_unbinded` L618：
  - 原 `YSLogger::info("Webhook: 刪除 Payment Token: {$payment_instrument_id}")` 明文 instrument_id
  - 改為結構化陣列 + 只留末 6 碼

### 3.4.14 - 2026-04-23

**失敗時導向 pay-for-order 訂單內頁，不再停在結帳頁**

- **背景**：WC 核心在 `process_payment` 之前就建立訂單，gateway 層無法阻止訂單產生
- **v3.4.13 的問題**：訂單產生了，畫面卻停在結帳頁 → UX 語意矛盾（使用者看到錯誤但訂單已在後台）
- **v3.4.14 改動**：`process_payment` 的 WP_Error 分支與未預期狀態分支改回傳 `{result:'success', redirect: pay-for-order URL}`
  - 使用者自動被導向訂單內頁
  - 訂單內頁顯示訂單明細、錯誤訊息（wc_add_notice 跨頁保留）、付款方式選擇、重試按鈕
  - 與 `YSRedirectHandler` 的 3DS FAILED 分支 UX 完全一致（同樣走 `get_checkout_payment_url()`）
- **仍然保留的行為**：訂單 meta（`PAYMENT_STATUS=ERROR` / `ERROR_CODE` / `ERROR_MESSAGE`）+ 訂單備註供管理員除錯

### 3.4.13 - 2026-04-23

**Revert v3.4.12 的 `$order->delete(true)`，回歸 WC 原生 UX**

- 檢討後確認：`process_payment` 的「WP_Error 分支」與「未預期狀態分支」本質上是**系統/協定層錯誤**（API 連線、認證、參數、未知回應），不是「付款失敗」
- 真正的付款失敗（卡片被拒、3DS 失敗）走 `YSRedirectHandler::process_payment_response` FAILED 分支 + webhook，那條路徑不刪訂單、導向 pay-for-order 供重試
- v3.4.12 直接 delete 過於積極，會讓管理員失去除錯軌跡、也與 WC 原生 UX 脫節
- v3.4.13 改為：訂單維持 pending 狀態 + 加訂單備註 + 錯誤 meta（`ERROR_CODE` / `ERROR_MESSAGE`）
- `result: failure` 讓使用者停在結帳頁，WC 的 `order_awaiting_payment` session 機制會在重試時沿用同一張訂單（購物車未變的前提下），**不會新建失敗訂單堆積**
- 與 Stripe / PayPal / 其他主流 gateway 的失敗處理模式對齊

### 3.4.12 - 2026-04-23

**簡化日誌系統 + 失敗訂單自動刪除 + 綁卡失敗友善訊息**

- **移除 `YSBindCardLogger` 獨立日誌類別**：整合至主 `YSLogger`（debug.log），減少維運負擔
  - 刪除 `src/Utils/YSBindCardLogger.php`
  - 移除設定頁「綁卡紀錄」tab、啟用開關、下載功能與相關清理 cron
  - `YSAddPaymentMethodHandler` / `YSGatewayBase` / `YSWebhookHandler` 原 `BindCardLogger::log` 呼叫點全數改用 `YSLogger::debug/info/error`
  - 停用 hook 保留對舊版 `ys_shopline_bindcard_log_cleanup` 排程的清除，確保升級乾淨
- **綁卡失敗顯示友善錯誤**：`add-payment-method` 流程的 `FAILED` 狀態訊息改走 `YSRedirectHandler::humanize_error_message()`，與結帳失敗訊息對齊
- **錯誤付款不產生訂單殘留**：`YSGatewayBase::process_payment` 兩處明確失敗分支（`create_payment_trade` WP_Error、未預期狀態）直接 `$order->delete(true)` 刪除訂單
  - 保留 3DS 失敗 → pay-for-order 的重試流程（只刪 SHOPLINE 從未受理的訂單）
  - 配合既有 `check_prior_trade_status` 的終態白名單，不會誤刪重試中的訂單

### 3.4.11 - 2026-04-23

**CardBind 佔位金額 10000 → 10100（沙盒測試相容）**

- 沙盒金額規則：**非 3D 交易金額去掉末兩位後必須為奇數才會成功**（10000 → 100 偶數會 decline），造成 $0 訂閱試用綁卡被 `The payment was declined after being flagged by the issuing bank.` 拒絕
- 全部 CardBind placeholder 金額統一改為 `10100`（TWD $101，奇數通過沙盒規則）
- 影響：`YSGatewayBase`、`YSCreditSubscription`、`ys-shopline-checkout.js` 共 5 處
- 生產環境不受影響（銀行授權驗證不區分奇偶，CardBind 仍只授權不請款）

### 3.4.10 - 2026-04-23

**Review 後修正（v3.4.9 diff review 抓到 4 個 blocker + 補強）**

- **B1 `wp_send_json_error` 後加 `return`**：`ajax_add_payment_method` 的三個錯誤分支補 return，避免 `wp_die_handler` 被 filter 改寫時繼續執行
- **B2 `redact_sensitive` 欄位擴充**：`firstName/lastName/name/holder` + `identityNumber/idNumber/taxId/nationalId` + `mobile` + `cvc/pan` + `paySession` 全列入
- **B3 redact 固定長度**：改為 `xx******yy`（固定 6 星號）+ 短於 8 字全星，不再依長度動態計算避免長度 fingerprint
- **B4 續扣 fallback 改 read-only**：`get_subscription_instrument_id` 的 WC default token fallback 不再回寫 subscription meta（避免「default 卡與訂閱綁的卡不同」時被錯卡續扣），僅 log warning 供人工稽核
- **S1 其他 log 點套 redact**：`YSWebhookHandler::process_webhook` 的 `customer.instrument.updated`、`YSGatewayBase::prepare_payment_data` 的 `Full payment data structure` 都接上 `redact_sensitive`
- **S2 unbind/token log 全遮罩**：`YSCustomer` 裡剩餘 4 處 `instrument_id` log 改為末 6 碼

### 3.4.9 - 2026-04-23

**安全強化 + 死碼清理 + 架構補強（v3.4.8 全面 review 後修正）**

**🔒 安全**
- API log 遮罩 PII 與 Token 欄位（`email/phone/phoneNumber/street` 部分遮罩；`apiKey/signKey/clientKey/customerToken/payToken/cvv/cardNumber` 全遮罩）
- `YSShoplineRequester::redact_sensitive()` 遞迴處理 request/response 的 log 內容，降低 wc-logs 外洩風險
- `prepare_payment_data` IDOR 防護：驗證 `ys_shopline_payment_instrument_id` 屬於當前訂單使用者，否則降級為 CardBindPayment/Regular
- 訪客訂單拒絕攜帶 `ys_shopline_payment_instrument_id`（訪客沒 WC Token）
- `ajax_add_payment_method` 加入 `$this->enabled === 'yes'` 檢查防止閘道停用時被濫用
- `reference_order_id` 改用 `bin2hex(random_bytes(4))`（原 `wp_rand(10,99)` 僅 90 種碰撞空間）
- `YSCustomer::unbind_payment_instrument` 與 payment-methods page 的 unbind log 遮罩 instrument_id（只留末 6 碼）

**🔧 續扣可靠性**
- `YSCreditSubscription::get_subscription_instrument_id()` 新增 fallback：subscription meta 為空時從使用者的 WC Payment Tokens 取 `default` 卡（限 `ys_shopline_credit` gateway_id），避免 webhook + redirect handler 都沒寫到時永久續扣失敗；取到後自動回寫 meta

**🔍 可觀測性**
- JS 加 `createPayment()` 結果 key log + `paymentInstrumentId` 尾碼（若有），驗證 SHOPLINE SDK 是否真會在用戶選「已綁卡」時回傳此欄位（這個回傳是 QuickPayment 路徑的前提）

**🧹 死碼清理**
- 移除 `YSAddPaymentMethodHandler::create_token_from_response()` 與 `fetch_instrument_info()`（約 108 行），這兩個 private 方法在 v3.4.7 後已改用 `YSCustomer::sync_tokens_from_api()` 取代

### 3.4.8 - 2026-04-23

**Revert — 回到 v3.3.3 單一 UI 路線**

v3.4.7 疊加 WC 原生 `saved_payment_methods()` 與 SDK 內建 UI，造成兩套卡片選擇介面（WC radio + SDK tab）重複且視覺跑版。回到 v3.3.3 的正確路線：**只用 SDK 內建的已綁卡選擇 UI**。

- 移除 `YSCreditSubscription::payment_fields()` 的 `saved_payment_methods()` + `tokenization_script()` 呼叫
- 移除 `YSCreditCard::payment_fields()` 的同樣呼叫
- `YSCreditSubscription::get_sdk_config()` 回到「有 `customerToken` 就 `bindCard.enable=true`」，不 unset token
- 移除 `YSGatewayBase::prepare_payment_data()` 的 `wc-{id}-payment-token` 讀取（保留 SDK 原生 `ys_shopline_payment_instrument_id` 路徑）
- 移除前端 JS 的 `onTokenChange` / `isUsingSavedToken` / `applyTokenUiState` 與 `placeOrder` 的已綁卡分支
- 移除 `#payment ul.woocommerce-SavedPaymentMethods` 相關 CSS
- 移除 `save_subscription_meta_from_order` 從 WC token 讀取 instrument_id 的新增邏輯（續扣 meta 寫入仍由 `YSRedirectHandler::update_subscription_instrument` 與 Webhook 兩路負責，v3.3.3 架構）

保留 v3.4.3～v3.4.6 的真正修復：AJAX 綁卡、CardBind amount=10000、`expireYear` 2→4 位、結帳 FAILED redirect 到 pay-for-order 頁、3DS SDK amount=10000。

### 3.4.7 - 2026-04-23

**重大改善 — 綁卡／已綁卡整合重構（AJAX 模式）**

本版同時處理「信用卡綁卡」與「訂閱結帳」兩條路徑的 UX 與流程一致性，解決先前 v3.4.2～v3.4.6 一連串症狀的根因：跨頁 3DS PCI session 丟失、已綁卡在訂閱頁不顯示、Token 儲存失敗。

**新增付款方式（My Account）— AJAX 重構**
- 完全重寫綁卡流程為 AJAX 模式：前端 SDK 實例保持活著，不跳獨立 3DS 頁
- 新增 AJAX endpoint `wp_ajax_ys_shopline_add_payment_method`
- 後端 `YSGatewayBase::do_add_payment_method_request()` 回 JSON `{nextAction, returnUrl}`
- 前端取到 `nextAction` 後以**原 SDK 實例** `paymentInstance.pay(nextAction)` 完成 3DS
- SDK 自己跳 `returnUrl` → `handle_add_method_redirect()` 建立 WC Token
- 移除已廢棄的 `YSAddPaymentMethodHandler::handle_3ds_page()` 與 `render_3ds_page()`

**結帳／訂閱 — 已綁卡與新卡統一支援**
- `YSCreditSubscription::payment_fields()` 與 `YSCreditCard::payment_fields()` 加回 WC 原生 `saved_payment_methods()` radio 列表
- 已綁卡時顯示卡片清單（含預設標記）+ 「使用新付款方式」選項；無綁卡則直接顯示 SDK 新卡 UI
- 前端 JS 新增 `onTokenChange` / `isUsingSavedToken` / `applyTokenUiState`
  - 選已綁卡 → 隱藏 SDK 容器 + 不初始化 SDK
  - 選「使用新卡」 → 顯示 SDK 容器 + 按需初始化
- `placeOrder` 偵測已綁卡 → 塞 `paySession='{}'` 交由 WC 提交（後端走 QuickPayment）

**後端標準化**
- `YSGatewayBase::prepare_payment_data()` 讀 WC 標準欄位 `wc-{id}-payment-token`（取代自訂 `ys_shopline_payment_instrument_id`）
- 選 token 時自動轉為 Shopline `paymentInstrumentId` 走 `QuickPayment` paymentBehavior

**訂閱續扣 Instrument ID 寫入保障（三條路徑）**
1. `YSRedirectHandler::update_subscription_instrument`（走 returnUrl redirect 成功時）
2. `YSCreditSubscription::save_subscription_meta_from_order`（新增：QuickPayment 即時 SUCCEEDED 不走 redirect 時，從 WC Token 補寫 instrument_id 至 subscription meta）
3. `YSWebhookHandler::update_pending_subscriptions_instrument`（webhook 非同步保底）

**WC Token 儲存修正**
- `YSCustomer::create_wc_token_from_instrument()` 處理 SHOPLINE 回傳的兩位數年份 `"30"` 轉為 `"2030"`，避免 `WC_Payment_Token_CC::validate()` 失敗拋 `Invalid or missing payment token fields` Exception

**結帳付款失敗改善**
- `YSRedirectHandler` 處理 `FAILED` 狀態時，自動 `wp_safe_redirect()` 至 WC pay-for-order 頁（`/checkout/order-pay/{id}/?key=...`），並顯示 `wc_add_notice` 錯誤訊息
- 使用者不再卡在感謝頁，可直接重選付款方式重試同一訂單

### 3.4.6 - 2026-04-23

**Hotfix — 3DS 頁面 SDK amount 為 0 導致驗證中斷**
- v3.4.4 修好 redirect 到 3DS 頁後，3DS 頁面 SDK 初始化報錯 `SDK Error: amount is required`
- 根因：`YSAddPaymentMethodHandler::render_3ds_page()` 的 SDK init 寫死 `amount: 0`
- SHOPLINE SDK 要求 `amount > 0`（與結帳頁 SDK 規則一致）
- 修法：3DS 頁 SDK init 改為 `amount: 10000`（對齊官方 CardBind 範例，此處僅用於執行 3DS `nextAction`，不會觸發扣款）

### 3.4.5 - 2026-04-23

**Hotfix — v3.4.4 遺漏 JS 配套**
- v3.4.4 後端 SDK config 已移除 `customerToken`，但前端 JS（`ys-shopline-checkout.js`）仍硬性要求 `customerToken`，導致綁卡頁顯示「無法取得客戶資訊，請確認您已登入。」
- 修法：綁卡頁 SDK 初始化不再要求 `customerToken`，強制啟用 `bindCard.enable: true`；若後端帶 `customerToken` 則向後相容一併傳入
- 對齊官方 `/guide/quick/` 4.1 CardBind 範例（SDK init 無 `customerToken`）

### 3.4.4 - 2026-04-23

**修復 — 新增付款方式 3DS 流程斷線**
- 修正「新增付款方式」完成輸入後不跳頁、Token 未儲存的嚴重 bug
- 根因：`YSGatewayBase::add_payment_method()` 回傳 `nextAction`，但 WooCommerce `WC_Form_Handler` 只認 `result` + `redirect`，導致 3DS 從未執行，Shopline trade 停留 `CREATED` 狀態
- 修法：回傳 `redirect` 指向 3DS 頁面（`?ys_shopline_3ds=1&add_method=1`），由 `YSAddPaymentMethodHandler::handle_3ds_page()` 渲染 SDK + `payment.pay(nextAction)`，3DS 完成後經 returnUrl 觸發 `handle_add_method_redirect()` 建立 WC Token

**修復 — 「新增付款方式」按鈕消失**
- `templates/myaccount/payment-methods.php` 原條件 `get_available_payment_gateways()` 在 My Account 無 cart/order 時常回空陣列
- 改為直接檢查 `ys_shopline_credit` 閘道是否啟用且支援 `add_payment_method`

**調整 — 綁卡頁只顯示新卡輸入（Q3）**
- 新增付款方式頁 SDK config 不再傳 `customerToken`，SDK 只顯示卡號輸入欄位（不再顯示已綁卡片列表）
- 對齊官方 `/guide/quick/` 4.1 純綁卡範例（SDK init 無 `customerToken`）

### 3.4.3 - 2026-04-23

**調整 — CardBind 金額對齊官方範例**
- `CardBind`（純綁卡）placeholder 金額 `100`（TWD $1）改為 `10000`（TWD $100）
- 對齊 SHOPLINE 官方文件 `/guide/quick/` 章節 4.1 的 CardBind SDK 初始化範例（`amount: 10000`）
- 統一兩條綁卡路徑：My Account「新增付款方式」、`$0` 訂閱試用結帳
- 同步前端 SDK init、後端 API 呼叫、`order.products[0].amount` 三處金額
- `CardBind` 為 SHOPLINE「非付款場景」paymentBehavior，銀行進行卡片授權驗證但不實際請款

**修復**
- 修正 `YSBindCardLogger` 記錄 `amount` 欄位誤植為 `0`（實際送出為 `10000`），避免日後除錯誤判

### 3.4.2 - 2026-04-23

**修復**
- 修正訂閱試用 $0 付款失敗（SHOPLINE API 錯誤 1025 `Create amount error`）
- 修正新增卡片頁相同錯誤
- 根因：SHOPLINE API 即使 `CardBind` 模式也不接受 `amount.value=0`，需傳 100（TWD $1）通過驗證
- `CardBind` 為 SHOPLINE「純綁卡」paymentBehavior，銀行進行授權驗證但不實際請款
- `YSCreditSubscription` supports 陣列加入 `add_payment_method`

**修復 — 我的帳戶頁「新增付款方式」按鈕消失**
- 根因：`$this->enabled` 讀的是 WC 原生 gateway settings，但本外掛用自訂 option `ys_shopline_{gateway}_enabled`，導致 `parent::is_available()` 回傳 false
- 修正：`__construct()` 中手動同步 `$this->enabled` 自自訂 option

### 3.4.1 - 2026-04-09

**修復**
- 修正綁卡 API 錯誤「order is required; billing is required」：`add_payment_method()` 補齊 `billing` + `order` 欄位
- 新增 `build_user_billing_address()` helper，從 user billing meta + 商店地址 fallback 組出地址

**UX 強化**
- 訂閱閘道結帳頁不再顯示已儲存卡片，強制走新增卡流程（避免已儲存卡無法直接訂閱的混淆）
- 訂閱綁卡提示移到「定期扣款」說明下方，改為藍色資訊框
- JS 依 bindOnlyMode 動態切換提示文字（試用期 vs 一般訂閱）

### 3.4.0 - 2026-04-09

**新增 — 綁卡專用日誌系統**
- 新增 `YSBindCardLogger` 獨立日誌類別，與 Debug Log 完全分離
- 進階設定新增「綁卡紀錄」開關（預設關閉）
- 設定頁新增「綁卡紀錄」tab：日期選擇、內容檢視、下載
- 每日輪轉、保留 30 天、cron 自動清理
- 敏感欄位（CVV、完整卡號、金鑰）自動遮罩
- 日誌目錄含 `.htaccess` 防直接 URL 存取

**修復 — 綁卡流程完整重構**
- 修正「新增付款方式」頁 SDK 錯誤 `amount is required (1004)`
- SDK init 採 amount=100 通過 SDK 驗證，後端仍用 `CardBind` + amount=0 不扣款
- 新增付款方式頁只顯示信用卡，排除分期/訂閱閘道
- 修正購物車有商品時新增卡片頁會抓購物車金額的 bug
- 訂閱試用 $0 首期走 `CardBind` paymentBehavior（原本強制 `CardBindPayment` 導致 SDK 1004）
- 新增卡片頁與 $0 訂閱結帳頁加入藍色提示文字說明綁卡驗證性質

### 3.3.3 - 2026-04-09

**修正**
- 修正 Token 同步導致「我的帳戶」頁白屏：API 回傳不完整的 `instrumentCard` 時 WC data store 驗證失敗
- `create_wc_token_from_instrument()` 加入完整防禦：`is_array()` 正規化、`is_scalar()` 型別檢查、`last4` 格式驗證、`catch \Throwable`
- 付款方式頁新增「預設」卡片用途提示（用於訂閱續扣，非結帳頁卡片順序）
- 後台說明文件補充預設卡片與結帳頁卡片順序的差異

### 3.3.2 - 2026-04-02

**改進**
- Apple Pay 不支援裝置改顯示友善提示（取代紅色 SDK 錯誤），並對 1100/2009/4200/4204 等錯誤碼提供中文說明
- 消除切換付款方式的競態風險：同 gateway 已有 instance 時 `onPaymentMethodChange()` 直接跳過
- order-pay 頁面不再註冊全域 `change`/`updated_checkout` listener，消除雙 handler 衝突

### 3.3.1 - 2026-04-02

**修正**
- 訪客 order-pay 頁面補傳 `order_key`，修正「無權存取此訂單」與 SDK 金額為 0 的問題
- Pay-for-order 切換付款方式加入 `clearConflictingInstances()`，防止同類型 SDK 衝突
- Block Checkout 暫時停用（`canMakePayment: false`），因尚未整合 SDK paySession 流程
- README 修正 Block Checkout 支援狀態描述

### 3.2.9 - 2026-04-01

**修正**
- 修正結帳頁首次載入時 SDK 重複渲染（所有付款方式出現兩次）
- 根因：`init()` 與 WC `updated_checkout` 同時觸發 `initSDK()`，`ShoplinePayments()` 被呼叫時即渲染 iframe
- 移除 `init()` 中的 `onPaymentMethodChange()` 呼叫，統一由 `updated_checkout` 初始化
- 保留 `sdkGeneration` + `pendingAjax` 作為額外防護層

### 3.0.2 - 2026-03-18

**修正**
- ATM 虛擬帳號資訊未儲存至訂單 meta，導致感謝頁與訂單內頁無法顯示銀行代碼、帳號、繳費期限
- `trade.customer_action` webhook 改為提取並儲存 VA 資訊（原本只做 log）
- Redirect handler 增加 `virtualAccount` fallback 路徑與 warning log

### 3.0.1 - 2026-03-14

**修正**
- 空字串 API 回應正確回傳 `empty_response` 錯誤碼（不再誤歸為 `json_decode_error`）
- GET 請求參數透過 `add_query_arg()` 加入 URL query string（不再被靜默忽略）

### 3.0.0 - 2026-03-13

**重構（Breaking）**
- API Client 統一：消除 `YSApi` / `YSShoplineRequester+YSShoplineClient` 雙軌架構
- `YSApi` 內部改委託 `YSShoplineRequester` 執行 HTTP 請求，對外維持 `array|WP_Error` 契約
- 新增 `YSApiException`（結構化 API 錯誤碼）與 `YSApiPartialSuccessException`（3DS 部分成功）
- `YSShoplineRequester` 新增 `idempotent_key` 與 400 部分成功容錯
- `query_session()`、`query_payment()`、`cancel_payment_by_ids()` 併入 `YSApi`
- `YSStatusManager` 改用 `YSApi`（`is_wp_error()` 取代 `try/catch`）
- 刪除 `YSShoplineClient`
- 移除未使用方法：`capture_payment`、`cancel_payment(array)`、`get_refund`、`check_credentials`、`get_api_url`、`is_test_mode`
- `get_api()` 簡化（憑證讀取委託 Requester）

### 2.4.3 - 2026-03-11

**新增**
- ATM 銀行轉帳後台新增「繳費期限」下拉設定（6 小時 / 1 天 / 2 天 / 3 天），並將 `expireTime` 送至 Shopline API
- 中租 zingla 銀角零卡後台新增「付款期限」下拉設定（2 天 / 3 天 / 5 天 / 7 天），並將 `expireTime` 送至 Shopline API

**修正**
- 付款失敗訂單備註現在包含付款方式名稱，例如 `Shopline payment failed (ApplePay): Invalid store url`
- 新增 "Invalid store url" 友善錯誤訊息對應（商店網域驗證失敗提示）

### 2.4.2 - 2026-03-11

**修正**
- 退款與取消 API 補齊 `referenceOrderId`（P0）：Shopline API 要求此欄位，缺漏導致所有退款/取消回傳 400 錯誤
- Apple Pay 圖示改用本地 SVG，移除失效的 Shopline CDN 連結

### 2.4.1 - 2026-03-11

**修正**
- 修正分期付款 SDK 無法渲染：Shopline SDK 不允許同頁面同時掛載多個相同 paymentMethod 實例，新增 `clearConflictingInstances()` 切換時清除舊實例
- checkout 更新時（DOM 替換）新增 `clearAllInstances()` 重置所有 SDK 狀態

### 2.4.0 - 2026-03-11

**新增**
- 信用卡分期付款獨立為新付款方式 `YSCreditInstallment`（Gateway ID: `ys_shopline_credit_installment`）
- SHOPLINE 設定頁新增「信用卡分期」啟用開關
- 分期付款最低金額未達時自動隱藏該付款方式（`is_available()`）

**變更**
- `YSCreditCard` 簡化為純信用卡一次付清（移除分期設定與邏輯）

### 2.3.9 - 2026-03-11

**新增**
- 信用卡分期設定新增「一次付清」選項（`installmentCounts` 含 `'0'`）

### 2.3.8 - 2026-03-05

**改進**
- 嚴格狀態機：只有終態（FAILED/EXPIRED/CANCELLED）允許重新付款
- Idempotent Key：API 呼叫帶冪等鍵，防止 Shopline 端重複扣款

### 2.3.7 - 2026-03-05

**修正**
- 防呆：3DS pending 訂單已有 tradeOrderId 時阻擋重複 API 呼叫
- 防呆：Pay-for-order 頁面加入 `_isSubmitting` flag，防止重複扣款
- ERROR meta 統一：Webhook 失敗、API 錯誤皆寫入 ERROR_CODE / ERROR_MESSAGE

### 2.3.6 - 2026-03-05

**修正**
- 錯誤訊息友善化：Shopline API 原始錯誤訊息轉為可讀中文提示
- 防呆：`process_payment()` 加入訂單狀態檢查，已付款成功的訂單不再重複呼叫 API
- 防呆：前端 JS 加入 `_isSubmitting` flag，防止重複提交

### 2.3.5 - 2026-03-05

**修正**
- 移除訂閱結帳頁雙重 UI（WC radio buttons 與 SDK 卡片選擇器）
- 新增 inline CSS 強制顯示 SDK 容器內卡片品牌圖示

### 2.3.4 - 2026-02-21

**修正**
- 修正訂閱閘道看不到已儲存卡片的問題

### 2.3.3 - 2026-02-20

**修正**
- 修正訂閱續扣 "No saved payment method" 錯誤
- 統一 Token Gateway ID + 消除所有硬編碼 Meta Key

### 2.3.2 - 2026-02-19

**重構**
- 重構 `YSCreditSubscription::process_subscription_payment()` 為三個獨立方法
- 統一 Meta Key 常數：所有硬編碼 `_ys_shopline_*` 改用 `YSOrderMeta::*` 常數

### 2.3.1 - 2026-02-17

**修正**
- 修正所有非信用卡閘道 `paymentBehavior` 從 `QuickPayment` 改為 `Regular`
- 修正 ATM 虛擬帳號欄位名稱與 API 不符
- 修正 Pay-for-order 頁面多項錯誤
- 新增 `PayForOrderHandler` 處理重新付款頁面

### 2.3.0 - 2026-02-15

**變更**
- 重寫 `YSCreditSubscription`：對齊 Shopline Recurring API 規格
- 續約扣款使用 `paymentBehavior: Recurring`（伺服器對伺服器）

### 2.2.0 - 2026-02-15

**變更**
- 統一所有命名為 PSR-4 風格（PascalCase 檔名 + namespace）
- 消除所有 `require_once`，全部由 PSR-4 autoloader 載入

### 2.1.0 - 2026-02-14

- 統一所有程式碼至 `src/` 目錄
- PHP 最低需求升級至 8.0

### 2.0.7 以前

- 儲存卡管理、3DS 處理、PSR-4 架構導入、Block Checkout 支援

---

## 授權

Copyright © YangSheep Design
