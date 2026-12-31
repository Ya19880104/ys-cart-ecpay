# Changelog

## 0.5.20 - 2026-12-31

### 重新取單、重選超商、重新建立物流單

- 上一次建立綠界物流單沒有收到結果，或綠界的回覆看不出有沒有建立時，在訂單頁按「重新取單」「重選超商」（YS CART 3.0.5 以上），或「重新建立物流單」（3.0.2 起、3.0.5 以前），外掛會先用上次的訂單編號向綠界查一次。以前按下去就直接重新建立，上一次其實建好的話，綠界那邊會有兩張。更早的 YS CART 照舊。
  - 綠界已經有那張物流單：連寄件編號一起記到訂單，不再建立一張。按「重選超商」的話，門市不會變更；要換門市，請先到綠界後台作廢那一張，重新整理訂單頁，再按「重選超商」。
  - 綠界已經有那張物流單，但沒有記到訂單：一樣不再建立，寫出物流編號，請到綠界後台核對，用那一張出貨。物流方式關著時會這樣，啟用以後再按一次就會記到訂單。YS CART 3.0.5 以前的版本，以及 3.0.5、3.0.5.1、3.0.6 使用 MySQL 資料庫時也會這樣（MariaDB 可以記到訂單），請更新 YS CART。
  - 綠界回覆找不到那個訂單編號，而且上次送出已經滿 10 分鐘：照舊重新建立，不用按第二次。
  - 綠界沒有回應：先不重新建立，過幾分鐘再按一次。綠界設定裡沒有可以用的商店代號與金鑰時，也先不重新建立，填好以後再按。
  - 綠界的回覆看不出有沒有物流單：先寫出綠界回了什麼。
  - 綠界有一張，但物流方式或成立時間和上次要建的不同，或沒有附上寄件編號：先寫出那一張的物流編號。
  - 貨到付款的訂單，綠界那一張代收的金額和訂單現在要收的差 1 元以上：不記到訂單，寫出兩個金額，請先到綠界後台作廢那一張。訂單現在不到 1 元時，寫明代收至少要 1 元、不能建立新的。
  - 訂單已經從貨到付款改成其他付款方式，綠界那一張還要代收：不記到訂單，寫出代收金額，請先到綠界後台作廢那一張。照那一張出貨的話，顧客收件時會再付一次。
  - 上面這四種（看不出有沒有物流單、和上次要建的不同或沒有寄件編號、代收金額不同、已經不是貨到付款），到綠界後台看過以後，同一個人 10 分鐘內再按一次才會重新建立。
  - 上次送出還不到 10 分鐘時，綠界回覆找不到、看不出有沒有，或還沒有附上寄件編號，都先不重新建立，寫出綠界回了什麼、幾點之後再按。
- YS CART 3.0.5 以上：上一次送出不到 10 分鐘、還在等綠界回覆時，按「重新取單」「重選超商」不會重新建立，寫出幾點之後再按。以前會直接再建立一張。
- 已經有物流單的訂單，「重新取單」「重選超商」和以前一樣。

### 重新取得轉帳帳號或繳費代碼（YS CART 3.0.7 以上）

- 顧客繳過綠界的轉帳帳號或超商代碼，店家在訂單頁確認那筆款處理過、把訂單改回「等候付款完成」以後，顧客可以重新付款，綠界會給新的帳號或代碼，也可以改選這張訂單可以用的其他付款方式。以前重新付款會被擋下。
  - 綠界再送來處理過的那一筆付款通知時，不會把訂單改成已付款，也不寫備註、不寄信；換了新的帳號或代碼以後也一樣。
  - 先前的帳號或代碼又收到另一筆付款時，照原本的方式記到訂單；新的也繳了的話，照原本的方式寫備註並通知店家重複付款。
  - 店家沒有確認處理過的，照舊不能重新付款。先前換掉的另一組還沒有過期時，頁面列出那一組，不另外給新的。
- 店家登記人工收款、之後確認處理過並改回「等候付款完成」的訂單，現在也可以重新付款，以前會被擋下。原本那一組顧客沒有繳過，仍然可以繳；外掛會留著那一組的紀錄，之後收到款會記到訂單。

### 0 元訂單的物流單（YS CART 3.0.7 以上）

- 優惠碼或折扣折到 0 元、不是貨到付款的訂單，現在可以建立綠界物流單。綠界的商品金額至少要 1 元，這時改填商品原價：下單時的單價乘數量，還沒有扣掉訂單折扣、優惠碼與購物金的金額；不到 1 元填 1 元，超過那個物流方式的上限就填上限。不會代收。以前寫「至少要 1 元」，不能建立。
  - 付款後自動建立物流單也一樣。
  - 沒有讀到訂單的商品時不會送出，寫明請重新操作一次。
- 貨到付款的訂單是 0 元時，照舊不能建立。

### 續約訂單收款備註

- 已結束的續約訂單收到綠界付款，YS CART 對不出是哪一期時，YS CART 3.0.7 以上會自己留一則訂單備註並寄信通知店家；外掛現在不再另外寫備註。以前站內付 2.0 的訂單會多一則備註，寫成店家通知信沒有寄出；其他綠界付款方式會再多寄一封信、多兩則備註。
  - 找不到「訂單結束後收到款項」信件範本、YS CART 沒有寄信時，外掛照舊加一則說明，寫明信沒有寄出、請到信件設定補上範本。

## 0.5.18 - 2026-12-27

### 設定頁與金流設置

- YS CART 3.0.6 以上、還沒有儲存過「金流設置」的商店：在綠界設定頁的「金流方式」取消勾選的付款方式，「金流設置」那一列現在會留著並顯示成關，從那裡就能重新開啟；以前那一列會消失或不能切換，要回到綠界設定頁勾選。存過「金流設置」的商店在 0.5.16 就已經可以這樣做，這次沒有改變。
  - 取消勾選後照舊不出現在結帳與重新付款，站內付 2.0 照舊不自動續扣。關著的時候儲存綠界設定頁的其他設定，或在「金流設置」沒有更動就儲存，都不會自己打開。
  - 更新到這一版以前就取消勾選的付款方式，第一次仍要到綠界設定頁勾選。
- YS CART 3.0.5.1 以前的版本照舊：沒有儲存過「金流設置」時，取消勾選的付款方式要到綠界設定頁勾選。那些版本的「金流設置」這時會把關閉的方式顯示成開啟，所以那一列不留；信用卡那一列留著，但不能切換。

### 付款後返回

- 顧客從綠界付款頁回到商店時，返回結果的檢查更嚴謹。檢查沒有通過時，會到訂單查詢頁，不是感謝頁。
  - 少數顧客付完款可能會看到訂單查詢頁。綠界的入帳通知、訂單狀態與取號都沒有改變。

### 查單

- 訂單改用其他付款方式以後，系統查詢付款結果時只問目前的付款方式。以前有些訂單還留著先前綠界付款的編號（改用其他方式的當時，綠界外掛是 0.5.9 以前的版本，或停用中），系統會拿那個舊編號去問綠界，沒有問目前的付款方式。沒有記下付款方式的舊訂單照舊由綠界查詢。

### 重新付款

- 訂單先前已經取得綠界的繳費帳號或代碼、這次送出的付款不能收時，外掛回覆的說明改成寫出原因和下一步：
  - 目前這一筆又是綠界的 ATM、超商代碼或超商條碼：「這筆訂單先前取得的繳費帳號或代碼，系統還沒有收到繳費或失效的通知，這次不能重新付款。請用已經取得的繳費帳號或代碼繳費，避免重複繳款；需要協助請聯絡本店。」
  - 改選另一個會再給繳費帳號或代碼、或外掛認不得的付款方式：「這張訂單先前取得的繳費帳號或代碼，系統還沒有收到繳費或失效的通知，所以不能改用這個付款方式。已經繳了的話，請不要再付一次；還沒繳的話，請用原本的帳號或代碼繳費，或改選其他付款方式。需要協助請聯絡本店。」
  - 以前都寫「先前取得的繳費帳號或代碼可能仍可使用，請擇一付款，避免重複繳款。」。
- YS CART 2.69.9 以上的重新付款頁顯示 YS CART 自己的句子，畫面不因這次更新改變；上面兩句用在更早的版本，以及用 API 自己做付款頁的網站。
- 還能重新付款時的提醒由 YS CART 顯示，外掛裡的那一句改成和 YS CART 3.0.6 相同。
- 哪些情況可以重新付款沒有改變。

### 後台更換取貨門市

- 訂單頁「重選超商」選完門市後，只會改到開地圖的那一張訂單。以前同一個分頁在選門市的時候換到另一張訂單，門市會帶進後來那一張。
  - YS CART 3.0.7 以上：選門市的視窗會等訂單頁收下才寫「門市選擇完成」並關閉；3 秒沒有收到回覆時，請你回訂單頁看目前的取貨門市。
  - 更早的 YS CART：原本那一頁已經換成別張訂單時不會更改，視窗會寫「門市沒有改成功，請回訂單頁再選一次。」。
- 顧客在結帳頁、訂單頁與訂閱選門市和以前一樣。

### 其他

- PHP 8.6 對名稱是 `NAMESPACE` 的類別常數會寫一行棄用訊息。外掛自己的那一個改名為 `EcpgPaymentController::REST_NAMESPACE`，網址沒有改變。
- 內附的 YS Plugin Hub Client 從 2.0.7 更新到 2.0.12：在外掛市集更新失敗時會顯示失敗與原因，以前有些失敗會顯示成功；翻譯檔的佔位符寫壞時，安裝、更新、啟用的結果照實顯示；它自己叫 `NAMESPACE` 的常數也改了名稱。

## 0.5.16 - 2026-12-25

### 設定頁與金流設置

- 修正在綠界設定頁關閉綠界並儲存後，停在「沒有存取這個頁面的權限」：現在回到 YS CART「金物流供應商管理」，並顯示「綠界設定已儲存，綠界已停用。」。設定頁開著時綠界已經在別的地方停用、這次又沒有存成時，也回到這一頁，寫明沒有儲存與下一步。
- 修正綠界的付款方式在 YS CART「金流設置」單獨關閉後，那一列不能再切換、要到綠界設定頁才打得開：現在在「金流設置」就能重新開啟，包括更新以前這樣關閉的。關閉其中一種不影響其他付款方式與物流；關閉的方式照舊不出現在結帳與重新付款，站內付 2.0 關閉後照舊不自動續扣。
- 存過「金流設置」的商店，在綠界設定頁的「金流方式」取消勾選的付款方式，也能從「金流設置」重新開啟。沒存過「金流設置」的商店照舊到綠界設定頁勾選。
- 修正付款方式全部在「金流設置」關閉後，綠界設定頁的「金流方式」仍顯示成開啟，這時按儲存會把它們全部重新開啟。

### 付款通知與查單

- 搭配核心 3.0.6：站內付 2.0 查單時，綠界回覆已付款（`TradeStatus` 為 `1`），但商店代號、訂單編號或金額核對不過，或沒有附 TradeNo 時，照舊不採用這次結果、不改訂單狀態，另把綠界回的 TradeNo、金額與這次付款的 MerchantTradeNo 交給核心（`YSPaymentReconcileResult::with_observation()`）。顧客從付款頁回到本站時，核心顯示「已收到付款資料，店家正在確認，請不要再付一次。」、不開放重新付款，並留訂單備註、寄店家信（寫明是綠界），同一筆交易一次；原本核心當成沒有查到結果而開放重新付款。核心沒有這個方法，或綠界回覆的不是已付款時，與原本相同。
- 搭配核心 3.0.6：一般綠界付款通知與站內付 2.0 的 ReturnURL、OrderResultURL 收到付款成功（`RtnCode` 為 `1`、不是模擬付款），但金額或編號和訂單對不上、沒有入帳時，當下就交核心留訂單備註、寄店家信（`YSPaymentSettlementPolicy::notify_unmatched_payment()`），不用等查單排程；同一筆交易只寄一封，綠界重送也不重複。原本訂單上看不到，頂多寫一筆系統日誌。包括：金額和這次付款建單的金額不同、沒有附 TradeNo、向綠界查單的結果和通知不同，以及先前那次 ATM／超商付款收到的金額或編號和當時的繳費資料不同。付款是訂單先前那一次付款嘗試時會告訴核心（`earlier_attempt`），目前這一次付款失敗也不會開放顧客重新付款，要等店家核對。付款失敗、取號通知、模擬付款的金額不同時不通知。給綠界的回覆與原本相同。核心 3.0.5.1 沒有這個方法，改由外掛在訂單加一則備註（同一筆只加一次），不寄信。

### 超商條碼

- 修正綠界超商條碼的訂單在本站看不到繳費資訊：取號通知現在把 `Barcode1`、`Barcode2`、`Barcode3` 三段條碼存進訂單（`payment_detail.pay_no`，依序以「|」相接），繳費期限照舊存在 `expire_date`。原本只讀 `PaymentNo`，而綠界超商條碼的這個欄位是空白。三段缺任何一段時不寫入，已存的代碼不變。
- 感謝頁與會員訂單明細在三段條碼文字下面加上可掃描的條碼圖（Code 39，由外掛畫出，不連外部服務）。搭配 YS CART 3.0.6 時，訂單頁與等候付款信分三段列出條碼並附超商櫃檯繳費說明；更早的版本顯示成一組以「|」相接的繳費代碼，櫃檯繳費說明由外掛補上。
- 這次更新以前已經取號的超商條碼訂單不會自動補上條碼：綠界收到通知成功的回應後不再重送。

### 付款返回與重新付款

- 修正訂單重新付款後，顧客才把先前那個綠界付款頁付完，瀏覽器卻被送到結帳頁、顯示購物車是空的：付款結果返回頁（`/ecpay/return`）現在也認得這張訂單先前的付款編號，回到同一張訂單的感謝頁。那一次的金額、商店代號與環境要和建單時相同；先前的付款返回時不發新的瀏覽憑證，能不能看訂單照 YS CART 原本的訪客憑證與登入規則。入帳與通知的處理沒有改。
- 付款結果返回頁認不出是哪張訂單時，改到 YS CART 的訂單查詢頁，不再到結帳頁。
- 修正關閉綠界信用卡或整個綠界金流後，原本能從訂單頁線上退款的商店變成只能記錄：關閉以前收的款照樣能線上退款。關閉整個綠界，或沒有在綠界設定頁開啟信用卡時，YS CART 後台「金流設置」會列出綠界信用卡，那一列不能切換，寫明已關閉、只用來處理先前訂單的退款；結帳頁照舊不列出關閉的付款方式。付款通知與查單原本就不受關閉影響，沒有改。
- 搭配核心 3.0.6：顧客在站內付 2.0 的本站付款頁刷卡，付款確認卻沒有送到綠界時（例如關掉頁面、斷線），外掛向核心回報這次付款沒有送出（`ys_ec_page_payment_unsent`），核心就能開放顧客重新付款。這次付款只要有準備送出或已送出的紀錄就不回報。顧客自己付的續約單、自動續扣，以及編號沒有向核心登記過的舊付款頁都不回報，照原本的規則。訂單取消、逾時或顧客已經重新付款之後才送到的付款確認，照舊不會呼叫綠界。
- 搭配核心 3.0.6：站內付 2.0 的付款確認已送給綠界、還沒有結果時，外掛向核心回報送出時間（`ys_ec_payment_charge_sent`），核心先確認付款結果，不馬上開放重新付款。已經把顧客交給銀行驗證頁的不算。查單時，綠界回覆的商店代號、訂單編號、金額都相符而且還沒付款（`TradeStatus` 為 `0`），外掛另告訴核心這一筆還沒付款；查單結果照舊不改訂單狀態。

### 超商選店

- 修正顧客先選好超商門市、再改付款方式就不能下單：信用卡、ATM、LINE Pay 等不代收的付款方式之間互換，門市照樣有效，不用重選。綠界電子地圖和付款有關的參數只有要不要代收（`IsCollection`），原本比的是付款方式的名稱。
- 付款方式在貨到付款與其他方式之間改變時，照舊要重新選擇門市；結帳頁現在當場把綠界門市卡改回未選，並在「選擇門市」按鈕旁寫出原因，不必等按下「確認下單」。還沒重新選擇就改回原本的付款方式時，剛才的門市會還原。送出結帳時的提示改成同一句。會員地址簿裡的門市照舊由 YS CART 重新帶入。
- 停用的綠界物流方式，名稱補上「綠界」，和啟用時相同（例如「綠界黑貓宅配（常溫）」），在 YS CART 後台看得出是哪一家；外掛的物流方式設定頁也用同一個名稱。
- 訪客選好超商門市後，在結帳時建立帳號或登入，不用重新選擇門市。同一個瀏覽器仍帶著選店當時那台訪客購物車的 cookie（headless 為 `X-YS-Guest-Token`）才沿用；沒有帶、不是同一台購物車，以及會員選的門市，照舊只有原本的人能用。

## 0.5.15 - 2026-12-21

### 搭配核心 3.0.6

- 搭配支援統一編號的核心，綠界首次付款使用訂單編號，後續付款嘗試加 `S1`、`S2`。站內付已存卡續扣使用本期訂單的編號；已送出的交易沿用原編號查詢、收通知和退款。
- 付款回呼先查核心的編號對照。查找升級前的雜湊舊編號時，會檢查近 90 天建立的訂單，另在最新訂單主鍵往前 20,000 號內檢查近期更新的舊訂單。找到後仍按該次付款嘗試的日期核對。已驗章的成功付款通知找不到訂單時，系統日誌會列出交易編號、金額、付款時間與人工核對步驟，回覆維持 `0|Order Not Found`。
- 向核心宣告綠界的網域 `ecpay.com.tw`（`ys_ec_order_source_return_hosts`）：顧客在綠界付款頁、站內付的 3D 驗證頁或超商門市地圖完成後導回本站時，核心不把這次回站記成新的訂單來源。3D 驗證頁的主機綠界沒有固定，所以宣告整個網域；核心沒有這個 filter 時沒有作用。

### 付款通知

