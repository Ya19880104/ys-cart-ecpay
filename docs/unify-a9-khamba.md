# A9：綠界後台設定統一

來源是已發布 0.5.13 的 `d66f941a19445a2b001e68adea44f1bb48057792`，包含原來
0.5.12 與 0.5.3 的歷史。此分支只供審查，沒有提高最低核心版或發版。

`EcpaySettings::register()` 在既有 bootstrap 階段掛
`ys_ec_admin_kh_addon_routes`，只宣告 `ys-provider-ecpay => ['']`。
設定頁的四個分頁以 `tab` 區分，都不使用 URL `action`。
未宣告的 `action` 照核心的舊路徑；設定送出的
`ys_cart_ecpay_save_settings` 是 admin-post action，不是頁面 action。

選樣板使用與核心 `YSAdminApp::is_kh_request()` 相同的
`method_exists(YSAdminAssets::class, 'is_rebuilt_request') && YSAdminAssets::is_rebuilt_request()`。
有能力且判為重做時使用 `templates/admin/ecpay-settings-kh.php`；否則繼續使用
原 `ecpay-settings.php`。舊樣板、舊 JavaScript、所有付款／物流／設定寫入本體保持原 bytes。

Khamba 樣板只呼叫核心 Partials。表單、欄位、開關、單選、選單、分頁、提示、收合說明與
排版都由核心輸出，不傳自訂 class 或自行輸出結構 HTML。沒有外掛 CSS。
核心原有的 Section collapsible API 保留進階說明收合，不必另造元件。
外掛沒有本批範圍內的商品編輯或訂單嵌入區塊，不使用商品頁籤 hook。

伺服器 IP 的既有唯讀 REST 功能在 Khamba 路徑改由
`assets/js/ys-ecpay-admin-settings-kh.js` 外部檔案處理；資料與 nonce 由 Text Partial 的
data 屬性傳遞。沿用 `ysEcAdmin` 的 root／nonce 優先順序與 same-origin GET，
沒有內嵌 executable script。原 `admin-settings.js` 保留供應商與物流來源切換掛點。

## 針對性契約

明確指定核心原始碼根目錄；測試載入該核心的實際 Partials，YSAdminAssets／App 與
WordPress 邊界是替身。不會開 WordPress、SQL 引擎、瀏覽器或連線。

```powershell
& $PHP tests/regression/v30000_ecpay_kh_settings_contract.php core2 $CORE
& $PHP tests/regression/v30000_ecpay_kh_settings_contract.php core3 $CORE
```

- `core2` 真的沒有 `is_rebuilt_request()`；四分頁、兩個供應商狀態、四種物流來源，共 32 格。
- 另測 14 個已知錯誤、未知錯誤、儲存成功及 crash 告警，共 17 格。
- 物流來源透過封閉假 wpdb 的 `get_row` 與實際 `Settings::db_probe()` 讀回；缺列與顯式值分開。
  每一列都斷言讀取成功、來源實際值與宣告相同，API 的四個來源在啟用／停用兩組都各有四個不同輸出。
- `tests/fixtures/unify-a9-core2-golden.json` 的 55 個 SHA（原 49 加六個宅配組合）由已發布 base 的實際 controller、
  Settings、catalogs 與舊樣板產生，只建立新檔，不由 Khamba 輸出回釘。
- Khamba 與 legacy 的實際 DOM 逐欄核 name／value／選擇值／disabled／required／
  autocomplete／placeholder／重量限制，並核 nonce、POST action、標籤與 ID 關聯。
- 錯誤文字快照 `ecpay-settings-errors.php` 與原封閉表相同；未知碼不發明訊息。
- 六組宅配情境直接宣告來源／指向及預期顯示／衝突，逐項驗區塊存在、open、警告、選中值。
- 來源選單的 data 掛點、id、aria-controls，以及供應商開關的 id／aria-expanded 都實際驗。
- 快照的 14 組文字另對舊樣板內嵌封閉表比對，不能只拿快照自證。說明字句也由舊畫面的文字片段核對。
- 全量掃描每個 class，使用從已釘核心 CSS 物件及明列元件身分掛點產生的封閉集合；集合本身另釘 SHA。
- 契約先拒絕 CRLF 宿主（HOST_GATE），再做原始 SHA 比對，不正規化 golden 行尾。
- 新樣板／文案／JS 在發版包契約列為必含；本內部文件由發版政策排除，保留在 repo 供兩關核。

早期的 49 格收據因假 wpdb 缺少設定列讀取，物流來源覆蓋宣稱不成立；修正收據保留該輪證據，
新 golden 從同一已發布 base 重新產生，沒有從新樣板回釘。真實 P0／原生 WordPress 仍另外驗證。

此批 author 只做本機針對性 PHP；實際 JS／瀏覽器畫面與 P0 整合後的端到端結果，留給
具名遠端畫面輪及兩關審查。靜態腳本接線、REST nonce、禁用內嵌碼有契約與改壞證據，
不當成實際瀏覽器驗收。

## 審查 grep 與舊碼邊界

```text
git grep -n -E 'class=|class_extra|style=|on[a-z]+=' -- templates/admin/ecpay-settings-kh.php
git grep -n -E 'ys_ec_admin_kh_addon_routes|is_rebuilt_request' -- src/Admin/EcpaySettings.php
git diff d66f941a -- src/Admin/EcpaySettings.php
git diff d66f941a -- templates/admin/ecpay-settings.php assets/js/admin-settings.js
```

第一條不應有結構 class／行內 style／事件輸出；最後一條應為空。全 repo grep 仍會命中
舊樣板，這是 FABLE-380 §1.1(4)(c) 要保留的相容路徑，不是 Khamba 分支的豁免清單。
不改核心 Partials，因此本外掛提交不重產核心 A1／T8。核心 P0 的資產與外框契約由其
自己的提交與兩關負責，本件不冒稱已在正式 P0 或原生站驗收。
