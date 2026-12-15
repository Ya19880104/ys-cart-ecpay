# v096：物流通知與放掉舊單

`tests/regression/v096_paired_local_abandonment_behavior.php` 核對「放掉舊物流單、直接重新建立」之後，綠界物流通知怎麼處理。它用有限的記憶體資料表，不連 WordPress、MySQL、綠界或任何網址，不能當作真實資料庫交易或正式站的證據。

## 怎麼跑

需要 PHP 8.5，`YS_CORE_SOURCE_ROOT` 指到 YS CART 3.0.5 以上的原始碼（要含核心的 `tests/regression/v30501_shipping_local_abandonment_behavior.php`，這支提供記憶體資料表）。核心沒有「放掉舊單」功能時，只跑沒有建單紀錄的舊物流單那一格。

每一格開一個子行程，一次只開一個，所以連子行程最多用到兩支 PHP。

## 用到的真實程式

核心的 `YSShippingDispatchAuthority`、`YSShippingAbandonment`、`YSShippingAdminStoreContext`，以及外掛的通知控制器、`CoreShippingContract`、物流方式目錄、檢查碼與收據。替身只有：WordPress 函式、憑證設定、核心的訂單／付款明細／貨態管線與訂單鎖。出現沒預期的 SQL 時整格算測具失敗，不算產品失敗。

## 格子

- 使用中的物流單：收據寫好才回 `1|OK`，順序是取得訂單鎖、寫收據、推進貨態、寫訂單與物流單、完成收據、放開鎖、發出通知事件。寫入失敗回 503 讓綠界重送。
- 編號格式：訂單編號、訂單編號加 S1、以前送出去的 `YSLG` 開頭與雜湊編號，都照資料表存的值認得。
- 已放掉的物流單（有沒有物流單列都算）：只在訂單時間軸記一筆 `stale_label`，回 `1|OK`，訂單、物流單、貨態與新單不變。重送同一則不重複記；記錄沒寫成回 503。
- 簽章錯誤、商店代號、物流子類型、訂單或編號對不上：回 400。
- 資料庫讀不到或連線途中更換：回 503，不寫任何資料。
- `admin-context-probe`：後台選店憑證只能用在同一張訂單；沒有訂單編號的後台憑證，只在這張訂單目前沒有要放掉的舊物流單時才收。
- `old-core-probe`：核心沒有這個功能時，設定頁提示要更新到哪一版，選店憑證照原本的規則認領。