- 搭配 YS CART 3.0.6（核心有 `YSPaymentLifecycleService::credit_superseded_payment()`）：一般綠界付款通知（`/ecpay/notify`）與站內付 2.0 的 ReturnURL、OrderResultURL 收到屬於已歸檔付款嘗試的付款成功，而訂單已結束、未付款（狀態清單與站內付相同），或還在 `pending`／`offline_payment` 時，改交核心入帳成已付款；外掛自己不改訂單狀態。原本已結束的訂單只留 `ecpay_paid_after_close`／`ecpay_ecpg_paid_after_close` 記號，還在等付款的訂單只留 `kind` 為 `open_order` 的記錄，訂單狀態都不變。一般綠界付款通知要先向綠界查單核實（核對項目同上），或是延遲通知帳本收下的成功通知（ATM／超商這類有離線繳費憑據的前手）；延遲通知帳本收下的不查單，以已驗章、已對過那次付款嘗試建單事實的帳本記錄為憑據。站內付要先查單核實。交核心前，外掛從付款明細的付款嘗試歷史（由新到舊）找這個 MerchantTradeNo：不能是目前的付款嘗試，付款方式要是綠界的付款方式，金額（那次的 `ecpay_charged_amount`，沒有時用訂單總額）要相符，那次記下的商店代號、環境與付款服務也要相符；一般綠界付款通知只交非站內付的那一次，站內付只交站內付的那一次。核心在改狀態的同一次寫入裡，用當下讀到的訂單與付款明細再核對一次。交給核心的付款資料與一般付款成功通知相同（TradeNo、實收額 `paid_amount`、MerchantTradeNo、付款方式），另帶那次付款嘗試記下的綠界欄位，以及這次通知的 gwsr、付款類型、分期、ECI、授權碼等欄位，幣別為 TWD。新增 `EcpayPaymentAttempt::superseded_credit_claim()`、`EcpayPaymentAttempt::superseded_credit_guard()`、`EcpayPaymentAttempt::superseded_credit_spec()`。
- 上一條交核心入帳的結果：入帳成功時，一般綠界付款通知回 `1|OK`，結果為新的 `EcpayLatePaidNotify::OUTCOME_CREDITED`，入帳的是分期付款而綠界落回一次付清時，照一般付款成功通知記 error log；站內付結果為 `paid`，照一般付款成功的回呼存卡。核心回報訂單已由另一筆付款付清時，外掛重讀訂單：訂單上記的 TradeNo 就是這一筆時當成重送（一般綠界付款通知回 `1|OK`；站內付在寫入時做同一筆證明，成立時結果為 `already_paid`）；訂單在已付款或履約中時，照上面已付款訂單的做法留 `duplicate`／`possible_duplicate` 記錄與訂單備註；重讀的訂單不是已付款時，不寫入，記 CRITICAL log，回 HTTP 500（`0|Persist Failed`；站內付為 `persist_failed`，可重送）。核心判定訂單關單前已收過款（不恢復成已付款，核心已通知店家）時，留記號與外掛的訂單備註，不再呼叫 `YSPaymentSettlementPolicy::notify_paid_after_close()`。核心以實收金額或幣別與訂單應付不符拒絕時（核心不入帳、已加訂單備註，已結束的訂單另寄店家信）：訂單已結束時留記號，外掛的備註看核心為這一筆留的不符紀錄，決定只加補充說明，以及要不要接店家通知信沒有寄出的說明；訂單還在等付款時留 `open_order` 記錄與訂單備註，CRITICAL log 的原因代碼為 `amount_mismatch` 或 `currency_mismatch`。核心以付款嘗試已變更（`stale`）或不支援拒絕時，照原本留記號或記錄。核心沒有回傳入帳結果、判定同一筆付款已處理過（`idempotent`，例如已付款的銀行轉帳之後取消、不退款，又收到這一筆的通知）時，照原本的處理：已結束的訂單交核心的已結束訂單收款通知、留記號與外掛的訂單備註，寫好回 `1|OK`（站內付為 `paid_after_close`），之後同一筆的重送不再查單、直接回 `1|OK`。核心沒有回傳入帳結果、以其他原因拒絕（`rejected`，例如訂單不存在）時，不寫入，記 warning log，回 `1|OK`（站內付為 `recorded`，結果頁照「付款結果確認中」）。核心沒有回傳入帳結果的其他情況（寫入結果不明、可重試的錯誤等）或丟出例外時，不寫入，記 CRITICAL log，回 HTTP 500（`0|Persist Failed`；站內付為 `persist_failed`，可重送）；重送時訂單已由這一筆入帳就照重送處理，不再交核心。核心沒有這個方法、付款嘗試歷史證明不了這一次、那一次的管道不同，或成功通知綁不上目前付款嘗試而沒有歸檔時，完全照原本的處理。`EcpayLatePaidNotify::record_historical_paid()` 新增選用參數 `$merchant_id`、`$environment`、`$payload`，沒給 `$payload` 時不交核心入帳；新增 `EcpgSettlement::core_claimed_blocked_payment()`、`EcpgSettlement::core_noted_blocked_payment()`。
- 一般付款與站內付的晚到付款紀錄（`ecpay_late_paid`／`ecpay_ecpg_late_paid`），改成只要這一筆已在紀錄裡，就通知核心處理店家核對信（`ys_ec_payment_late_success_recorded`）：這一次新增、寫入當下已由同時進來的另一次寫好，或重送時發現已記過，都會通知。原本只有這一次新增成功才通知，紀錄已寫進去、但這一次沒有拿到寫入成功的結果時，之後的重送都不再通知，店家核對信不會補寄。信寄不寄、寄過的要不要再寄由核心判斷；這次更新以前寫好的紀錄，綠界再重送同一筆時也會通知核心。只有已結束訂單的記號（`ecpay_paid_after_close`／`ecpay_ecpg_paid_after_close`）時不通知。
- 一般綠界付款通知（含延遲通知帳本收下的）重送時，訂單已由這一筆付清而不再交核心的那一種，先看付款明細：核心把關單的訂單恢復成已付款之後、寄店家信之前程式中斷，恢復標記還有沒寄出的店家信時，交核心補寄（`YSPaymentSettlementPolicy::notify_paid_restored()`）。寄過的不會再寄，由核心判斷；外掛不改訂單，補寄失敗只記 warning，照樣回 `1|OK`，之後由 YS CART 排程續作時補寄。核心沒有這兩個方法時照舊只當重送。
- 站內付 2.0 同樣處理：ReturnURL、OrderResultURL 收到的付款成功證明訂單已由這一筆付清、結果為 `already_paid` 時，恢復標記還有沒寄出的店家信就交核心補寄（`YSPaymentSettlementPolicy::notify_paid_restored()`）。包括：晚到付款紀錄記的是同一筆（這一次查單後新寫，或重送時已記過）；已付款訂單的同一筆重送，核心以訂單狀態拒絕、或判定付款嘗試已變更（`stale`）之後，重讀訂單證明是同一筆。寄過的不會再寄，由核心判斷；訂單由另一筆付款付清（`duplicate`／`possible_duplicate` 記錄）時不交。外掛不改訂單，補寄失敗只記 warning，結果照樣是 `already_paid`，之後由 YS CART 排程續作時補寄。核心沒有這兩個方法時照舊。

### 設定頁

- 重做後台的 API 設定頁：金流、B2C 超商／宅配、C2C 店到店三組的「測試模式」開關改成「執行環境」，兩個選項「正式環境」「測試環境」，灰字只在選「測試環境」時出現：金流寫明交易送往綠界測試主機、不會真的扣款，物流兩組寫「目前為測試環境，不會建立實際託運單。」；選「正式環境」沒有灰字，原本在下方另外依存檔狀態印的那一行也拿掉。標題改成「金流執行環境」「B2C 超商／宅配 — 執行環境」「C2C 店到店 — 執行環境」，「共用此組的物流…」與「清除此組憑證」的說明也把「測試模式」改成「執行環境」。
- 搭配 YS CART 3.0.6 時兩個選項並排，換選項時灰字跟著出現或消失；YS CART 沒有公布單選並排能力（`field.radio_inline`）時，例如 3.0.6 以前，兩個選項上下排，灰字只在目前存的是測試環境時出現。
- 存檔改成看送來的值：只有 `1` 存成測試環境，`0`、沒有送、或其他值都存成正式環境。存值仍是 `1`／`0`；核心 2.x 用的舊設定頁照舊是勾選框，沒勾就是沒有送，照樣存成正式環境。
- 重做後台的設定頁，存檔結果改用 YS CART 的右下浮出通知與原位紅字，頁面頂部不再放帶框提示：存檔成功只跳「綠界設定已儲存。」；存檔失敗跳浮出通知，並在出錯的那一段設定開頭留一行紅字（交易模式、物流 API 設定、金流方式、物流方式、供應商狀態），不屬於某一段、那一段不在目前分頁或綠界沒有啟用時放在表單最上方；讀取時發現付款方式清單有問題只留紅字、不跳通知；「上一次儲存綠界設定沒有完成」的鎖定提示改成原位紅字。YS CART 沒有浮出通知與原位紅字時（例如 3.0.2），照原本在頁面頂部顯示帶框提示。

### 訂單頁

- 續扣訂單按「向綠界查詢結果」之後，結果改用 YS CART 的右下浮出通知，不再印帶框提示：綠界確認已付款並補記完成，或明確回報尚未付款時，只跳浮出通知，「重新開啟訂單頁核對最新狀態」按鈕照舊；其他結果（沒有查詢綠界、查不到付款結果、已付款但沒有補記完成等）跳紅色浮出通知，另留一行同樣文字的紅字：「綠界續扣結果確認」區塊還會顯示時放在區塊最上方，不再顯示時放在原本提示框的位置。這些結果原本是黃色警告框。YS CART 沒有浮出通知與原位紅字時（例如 3.0.2），照原本顯示帶框提示。

## 0.5.14 - 2026-12-16

- 搭配 YS CART 3.0.5：綠界物流單可以放掉舊單、直接重新建立。重建時本站不再使用舊單、改用新建的物流單；綠界那邊的舊單不會作廢，要到綠界後台處理。
- 送給綠界的物流編號照 YS CART 3.0.5 的訂單編號規則：第一次是訂單編號，重建時在後面加 `S1`、`S2`（綠界不收的符號會去掉）。以前已經送出去的舊編號，收物流通知、查詢、列印都照原本存的編號認得。
- 舊物流單的通知在重建之後才到時，只在訂單時間軸記一筆，不改訂單、新物流單與出貨狀態；同一則通知重送不會重複記。記錄沒有寫成時回 HTTP 503，讓綠界重送。
- 後台訂單頁重選超商時，開地圖可以帶訂單編號：先核對管理員權限、訂單存在、訂單的物流方式和要開的地圖相同，不符就不開地圖。選好的門市只能用在同一張訂單；開地圖時沒有帶訂單編號的，只在這張訂單目前沒有要放掉的舊物流單時才收。結帳與訂閱帶訂單編號照舊拒收。
- 列印表單綁定訂單目前使用的物流單：物流單已放掉或換成新單時，舊的列印資料不能再用。
- 最低搭配的核心改為 YS CART 3.0.5。裝在 2.67.11 到 3.0.5 之間的核心時，收款與物流照原本的方式運作、不會停用，只是不能放掉舊單重建；綠界設定頁會用紅字寫出要更新到哪一版。低於 2.67.11 時整個外掛不載入，與原本相同。
- 核心算不出結帳金額，或金額是 0 時，結帳頁照樣列出綠界付款方式，和藍新、街口一致；送出結帳時，核心照舊用訂單的實際金額檢查各付款方式的最低金額。
- 連線到綠界的逾時一律改為 30 秒：物流（建立、查詢、取消物流單，以及更新門市清單）、查單、信用卡關帳查詢、信用卡退刷，以及站內付 2.0 的取得 Token、查詢與刪除已存卡片、查單，原本是 20 秒；站內付 2.0 的付款、綁卡付款與已存卡片付款原本是 35 秒。重試與付款結果的判斷不變。
- 建立、查詢、取消、列印物流單時遇到綠界設定正在儲存，訊息改成寫明這次有沒有送出資料，以及下一步要做什麼。
- 付款頁、重新付款、結帳、退款、查單、選擇門市與綠界設定頁的錯誤訊息改寫：寫明這次有沒有送出付款、退款或查詢，以及下一步要做什麼；付款或退款可能已經送出時，請顧客不要重複付款、請店家不要再退一次；只有要由本店核對款項的，才請顧客聯絡本店。選擇門市與付款完成導回各有一句英文改成中文。付款、退款與選擇門市的判斷和流程不變。
- 退款、續約扣款、查單、建立與取消物流單、列印和選擇門市返回頁的英文句子，以及「結果未明」「未知錯誤」，改成中文說明：寫明這次有沒有送出、綠界回了什麼，以及下一步要做什麼。綠界有附訊息時照原文附上，並註明是綠界回覆的內容；建立物流單被綠界退回時，外掛照舊只傳綠界的原文，由 YS CART 組成畫面上的句子。付款要求已送到綠界、本站還沒有收到付款完成通知時，請顧客不要重複付款，到訂單頁重新整理查看付款狀態。判斷和流程不變。
- 其餘顧客與店家看得到的錯誤訊息，原本寫「無法判定」「無法解讀」「缺少交易識別」或用內部用語的，也改成寫明讀到什麼、這次有沒有送出，以及下一步要做什麼。範圍是站內付付款頁、結帳、退款、續約扣款與補記、建立物流單、選擇門市、綠界設定頁，以及 YS CART 版本或功能不足時的提示。站內付被綠界拒絕時，付款頁照原文附上綠界的訊息，並註明是綠界回覆的內容。可能重複付款的訂單備註，改寫成訂單上沒有記下是由哪一筆付款付清。判斷和流程不變。
- YS CART 的資料表還沒有完成升級時，提示改成請店家到 YS CART 後台查看升級提示，不再叫人停用 YS CART 再啟用；訂單沒有選取貨門市時，提示寫出訂單頁的按鈕名稱「重選超商」。
- 綠界信用卡退款凍結時，記錄檔與命令列的說明附上完整的核對指令（訂單 ID、請求編號，以及綠界後台已經完成或沒有完成時各要怎麼執行）。凍結的判斷不變。YS CART 3.0.2 起訂單頁也看得到（3.0.1 只在當次退款的回應裡）：先寫發生什麼、請店家先到綠界後台查這筆有沒有退成功，後面附上給主機管理者執行的指令；YS CART 最多留 300 字，放不下時只寫前半段，完整指令在記錄檔。指令的每個參數都用單引號包住；請求編號要符合 YS CART 的請求編號格式（英數字開頭，只含英數字與 . _ : -，最多 191 字）才放進指令，不符合時改寫「請求編號格式不對，請主機管理者到綠界後台核對後再處理」；`wp ys-ecpay refund-attempts resolve` 印出的指令、核定同步沒有寫成時附的指令也照這個做法。先前的退款紀錄標為完成但內容不完整的那一種，只附記成已退款的指令，因為記成 aborted 會和外掛的紀錄衝突；綠界後台沒有完成時，改請主機管理者用 `wp ys-ecpay refund-attempts list` 查看紀錄。
- 執行 `wp ys-cart refund-finalization resolve` 之後，綠界外掛沒有那筆退款的送出紀錄時，改為回報沒有凍結要解除；原本什麼都不回報，指令已經完成，畫面卻顯示「尚未解除凍結」並以失敗結束。記成已退款時，回報改寫「綠界外掛沒有送出過這筆退款，請到綠界後台確認這筆錢實際有沒有退」，並在命令列另外印出這句警告。同一張訂單還有另一筆退款沒有記下結果時，照舊以失敗結束，並寫明是哪一筆、要執行哪一個指令。
- 綠界退回付款後自動建立的物流單而沒有附上原因時，外掛不再把本站的說明當成物流商的回覆傳給 YS CART。退款紀錄的 `RtnMsg` 只放綠界回覆的原文，本站的說明改放註記。
- 站內付 2.0（ECPG）的 ReturnURL（`/ecpay/ecpg/return`）與 OrderResultURL（`/ecpay/ecpg/result`）在改訂單狀態前，先以 `EcpgClient::query_trade()` 向綠界查單。查單成功、送查單的商店代號與環境等於解回呼的那一份、MerchantID 與 MerchantTradeNo 相符、`TradeAmt` 等於建單時送出的 `ecpay_charged_amount`，而且 `TradeStatus` 為 `1`、有 TradeNo 並與回呼的 TradeNo 相同，才標已付款。回呼回報失敗時，只有查單 `TradeStatus` 為 `10200095`（交易未成立）才標失敗；查單 `TradeStatus` 為 `0`（未付款／處理中）或其他值時不標失敗，結果為 `unverified`；查單為已付款時改以查單結果走已付款流程，不標失敗。
- 查單逾時、HTTP 錯誤、綠界回報查無交易、交易狀態無法判定、成功回呼但查單仍未付款，或查單功能不存在時，不改訂單狀態，結果為新的 `unverified`：ReturnURL 回 HTTP 500（`0|Verification Pending`）讓綠界重送，OrderResultURL 顯示「付款結果確認中」。查單的商店代號、訂單編號、金額或 TradeNo 不符時不改狀態並記警告；回呼回報失敗時 ReturnURL 照舊回 `1|OK`，回呼回報已付款時見下面以「站內付 2.0 回報已付款的結果」開頭的那一條。查單相關 log 只記訂單 ID、來源、查單結果代碼（`outcome`）與原因代碼。`/ecpay/ecpg/confirm`、`/ecpay/ecpg/charge-saved` 的結果不查單，行為不變。
- 站內付 2.0 的 ReturnURL 與 OrderResultURL 遇到訂單已有定論時不再查單。已付款或履約中的訂單收到成功回呼，訂單上已存的 TradeNo 與回呼相同、有這次付款嘗試的已付款收據，而且沒有還沒完成的存卡時，不查單，照樣交核心 `mark_paid`（沒有收據時先查單，見下面以「站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報已付款的結果，查單確認綠界已收款」開頭的那一條）：核心回成功（同一筆的冪等續作）時結果為 `paid`，核心以訂單狀態拒絕時，只有下面以「上一條的例外」開頭那一條的同一筆證明成立才為 `already_paid`；存卡還沒完成時照舊查單、存卡。失敗回呼遇到不在 `pending`／`offline_payment` 的訂單時不查單、不改狀態，ReturnURL 都回 `1|OK`：派送已收尾成成功的訂單（一般的已付款訂單），失敗方向的回呼綁不上付款嘗試，回 `rejected`，並記一筆 error log（訊息是「ECPG 授權金額與建單金額不符，拒絕標記已付」）；回呼綁得上時（沒有派送紀錄的舊訂單，或派送還沒收尾），已付款或履約中的訂單回 `already_paid`，其他狀態回 `rejected`。
- 已結束、未付款的站內付訂單收到成功回呼時，仍先查單。狀態清單是外掛內建的 `cancelled`、`failed`、`timeout`、`abnormal`、`trash`、`refunded`，核心有 `YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES` 時再把它併進來（不取代內建清單）；`pending`、`offline_payment` 與已付款、履約中的狀態不算，即使核心清單列了也一樣。查單確認已付款時呼叫核心 `mark_paid`；核心因訂單狀態拒絕轉移時（訂單狀態不變、不存卡），在 payment_detail 的 `ecpay_ecpg_paid_after_close` 記下這筆交易（TradeNo、金額、來源、時間），記一筆 CRITICAL log，結果為新的 `paid_after_close`：ReturnURL 回 `1|OK`，OrderResultURL 顯示「付款結果確認中」。只有確定是重複付款時 CRITICAL log 才註明是重複付款，判斷見下面以「站內付 2.0 與一般綠界付款通知在已結束」開頭的那一條。同一筆交易再收到成功回呼時不再查單。記錄寫不進去時回 `persist_failed`（ReturnURL 回 HTTP 500）；查單結果不明或尚未付款時回 `unverified`。這兩條 log 只記訂單 ID、來源與訂單狀態。
- 已結束、未付款的站內付訂單收到成功回呼，成功方向的回呼綁得上這張單的付款嘗試（派送已收尾成成功，或沒有派送紀錄的舊訂單），而且訂單上已存的 TradeNo 與回呼相同時，視為原本那筆付款的重送：不查單、不呼叫核心 `mark_paid`、不記 CRITICAL log，結果為 `already_paid`（ReturnURL 回 `1|OK`，OrderResultURL 導到感謝頁）。原本這種情況會記 CRITICAL log 並回 HTTP 500。派送已收尾成失敗的訂單（核心續約扣款被綠界拒絕時也會在訂單上寫入 TradeNo）即使 TradeNo 相同也不算重送，照上一條處理：先查單，查單確認已付款時記 `ecpay_ecpg_paid_after_close` 與 CRITICAL log，log 不註明重複付款。
- 站內付 2.0 回報已付款的結果（`RtnCode` 為 1，`TradeStatus` 沒帶或為 `1`）沒有記到這張訂單時，結果改為新的 `unapplied`（`retryable` 為 `true`），不再是 `rejected` 或 `already_paid`。適用的情況：結果屬於已歸檔的付款嘗試；綁不上目前付款嘗試（例如金額與建單金額不符；派送已收尾成失敗、訂單已付款或履約中；例外見下面以「站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報已付款的結果，訂單在」開頭的那一條）；沒帶 TradeNo；與查單結果不符；核心以付款嘗試已變更（`stale`）拒絕；核心以訂單狀態拒絕或回傳的不是陣列，而訂單在已付款或履約中的狀態。其中結果屬於已歸檔的付款嘗試、訂單在已付款或履約中而綁不上目前付款嘗試，以及這一次已查單、核心以訂單狀態拒絕而訂單在已付款或履約中的狀態，在 ReturnURL 與 OrderResultURL 查單確認綠界已收款時另有處理，見下面以「站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報已付款的結果，查單確認綠界已收款」開頭的那一條。這些情況不改訂單狀態、不存卡，記一筆 CRITICAL log，context 為訂單 ID、來源、原因代碼（`archived_attempt`、`attempt_unbound`、`trade_no_missing`、`provider_query_mismatch`、`attempt_stale`、`paid_state_without_same_payment_receipt`）、MerchantTradeNo 與 TradeNo。ReturnURL 回 HTTP 500（`0|Payment Not Applied`）讓綠界重送，原本回 `1|OK`；OrderResultURL 顯示「付款結果確認中」；`/ecpay/ecpg/confirm`、`/ecpay/ecpg/charge-saved` 回 HTTP 202（`pending`）。原本核心以訂單狀態拒絕、訂單在已付款或履約中的狀態時回 `already_paid`，OrderResultURL 導到感謝頁，confirm／charge-saved 回已付款；其他情況原本回 `rejected`。
- 上一條的例外只適用兩種情況：核心以付款嘗試已變更（`stale`）拒絕，以及核心以訂單狀態拒絕或回傳的不是陣列、而訂單在已付款或履約中的狀態；其他情況（結果屬於已歸檔的付款嘗試、綁不上目前付款嘗試、沒帶 TradeNo、與查單結果不符）都不做下面的同一筆證明。這兩種情況下，重讀訂單後，訂單在已付款或履約中的狀態、訂單上記的 TradeNo 就是這一筆（訂單的 `gateway_trade_no` 欄位有值時看欄位；沒有值時看 payment_detail 的 `gateway_trade_no` 與 `trade_no`，有值的都要相同），而且有這次付款嘗試的已付款收據時，結果為 `already_paid`，ReturnURL 回 `1|OK`。這時這份結果帶 `BindCardID`、訂單有會員、而收據上的存卡還沒完成時，不從這份結果存卡，存卡結果為失敗，ReturnURL 回 HTTP 500（`0|Persist Failed`）並記 warning。
- 站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報已付款的結果，訂單在 `pending`／`offline_payment`、但派送已收尾成失敗（例如核心到期處理先把派送結算成失敗，成功方向綁不上）時，改用失敗方向確認這份結果屬於目前付款嘗試（MerchantTradeNo、金額、商店代號、環境、派送都相符），先查單，查單確認已付款時呼叫核心 `mark_paid`（guard 用同一份綁定），核心標成已付款時結果為 `paid`，存卡照常，ReturnURL 回 `1|OK`。查單結果不明或尚未付款時為 `unverified`，與查單結果不符時為 `unapplied`，都不改訂單。`/ecpay/ecpg/confirm`、`/ecpay/ecpg/charge-saved` 不查單，這種情況照舊為 `unapplied`。
- 站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報失敗的結果，訂單在 `pending`／`offline_payment`、查單確認已付款，但成功方向綁不上目前付款嘗試（例如派送已收尾成失敗）時，改用這份失敗結果本身通過的綁定（同一個 MerchantTradeNo、金額、商店代號、環境、付款嘗試），呼叫核心 `mark_paid`（guard 用同一份綁定），核心標成已付款時結果為 `paid`，ReturnURL 回 `1|OK`；原本為 `unapplied`（原因代碼 `provider_paid_attempt_unbound`，ReturnURL 回 HTTP 500），這個原因代碼不再出現。查單結果不明或尚未付款時照舊為 `unverified`，與查單結果不符時照舊為 `rejected`，都不改訂單；付款嘗試在核心寫入前已變更時為 `unapplied`。
- 站內付 2.0 的 ReturnURL 與 OrderResultURL 收到回報已付款的結果，查單確認綠界已收款、但沒有辦法套用到這張訂單時，改為留記錄與訂單備註，寫入成功才回 `1|OK`；原本為 `unapplied`（ReturnURL 回 HTTP 500）。適用三種情況：結果屬於已歸檔的付款嘗試（任何訂單狀態；查單核對的金額是回呼帶的金額，回呼已先與那次付款嘗試的建單金額比對過）；成功方向綁不上目前付款嘗試（例如派送已收尾成失敗），而訂單在已付款或履約中的狀態；這一次已查單（包括回呼回報失敗、查單已付款而改走已付款流程），核心以訂單狀態拒絕、同一筆證明不成立，重讀訂單仍在已付款或履約中的狀態。先向綠界查單，核對項目與第一條相同；查單結果不明、尚未付款或交易未成立時為 `unverified`（ReturnURL 回 HTTP 500，`0|Verification Pending`），與查單結果不符時為 `unapplied`，都不寫入。查單確認已付款後：訂單已結束、未付款（狀態清單同上）時，先呼叫核心 `YSPaymentSettlementPolicy::notify_paid_after_close()`（核心有這個方法時），再照上面記 `ecpay_ecpg_paid_after_close` 與 CRITICAL log，結果為 `paid_after_close`（是否註明重複付款見下面以「站內付 2.0 與一般綠界付款通知在已結束」開頭的那一條）；其他狀態時，在 payment_detail 的 `ecpay_ecpg_late_paid` 記下這筆交易（TradeNo、金額、來源、歸屬 `attempt`、`kind`、原送出編號 `mer_trade_no` 與偵測時間 `detected_at`），並在同一次寫入加一則 warning 訂單備註，寫明綠界訂單編號、交易編號與金額（核心有 `YSPaymentSettlementPolicy::with_note()` 時用它，沒有時照 payment_detail 的 `notes` 格式寫）。`attempt` 為 `archived_attempt`、`attempt_unbound` 或 `current_attempt`（第三種情況）。`kind` 與備註：訂單在已付款或履約中，訂單的 `gateway_trade_no` 欄位是另一筆，或欄位沒有值、payment_detail 的 `gateway_trade_no`／`trade_no` 有值而且都是另一筆時為 `duplicate`，備註寫「重複付款，請到綠界後台人工退款；系統不會自動退款。」；欄位沒有值，payment_detail 的兩個值都沒有或其中一個就是這一筆時為 `possible_duplicate`，備註寫可能是重複付款，請到綠界後台核對，確認是重複付款請到綠界後台人工退款；訂單在已付款或履約中、訂單的 `gateway_trade_no` 欄位就是這一筆時（包括沒有這次付款嘗試的收據；原本這種情況照舊為 `unapplied`），在寫入的同一次 CAS 裡看 payment_detail：`gateway_trade_no`／`trade_no` 有值的都是這一筆、至少一個有值，而且 `paid_amount` 等於查單金額時為 `same_payment`，只記下這筆交易，不加訂單備註、不記 CRITICAL log，結果為 `already_paid`（ReturnURL 回 `1|OK`），不存卡，這份結果帶 `BindCardID`、訂單有會員時記 warning；不成立時為 `possible_duplicate`，備註與 CRITICAL log 同上；結果屬於已歸檔的付款嘗試、訂單在 `pending`／`offline_payment` 時為 `open_order`，備註寫訂單在等待另一次付款，顧客若又完成另一次付款就是重複付款，請到綠界後台人工退款其中一筆；結果屬於已歸檔的付款嘗試、訂單在上面以外的狀態時為 `unattributed`。以進來時讀到的訂單狀態做 CAS（第三種情況用重讀到的狀態），寫入成功時結果為新的 `recorded`（`same_payment` 見上），ReturnURL 回 `1|OK`，OrderResultURL 顯示「付款結果確認中」，並記 CRITICAL log（`duplicate` 註明是重複付款，`possible_duplicate` 註明可能是重複付款、判斷不出訂單由哪一筆付清），context 為訂單 ID、來源、訂單狀態、`attempt`、`kind`、MerchantTradeNo 與 TradeNo。寫不進去時（包括 `ecpay_ecpg_late_paid` 已有、但不是清單的值）為 `persist_failed`，ReturnURL 回 HTTP 500（`0|Persist Failed`），記 CRITICAL log。訂單狀態不變、不存卡、不退款。同一筆交易已記過 `ecpay_ecpg_late_paid` 或 `ecpay_ecpg_paid_after_close` 時，成功回呼不查單、不再寫入，結果與第一次相同。仍為 `unapplied`（ReturnURL 回 HTTP 500）的有：沒帶 TradeNo；與查單結果不符；成功方向與失敗方向都綁不上，而訂單在 `pending`／`offline_payment` 或已結束；核心回 `stale`。`/ecpay/ecpg/confirm`、`/ecpay/ecpg/charge-saved` 不查單，這些情況照舊為 `unapplied`。
- 站內付 2.0 的 ReturnURL 收到回報已付款的通知，只有結果為 `paid`、`already_paid`、`paid_after_close`、`recorded` 時回 `1|OK`；結果為 `rejected`（例如 MerchantID 與本站設定不符）時也改回 HTTP 500（`0|Payment Not Applied`），並記 warning。其他通知在結果為 `paid`、`already_paid`、`paid_after_close`、`recorded`、`failed`、`pending`、`rejected` 時回 `1|OK`，結果為 `unapplied` 或這些以外的狀態時回 HTTP 500（`0|Payment Not Applied`）。結果為 `persist_failed`、存卡失敗或 `unverified` 時照舊回 HTTP 500（`0|Persist Failed`、`0|Verification Pending`）。新增 `EcpgSettlement::STATUS_UNAPPLIED`、`EcpgSettlement::STATUS_RECORDED` 與 `EcpgSettlement::reports_paid()`。
- 綠界付款通知（`/ecpay/notify`）、取號通知（`/ecpay/payment-info`）、付款完成導回（`/ecpay/return`）、站內付 2.0 的 ReturnURL（`/ecpay/ecpg/return`）與 OrderResultURL（`/ecpay/ecpg/result`），以及綠界的兩個付款對帳器，改成只要付款憑證（商店代號、HashKey、HashIV）都已設定就註冊，不再看綠界的啟用開關、付款能力或付款方式開關；站內付的兩條回呼另外照舊要求核心具備站內付需要的能力。原本至少要有一個付款方式開著才註冊（站內付回呼要站內付方式開著），付款方式全部關掉後，綠界的通知會打到 404；付款憑證沒設時，這些路由與對帳器一律不註冊（原本方式開著時通知路由會註冊）。付款方式關掉時，閘道與站內付付款頁、取 Token、確認付款、以已存卡片付款四條路由照舊不註冊。簽章驗證、查單、權限檢查與訂單狀態判斷不變。`EcpgPaymentController::register_routes()` 拆成 `register_checkout_routes()`（四條付款路由）與 `register_callback_routes()`（兩條回呼）；`Plugin::REGISTERED_GATEWAY_IDS` 與 `has_enabled_payment_methods()` 移除。
- 一般綠界付款通知（`/ecpay/notify`）與取號通知（`/ecpay/payment-info`）對到目前付款嘗試是站內付的訂單時，不寫入任何資料、回 `1|OK` 並記 warning，不再替站內付訂單改狀態。
- 一般綠界付款通知（`/ecpay/notify`）回報付款成功（`RtnCode` 為 1、不是模擬付款），但屬於已歸檔的付款嘗試而延遲通知帳本沒有收下（沒有 ATM／超商繳費憑據的前手，例如信用卡），或成功方向綁不上目前付款嘗試時，改交新的 `EcpayLatePaidNotify::settle()`；原本回 `1|OK`、不寫入，只記 warning（「已 ACK 且零寫入」）。先向綠界查單（`EcpayPaymentClient::query_trade()`），`TradeStatus` 為 `1`、`TradeAmt` 與 TradeNo 都和通知相同才往下；查單結果不明或尚未付款時不改訂單，回 HTTP 500（`0|Verification Pending`）。綁不上、但失敗方向綁得上目前付款嘗試（例如核心到期處理已把派送結算成失敗）時：訂單在 `pending`／`offline_payment` 時呼叫核心 `mark_paid`（來源 `webhook_ecpay_notify_late`，guard 用失敗方向的綁定，付款明細、gwsr 與分期等欄位、`gateway_trade_no` 欄位與一般成功通知相同），核心標成已付款時回 `1|OK`；訂單已結束、未付款（狀態清單與站內付相同）時，核心以訂單狀態拒絕後，在 payment_detail 的 `ecpay_paid_after_close` 記下這筆交易（TradeNo、金額、來源、歸屬），以核心回報的訂單狀態做 CAS，寫入成功才回 `1|OK`，並記 CRITICAL log（是否註明重複付款見下面以「站內付 2.0 與一般綠界付款通知在已結束」開頭的那一條）。屬於已歸檔付款嘗試、或失敗方向也綁不上，而訂單已結束時，查單確認後先呼叫核心 `YSPaymentSettlementPolicy::notify_paid_after_close()`（核心有這個方法時），再照上面記 `ecpay_paid_after_close` 與 CRITICAL log。查單確認已付款、但沒有辦法套用到訂單時，在 payment_detail 的 `ecpay_late_paid` 記下這筆交易（TradeNo、金額、來源、歸屬、`kind`、原送出編號 `mer_trade_no` 與偵測時間 `detected_at`），並在同一次寫入加一則 warning 訂單備註，寫明綠界訂單編號、交易編號、金額與不會自動退款（核心有 `YSPaymentSettlementPolicy::with_note()` 時用它，沒有時照 payment_detail 的 `notes` 格式寫）；以進來時讀到的訂單狀態做 CAS（核心拒絕後記錄時用核心回報的狀態，另一筆搶先付清時用重讀到的狀態），寫入成功才回 `1|OK`，並記 CRITICAL log；訂單狀態不變、不退款。適用：已歸檔但訂單還在待付款（`kind` 為 `open_order`）；訂單在已付款或履約中，包括核心標已付款前被另一筆搶先（記錄時用重讀到的訂單狀態）：訂單的 `gateway_trade_no` 欄位是另一筆，或欄位沒有值、payment_detail 的 `gateway_trade_no`／`trade_no` 有值而且都是另一筆時為 `duplicate`，備註寫「重複付款，請到綠界後台人工退款；系統不會自動退款。」，CRITICAL log 註明是重複付款；欄位沒有值，payment_detail 的兩個值都沒有或其中一個就是這一筆時為 `possible_duplicate`，備註寫判斷不出訂單由哪一筆付清、可能是重複付款，請到綠界後台核對，CRITICAL log 註明可能是重複付款；失敗方向也綁不上而訂單沒有結束、訂單狀態不是待付款也不是已結束、核心以其他原因拒絕（`unattributed`）。同一筆交易已記過 `ecpay_paid_after_close` 或 `ecpay_late_paid`，或訂單已付款而訂單上的 TradeNo 就是這一筆時，不查單，回 `1|OK`。回 HTTP 500 讓綠界重送的只剩：查單結果不明或尚未付款（`0|Verification Pending`）；沒帶 TradeNo、查單結果與通知不符、核心回 `stale` 或可重試的錯誤、記號或記錄寫不進去（`0|Persist Failed`，記 CRITICAL log）。CRITICAL log 的 context 只有訂單 ID、訂單狀態、歸屬（`archived_attempt`／`attempt_unbound`）、原因代碼（`order_open_with_another_attempt`、`order_paid_by_another_attempt`、`order_paid_by_another_payment`、`order_paid_payer_unknown`、`attempt_unbound`、`trade_no_missing`、`provider_query_mismatch`、`order_state_unsupported`、`attempt_stale`、`core_refused`）、MerchantTradeNo 與 TradeNo。回報失敗的通知與模擬付款不走這條；目前付款嘗試是站內付的訂單見上一條；延遲通知帳本收下的成功通知，以及成功方向綁得上目前付款嘗試、核心以訂單已結束拒絕的成功通知，見下面以「一般綠界付款通知回報付款成功、」開頭的兩條。
- 一般付款與站內付的晚到付款紀錄新增成功後，外掛通知核心處理店家核對信。同一筆通知重送時不會再次觸發。外掛也向核心宣告會保留晚到付款紀錄，YS CART 3.0.5 依這項宣告與訂單狀態判斷是否自動重新開放重付。
- 一般綠界付款成功回呼把綠界回傳的實收額 `TradeAmt` 以 `paid_amount` 交給 YS CART，供核心核對訂單金額。
- 站內付 2.0 與一般綠界付款通知在已結束、未付款的訂單留 `ecpay_ecpg_paid_after_close`／`ecpay_paid_after_close` 記號時，在同一次寫入另加一則 warning 訂單備註（核心有 `YSPaymentSettlementPolicy::with_note()` 時用它，沒有時照 payment_detail 的 `notes` 格式寫）；核心自己的通知與備註照舊。核心已為這一筆寫過備註（payment_detail 的 `_ys_payment_settlement` 裡有這筆交易的收款事實或通知認領）時，只加一則補充說明，寫明是同一筆付款，並補綠界訂單編號與金額；否則加完整的一則，寫明綠界訂單編號、交易編號、金額，以及系統沒有把訂單改回已付款、也不會自動退款。備註只寫這一次實際做過的驗證：有向綠界查單時寫「已向綠界查單確認」；沒有查單時（見下面以「一般綠界付款通知回報付款成功、」開頭的兩條）寫綠界付款通知已驗證檢查碼，以及與這張訂單目前的付款嘗試相符，或與延遲通知帳本收下的前一次付款嘗試記錄相符，不寫查單。只有確定是重複付款時，備註與 CRITICAL log 才寫重複付款，備註另寫付清訂單的那一筆交易編號與「請到綠界後台人工退款」。確定是重複付款要訂單狀態為 `refunded`，而且訂單的 `gateway_trade_no` 欄位有值、是另一筆；一般綠界通知以這個欄位為準（備註寫欄位上的那一筆）；站內付另外要 payment_detail 是綠界回報付款成功的形狀（`trade_status` 為 `1`，或沒有 `trade_status` 而 `response_code` 為 `1`；`response_code` 有值時必須是 `1`；`payment_type` 不是 `manual`；沒有人工收款登記的 `ys_manual_collection`），而且 payment_detail 的 `gateway_trade_no`／`trade_no` 有值的只有一個、不是這一筆（備註寫這一個）。其他情況（包括已取消、已關閉等不能證明之前付過款的狀態）備註寫「請到綠界後台核對並人工處理」，CRITICAL log 不寫重複付款。核心把這一筆當成訂單原付款的重送、刻意不寄通知時，外掛的完整備註改寫這是訂單原付款的再次通知、不是另一筆新的款項（核心已寫過備註時照上面只加補充說明），log 改記 info（無需處理），不記 CRITICAL log，也不接下面的店家通知信沒寄出說明；站內付的 OrderResultURL 這時顯示「付款已完成」並連到訂單頁。外掛照核心的條件判斷這種情況，全部成立才算：核心有 `YSOrderRefundEligibility::original_payment_recorded()`；重讀的訂單狀態是 `cancelled`、`failed`、`timeout`、`trash` 或 `refunded`；訂單的 `gateway_trade_no` 欄位就是這一筆；核心的 `_ys_payment_settlement` 讀得懂；站內付另要 payment_detail 是上面說的綠界回報付款成功的形狀；`original_payment_recorded()` 回 `true`。記號已有這筆交易時不再加備註；記號欄位不是清單時不寫入、不加備註。
- 一般綠界付款通知回報付款成功、成功方向綁得上目前付款嘗試，而核心 `mark_paid` 以訂單已結束、未付款拒絕（不可重試、不是 `stale`，核心回報的訂單狀態在已結束、未付款的清單裡）時，改走以「站內付 2.0 與一般綠界付款通知在已結束」開頭那一條的已結束記號流程；原本回 `1|OK`，不寫記號、不加備註、不記 CRITICAL log。同一筆交易已記過 `ecpay_paid_after_close` 或 `ecpay_late_paid` 時不再寫入，回 `1|OK`。否則先呼叫核心 `YSPaymentSettlementPolicy::notify_paid_after_close()`（核心有這個方法時），再以核心回報的訂單狀態做 CAS，在 payment_detail 的 `ecpay_paid_after_close` 記下這筆交易（TradeNo、金額、來源、歸屬 `current_attempt`），在同一次寫入加訂單備註，並記 CRITICAL log（核心刻意不通知的原付款重送改記 info，見上一條）。這條路不向綠界查單：通知已驗證檢查碼，金額、綠界訂單編號、商店代號、環境與付款嘗試都已綁定這張訂單目前的付款嘗試；備註與 log 寫這個驗證，不寫查單確認。記號寫入成功就回 `1|OK`；寫不進去、讀不到 payment_detail，或通知沒有 TradeNo、金額（原因代碼 `refused_closed_input`）時回 HTTP 500（`0|Persist Failed`）讓綠界重送。核心以可重試的原因拒絕時不走這條，照舊記 CRITICAL log「狀態推進失敗」並回 HTTP 500。
- 一般綠界付款通知回報付款成功、屬於已歸檔的付款嘗試，而延遲通知帳本已收下（帳本把那次付款嘗試記成已收款、待人工處理，例如 ATM／超商這類有繳費憑據的前手）時，帳本寫好之後，再從已寫好的帳本證明這一筆：帳本那一筆的核對項目（商店代號、環境、金額等）與這份通知相符，而且記的交易編號與通知證據摘要都和這一筆相同，或帳本為同一個前手記下「已收款之後又一筆成功」的異常，而且異常記的金額、交易編號、商店代號、環境與證據摘要都相符。原本只記 warning 就回 `1|OK`，沒有訂單備註、沒有 CRITICAL log。證明成立時照訂單狀態處理：同一筆交易已記過 `ecpay_paid_after_close` 或 `ecpay_late_paid` 時不再寫入；訂單已結束、未付款時，先呼叫核心 `notify_paid_after_close()`（核心有這個方法時），再照以「站內付 2.0 與一般綠界付款通知在已結束」開頭那一條的已結束記號流程記 `ecpay_paid_after_close`（歸屬 `archived_attempt`）、訂單備註與 CRITICAL log；訂單在已付款或履約中、訂單的 `gateway_trade_no` 欄位就是這一筆時不寫入；訂單在已付款或履約中而不是這一筆時，照以「一般綠界付款通知（`/ecpay/notify`）回報付款成功」開頭那一條的規則記 `ecpay_late_paid`（`duplicate` 或 `possible_duplicate`）、訂單備註與 CRITICAL log；訂單在 `pending`／`offline_payment` 時記 `open_order`；其他狀態記 `unattributed`（歸屬都是 `archived_attempt`）。重複付款的判斷照本外掛的規則，不看帳本的異常旗標。這條路不向綠界查單：備註與 log 寫「綠界付款通知已驗證檢查碼，與延遲通知帳本收下的前一次付款嘗試記錄相符」，不寫查單確認。寫入成功或不需寫入時回 `1|OK`；寫不進去、讀不到 payment_detail、通知沒有 TradeNo 或金額（原因代碼 `historical_input`），或帳本正常收下卻證明不了這一筆時，回 HTTP 500（`0|Persist Failed`）。帳本記下的是異常而證明不了這一筆時，照舊記 warning 並回 `1|OK`。
- 已結束、未付款的訂單收到綠界回報的付款（站內付 2.0 與一般綠界付款通知，包括上面兩條），這一次由外掛寫下記號，而核心沒有為這一筆認領店家通知信（payment_detail 的 `_ys_payment_settlement` 裡沒有這筆交易的通知認領）時，在同一次寫入的那一則外掛訂單備註（完整的一則或補充說明）最後面接一句說明：找不到「訂單結束後收到款項」信件範本時寫「店家通知信沒有寄出：找不到「訂單結束後收到款項」信件範本，請到信件設定補上。」，其他情況（例如核心沒有寄出這封通知、查範本時發生錯誤）寫「店家通知信沒有寄出，請確認 YS CART 版本與信件設定。」。寫入成功後記一筆 error log（不是 CRITICAL），訊息為「已結束訂單收到綠界回報的付款，付款紀錄已寫好，但店家通知信沒有寄出；已寫在訂單紀錄」，context 為訂單 ID、訂單狀態、來源、原因（`template_missing` 或 `not_notified`）、MerchantTradeNo 與 TradeNo。核心把這一筆當成訂單原付款的重送、刻意不通知時，不加這句、不記這筆 log。後台不另外顯示提示，也不寫 option。記號寫好就回 `1|OK`。新增 `EcpgSettlement::mail_not_sent_reason()` 與 `EcpgSettlement::mail_not_sent_note()`。
- 站內付 2.0 的已結束訂單收到成功結果，`ecpay_ecpg_paid_after_close` 記號裡已有同一筆交易（TradeNo 相同）、但記的金額和這一次不同時，仍當作已記過、照原本的結果回（ReturnURL 回 `1|OK`），記號不改寫，另記一筆 CRITICAL log「ECPG 已結束訂單收到的付款與記號是同一筆交易，但金額與記號不符；記號不改寫，請到綠界後台核對這一筆的實收金額」，context 為訂單 ID、來源、TradeNo 與這一次的金額。這一次的金額不明（回呼沒帶金額或為 0，或呼叫端沒有建單金額）時不比。
- `EcpgSettlement::closed_unpaid_states()` 改為 public。`EcpayPaymentController` 把付款成功通知的證據欄位（gwsr、分期與紅利欄位、付款方式）與分期落空偵測抽成 `paid_callback_evidence()`，一般成功通知的行為不變。
- 站內付 2.0 各路由的權限檢查在核心 `YSInboundPermission` 類別不存在時，改回 `WP_Error`（HTTP 503），原本直接放行。
- 綠界付款回呼（`/ecpay/notify`、`/ecpay/payment-info`、`/ecpay/return`）、物流通知（`/ecpay/logistics-notify`）與門市選擇回呼（`/ecpay/store-callback`）的權限檢查，在核心 `YSInboundPermission` 類別不存在時同樣改回 `WP_Error`（HTTP 503），原本直接放行。核心類別存在時照舊交給核心判斷。
- 修正搭配支援多個銀行轉帳方式的 YS CART 3.0.2 時，訂單仍有舊綠界繳費碼，改用新增的銀行轉帳方式重新付款會被誤擋的問題。既有的避免重複繳款提示及付款守門照常。
- 修正 ATM 與超商代碼付款的訂單備註「取號成功 — 方式」「付款成功 — 方式」顯示「未知」的問題。一般綠界付款通知、取號通知與一般綠界付款對帳器交給核心的 `payment_type`，綠界 `PaymentType` 是 `ATM` 或以 `ATM_` 開頭時改為 `atm`，是 `CVS` 或以 `CVS_` 開頭時改為 `cvs_code`（核心的付款方式代碼，備註顯示「ATM 虛擬帳號」「超商代碼」）；取號通知另在同一次寫入把綠界原值存進 payment_detail 的 `ecpay_payment_type`（付款成功通知原本就有存）。其他付款方式（信用卡、條碼、WebATM、TWQR 等）照舊交綠界原值，備註仍顯示「未知」。
- 修正站內付 2.0（ECPG）信用卡付款需要 3D 驗證時，3D 驗證網址沒有交給瀏覽器、訂單停在待付款的問題（`/ecpay/ecpg/confirm` 與 `/ecpay/ecpg/charge-saved`）。綠界 CreatePayment 要求 3D 驗證時，回應的 `OrderInfo` 只有 `MerchantTradeNo`，沒有 `TradeAmt`，也沒有 `CardInfo`；原本把沒帶的金額當成 0，交付 3D 網址前的檢查因此一律不通過，記 warning「ECPG 3D 回應未通過目前付款嘗試的原子交付檢查」，回 HTTP 202 並把顧客導到感謝頁。現在兩個金額欄位都不存在時，改用這次付款嘗試建單時記錄的 `ecpay_charged_amount` 比對；回應有帶金額時照舊必須等於這個金額，帶了但不是正整數時照舊不通過（金額是 0 的例外見下面讀金額的那一條）。商店代號、環境、MerchantTradeNo、付款嘗試、瀏覽器授權與一次性交付的檢查不變；付款結果照舊由 ReturnURL／OrderResultURL 回呼查單後決定。`EcpayPaymentAttempt::claim_browser_result_handoff()` 最後一個參數改為 `?int`，`null` 表示綠界沒回報金額。
- 站內付 2.0 的 `/ecpay/ecpg/confirm` 與 `/ecpay/ecpg/charge-saved`：綠界回應解得開、而且 `ThreeDInfo.ThreeDURL` 不是空字串（去掉前後空白後）時，不論 `RtnCode` 是 1、0、10300066 或其他值，都先走 3D 交付，不再先判失敗或結果不明。原本 `RtnCode` 不是 1 時，先依失敗或結果不明處理，3D 網址不交給瀏覽器。沒有 `ThreeDURL`、或只有空白時照舊：`RtnCode` 不是 1 判失敗（10300066 為結果不明）。
- 交給瀏覽器的 3D 網址先驗證：必須是 `https`，主機必須以 `.ecpay.com.tw` 結尾，而且前面至少有一段合法的網域標籤（`ecpay.com.tw` 本身、`ecpay.com.tw.evil.example`、`xecpay.com.tw`、結尾帶點的主機都不算），不能有帳密段、連接埠只能省略或 443、不能含空白、控制字元或反斜線。主機名不分 stage 與正式；環境照舊由交付檢查比對回應所用憑證的商店代號與環境。不合格時不交付、不改訂單狀態，回 HTTP 202 並導到感謝頁，記 warning「ECPG 3D 驗證網址不合格，未交付」，context 為 `order_id`、`source`、`reason`（`three_d_url_not_https`、`three_d_url_host_not_allowed`、`three_d_url_malformed`），主機不符時另記 `host`（只有主機名）。新增 `EcpgClient::THREE_D_HOST_SUFFIX`、`three_d_url_rejection( string $url )`、`three_d_url_host()`。
- warning「ECPG 3D 回應未通過目前付款嘗試的原子交付檢查」的 context 加上 `reason`，是交付檢查沒過的那一條的固定代碼（例如 `amount_mismatch`、`trade_no_mismatch`、`merchant_mismatch`、`nonce_mismatch`、`authorization_already_handed_off`、`attempt_mismatch`，完整清單在 `claim_browser_result_handoff()` 的說明）。`claim_browser_result_handoff()` 新增第 11 個參數 `?string &$reason`，交付成功時為空字串。
- 站內付 2.0 的 `/ecpay/ecpg/confirm` 與 `/ecpay/ecpg/charge-saved` 交付 3D 網址前讀綠界回報的金額：依 `OrderInfo.TradeAmt` → `CardInfo.Amount` 的順序取第一個存在而且不是 `null` 的值。值是 JSON `null` 時改視同欄位不存在，改用付款嘗試記錄的 `ecpay_charged_amount` 比對；原本欄位存在但值是 `null` 時當成 0，交付檢查以 `amount_invalid` 拒絕。只含數字的字串可以帶前導 0（例如 `"090"` 讀成 90，最多 18 位有效數字），原本會被拒絕。大於 0 的整數與不帶前導 0 的數字字串照舊讀成該金額。值是 int `0` 或只含 0 的字串（例如 `"0"`、`"000"`）時視同沒回報，跳過這個欄位往下取；兩個欄位都跳過或不存在時改用 `ecpay_charged_amount` 比對（例如 `TradeAmt` 為 0、`CardInfo.Amount` 為 90 時讀成 90），原本交付檢查不通過。這一條只在回應帶非空、通過網址驗證的 `ThreeDURL` 時適用；不帶 `ThreeDURL` 的回應不走 3D 交付，金額 0 照舊由付款結果的金額核對拒絕。負數、浮點數（包括 JSON 數字 `90.00` 與 `0.0`）、帶小數點的字串（例如 `"90.00"`、`"90.5"`、`"0.00"`）、空字串與其他非數字的值照舊拒絕（`amount_invalid`）。讀到的金額照舊必須等於 `ecpay_charged_amount`。
- warning「ECPG 3D 回應未通過目前付款嘗試的原子交付檢查」的 `reason` 是 `amount_invalid` 或 `amount_mismatch` 時，context 另加 `amount_fields`：`OrderInfo.TradeAmt` 與 `CardInfo.Amount` 中存在的鍵各一筆，包含 `field`（鍵名）、`type`（PHP 型別）與 `value`（值）。字串不是 32 字元以內的數字樣式時不記 `value`、改記 `length`；陣列改記 `count`。其他 `reason` 的 context 不變。
- 站內付 2.0 續約扣款（`EcpayEcpgCreditGateway::process_token_charge()`）：綠界回報失敗（`RtnCode` 不是 1）但回應帶非空 `ThreeDInfo.ThreeDURL` 時，改回 `indeterminate` 為 `true`、訊息「綠界要求 3D 驗證，續約扣款結果不明，待查單確認，請勿重複扣款。」，原本回 `indeterminate` 為 `false`，核心會當成確定拒付。`ThreeDURL` 不存在、空字串或只有空白時照舊回 `indeterminate` 為 `false`。
- 站內付 2.0 的訂閱續約訂單送出續扣後結果不明（付款派送為 `indeterminate` 或 `submitted`）、訂單還在 `pending` 時，後台訂單頁側欄新增「綠界續扣結果確認」區，只給有 `manage_options` 權限的使用者看，提供「向綠界查詢結果」按鈕。只在訂單可以證明是這一次綠界續扣時出現：閘道與付款方式都是 `ys_ec_ecpay_ecpg_credit`、幣別 TWD、沒有付款時間、退款金額為 0，payment_detail 是訂閱續約（訂閱 ID、續約期別與續約閘道都對得上），建單時記的商店代號、環境、綠界訂單編號與 `ecpay_charged_amount` 齊全、金額等於訂單總額與續約金額，而且綁得上目前付款嘗試、有送出紀錄。按下查詢時，先在 payment_detail 的 `_ys_ecpay_renewal_admin` 預留一筆查詢記錄（以訂單現況做 CAS），再經綠界付款對帳器向綠界查單；回來後確認訂單與預留記錄都沒有變動，並核對查單回應的商店代號、環境、綠界訂單編號與金額都等於建單時記的值。查單明確回報尚未付款時記下結果，訂單付款狀態不變；確認已付款時交核心 `YSSubscriptionRenewalPaymentCoordinator::reconcile_confirmed_success()` 補記，並帶查詢前的訂單前像（`expected_claim`）讓核心核對；其他情況不補記，請店家到綠界後台核對。這個功能只查詢，不會再次扣款；表單只接受查詢，其他動作（例如取消）一律拒絕（`decision_invalid`），不呼叫任何服務。資料庫連線無法證明沒有進行中的交易時不查詢。**核心版本需求**：這一區要核心提供 `YSRenewalReconciliationClaim::capture()`、`YSSubscriptionRenewalPaymentCoordinator::RECONCILE_EXPECTED_CLAIM_VERSION`（1 以上）、`reconcile_confirmed_success()` 第 9 個參數 `expected_claim`，以及 `YSOrder::transition_with_detail()` 第 8 個參數 `expected_column_values`；核心還沒有「續約補記時核對查詢前的訂單前像」這項功能（缺上面任何一個介面）時，這一區不會出現，例如 YS CART 核心 3.0.2；續約扣款與其他付款流程不受影響。兩個綠界付款對帳器新增 `get_observation()`，回報最近一次查單的事實給這個功能核對；核心呼叫的 `reconcile()` 回傳的動作與內容不變，只有一般綠界對帳器付款明細的 `paid_amount` 改成只接受正整數或不帶前導 0 的整數字串（其他寫法記為 0），原本接受任何數字樣式並轉成浮點數。新增 `EcpayRenewalAdmin`、`EcpayRenewalAdminResolution`。
- 綠界設定頁改用新版後台介面；舊核心仍保留原設定畫面。設定儲存、付款及物流行為不變。
- 物流 requester 新增核心 exact 出貨契約 `preflight_effect_exact()` 與 `create_order_effect_exact()`（參數 `array $order_data, object $db, array $fence`，與核心統一金物流相同）。成功時回傳的鍵與 `create_order()` 相同；`create_order()`、`preflight()` 與後台手動建立物流單的路徑，除了下面三句英文訊息改成中文，行為未修改。
- 這兩支只經核心交來的原站連線與 fence 讀原站設定表：憑證與環境、物流方式啟用狀態、寄件人預設、7-ELEVEN 交貨便退貨門市、郵局預設重量。`ServerReplyURL` 由原站 options 表的 `home` 與 `permalink_structure` 組成，`MerchantTradeDate` 取 fence 的 `effect_time`；不呼叫 `rest_url()` 與 `current_time()`。
- 設定維護鎖在原站 options 表以 fence 登記、續約、刪除讀取者列（列名與值格式與一般路徑相同）。每次呼叫物流方式物件之後與送出之前，都證明原站連線仍是閒置的原連線；證明不了、設定讀不到、維護中、憑證不完整或欄位不合格時，回 `rejected_before_send`／`not_sent`，不送出請求。
- `preflight_effect_exact()` 收到的訂單沒有 `merchant_trade_no` 時，以與核心特店交易編號同形的占位值（`YSL` 加 17 碼，共 20 字元）組欄位，只驗格式與長度、不送出；有帶就照原值驗。`create_order_effect_exact()` 仍要求訂單帶 `merchant_trade_no`，沒有就回 `rejected_before_send`／`not_sent`。
- exact 判斷物流方式啟用狀態時，站上若沒有 provider 的 lifecycle 新鍵、而舊啟用鍵 `ys_ec_ecpay_enabled` 為開，不存在的 shipping capability 列與方式狀態視為開啟（與一般路徑讀取時搬遷後的結果相同）；不寫入任何設定。
- 確定送不成、要店家修好才能再送的情況，exact 路徑告訴核心不要重試：物流方式不能用（沒有啟用、物流憑證不完整，或中華郵政沒有包裹預設重量）、訂單資料不合格（沒有取貨門市、金額不足 1 元或超過上限、缺付款方式、代收方式和付款方式對不上、物流方式不支援代收、包裹重量不合格）。`create_order_effect_exact()` 回 `rejected_before_send`／`not_sent` 時帶 `automatic_retry_allowed => false`；`preflight_effect_exact()` 在核心有 `YSShippingRequestRejected`（核心 3.0.2 起）時丟這個類別，沒有就照舊丟 `RuntimeException`。讀不到商品重量（資料庫查詢失敗）、讀不到設定、維護中、連線證明不過照舊可重試。核心 3.0.2 收到這兩種結果時不再重試，並在訂單頁提示改手動建立；舊核心照舊重試。
- 物流方式不能用、代收方式和付款方式對不上、物流方式不支援代收的訊息改成中文，一般路徑與 exact 路徑同一句（原本是英文：`ECPay shipping method is not operable.`、`The immutable collection mode does not match the bound payment method.`、`The selected shipping method does not support collection.`）。
- **升級注意**：先裝本版、核心還是 3.0.1 的站，綠界的付款後自動取號會因核心判斷物流方式啟用狀態時代號對不上而重試（最多 12 次、約 32 小時）。核心升到 3.0.2 之後，還在重試中的單下一次重試會真的向綠界建單；已在 YS CART 建過物流單的單照舊略過。若已在綠界後台另外建單（沒經過 YS CART），請先在該訂單手動處理，避免重複建單。
- 綠界設定頁使用核心的付款方式清單解析入口，舊核心使用相同規則的本地解析。清單格式異常或無法讀取時，綠界各付款方式顯示為關閉，並提示前往金流設置。合法的空清單代表沒有可顯示的付款方式。
- 儲存綠界付款方式時，只更新已存在且格式合法的結帳付款方式清單。其他金流的方式代碼保留原始大小寫，格式異常的清單保留原值。
- 從清單異常的付款頁儲存時，只寫入明確勾選的付款方式，供應商開關以表單快照判斷有沒有變更。舊表單未帶快照且存檔當下發現清單異常時，保留付款開關並提示重新整理後再存，已送出的分期期數仍依原規則儲存。

## 0.5.13 - 2026-10-19

- ATM、超商、條碼、WebATM、Apple Pay、TWQR、BNPL、銀聯、微信支付、分期與站內付信用卡的退款改為只記錄、不向綠界送出（原本會被誤判為結果未明而凍結、需用指令列處理）；信用卡一次付清的自動退款設定不變。
- 一併納入未獨立發布的 0.5.12 首購訂閱綁卡改動：站內付 2.0（ECPG）存卡後，先把這次首購使用的卡片身分寫進 Core 的已付款收據，再帶收據綁卡。搭配 Core 2.69.7 以上，訂閱尚未建立時可由 Core 接續完成；舊 Core 或 Core 未收下卡片權威時，仍維持原有綁卡與要求綠界重送的流程。
- 一併納入 0.5.12 的站內付訂閱能力宣告：明確支援訂閱、續扣由本站 Core 排程；舊 Core 仍以 `supports_token()` 相容判定。最低 Core 版本維持 2.67.11，不啟用綠界代管定期定額，也不變更店家既有付款開關。

## 0.5.12 - 未獨立發布（原記錄日期：2026-09-23；變更併入 0.5.13）

- 站內付 2.0（ECPG）首購訂閱綁卡改對齊 Core 的首購卡片權威：BindCardID 存進卡片庫後，先把「這張卡是這筆首購的扣款卡」寫進 Core 的已付款收據（`YSInitialSubscriptionCardBinding::enroll()`），再帶收據綁卡。Core 2.69.7 起與訂閱同步綁卡；訂閱尚未建立時交給 Core 以同一份權威完成，不再回失敗要求綠界重送。
- 舊 Core（2.69.6 以前只接受 PayUni 的首購卡片權威、或沒有該 API）與權威被拒時，一律維持 0.5.11 行為：不帶收據綁卡，訂閱尚未建立就回失敗讓綠界重送。權威沒寫進收據時絕不回成功。
- 站內付 2.0 閘道宣告「支援訂閱」（Core 2.69.7 的可選介面 `YSSubscriptionCapableGatewayInterface`，續扣排程由 Core 負責）；舊 Core 仍以 `supports_token()` 判定，行為不變。
- 最低 Core 版本維持 2.67.11；與訂閱同步綁卡需 Core 2.69.7。

## 0.5.11 - 2026-09-15

- ECPay 重新付款 rotation 以同一 CAS 歸檔精確 predecessor 收據；晚到 AIO／ATM／超商／ECPG callback 只在持久寫入已付款、已失敗或有限異常證據後 ACK，重播與舊別名不能改寫目前 attempt。
- hosted form、browser send 與 callback lifecycle 都重驗 fresh gateway、payment method、TWD 金額、環境及 merchant 身分；owner 或金額／幣別漂移會 fail closed，不會交付過時付款表單。
- BARCODE 與未知延遲目標沿用保守阻擋，舊 0.5.9 hosted identity 與真正 pre-attempt 訂單仍保留既有有界相容；最低 Core 版本維持 2.67.11。

## 0.5.10 - 2026-09-14

- 每次重新付款會在 Core 的同一 rotation CAS 歸檔舊 ECPay MerchantTradeNo、金額、環境與對帳／退款證據；延遲 AIO／ATM／ECPG callback 只能被找到與 ACK，不能寫進新 attempt。
- AIO 與 ECPG callback 將 incoming MerchantTradeNo、attempt/dispatch、merchant、環境、金額與 scalar gateway 在同一 lifecycle CAS 重驗；每次 CAS 重試都以 fresh SQL row 對拍 `gateway_id` 與 `payment_method`，成功證據、TradeNo 與狀態不再分段寫入。只有 scalar gateway 為 NULL 的真正 pre-attempt legacy 列保留有界相容。
- ATM／超商取號只把 `vAccount`／`PaymentNo` 當作繳費識別，`BankCode` 保留為銀行資料；QueryTrade 缺少 `PaymentType` 時沿用舊單的 `payment_method` 類型，缺少新識別則保留已存值。
- ECPG 託管付款頁帶 exact attempt fingerprint，provider I/O 前後都重驗 owner，已送出但回應不明保持 pending，明確失敗只有在 guarded terminal 寫入成功後才提供重新付款。
- 最低 Core 版本提高至 2.67.11；舊 0.5.9 託管連結與 pre-attempt 訂單保留有界相容路徑。

## 0.5.9 - 2026-09-14

- ECPay 設定頁改用與 Core provider 一致的頁首儲存動作、分頁導覽及緊湊 section，不再用單一白色 Surface 包住整頁。
- B2C 與 C2C 物流仍可各自停用、共用金流設定或使用獨立設定；只有獨立設定會展開憑證欄位，已儲存金鑰仍維持留空不變更。
- 供應商啟用後才顯示對應設定，尚未支援的交易模式說明預設收合；付款、回呼、憑證來源與 lifecycle 語意不變。

## 0.5.8 - 2026-09-13

- 內嵌 YS Plugin Hub Client 同步至受審的 `2.0.7` full runtime，後台市集、外掛操作、設定與日誌傳輸改走 WordPress REST，並保留原有權限、資料 owner 與 first-loader 契約。付款、設定保存、資料移轉、ECPG 訂閱與物流行為不變。

## 0.5.7 - 2026-09-13

- 內嵌 YS Plugin Hub Client 同步至受審的 `2.0.6` full runtime，納入 updater、快取資料、schema readback、日誌防護與工具箱選單正規化；外掛最低 PHP 版本同步調整為 8.2。付款、設定保存、資料移轉、ECPG 訂閱與物流行為不變。

## 0.5.6 - 2026-09-13

- 修正 AIO 付款完成後返回商店顯示無效訂單：付款表單與已驗證的回傳頁共用 Core 訂單完成頁網址及訂單識別，並沿用既有訪客存取授權。金流結算與訂閱綁卡流程不變。

## 0.5.5 - 2026-09-13

- 設定頁沿用共用頁首，移除內容面板內的重複標題；設定儲存、金鑰保留、付款與物流行為不變。

## 0.5.4 - 2026-09-12（AIO／物流需 YS CART core >= 2.61.7；ECPG 需 Core >= 2.66.3；多溫層 mapping 需 Core >= 2.67.0）

### Changed

- ECPG 結算把首單綁卡納入 Core `YSPaymentEffects` durable receipt：只有 receipt effect 完成才 ACK；重播先 query 已保存 receipt，續單／custom payment 不再等待不存在的首單 subscription row，也不覆寫既有 mandate。ECPG method-level gate 要求 Core 2.66.3 的完整 receipt 與初始訂閱卡片綁定 API；AIO 與物流的全域 floor 維持 2.61.7。
- ECPG 補單／查詢走專屬 reconciler，不再誤接 AIO client；訂單已進 shipping／completed 時，vault retry 仍須 durable receipt 的綁卡 effect 完成才 ACK。
- 既有 ECPay 設定頁改由 Core Surface／Section／Field／Button 等 Partials 組合；設定來源、欄位名稱、save action、nonce、PRG 與 capability gate 不變。
- 11 個物流方法的 `temperature_layer_mapping_v1` 由同一份 shipping catalog 導出，每個方法只宣告其 exact `room`／`chilled`／`frozen` profile。能力只在載入 Core 2.67.0+ 時出現；runtime decision／digest／wire provider 均為 registered method 的 `ecpay`，manifest id `ys_ecpay` 仍只管理 lifecycle。Rolling upgrade 在舊 Core 保持 capability absent、strict-v1／AIO／物流行為不變。

## 0.5.3 - 2026-09-11（需 YS CART core >= 2.61.7）

### Removed

- 撤回 0.5.1 加的三件事：物流設定存檔時同步向綠界重抓門市目錄、設定頁的「立即更新門市目錄」按鈕、以及「門市目錄尚未建立——顧客現在選不了門市」警示（連同 `EcpayStoreDirectory::cached_count()` 與契約 `v052_store_directory_bootstrap`）。
  - 為什麼：0.5.1 是對錯誤根因的修補。0.5.2 已證明下單只需要店號，門市目錄只影響後台顯示的店名；存檔時同步出網等於每次存設定都多打一輪綠界 API、拖慢儲存，而那句警示在 0.5.2 之後是錯的——顧客選得了門市。
  - 門市目錄本身回到 0.5.0 的原設計：twicedaily 排程在背景更新、回呼查不到時排一次近期補抓，不再是任何下單關卡。

## 0.5.2 - 2026-09-11（需 YS CART core >= 2.61.7）

### Fixed

- 🔴🔴 **選完超商門市卻結不了帳**（客戶站事故，接續 0.5.1）：顧客選好門市，結帳時被擋在「目前無法取得門市的伺服器權威資料，請稍後重新選擇門市。」——再選幾次都一樣。**這才是主因，門市目錄有沒有建好其實不影響下單能力。**
  - 根因：上 wire 的只有 `CVSStoreID`（建單的 `ReceiverStoreID`），它由一次性 nonce 綁在選店 token 裡、綠界建單時自行驗證，瀏覽器偽造不了。`store_verified` 只反映「我方門市目錄查不查得到這間店的**顯示名稱**」。訂單成立那一刻的認領（`claim_selection_authoritative`）從來就只認 store_id、不看 store_verified；但結帳前的欄位驗證（`inspect_selection_authoritative`）卻硬性要 `store_verified===1`，於是目錄一空就把合法訂單擋死。
  - 修正：讓欄位驗證與訂單成立一致——**有店號就放行**，名稱缺了只影響顯示。回呼端維持原本的降級（查得到用目錄的 canonical 名稱並標 verified；查不到用綠界回呼帶回的 `CVSStoreName`／`CVSAddress` 並標 unverified），只是 unverified 不再是結帳的 gate。
  - 契約 `v053_store_selection_accepts_unverified` 釘住「gate 移除」與「inspect 與 claim 一致」；`store_verified===1` 的端到端仍由 `v035`／`v036` 覆蓋。

## 0.5.1 - 2026-09-11（需 YS CART core >= 2.61.7）

### Fixed

- 🔴 **剛裝好的站選不了超商門市**（客戶站事故）：顧客選完門市會拿到「目前無法取得門市的伺服器權威資料」，全家與 7-ELEVEN 都下不了單。根因不是憑證也不是 API，是**時機**——門市目錄只由 `twicedaily` 排程建立，新站在第一次排程跑完之前目錄是空的；低流量站的 WP cron 又可能遲遲不觸發，於是目錄一直空著。站主在後台也看不到這個狀態，只能從客訴才知道。
  - 物流分頁**儲存設定時同步重建目錄**，並把「補了幾間門市」寫在存檔後的通知裡。
  - 物流分頁新增**「立即更新門市目錄」**按鈕（走同一個 nonce 與權限檢查），給「剛裝好／剛換憑證／排程沒跑」三種情況一個手動出口。
  - 每個**啟用中**的超商方式直接顯示目錄現況：已快取幾間，或「門市目錄尚未建立——顧客現在選不了門市」。沒啟用的方式不顯示，以免誤導。
  - 重建後仍是 0 間時，通知會說出可能原因（商店代號／HashKey／HashIV 不符，或綠界後台沒對這組 MerchantID 開通該項物流）。
  - **顧客路徑不變**：選店回呼仍然只讀快取、絕不同步出網（外部 API 慢或掛掉都不該擋住結帳）。契約 `v052_store_directory_bootstrap` 逐條釘住這一點。

## 0.5.0 - 2026-09-10（需 YS CART core >= 2.61.7）

### Added

- **站內付 2.0 綁卡信用卡**（`ys_ec_ecpay_ecpg_credit`，軌 B）。綠界成為與 PayUni 同級的真 token provider：
  - 結帳時本外掛不碰綠界，只持久化穩定的交易識別（由核心 operation key 導出的 MerchantTradeNo、實際金額、流程種類、會員鍵），把顧客送到**本站網域**的託管付款頁。頁面依官方順序載入 jQuery → node-forge → 綠界 JS SDK，卡號欄位由綠界元件渲染、卡號直送綠界（官方載明無需 PCI-DSS）。
  - 訂閱訂單走「交易且綁卡」（`GetTokenbyBindingCard` → `CreateBindCard`）：一次授權既付本期又拿到 `BindCardID`，以 YSCrypto 加密存進核心卡片庫並設為該閘道的預設卡。一般訂單走純交易（`GetTokenbyTrade` → `CreatePayment`），不留卡。已登入且已綁卡的顧客可在付款頁直接用已綁定的卡付款（`CreatePaymentWithCardID`），免再輸卡號。
  - 續約由核心排程呼叫 `process_token_charge()`，以 `BindCardID` 幕後授權（`CreatePaymentWithCardID`，Need3D=0），契約與 PayUni 逐條對齊：前置拒絕（政策閘、訂單狀態、卡片權威四態、金額精確整數）、送出前把 dispatch 標成 submitted、交易識別先落盤、結果分成 success／provider_failed／indeterminate 原樣交回核心。
  - 3D 驗證用整頁導轉（綠界禁止 iframe）。結果最多從三條路進來（同步回應、OrderResultURL、ReturnURL），全部匯集到同一段冪等落地：MerchantID → MerchantTradeNo 歸屬 → RtnCode → TradeStatus → 金額（比**建單時實際送出**的金額）→ TradeNo，通過才推進已付款並存卡；第二次進來被狀態機業務拒絕時讀成「已付」而非錯誤。
  - 對綠界的回應規則：解不開／不是本店的＝400、找不到訂單＝404、已處理（含重複）＝`1|OK`、**我們自己寫不進 DB**（含綁卡存不進去——`BindCardID` 只在那份 payload 裡）＝500 不 ACK，讓綠界依其機制重送。
  - 站內付 AES-JSON 客戶端：`Data` 編解碼與官方 PHP SDK `AesService` 逐字一致（json_encode → urlencode → AES-128-CBC → Base64；以官方測試向量釘住）；信封只有 `Timestamp`（不帶發票／物流的 `Revision`）；Token／交易走 `ecpg`、查詢走 `ecpayment` 兩個 domain 不混用；逾時、HTTP 非 200、Data 解不開、RtnCode 10300066 一律判「結果不明」，絕不壓成失敗。
  - 本方式預設關閉，後台標明需為綠界特約商店並開通「站內付 2.0」與「綁定信用卡」；manifest 的 `allowed_hosts` 補上 `ecpg(-stage)`／`ecpayment(-stage)`，回呼路由 `/ecpay/ecpg/return`（S2S）與 `/ecpay/ecpg/result`（3D 導回）。
- 測試：`v055` AES 官方向量、`v056` 客戶端契約（信封／分類／送出前置）、`v057` 型錄接線＋首刷持久化＋續扣契約、`v058` 結果落地與回呼（子程序驗 ACK 規則）；`v053` 的型錄計數更新為 12。

### Changed

- **最低核心版本提高到 2.61.7**（原 2.58.0）：綁卡續扣依賴該版的 order-scoped token-charge 契約（`YSOrderScopedTokenChargeGatewayInterface`、`YSSavedCardChargePolicy` 續約閘、`YSCreditCard` token 權威、`YSPaymentDispatch` 卡片身分綁定）。舊核心上外掛照舊不註冊任何方式並顯示後台通知。
- 「交易模式」選擇器的語意收窄為**一般支付（導轉）的交易模型**；站內付 2.0 綁卡以獨立付款方式與導轉方式並存，不經過該選擇器（`ecpg_web` 全域模式仍未實作，畫面說明已更新）。
- `EcpayGatewayBase::process_payment()` 的建單識別持久化抽成 `persist_payment_identity()`，導轉與站內付共用同一段（行為與訊息不變）。
- 型錄 descriptor 新增 `transport`（`aio`／`ecpg`），`EcpayPaymentCatalog::transport()` 導出。

### Fixed

- `Plugin::REGISTERED_GATEWAY_IDS` 只列 0.4.0 之前的四個方式：只開 WebATM／分期／銀聯／Apple Pay／TWQR／微信／BNPL 時，付款回呼路由根本不會註冊，綠界通知打到 404、訂單永遠停在待付款。現在與型錄同集合（`v057` 釘住兩邊相等）。

## 0.4.1 - 2026-09-10（需 YS CART core >= 2.58.0）

### Added

- 偵測「分期落回一次付清」。綠界官方在信用卡分期付款明載：**若廠商未開通刷卡分期期數，交易會自動改為信用卡一次付清**。那是一筆看起來完全成功的失敗——`RtnCode=1`、金額與我們送出的相符、訂單正常轉為已付款，但消費者選了分期卻被一次扣完，系統裡沒有任何一處會察覺（金額核對比的是我們自己送出的金額，那個金額本來就沒變）。現在以綠界回傳的 `stage`（實際期數）比對：分期方式付款卻收到 `stage < 2` 時，於訂單付款紀錄留下 `ecpay_installment_fallback`，並寫一筆帶交易編號與實際期數的錯誤日誌。**仍然照常 ACK 與轉為已付款**——款項確實收到了，拒絕 ACK 只會讓綠界無止盡重送。綠界沒送 `stage` 時不判定：缺證據不等於證明落空。
- 設定頁說明分期手續費怎麼算。綠界導轉的期數是消費者在綠界付款頁上選的，我們送出訂單時還不知道會分幾期，**因此無法在結帳頁依期數加收手續費**。要讓消費者負擔分期成本，用綠界自己的「消費者自費分期」：訂單滿 1,000 元時綠界在付款頁提供，手續費由消費者一次付清，商家收全額；它是信用卡一次付清與分期的附加服務，預設就開著（一般前台會員無法申請關閉）。另列出綠界禁止的組合：分期不可與紅利折抵、定期定額並用，銀聯卡不支援分期，簽帳金融卡會被綠界擋下。

## 0.4.0 - 2026-09-09（需 YS CART core >= 2.58.0）

### Added

- 一般支付（導轉）補齊綠界官方 AIO 的全部付款方式，從 4 種增為 11 種。新增：**WebATM**、**信用卡分期**、**銀聯卡**、**Apple Pay**、**TWQR 行動支付**、**微信支付**、**BNPL 無卡分期**。
  - 需向綠界另外申請開通的方式（分期／銀聯／Apple Pay／TWQR／微信／BNPL）在後台各自標明開通條件，且**一律預設關閉**。沒開通就開著，消費者會走到綠界付款頁才被擋下——症狀出現在最貴的地方。
  - 升級不會自動開啟任何新方式：預設開啟的仍然只有 0.4.0 之前就在賣的信用卡／ATM／超商代碼／超商條碼。
- 新增「分期期數」設定。只接受綠界載明的期數（3、5、6、8、9、10、12、18、24、30N），存檔時正規化：未知值丟掉、重複去除、順序固定。留空代表分期不可用——不會送出空白的 `CreditInstallment` 讓綠界當成一次付清處理（那是結帳頁寫著分期、消費者卻被扣全額的無聲錯誤）。
- BNPL 依綠界規則設 3,000 元下限，金額不足時結帳頁就不顯示這個方式，而不是讓消費者選完才被綠界退回（錯誤碼 10200105）。

### Changed

- 「有哪些付款方式」收斂為單一事實來源 `EcpayPaymentCatalog`（與物流的 `EcpayShippingCatalog` 同一個做法）。先前這份清單抄在五個地方：`manifest.php`、`Plugin::register_gateways()` 的一連串 if、`Plugin::is_method_enabled()` 的 legacy map、`Settings::PAYMENT_METHOD_KEYS`，以及後台的 `PAYMENT_GATEWAY_IDS` 與標籤表。漏掉任何一份的症狀不是「方式不見了」，而是**它半開著**——後台勾得到卻註冊不進去，或 manifest 認不得因而一律判停用。現在加一個方式＝型錄加一列。
- 付款方式可帶自己的 AIO 欄位（銀聯的 `UnionPay=1`、分期的 `CreditInstallment`）。這些欄位在**簽章之前**併入，因此一定落在 CheckMacValue 範圍內；欄位名與建單欄位撞名時**拒絕建單**，不允許覆寫——`TotalAmount` 被換掉會讓實際扣款金額與我們記錄的 `charged_amount` 不一致（退款端據此判定全額／部分），`ReturnURL` 被換掉則付款通知永遠回不來。

## 0.3.4 - 2026-09-09（需 YS CART core >= 2.58.0）

### Added

- 設定頁新增「交易模式」：把綠界三種各自獨立的金流服務攤開讓商家選擇，並標明本外掛的支援狀態。
  - **一般支付（導轉）**——目前唯一可用，也是預設。消費者跳轉綠界付款頁完成付款，卡號全程不經過本站，沒有 PCI-DSS 負擔；涵蓋信用卡、ATM 虛擬帳號、超商代碼、超商條碼。畫面明確標示**不支援訂閱自動扣款**。
  - **站內付 2.0 Web（特店專用）**——尚未實作，但提供說明、綠界開通步驟與伺服器對外 IP（供綠界索取時複製）。綠界官方文件並未要求 IP 白名單，文案據實說明，不謊稱必填。
  - **定期定額（訂閱）**——規劃中，說明其為綠界端排程扣款、每期回呼通知本站。
  - 另標明「信用卡幕後授權」需 PCI-DSS SAQ-D，本外掛不支援也不規劃。
- 金流設定區依目前環境顯示交易實際送往 `payment-stage.ecpay.com.tw`（測試、不會真的扣款）或 `payment.ecpay.com.tw`（正式、會真實扣款）。

### Changed

- 尚未實作的交易模式在畫面上看得到但**不可送出**；若仍被送進來，整次儲存以 `unsupported_payment_mode` 拒絕，**不靜默降級**成一般支付——讓商家以為已切換而實際沒切，是比不給選更危險的失敗形態。資料列若被人為改成未實作的值，讀取端一律回退到一般支付。

## 0.3.3 - 2026-09-09（需 YS CART core >= 2.58.0）

### Fixed

- 儲存核對：`setting_value` 在資料表上是 nullable LONGTEXT，先前 `Settings::db_probe()` 把 NULL 當成讀取失敗而中止整次儲存（`settings_state_read_failed`）。現在依 core `get_setting()` 的既有語意把 NULL 視為「不存在」，只有真正的查詢錯誤或不可判定的型別才中止。

### Changed

- 「宅配使用的設定」只在 B2C 與 C2C 兩組都在使用時顯示；若宅配目前指向的那一組已設為「不使用」，改為展開並顯示警告提醒改選。欄位未顯示時不會送出，原本的選擇保持不變。
- 移除 0.3.2 拿掉金鑰變更閘門後殘留、已零引用的九個方法（`payment_method_is_enabled`、`unresolved_payment_attempts_state`、`sync_provider_lifecycle_verified`、`lifecycle_provider_enabled_state`、`home_method_is_enabled`、`method_is_enabled_from_db`、`setting_truthy`、`all_methods_authority_state`、`label_authority_state`）與四則已無生產者的錯誤文案，無行為變更。
- 程式註解中的「信用卡查詢檢查碼」統一改為綠界官方名稱「商家檢查碼（CreditCheckCode）」。

## 0.3.2 - 2026-09-09（需 YS CART core >= 2.58.0）

### Fixed

- 修正設定空字串被 WordPress `wpdb::get_var()` 當成不存在，導致儲存後核對誤報並還原。改以完整資料列判斷存在性，保留真正寫入失敗的回復處理。
- 更換金鑰改為頁面影響提示，不再要求先停用全部方式或清空歷史待付款／物流單；保留管理員權限、加密及寫入期間互斥。

### Changed

- B2C／宅配與 C2C 可各自選擇不使用、共用金流或分開設定；只有分開設定展開獨立金鑰與測試模式。切換來源保留原設定，舊版未明確選擇的來源維持原解析。
- 商家檢查碼移入選填的信用卡退款進階設定；一般收款與設定儲存不需要填入。

## 0.3.1 — 未單獨發布，內容隨 0.3.2 一併發布（需 YS CART core >= 2.58.0）

### Fixed

- 全數位商品不需配送時，ECPay 不再因空白物流方式攔截其他付款方式的普通結帳；沿用既有型錄歸屬判斷回傳未處理，並保留 typed context 與一次性物流 claim 的驗證。
- headless `GET /ecpay/store-result` 現在從 query string 讀取 one-time code 與 cart
  scope；先前誤用只解析 JSON／form body 的共用 parser，合法提領一律回 400。
- headless `GET /ecpay/store-result` 的參數**形狀**現在在解析身分之前就被檢查：`code` 或
  `cart_scope` 有提供但非純量、或 `code` 清理後為空，一律直接回 400，不解析 principal、
  不動一次性提領碼。先前只是把非純量「丟掉」再照常提領——而 `?code=<有效提領碼>&cart_scope[]=…`
  會讓 scope 靜默降成 `default`，對登入者與 headless 訪客而言 principal 仍然相符，於是那張
  **有效**的提領碼被畸形請求消耗掉並回 200，顧客只能重選門市。被拒絕的回應沿用提領層既有
  訊息，並維持 `Cache-Control: no-store, private`。
- 在沒有可選 PHP `mbstring` extension 的 WordPress 主機上，不再因付款、物流或退款
  字串長度限制而 fatal；共用 UTF-8 fallback 仍以完整 code point 截斷。
- 付款通知的 `SimulatePaid=1` 現在只回覆 `1|OK`，不再寫入真實交易身分或推進
  paid lifecycle。
- 回應解碼改為**逐端點**對齊綠界官方 PHP SDK，不再依「有沒有簽章」一刀切：官方指定
  `PostWithCmvVerifiedEncodedStrResponseService` 的端點（AIO `QueryTradeInfo`、國內物流
  `QueryLogisticsTradeInfo`）使用 `VerifiedEncodedStrResponse` 的 literal `+` 保留規則；
  官方指定一般 decoder 的端點（`CreditDetail/DoAction`、國內物流 `/Express/Create`）
  維持將 `+` 解成空白。
- 國內物流建單 `/Express/Create` 的回應解碼回到官方的一般 form decoder。先前一併套用
  literal `+` 保留規則，會讓回應中帶空白的簽署欄位（如 `UpdateStatusDate`）解成
  `2026/08/28+12:00:00`，CheckMacValue 因此驗不過——綠界端其實已經成立物流單，本站卻
  一律判定 `indeterminate`，超商／宅配建單等同全面停擺且不會自動重試。
- CheckMacValue 輸入與 REST callback 改為保留官方實際簽署的 decoded scalar bytes：
  不再 trim，也不再對 WordPress 已 unslash 的 body params 二次 unslash；欄位只在驗章
  成功後、寫入或顯示前才清理。
- `CreditDetail/QueryTrade/V2` 與 `DoAction` 回應改為 fail-closed 綁定請求交易身分與
  金額；缺失或錯筆回應維持 indeterminate，不允許盲重送不可逆退款。綁定的欄位依綠界
  官方現行文件（QueryTrade/V2：成功時 `RtnMsg` 為空、`RtnValue.TradeID`／`amount`／
  `close_data`；DoAction：URL-encoded 的 `MerchantID`／`MerchantTradeNo`／`TradeNo`／
  `RtnCode`／`RtnMsg`）。真實退款 action 的結果、狀態流轉與重試行為仍為
  live-deferred——綠界測試環境不提供 DoAction，且自動退款預設關閉。
- 物流 callback 改用 typed replay reservation 與 stable event id；所有 provider
  projections 與 replay commit 完成後才發布 shipping pipeline hook，寫入失敗時零 hook。
  已完成 replay 保留四天，涵蓋綠界官方三天重送窗口並多留一天緩衝。
- 電子地圖回跳 URL 在加入 one-time result code 前不再做 display-context escape，保留
  原本的多個 query parameters。

### Changed

- 🔴 **`cart_scope` 成為 canonical ABI（破壞性、刻意 fail-closed）**。它必須**原樣**符合
  `/^[a-z0-9_]{1,32}$/`，或整個省略；**只有完全未提供才會套用 `default`**。伺服器不再
  正規化、也不再降級：`HEADLESS_1` 不會被當成 `headless_1`，`my-scope`、`!!!`、空字串、
  `null`、陣列、超過 32 字元一律回 400。
  三條 public boundary 一致：`POST /stores/ecpay/map-url`（`invalid_cart_scope`）、
  `GET /ecpay/store-result`（`store_result_invalid`）、`POST /stores/ecpay/reauthorize`
  （`invalid_saved_store_request`），且都在解析 principal、開 map session、鑄 selection
  token 或消耗一次性提領碼**之前**就拒絕。
  之所以不能「先正規化再用」：`current_principal()` 對登入者會在讀 scope 之前就回
  `'u:<id>'`，headless 的 `X-YS-Guest-Token` 分支也與 scope 無關——正規化等於用**另一個
  scope 的身分**去動敏感資源。判準集中在 `src/Support/CartScope.php`（取代先前三份各自
  漂移的 `sanitize_cart_scope()` 副本），headless SDK 送出前套用同一條規則。
  **升級注意**：送非 canonical scope 的呼叫端會開始收到 400，而不再被靜默改綁。
- `POST /stores/ecpay/map-url` 現在在任何 string cast 之前檢查參數形狀。先前
  `{"cart_scope":["x"]}` 會發 array-to-string warning 並產生一個合法但錯誤的 scope；
  `return_url` 送物件更會是未捕捉的 fatal。畸形請求也不再消耗呼叫端真正的節流配額。
- `POST /stores/ecpay/reauthorize` 的欄位存在性判斷由 `isset()` 改為 `array_key_exists()`，
  `null` 因此被正確視為「有提供但形狀錯」；形狀檢查同時上移到任何資料庫讀取之前
  （認證仍排第一）。
- 管理端列印 `admin_post_ys_cart_ecpay_print` 現在先驗 key 的**確切格式**
  （`/^[A-Za-z0-9]{24}$/`，即鑄造端 `wp_generate_password( 24, false, false )` 的形狀），
  再碰任何 transient 或送出任何 header。`?key[]=x` 不再觸發 array-to-string warning，也不再
  以捏造的識別碼做 transient 讀取與刪除；錯誤訊息維持既有那一句，不洩漏 transient 識別資訊。
- 公開的 `GET /ecpay/store-result` 的守門順序成為契約：**形狀 → 身分 → 計量 → 提領**。
  `code` 必須**原樣**符合鑄造格式 `/^[A-Za-z0-9]{32}$/`（callback 簽發的確切形狀）——任何
  其他非空值先前仍會解析身分、花掉共享限流配額、再進提領層做一次必然失敗的 transient
  讀取；現在一律在最前面以 generic 400 拒絕，零身分、零計量、零提領。解析不出 principal
  的請求（匿名且無 guest token）同樣拿 generic 400 且**不計量**——Core 的 `get_client_ip()`
  在 CDN／反向代理後全站共用一個 IP bucket，替辨識不出的呼叫端計量等於讓匿名垃圾流量
  阻塞正常 claim。
- 上述節流複用 Core 既有的 `YSRateLimiter`，改為雙 bucket、與姊妹端點 `ecpay_map_url()`
  同構。第一個 bucket 的 action 名稱由 principal 的 SHA-256 導出（12/60）——外部輸入
  **不能直接注入** action 名稱（恆為固定前綴＋hash 導出後綴）；而 Core 的 `check()` 會再把
  client IP 拼進儲存 key，因此它實際是 **per-(principal, IP)** 的細粒度上限，不是跨 IP 的
  單一 actor cap，且訪客可藉輪換 guest token 換得新 bucket。**該 IP 的整體 cap 由保留的
  per-IP bucket 承擔**（`ecpay_store_result_ip`，60/60）；**不另建**任何平行儲存。
  429 之後**不提領**。限流器不可用時 fail-safe 為放行，並由 v031 在一個真的沒有該類別的
  子程序中證明。
- headless 文件與 README 的 SDK 驗證宣稱**縮限至實際範圍**：只有 `requestStoreMapForm()`
  與 `claimStoreResult()` 兩個高階 helper 在送出前驗證 `cart_scope`（共用同一個 validator）；
  legacy raw helper（`requestMapForm` 等）為 ABI 相容原樣送出、由伺服器 fail-closed。
  `docs/headless.md` 新增 SDK helper 驗證範圍表。
- 最低核心版本提高為 **YS CART 2.58.0**，並 fail-closed 探測 order serialization、
  typed replay reservation／token／commit／release、五參數 shipping pipeline advance
  與 deferred hook capability；舊 gate transient namespace 同步升版，避免沿用先前的
  false-green cache。

### Tests

- 新增付款模擬通知、物流 callback durability／replay 狀態機、ECPay 回應身分與 parser、
  電子地圖 multi-query return URL 的可執行 regression，並補強 raw signed REST bytes 與
  Core 2.58 capability gate oracle；另以停用所有 php.ini extensions 的子程序驗證
  `mbstring` fallback，並覆蓋 headless store-result 的 query-only ownership claim。
- 新增 requester 邊界的物流回應 decoder 路由契約（`v030`）：以**互斥**的一對線上形狀
  同時釘住 `/Express/Create` 用一般 decoder、`/Helper/QueryLogisticsTradeInfo` 用
  verified decoder，任一條被換成另一個 decoder 就會變紅；同時保留 transport-error、
  numeric-prefix、identity 與必填欄位的既有 fail-closed oracle。
- `v029` 增補 headless store-result 的參數形狀契約，並改為量測 **principal／claim 的呼叫
  次數**而不是引數值——只斷言引數的話，「被呼叫但引數是空字串」與「根本沒被呼叫」完全同形。
  涵蓋 array code、array scope、兩者皆 array、缺 code、空 code、whitespace-only code、
  `null`（釘住 `array_key_exists` 而非 `isset`）與 `code='0'`（釘住 `'' ===` 而非 `empty()`）。
  另新增 **route custody**：捕捉 `register_rest_route()` 的 exact config，釘住這條路由不得
  宣告 `args`／`sanitize_callback`（否則 WP 會在 handler 之前把陣列洗成純量 `''`，形狀閘門
  永遠不觸發、而行為測試看不出來），並釘住前置拒絕的 exact error code／message 與 no-store。
- 新增 `v031`（`cart_scope` canonical ABI，三條 public boundary ＋ 節流契約，含在一個真的
  沒有 `YSRateLimiter` 的子程序中證明 fail-safe）與 `v032`（列印 key 的 exact 形狀閘門）。
- `v013` 增補 SDK／文件的 canonical validator custody：釘住 SDK 只有**一份** pattern、map 與
  claim 兩條路徑共用同一個 validator、pattern 與伺服器端 `CartScope` 逐字相同，並實際以
  Node 執行 SDK 驗證兩條路徑都在**發出任何請求之前**就 reject。
- 修復 `v037`／`v039` 在**自己的 pin 上**就是 fatal 的手動 require 鏈：Core 2.59.4 併入
  Core 2.61 之後，`YSFulfillmentSnapshotService` 改以 `YSShippingMethodId::normalize()`
  正規化 `method_id`，而這兩支測試沒有 autoloader、也沒有 require 那個類別，於是
  `Class ... not found` 直接中止（連帶讓驅動它們的 `v040` 全紅）。補上 require 之後
  v037 14/0、v039 16/0、v040 10/0。
  同時把這兩個路徑納入 `SubscriptionProductSqlFixture::ALLOWED_DESCENDANT_PATHS`——
  該 allowlist 把 ECPay 樹鎖在 pin 上，不擴充就沒辦法修一支在 pin 上本來就紅的測試，
  而 allowlist 檔案本身就在允許清單內，因此這是它自己規則容許的擴充。

## 0.3.0 - 2026-08-17（信用卡退款；需 YS CART core >= 2.57.0）

> 本節僅列**相對已發布 0.2.16** 的新內容。0.3.0 開發線早期實作的 C2C／低溫／
> 貨到付款、電子地圖購物車守門、durable callbacks 與可重現發佈包等，已由
> 0.2.12–0.2.16 先行出貨（見下方各節），不在此重列；其中 `UNIMARTFREEZEC2C`
> （7-ELEVEN 冷凍 C2C）依官方型錄審查**移除**——綠界目前僅載明冷凍 B2C，
> 冷凍 C2C 需綠界書面確認後才會加入。

### Added

- **信用卡退款（query-first 狀態機）**：先查 `CreditDetail/QueryTrade` 關帳狀態，
  依綠界官方流程分流——已授權→N（僅全額）、要關帳全額→E 後接 N、要關帳部分→R、
  已關帳→R；狀態未知一律拒絕操作。**待受控正式商店實測**（stage DoAction 官方
  不可用；gate 清單見 `docs/credit-refund-sandbox-gate.md`），驗證通過前不對外
  宣稱支援。
- 以 core `refund_request_id` 為冪等鍵的 crash-safe 退款防護：同請求已成功→冪等
  重放（要求完整證據：plan 逐字元相等、executed === plan、每步 operation 齊備、
  非空 `response_trade_no`；禁止 fallback 到原交易編號）；**傳輸不確定（timeout／
  非 2xx／無 RtnCode）→ 維持 pending 拒絕盲重送**；只有 provider 明確拒絕才可重試。
- **原子式退款 reservation**：仲裁與寫入在同一個 CAS closure 內完成（CAS 落敗時
  mutator 以當下最新 ledger 重跑判定），只有一個併發請求能 reserve 成功；任何
  `DoAction` 都必須在 reservation 落盤之後。reservation 綁定核心
  `_ys_refund_finalization`（請求存在、gateway 歸屬、金額一致、累計不超過實際
  請款金額）與核心授權狀態（`status=submitting` 且未 finalized／未 provider_done／
  非 record_only）。
- 交易指紋（金額／`TradeNo`／`MerchantTradeNo`／`gwsr`／環境／商店代號）
  **typed-present** 且型別敏感比對；每一步寫入在 CAS 內重驗；舊紀錄缺指紋一律
  視為「無法證明是同一筆」＝不是。多步流程（E→N）每步成功先 durable 記錄才送
  下一步；終態寫入失敗回 `indeterminate`（不宣告成功）。
- 每一步金流動作追加**不可變 result event**（token、step、attempted／executed、
  傳輸分類、RtnCode／RtnMsg、回應交易編號、指紋摘要、時間戳），append-only 冪等。
- 訂單級退款凍結：存在任何結果未明的退款請求即拒絕新退款操作，直到人工核定。
- `wp ys-cart-ecpay refund-attempt` CLI（list／resolve；resolve 為真 CAS conditional
  UPDATE），與核心 finalization 人工核定的自動同步（gateway 歸屬＋金額＋原交易
  指紋三道核對全在同一 CAS closure；terminal tuple 嚴格比對）。
- 宣告 `supports_gateway_refund()`（core 退款能力協定）：信用卡 true、ATM／超商／
  條碼維持人工。**自動退款預設關閉**（`ys_ec_ecpay_auto_refund_enabled` 於 gate
  完成後明確開啟；0.3.0 維持 record-only／manual-only）。
- 新增「信用卡查詢檢查碼」（CreditCheckCode）設定欄位（加密儲存、與 payment
  憑證同一原子管線與清空語意；不參與 CheckMacValue 簽章故**不屬於 signer
  snapshot**）；建單改送 `NeedExtraPaidInfo=Y` 並於付款通知持久化授權單號（gwsr；
  落盤為必要條件，寫不進去即中止後續退款路徑）。
- 分期／紅利／銀聯／無法證明付款方式的交易一律導向人工退款（聚合所有證據來源、
  canonical 非負整數才算數、來源衝突或無欄位＝不可判定 fail-closed）。
- 測試模式（stage）直接拒絕退刷（綠界官方明載 stage 無實際授權、DoAction 不可用）。

### Changed（core 2.57.0 配對）

- 宣告核心硬性需求 **YS CART >= 2.57.0**（`YS_CART_ECPAY_REQUIRES_CORE`）；
  `core_requirements()` 能力探測新增 `YSPaymentDetailStore`（共用 CAS）與
  `YSPaymentDispatch::current_operation_key`。版本／能力不符時 bootstrap 只掛
  admin notice，不註冊任何 gateway、物流、REST 路由或 CLI；核心整個缺席也改為
  notice-only（不再靜默）。
- `payment_detail` 的所有寫入**委派核心共用 CAS（`YSPaymentDetailStore`）**；
  `Support\OrderPaymentDetail` 僅保留為薄殼（核心服務缺席＝一律失敗，絕不退回
  provider 私有寫入器）。物流 callback 的 shipping 投影同步改走此 CAS——付款
  通知、退款 ledger、物流投影是同一個 JSON 欄位的併發 writer。
- `MerchantTradeNo` 改由核心**穩定 operation key** 導出（order_id／attempt 世代／
  nonce 的函數；續作沿用已記錄的編號），不再是 `'YS' . $order_id . 'T' . time()`；
  缺 dispatch context 回空字串並中止建單。建單回傳 typed outcome
  （`rejected_terminal`／`provider_unavailable`＋`retryable`）。
- 建單金額 **canonical TWD 正整數**（非整數拒絕、不四捨五入）；實際送出金額持久化
  為 `ecpay_charged_amount`，退款全額／部分判定與剩餘額度全部改用它；退刷金額同
  契約。建單同時持久化環境與商店身分（`ecpay_environment`／`ecpay_merchant_id`），
  退款時要求一致。
- 建單 gateway identity（`gateway_id`／`payment_method`）寫入失敗不得交付款表單；
  `QueryTradeInfo` 授權身分 raw bytes 逐位比對；請款金額以
  `CoreRefundAuthorization::canonical_int()` 解析（禁止 string-cast alias）。
- 退款出網入口（`CreditDetail/QueryTrade`／`DoAction`）納入 0.2.16 的 **reader
  lease＋pre-send fence** 體系（與建單表單、QueryTradeInfo、物流出網同級）。

### Tests

- v015／v017／v018／v020／v021（退款契約全套）、v019（靜態符號解析：`src/` 短名
  類別引用必須來自 use／同 namespace 檔案／全域白名單）、v004 Git-blob 比對改用
  binary-safe 讀取（`proc_open`，不 split、不 `rtrim`）。

## 0.2.16 - 2026-08-16（已發布）

### 金流簽章納入權威＋讀寫真互斥（R14）

- **金流（payment）簽章來源納入同一 authority**：變更金流 MerchantID／HashKey／
  HashIV／環境時，必須（a）停用全部綠界付款方式（已簽出的結帳表單以舊憑證
  送回會失驗）（b）沒有進行中的綠界付款訂單（pending 訂單的回呼與查詢都按
  當下憑證驗章，變更會使其無法收斂）（c）狀態查詢成功——否則儲存不套用。
- 設定 commit 與**所有**簽章／驗章操作（付款表單、付款與物流回呼、物流建單／
  取消／查詢、電子地圖、門市清單、託運單列印）改為 reader/writer **真互斥**：
  出網操作全程持 reader lease、送出前 own-row fence；設定儲存讓步給進行中的
  操作。前次儲存程序中斷（crash）時，所有出網操作暫停並於後台顯示警示，
  重新儲存成功即恢復——不會有任何請求以「寫到一半」的憑證出網。
- provider 啟用開關的核心鏡像同步納入原子範圍：同步後讀回驗證，失敗連同本次
  全部設定一起還原。

### 設定儲存原子化與出網互斥（R13）

- api tab（provider 開關／宅配憑證來源／重用開關／三組憑證）改**單一原子管線**：
  先計算 desired state（零寫入）→ provider 維護鎖內驗 gate → 逐鍵 commit＋DB
  readback。任何會改變 effective 簽章來源的變更（含金流 key 旋轉於重用生效中、
  清除使用中的憑證組、宅配憑證來源切換）共用同一 gate：全部物流方式停用＋無
  未結束／升級前物流單＋狀態查詢成功。被 gate 拒絕的儲存**連一個暫時值都不曾
  寫入**——不存在「寫入→驗證→回滾」期間並行建單讀到暫時簽章出網的窗口。
- 物流建單／取消／查詢／列印在送出前檢查同一把維護鎖：設定 commit 進行中一律
  拒送（未送出任何請求，稍後重試即可）。
- 寫入失敗的回滾以 {存在性, 值} 恢復每一鍵：原本不存在的設定列以刪除恢復
  「不存在」態（不是寫空字串），test_mode 的預設語意不被汙染；回滾全量掃描
  不因單鍵失敗中斷，結束後以簽章快照驗證回到儲存前狀態，失敗誠實回報。
- 憑證環境判定硬化：正式環境只在 test_mode 顯式為 '0' 時成立，缺值／空字串
  一律視為測試環境（環境不明時打測試端點，錯誤大聲可見）。

### 重用金流憑證（顯式模式）

- 物流簽章可重用金流憑證：綠界商家通常金流物流共用同一組 MerchantID／HashKey／
  HashIV，新開關啟用後，**所有物流憑證欄位（含舊版單一憑證）全部留空**時，
  物流建單／選店／查詢／回呼即以金流 tuple 簽章，環境（測試／正式）以金流為單一
  真相。任一物流欄位有值（含 partial）本模式不生效，仍走該組原有規則；開關開啟
  但金流 tuple 不完整一律 fail-closed。與宅配憑證來源（HOME family）正交。
- 切換本開關是**維護操作**：存在未結束或升級前的物流單、或狀態查詢失敗時拒絕
  切換（比照宅配憑證來源守門）；開關寫入後 readback 驗證。
- 各物流憑證組新增「清除此組憑證」：勾選存檔即整組清空（原「secret 空白＝保留」
  慣例讓已填過的站永遠清不空、進不了重用模式）。

## 0.2.15（已發布）

### 宅配憑證能力

- HOME（黑貓／郵局）不再硬綁 B2C 測試帳號分組。後台新增明確的「宅配憑證來源」：
  預設沿用 B2C／宅配憑證，也可依綠界後台該 MerchantID 的實際開通能力改用 C2C
  憑證。同一個 C2C profile 因此可以合法服務 C2C 超取與 HOME，不需要把同一組
  MID／HashKey／HashIV 假裝成兩套憑證。
- 只有「尚未建立 profile option」的升級站沿用既有 B2C／宅配預設；已儲存的非法值
  fail closed，舊版表單缺少新欄位時保留現值，不會靜默切換 signer。
- 切換 profile 前必須先停用全部 HOME 方法，且不得有 active authority 或無 attempt 的
  legacy HOME label；狀態查詢失敗時拒絕切換，避免舊單 callback／query／print 失驗。
  partial credential、跨 profile 相同 tuple 與 exact method identity 的既有守門維持不變。

## 0.2.14（已發布）

### 配對契約與安全性

- 最低核心版本提升至 **YS CART 2.56.12**。啟動時會同時驗證物流 authority、
  storefront 查詢、地址 `shipping_provider` schema、付款 reconciliation 與安全加密能力；
  部分部署不掛 provider hooks，也不會以明文保存密鑰。
- B2C／預設宅配與 C2C 改用兩組獨立物流憑證；所有建單、電子地圖、callback、查詢、列印、
  取消與門市目錄都依 exact method/channel 選帳號，簽章 tuple 相同或交叉替換時 fail closed。
- 結帳改走 typed fulfillment resolve/claim：canonical destination、服務條件與 immutable
  snapshot 由 Core 在同一次訂單交易落盤，provider claim 不再事後覆寫訂單。
- 已存 CVS 地址改為登入擁有者 + exact provider/method 的 server-side reauthorization；
  canonical directory miss 會排補抓並回 409，每次只簽 fresh one-use token，response 為 no-store。

### 物流 API

- 依官方 11 種方式更新 create/print 契約：UNIMARTFREEZE 支援 COD；TCAT 溫層條件；
  POST 重量；FAMI／UNIMART／HILIFE C2C 等長批次（上限 100），缺欄、逗號注入、混 method
  或 mixed subtype 均整批拒絕。
- 新增簽章與 durable identity 全綁定的 QueryLogisticsTradeInfo/V5；取消 API 僅允許
  exact UNIMARTC2C，且只有 `1|OK` 是 terminal cancelled。
- 物流狀態採官方狀態表的單一映射；未知與退回中的非終態不猜。query 與 webhook 都在
  order serialization 內重驗 current active label，已取消／被替換的舊 label 只 ACK/no-op。
- 門市目錄快取 key 綁定 credential family、環境與 signer identity；stage→live 或帳號輪替
  立即 miss，stage dummy store 不會沿用到正式環境。

### 金流 authority

- QueryTradeInfo/V5 回應必須驗 CheckMacValue、MerchantID、MerchantTradeNo；paid 還要求
  TradeNo 與正整數 TradeAmt。缺欄或金額不符保持 frozen，零 lifecycle transition。
- 送出付款表單前，MerchantTradeNo/gateway/payment identity 必須 durable exact readback；
  明確 pre-send 拒絕與 provider-effect 後不確定結果使用不同 typed outcome。

## 0.2.13（未發布）

### 修正（stage 實測驅動；FINDINGS-STAGE-2026-08-13）

- **門市目錄解得動真實的 GetStoreList 形狀**。綠界的回應是
  `StoreList[].{CvsType, StoreInfo[]}` 兩層巢狀（stage 實測），0.2.12 的
  parser 把群組元素當門市列 → 永遠解出空清單 → 所有選店恆為
  `store_verified=0`。攤平巢狀後 canonical 名稱地址開始生效；並新增
  「RtnCode!=1 不得快取空清單」守門。
- **數字錯誤碼開頭的同步拒絕歸為明確拒絕**。官方的同步拒絕除了
  `0|ErrorMessage` 還有 `10500040|商品金額範圍為1~20000元` 這種
  **錯誤碼開頭**的形狀（stage 實測）。0.2.12 只認 `0|`，錯誤碼開頭的會
  落到 indeterminate——安全但把常見欄位錯誤都變成人工裁決。現在
  成功只有 `1|`，其餘數字前綴＝provider_failed；完全認不出的形狀
  仍是 indeterminate。
- **門市目錄接上 production**（此前只有測試會呼叫 `refresh()`，安裝後快取
  永遠不會建立）：`register_cron()` 掛 twicedaily 排程（首跑 +60 秒）；
  選店查不到 canonical 時排 60 秒後的單發補抓——單發用**獨立 hook**
  （`…_soon`）去重，與週期事件共用 hook 會被 `wp_next_scheduled()`
  永遠擋住，補抓一次都排不進去。
- **GetStoreList 請求補簽 `CheckMacValue`**（官方契約必填；先前 stage 實測
  通過是測試腳本自己簽的，production 未簽正式環境會被打回）。
- **通路綁定**：多通路回應只攤平 `CvsType` 等於請求通路的群組。不同通路
  可能有同號門市，不綁定會把別家通路的門市名掛在這家的號碼上並標成
  canonical。
- **快取寫入以「寫後讀回逐位比對」為準**：`set_transient()` 回傳值不可靠
  （值相同回 false），只比筆數又會被「舊快取剛好同筆數」騙過——寫入失敗
  時 `refresh()` 回 0，不把殘留的舊門市冒充成新目錄。
- **總開關 gating**：provider 整個停用後，目錄排程不再對綠界發任何 HTTP
  （`refresh_enabled_channels()` 改走「總開關 × 方法旗標」的合成 gate；
  殘留的方法旗標不再足以觸發請求），`register_cron()` 在停用時同時清掉
  既有排程，停用的站不會一直醒來。
- 修 `HttpFormClient::parse_body()` 對 JSON 回應丟 PHP warning 的根因
  （JSON body 早退＋scalar-safe 映射，附零 warning 常設守門測試）。

## [0.2.12] - 2026-08-13

物流專用版（shipping-only），自 `v0.2.10` 重新實作。**不含**信用卡退刷、退款授權、
CLI 退款、payment detail CAS，也不要求核心 2.57.0——搭配核心 2.56.9 即可。

（`0.2.11` 已被 map-only 分支占用，故版號直接進到 `0.2.12`。）

### Added

- **11 個獨立的物流方式**，每一個都有自己的 `method_id`、啟用開關、運費、免運門檻
  與 wire 欄位：全家（B2C／C2C）、7-ELEVEN（B2C／C2C）、萊爾富（B2C／C2C）、
  7-ELEVEN 冷凍（B2C）、黑貓宅配常溫／冷藏／冷凍、中華郵政。
  超商 B2C 與 C2C 使用不同 subtype 與營運流程；實際可用服務及憑證組合以綠界後台
  對該 MerchantID 的開通能力為準。C2C 另有專屬寄貨／驗證碼與部分退貨門市欄位。
- `EcpayShippingCatalog`：物流方式的**單一事實來源**。manifest、類別註冊、後台
  清單與存檔、啟用清單、電子地圖 subtype、送單欄位、回呼驗證、封裝與測試矩陣全部
  由它導出。先前這份清單散在七個地方各寫一份，漏一處的症狀不是「方式不見了」，
  而是**它半開著**——後台勾得到但註冊不進去、地圖開得起來但送單 subtype 對不上。
- 後台每個 C2C 方式各有**自己的**退貨門市代號輸入欄位；中華郵政有包裹預設重量欄位。
  未填寫時該方式無法啟用（不是等到出貨那天才失敗）。

### Fixed

- **物流狀態 callback 進入核心的訂單級 advisory serialization**。不同簽章的狀態通知
  不會再同時讀到同一個舊狀態、各自通過 pipeline 後由較舊事件最後覆寫；鎖內會重查
  label 綁定、丟掉鎖前 order cache，且 advisory lock release 不確定時不 ACK。
- **認領門市選擇時以伺服器保存的 tuple 覆寫訂單，並讀回確認**。結帳請求不能再
  改寫 token 內的門市名稱與地址；寫入回 false 或 silent no-op 都會讓結帳失敗。
  官方 map response 本身沒有簽章，所以查不到 canonical directory 時名稱／地址只
  標成 `store_verified=0` 的顯示 hint，不宣稱是供應商驗證資料；建單 wire 使用店號。
- **物流通知在 `SHOW TABLES` 查不動時回 503**。先前把查詢失敗讀成「表不存在」，
  於是走到「不是我們的單」→ ACK，而 ACK 不可逆。
- **pipeline 拒絕遲到／亂序的通知時，`payment_detail` 的狀態投影也不再被覆寫**
  （先前只擋了物流單那一側）。憑據類欄位仍然補上——它們是補齊，不是倒退。
- **headless 訪客的購物車讀 `X-YS-Guest-Token`**（能力自核心 2.56.7 引入；本版最低
  核心因物流 authority 的 migration serialization 修復而提升至 2.56.9）。前端在另一個
  origin 時沒有我方 cookie，先前會被當成空車，於是所有物流方式都「不受商品限制」。
- **門市選擇憑證的擁有者改由電子地圖那一刻決定**（回呼只能複製，不得重算）。
  綠界選店頁以跨站 browser POST 回到 callback，而購物車 cookie 是
  `SameSite=Lax`——跨站 POST 不會帶。在回呼裡重算身分，訪客一律算出空字串，
  於是簽出一張「無法識別擁有者」的憑證：顧客帶著它回到結帳頁，反而被自己的守門
  擋下來。這不是攻擊情境，是**正常流程 100% 失敗**。身分現在在同源的地圖請求裡
  算好、存進 map session；算不出身分時直接不開地圖（讓顧客選完門市才失敗，
  善後成本高得多）。headless 前端在另一個 origin 時沒有我方 cookie，訪客身分
  改以核心既有的 `X-YS-Guest-Token` 判定。
- **跨 origin headless 選店改成一次性 result-code exchange**。callback 不再要求另一個
  origin 去讀 WordPress origin 的 localStorage；它只向 allowlisted `return_url` 帶一個
  32 字元 code，前端用同一 principal 到 `/ecpay/store-result` 提領一次。SDK 同時改用
  absolute `apiBase`、`credentials: include`，並提供 guest token／WP nonce、result claim
  與 checkout helpers。
- **結帳驗證只驗不消耗，憑證在訂單成立那一刻才認領**。先前在欄位驗證裡就把憑證
  刪掉了——而驗證會因為**其他欄位**（電話格式、地址沒填）整批失敗，顧客照著錯誤
  訊息補好再送出，卻被告知「請重新選擇門市」，而他從頭到尾沒動過門市。
  一次性與原子性不變（仍以 `delete_transient()` 的回傳值認領），兩個併發的結帳
  依舊只有一個能用掉那次選店。
- **電子地圖的付款方式改為驗值，不只驗欄位存在**。先前只檢查 key 有沒有送，於是
  空字串、未註冊的金流、以及「貨到付款 × 不支援代收的物流方式」三種都會過，
  而且全部被靜默當成 `IsCollection=N`。最後那一種最傷：顧客選了貨到付款，地圖卻用
  「不代收」去篩門市，他選得到一個不支援代收的門市，結完帳，送單那天才被綠界拒絕。
- **物流通知在 label 尚未落盤時回 503，而不是 ACK 掉**。建單的順序是
  「送出 → 收到回應 → 才 INSERT label」，通知完全可能在那個 INSERT 之前抵達
  （回應遺失、本地落盤失敗的那些單尤其如此——而那正是最需要後續通知的情況）。
  分辨的依據是建單授權：`MerchantTradeNo` 在送出**之前**就落盤，查得到就代表這一單
  確實是我們發出去的，只是 label 還沒寫進來。查不到才是真的不干我們的事。
- **物流通知先讓 pipeline 決定，狀態才寫得下去**。順序反過來的話，遇到一則遲到或
  亂序的通知就會：label 已經被改成「配送中」，pipeline 才說「已取貨不能倒退」而拒絕
  ——訂單說已取貨、label 說配送中，兩邊各說各話，而我們還回了 `1|OK` 讓對方不要再送。
- **傳輸層失敗一律回 `indeterminate`**：逾時、連線中斷、非 2xx、簽章驗不過、
  回應缺必要欄位都不是「明確失敗」——只證明我們不知道。只有綠界簽章驗過且明白
  回報拒絕才是 `provider_failed`。先前一律壓成沒有 outcome 的失敗，呼叫端會預設
  終局失敗而放行下一次建單。
- **門市選擇憑證改綁精確的付款方式**（不再只比代收模式 N/Y）：用信用卡選的門市
  不能拿去給另一個非代收金流用。
- **訪客的憑證也綁身分**：登入者綁 user id、訪客綁購物車 session；兩邊都算不出
  身分時一律拒絕（正常結帳一定有購物車 session）。
- **一次性消耗改為原子認領**：先 `get` 再 `delete` 的寫法會讓兩個併發的結帳同時
  通過；現在以 `delete_transient()` 的回傳值認領，搶不到的那一個被拒絕。
- **中華郵政重量：明確傳入 `<= 0` 也 fail-closed**，不再退回後台預設值。
  後台預設值只在呼叫端**根本沒提供**這個欄位時才用（核心現在只在算得出正的重量時
  才帶，讀取失敗帶 `null`，商品沒重量則不帶）。
- **物流通知的追蹤碼只取 `BookingNote`**：不再退回 `AllPayLogisticsID`。
  顧客拿物流編號去物流商網站是查不到的，而客服看到「有追蹤碼」就不會再追。
- **通知在全部寫入 durable 之後才 ACK**：訂單更新後讀回來確認，pipeline 的
  persistence 失敗回 503。
- **`ReturnStoreID` 依官方規格修正**：它是**選填**，而且**僅 7-ELEVEN C2C
  （UNIMARTC2C）適用**，未設定時綠界會退回原寄件門市。先前兩件事都搞錯——對全家／
  萊爾富送出一個它們不吃的欄位，又因為沒填就不讓方式啟用（那是一個完全合法的設定）。
- **建單成功必須帶回非空的 `AllPayLogisticsID`**（11 個方法皆然），且回傳的
  `provider_trade_no` 只認它，不得 fallback 到 `MerchantTradeNo`。
- **特店交易編號改由核心的建單授權提供**（送出前已落盤），requester 不再自己編；
  缺值或超過 20 字元一律中止。
- **中華郵政重量全面 fail-closed**：核心回報讀取失敗（`null`）、值 ≤ 0、
  或超過 20 公斤都中止建單，**不再 clamp 成 20**。悄悄把 25 公斤改成 20 公斤送出去，
  綠界收下的是一張運費算錯、到門市才被退的單，而系統這邊看起來一切正常。
  後台輸入超出範圍時視同未填（該方式因此無法啟用，錯誤是看得見的）。
- **物流通知在資料庫失敗時不再 ACK**。`find_label()` 改為 typed 結果，把「確定不是
  我們的單」與「資料庫讀不動」分開；讀取或寫入失敗一律回 503 讓綠界重送，全部寫入
  durable 之後才回 `1|OK`。ACK 不可逆——回了 OK，那筆狀態就永遠遺失了。
- **取消回 typed `unsupported`**（不是 `false`），並接受陣列 context。本版未實作綠界
  的取消 API；回 `false` 會讓核心的重新取單／換門市把它讀成「可以重建」，而綠界那邊
  的舊單還活著。
- **門市選擇改為伺服器端綁定**：選店回呼發出一張不透明的 token，權威資料（擁有者、
  購物車 scope、物流方式、subtype、門市、代收前提）全部留在伺服器；結帳時由伺服器
  消耗並逐項比對，付款方式 N→Y／Y→N、換方式、竄改門市代號、重複使用都會被拒絕並
  要求重選。先前整包資料放在 localStorage 由前端送回，「這次選店的代收前提」是一個
  可竄改的欄位，等於沒有守門。headless SDK 的 `requestStoreMapForm()` 也改為必須帶
  付款方式，並提供 `selectionToken()` 與 `selectionTokenField`。
- **bootstrap 加上核心版本與能力／schema gate**：核心低於 2.56.9、缺少建單授權 API、
  或物流 schema 未就位時**一個 hook 都不掛**，只顯示後台提示。「先發核心再發本外掛」
  是流程約定，不能取代 runtime gate。
- **貨到付款不再由後台開關決定**。`IsCollection` 改由**訂單實際的付款方式**決定
  （`ys_ec_cod` → `Y`，其餘 → `N`）。先前 `supports_cod()` 讀一個後台設定並直接
  當成 wire 值，只要業主打開它，**線上已刷卡付完的訂單也會送出代收**，顧客到門市
  取貨時被再收一次錢。`supports_cod()` 現在只表示「這個通路能不能代收」這個能力，
  供核心決定貨到付款要不要出現在結帳頁。訂單缺 `payment_method` 時中止建單——
  缺欄位不是 `false`，是無法證明。
- **C2C 退貨門市改為每個方式一把 key**，並補上後台輸入與儲存。先前所有 C2C 共用
  一個隱藏設定且後台沒有任何入口：業主無從填起，送單必然失敗；就算手動塞進資料庫，
  全家的退貨門市也會被 7-ELEVEN 拿去用。
- **寄件憑據完整回傳給核心落盤**：`CVSPaymentNo`（寄貨編號）與 `CVSValidationNo`
  （7-ELEVEN 驗證碼）分開回傳，不再混進 tracking。回應缺少該方式「沒有它就出不了貨」
  的欄位時視為建單失敗。
- **列印端點依通路決定**。C2C 有各超商專屬的列印 API 且必須帶寄貨編號（7-ELEVEN
  還要驗證碼），舊版一律打 B2C 的 `printTradeDocument`——C2C 因此印不出託運單。
- **中華郵政的欄位改對**：補上綠界規定必填的 `GoodsWeight`，並停止送出官方明載
  「請忽略」的 `Temperature`／`Distance`／`Specification`／`ScheduledDeliveryTime`。
- **7-ELEVEN 家族補上 `CollectionAmount`**（綠界載明 UNIMART／UNIMARTC2C／
  UNIMARTFREEZE 必填，缺了建單失敗）。
- **選店回呼的綁定改為必填**。`MerchantTradeNo` 與 `LogisticsSubType` 先前寫成
  「有傳才比」——不送那個欄位就自動通過，等於可以把 B2C 的選店結果掛到 C2C 的
  session 上。現在缺欄位一律拒絕。
- **物流狀態通知綁定到具體那一張物流單**：先以 (provider, 物流編號) 找出該列，
  再逐項驗 `MerchantTradeNo`／`LogisticsSubType`／物流方式，最後才以主鍵更新。
  舊版以 (order_id, provider_trade_no) 當更新條件，同一張訂單有多張單時可能一次
  改到不只一列。
- **建單簽章驗證不再把自家的合成欄位算進去**。`_status_prefix` 是解析
  `1|Key=Val&…` 回應時我們自己加的，綠界從未送過它；把它丟進 CheckMacValue 會讓
  每一筆帶前綴的回應都驗不過——症狀是建單其實成功了，本地卻判定簽章失敗，
  於是物流單變成孤兒。
- **特店交易編號不再含時間**。舊版以 `substr(time(), -6)` 當尾碼，同一張訂單每重試
  一次就在綠界那邊產生一張新的物流單。改由（訂單編號 × 物流方式 × 第幾次建單）
  穩定導出。
- **電子地圖補上商品物流允許清單守門**（與核心結帳共用同一份述詞，fail-closed），
  並拒收 `order_id` 參數。
- 缺收件門市代號時中止建單——綠界明載門市代號必須來自電子地圖，不可手填猜測。

### Notes

- 綠界官方 API skill（V3.2）與官方 PHP SDK 列出的 C2C subtype 只有
  `FAMIC2C`／`UNIMARTC2C`／`HILIFEC2C`／`OKMARTC2C`，**沒有冷凍 C2C**。
  因此 7-ELEVEN 冷凍只提供 B2C；自創一個未載明的 subtype 只會讓送單被綠界拒絕。
- 逐 subtype 的代收支援矩陣官方文件未載明。7-ELEVEN 冷凍與中華郵政採 fail-closed
  （不開放代收），待以綠界合約內容確認後再放行。

## [0.2.10] - 2026-07-28

### Fixed

- Stop the bundled YS Hub Client library from registering an invalid
  WooCommerce HPOS declaration from its vendor path.
