<?php
declare(strict_types=1);

/** 給顧客與店家看的句子：先寫這次實際發生什麼（有沒有送出、款項怎麼了），再寫下一步。
 * 不寫「無法確認」、不叫人等、不叫店家聯絡技術支援。扣款或退款可能已經送出時，不寫沒有扣款／沒有退款，也不引導再付或再退一次。
 *
 * Run: php tests/regression/v106_payment_shipping_wording_contract.php
 */

$root = dirname( __DIR__, 2 );
$pass = 0;
$fail = 0;
$check = static function ( string $label, bool $ok, mixed $context = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS {$label}\n";
		return;
	}
	++$fail;
	echo "FAIL {$label} -- " . json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
};

/** 取出字串常值與 HTML 文字，註解不算。 */
$literals = static function ( string $path, string $skip = '' ) use ( $root ): array {
	$source = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/' . $path ) );
	if ( '' !== $skip ) {
		$source = (string) preg_replace( $skip, 'x(', $source );
	}
	$found  = [];
	if ( str_ends_with( $path, '.js' ) ) {
		preg_match_all( '~//[^\n]*|/\*.*?\*/|\'(?:\\\\.|[^\'\\\\\n])*\'|"(?:\\\\.|[^"\\\\\n])*"~su', $source, $tokens );
		foreach ( $tokens[0] as $token ) {
			if ( '/' !== $token[0] ) {
				$found[] = substr( $token, 1, -1 );
			}
		}
		return $found;
	}
	foreach ( token_get_all( $source ) as $token ) {
		if ( ! is_array( $token ) ) {
			continue;
		}
		if ( T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
			$found[] = substr( $token[1], 1, -1 );
		} elseif ( in_array( $token[0], [ T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ], true ) ) {
			$found = array_merge( $found, explode( "\n", $token[1] ) );
		}
	}
	return $found;
};

// 種類：not_sent＝確定沒有送出；maybe_sent＝付款、扣款或退款可能已經送出；label_sent＝建單要求已經送出；store_check＝要由本店核對；plain＝沒有動到款項，或只說明綠界回了什麼。
$copies = [
	// 付款頁與結果頁
	[ 'plain', 'src/Api/EcpgPaymentController.php', 1, '這張訂單目前的狀態不能付款，這個頁面沒有送出付款。請到訂單頁查看訂單狀態。' ],
	[ 'plain', 'src/Api/EcpgPaymentController.php', 1, '沒有讀到付款資料' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請按「回到結帳」重新開啟付款頁。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 3, '這次沒有讀到這筆訂單的付款資料，也沒有送出付款。請重新整理頁面，再付款一次。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '這次沒有送出付款，也沒有扣款。請重新整理頁面，再付款一次，或改用其他付款方式。' ],
	[ 'plain', 'src/Api/EcpgPaymentController.php', 1, '這次付款沒有完成。請重新付款，或改用其他卡片。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 2, '付款要求已經送出，但還沒有收到綠界的付款結果。請不要重複付款，請到訂單頁查看付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 1, '付款要求已經送出。請不要重複付款，請到訂單頁查看付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 2, '付款要求已經送到綠界，但本站還沒有收到付款完成的通知。請不要重複付款，請到訂單頁重新整理，查看付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 1, '綠界要求 3D 驗證，但驗證頁沒有開啟。請不要重複付款，請到訂單頁查看付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 1, '頁面沒有收到回覆。請重新整理頁面，查看這筆訂單的付款狀態，不要重複付款。' ],
	[ 'plain', 'src/Api/EcpgPaymentController.php', 1, '沒有讀到付款結果' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 1, '這個頁面沒有讀到綠界的付款結果。請不要重複付款，請到訂單頁查看這筆訂單的付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpayPaymentController.php', 1, '這個頁面沒有讀到綠界的付款結果。請不要重複付款，請到訂單頁查看這筆訂單的付款狀態。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 1, '已經收到綠界送回的資料，這次沒有更新訂單的付款狀態。請不要重複付款，請到訂單頁查看付款狀態。' ],
	[ 'store_check', 'src/Api/EcpgPaymentController.php', 1, '綠界送回了付款結果，但本站找不到對應的訂單，這筆款項要由本店核對。請不要重複付款，並聯絡本店，提供訂單編號或綠界交易編號。' ],
	// 重新付款
	[ 'store_check', 'src/Payment/EcpayPaymentAttempt.php', 2, '這張訂單先前的綠界付款紀錄讀不出來，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。' ],
	[ 'store_check', 'src/Payment/EcpayPaymentAttempt.php', 1, '綠界回報這張訂單先前有一筆付款成功，要先由本店核對這筆款項。請不要另外再付款，並聯絡本店。' ],
	[ 'store_check', 'src/Payment/EcpayPaymentAttempt.php', 1, '這張訂單的綠界付款紀錄筆數已達上限，要先由本店核對，才能重新付款。請聯絡本店，並提供訂單編號。' ],
	[ 'store_check', 'src/Payment/EcpayPaymentAttempt.php', 1, '這張訂單的綠界繳費資料不完整，或和訂單內容不符，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。' ],
	[ 'store_check', 'src/Payment/EcpayPaymentAttempt.php', 1, '這筆綠界付款已經記在先前的付款紀錄裡，要先由本店核對，才能重新付款。請不要另外再付款，並聯絡本店。' ],
	// 結帳送出
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 2, '這次沒有建立綠界付款，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 2, '綠界金流設定不完整，付款沒有送出，也沒有扣款。請改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '沒有讀回這次的付款資料，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' ],
	// 退款與查單
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這張訂單沒有記錄建立付款時的綠界環境與商店代號（0.3.0 之前建立的付款），這次沒有送出退款。請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界的交易查詢沒有得到可以採用的結果，這次沒有送出退款。查詢時的訊息：%s請重新整理頁面，看過退款紀錄後再操作一次，或到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有查到這筆交易的關帳狀態，這次沒有送出退款。查詢時的訊息：' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '請重新整理頁面，看過退款紀錄後再操作一次，或到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這張訂單先前有一筆退款還沒有記下結果（請求 %s），本單退款已凍結，這次沒有送出退款。請到綠界後台核對先前那一筆退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界後台已經完成這筆退款（或取消授權）時，請主機管理者執行 %s；沒有完成時，把指令裡的 paid 改成 aborted 再執行。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界後台已經完成這筆退款（或取消授權）時，請主機管理者執行 %1$s。沒有完成時不能記成 aborted（本站這筆已記成完成），請主機管理者執行 %2$s 查看紀錄。' ],
	[ 'plain', 'src/Payment/CoreRefundAuthorization.php', 1, '請求編號格式不對，請主機管理者到綠界後台核對後再處理。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '這次的退款要求沒有送到綠界，請主機管理者再執行 %s。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '這次的退款要求沒有送到綠界，但這次的' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '向綠界送出退款要求時，沒有收到可以採用的結果，請不要再退一次。本單退款已凍結，請到綠界後台核對這筆退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '向綠界送出退款要求時，沒有收到可以採用的結果：' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這次沒有送出退款（動作 %1$s）。%2$s' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界沒有接受這次退款（動作 %1$s，RtnCode %2$s）。%3$s請到綠界後台核對這筆交易後再操作一次，或直接在綠界後台處理退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆退款成功，但回覆的交易編號（TradeNo）空白或和這張訂單不符。本單退款已凍結，請到綠界後台核對這筆退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有得到綠界的查詢結果。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆的檢查碼（CheckMacValue）沒有通過核對。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆的內容格式不對。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆的訂單編號（MerchantTradeNo）和這次查詢不符（回覆 %s）。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界的回覆沒有交易編號（TradeNo）。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆的交易編號（TradeNo）和這張訂單不符（回覆 %s）。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆退款成功，但回覆的交易編號（TradeNo）空白或和這張訂單不符。退款要求已經送到綠界，請不要再退一次。本單退款已凍結，請到綠界後台核對這筆退款。' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 2, '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出查詢。請到綠界設定頁確認已儲存，再重新操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 2, '查詢綠界時設定正在儲存，所以這次沒有送出查詢。請重新操作一次。' ],
	// 取消關帳之後的第二步也會用到這兩句，前一步可能已經生效，所以只說「這一步」，也不叫人再退一次。
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這一步沒有送到綠界。請到綠界設定頁確認已儲存，再看這張訂單的退款紀錄。' ],
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '送出退刷時綠界設定正在儲存，所以這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 1, '綠界金流設定不完整，或這張訂單沒有綠界訂單編號，這次沒有送出查詢。請到綠界設定頁核對商店代號、HashKey 和 HashIV。' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 1, '綠界金流設定不完整，這次沒有送出查詢。請到綠界設定頁核對商店代號、HashKey 和 HashIV。' ],
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '綠界金流設定不完整，這一步沒有送到綠界。請到綠界設定頁核對商店代號、HashKey 和 HashIV，再看這張訂單的退款紀錄。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 3, '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「%s」。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆 HTTP %d，沒有讀到查詢結果。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界的回覆沒有檢查碼（CheckMacValue），或檢查碼核對不符，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆的商店代號或訂單編號和這次查詢不符，或沒有付款狀態，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆這筆交易已付款，但沒有附可以使用的交易編號或金額，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆 HTTP %d，沒有讀到關帳資料。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回報這次關帳查詢沒有成功。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆的關帳資料不完整，或授權單號、金額和這筆交易不符，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆的關帳明細裡有一筆金額格式不對，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界的回覆裡沒有關帳狀態。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆的關帳狀態是「%s」，本站沒有對應的退款方式。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆 HTTP %d，沒有讀到退款結果。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界的回覆裡沒有結果代碼（RtnCode），沒有讀到退款結果。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界回覆的商店代號、訂單編號或交易編號空白，或和這筆退款不符，這份回覆沒有採用。' ],
	[ 'plain', 'src/Payment/EcpayPaymentClient.php', 1, '綠界沒有附上原因。' ],
	// 查單對帳
	[ 'not_sent', 'src/Payment/EcpayPaymentReconciler.php', 1, '這張訂單沒有綠界訂單編號，沒有送出查詢。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '沒有得到綠界的查詢結果。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '綠界回覆這筆交易已付款。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '綠界回覆這筆交易沒有成立，顧客沒有完成付款（TradeStatus 10200095）。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '綠界回覆這筆 ATM、超商代碼或條碼繳費還沒有付款。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '綠界回覆有這筆交易，但還沒有付款。' ],
	[ 'plain', 'src/Payment/EcpayPaymentReconciler.php', 1, '綠界回覆的付款狀態是「%s」，本站沒有對應的處理方式。' ],
	[ 'not_sent', 'src/Payment/EcpgPaymentReconciler.php', 1, '這張訂單沒有可用的綠界訂單編號，沒有送出查詢。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 2, '沒有得到綠界的查詢結果。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆的商店代號或訂單編號和這張訂單不符，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆的金額和這張訂單的付款金額對不上，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆這筆交易已付款，但沒有附交易編號，這次查詢結果沒有採用。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆這筆交易已付款。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆有這筆交易，但還沒有付款。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界的回覆裡沒有付款狀態。' ],
	[ 'plain', 'src/Payment/EcpgPaymentReconciler.php', 1, '綠界回覆的付款狀態是「%s」，本站沒有對應的處理方式。' ],
	// 續約扣款與站內付回呼
	[ 'maybe_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '綠界接受了這次續約扣款要求，但回覆裡沒有完整的已付款資料（交易編號、金額、付款狀態），或要求 3D 驗證。請不要再次扣款，請到綠界後台核對這筆扣款。' ],
	[ 'maybe_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '綠界要求 3D 驗證，這筆續約扣款沒有收到付款完成的結果。請不要再次扣款，請到綠界後台核對這筆扣款。' ],
	[ 'maybe_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '向綠界送出續約扣款要求時，沒有收到可以採用的付款結果。請不要再次扣款，請到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Admin/EcpayRenewalAdmin.php', 1, '本站已經記下要送出這次續扣，但還沒有記下付款結果。請先向綠界查詢：綠界回覆已付款才會補記，不會再次扣款。查不到付款結果時，請到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回覆的 TransCode 格式不對，沒有讀到處理結果。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回覆的 RtnCode 格式不對，沒有讀到處理結果。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回報這筆交易還沒有付款結果（RtnCode 10300066）。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「' ],
	[ 'plain', 'src/Ecpg/EcpgAesCodec.php', 1, 'HashKey 和 HashIV 必須各是 16 個字元，請到綠界設定頁核對。' ],
	[ 'plain', 'src/Ecpg/EcpgSettlement.php', 1, '綠界回報這筆交易還沒有付款結果（RtnCode 10300066）。' ],
	[ 'plain', 'src/Ecpg/EcpgSettlement.php', 1, '向綠界查單沒有得到這筆交易的最後結果（查詢沒有成功、處理中或還沒有付款），這次沒有更新訂單。' ],
	[ 'plain', 'src/Ecpg/EcpgSettlement.php', 1, '綠界已收款，但訂單已結束。請到綠界後台核對這筆款項。' ],
	[ 'plain', 'src/Ecpg/EcpgSettlement.php', 1, '綠界已收款，但沒有套用到這張訂單；已留記錄與訂單備註。請到綠界後台核對這筆款項。' ],
	// 綠界有回訊息時附上原文，並註明是綠界回覆的內容
	[ 'plain', 'src/Support/HttpFormClient.php', 1, '綠界回覆的內容：「%s」（RtnCode %s）。' ],
	[ 'plain', 'src/Support/HttpFormClient.php', 1, '綠界回覆的內容：「%s」。' ],
	// 物流單
	[ 'plain', 'src/Support/HttpFormClient.php', 1, '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「%s」。請到綠界後台查看這張訂單的物流單。' ],
	[ 'plain', 'src/Support/HttpFormClient.php', 1, '綠界回覆 HTTP %d，沒有讀到處理結果。請到綠界後台查看這張訂單的物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '綠界沒有建立這張物流單，也沒有附上原因。' ],
	[ 'label_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '建單要求已經送出，但綠界的回覆沒有通過檢查碼（CheckMacValue）核對。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' ],
	[ 'label_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '建單要求已經送出，但綠界回覆的訂單編號和這次送出的不符。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界沒有提供這個物流方式的線上取消，這次沒有送出取消請求。請到綠界後台處理這張物流單。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '這張物流單缺少取消要用的編號（綠界物流編號、寄貨編號、驗證碼或訂單編號），或記錄的物流方式不符，這次沒有送出取消請求。請到綠界後台處理這張物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界已經取消這張物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界沒有取消這張物流單，也沒有附上原因。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界沒有取消這張物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '取消請求已經送出，但綠界的回覆不是取消成功，也不是明確拒絕。請到綠界後台查看這張物流單有沒有取消。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '這張物流單缺少查詢要用的編號（綠界物流編號或訂單編號），或記錄的物流方式不符，這次沒有送出查詢。請到綠界後台查看這張物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界的查詢回覆沒有通過檢查碼（CheckMacValue）核對，這次查到的內容沒有採用。請重新查詢一次，或到綠界後台查看這張物流單。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界回覆的編號或物流方式和這張物流單不符，或沒有貨態，這次查到的內容沒有採用。請到綠界後台查看這張物流單。' ],
	// 列印
	[ 'plain', 'src/Api/EcpayPrintController.php', 1, '目前的帳號沒有列印物流單的權限。請改用有權限的管理員帳號登入後再列印。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 1, '列印網址不完整，沒有送出列印。請回訂單頁重新按列印。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 1, '這份列印資料已經用過或過期，沒有送出列印。請回訂單頁重新按列印。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 1, '這個綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），沒有送出列印。請到綠界設定頁核對物流方式。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 2, '列印途中綠界設定正在儲存，或資料庫連線有變動，沒有送出列印。請回訂單頁重新按列印。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 1, '這份列印資料和目前的綠界物流設定（商店代號、金鑰或測試／正式環境）不符，沒有送出列印。請回訂單頁重新按列印。' ],
	[ 'not_sent', 'src/Api/EcpayPrintController.php', 1, '列印網址不是綠界的物流主機，沒有送出列印。請回訂單頁重新按列印。' ],
	// 選店
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 2, '綠界送回的門市資料沒有通過驗證，這次沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的資料不存在、已經用過或過期。請回到原本的頁面查看取貨門市；沒有帶入就重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的資料不完整或內容不符，沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '目前登入的會員和開始選店時不同，這次沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的資料不完整，沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這個取貨方式目前不能用，這次沒有選到門市。請回到原本的頁面，改選其他物流方式。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '綠界送回的資料沒有門市編號，這次沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的結果已經處理過。請回到原本的頁面查看取貨門市；沒有帶入就重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 2, '門市選擇沒有存成功，這次沒有選到門市。請回到原本的頁面，重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 9, '綠界門市選擇' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '付款方式改成貨到付款，請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '付款方式從貨到付款改成其他方式，請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這個物流方式不支援貨到付款，這次沒有採用。請改選其他物流方式，或改用其他付款方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '這個物流方式不支援貨到付款，這次沒有採用。請改選其他物流方式，或改用其他付款方式。' ],
	[ 'plain', 'src/Plugin.php', 3, '物流收件資料沒有處理完成，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的物流收件資料不完整或內容有變動，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' ],
	[ 'plain', 'src/Plugin.php', 2, '物流方式或付款方式的資料不完整，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '開啟選店頁的次數已達上限，這次沒有開啟；1 分鐘後可以再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 2, '這次沒有讀到訂閱資料，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '讀取選店結果的次數已達上限，這次沒有讀取；1 分鐘後可以再操作。' ],
	[ 'plain', 'src/Plugin.php', 1, '帶入已儲存的門市時發生錯誤，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 1, '這次沒有讀到付款方式，選店頁沒有開啟。請重新整理頁面後再選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 1, '本站的門市資料裡沒有這間門市，這次沒有帶入。請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 1, '目前的登入狀態和已儲存門市的會員不相符，這次沒有帶入門市。請重新登入後再選一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 1, '門市選擇沒有存成功，這次沒有帶入門市。請重新整理頁面後再選一次，或重新選擇門市。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '這次選店沒有完成，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 2, '選店後要返回的網址不正確，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 2, '選店頁的資料不完整，這次沒有開啟綠界選店頁，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '綠界選店請求逾時，這次沒有開啟綠界選店頁，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '沒有讀到這筆已儲存的地址，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '帶入已儲存的門市逾時，取貨門市沒有變更。請重新整理頁面後再選一次，或重新選擇門市。' ],
	// 店家後台
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '這張訂單的查詢次數已達上限，這次沒有查詢綠界，訂單沒有變更。請到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '這次沒有產生查詢編號，沒有查詢綠界，訂單沒有變更。請重新整理訂單頁後再查詢一次。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '查詢前訂單資料已變更，或沒有收到查詢記錄寫入完成的回覆，這次沒有查詢綠界。請重新整理訂單頁後再查詢一次。' ],
	[ 'renewal', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '查詢之後，沒有收到查詢記錄寫入完成的回覆，這次沒有補記付款，也沒有重新扣款。請重新整理訂單頁後再查詢一次。' ],
	[ 'renewal', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '這次查詢沒有得到這筆扣款的付款結果，沒有補記付款，也沒有重新扣款。請到綠界後台核對這筆扣款，核對完成前請不要再次扣款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '沒有讀到這筆訂閱可以扣款的綁定信用卡，這次沒有送出扣款。請會員重新綁定信用卡，或改用人工付款。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '這次沒有儲存，設定沒有變更：另一個設定儲存，或綠界作業（建單、查詢、回呼、列印）正在使用這些設定。請重新整理頁面後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '這次沒有儲存，設定沒有變更：另一個設定儲存，或綠界作業（建單、查詢、回呼、列印）正在使用這些設定。請重新整理頁面後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '付款方式清單的資料格式不正確，綠界的金流方式設定目前不能儲存。請先到「金流設置」頁重新勾選需要的付款方式並儲存，再回來設定這一頁。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '付款方式清單的資料格式不正確，綠界的金流方式設定目前不能儲存。請先到「金流設置」頁重新勾選需要的付款方式並儲存，再回來設定這一頁。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '設定沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '設定沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	// 命令列
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '同步時讀不到 core 的退款請求，這次沒有同步' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, 'core 或 ecpay 的退款紀錄沒有可用的 amount，金額沒有比對，這次沒有同步' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, 'attempt 或訂單缺少識別碼，交易 fingerprint 沒有比對，這次沒有同步' ],
	// 改成事實加下一步，不寫內部用語：付款頁與退款
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '沒有取得付款代碼，這次沒有送出付款。請重新整理頁面，再付款一次。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 3, '這個付款頁不能再付款：找不到這張訂單、訂單目前的狀態不能付款，或付款頁已經換過。這次沒有送出付款，請到訂單頁查看訂單狀態。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '這張訂單沒有可以使用的 Email 或手機，付款沒有送出，也沒有扣款。請改用其他付款方式。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '這個付款頁已經換過，或訂單狀態有變更，這次沒有送出付款。請到訂單頁查看付款狀態。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '沒有收到綠界的付款代碼，付款沒有送出。請重新整理頁面，再付款一次。' ],
	[ 'maybe_sent', 'src/Api/EcpgPaymentController.php', 2, '這個付款頁不能再送出付款：這次付款已經在處理、付款頁已經換過，或沒有收到付款資料寫入完成的回覆。請不要重複付款，請到訂單頁查看付款狀態。' ],
	[ 'not_sent', 'src/Api/EcpgPaymentController.php', 1, '找不到這張已綁定的卡片，這次沒有送出付款。請改用其他卡片。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '找不到這張訂單，這次沒有送出退款。請回訂單列表重新開啟訂單。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這次退款沒有帶退款請求編號（refund_request_id），沒有送出退款。請重新整理訂單頁，再操作一次退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界信用卡的退款金額必須是大於 0 的整數（新台幣，不含小數），這次沒有送出退款。請修改退款金額後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款金額超過可退餘額（可退餘額 %s），這次沒有送出退款。請修改退款金額後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這次沒有讀到這張訂單的付款紀錄，沒有送出退款。請重新整理訂單頁再操作一次；還是一樣時，請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這張訂單的付款紀錄裡沒有綠界交易編號或綠界訂單編號，這次沒有送出退款。請到綠界後台查看這筆付款，在綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '目前的綠界設定和這張訂單付款時不同（付款時：%s／%s，目前：%s／%s），這次沒有送出退款。請把綠界設定改回付款時的環境和商店代號再操作一次，或到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有收到綠界授權單號（gwsr）寫入完成的回覆，這次沒有送出退款。請重新整理訂單頁再操作一次，或到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界的查詢回覆和這張訂單的付款紀錄裡都沒有授權單號（gwsr），這次沒有送出退款。請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這筆交易是%s，本站只會自動退一般信用卡的款項，這次沒有送出退款。請到綠界後台處理退款。（判斷依據：%s）' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這張訂單的付款紀錄沒有可用的實際請款金額，這次沒有送出退款。請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款金額超過實際請款金額（請款 %d 元），這次沒有送出退款。請修改退款金額後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這筆交易還沒有請款（已授權，或前次操作已取消），只能全額取消授權，這次沒有送出退款。請把退款金額改為全額再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '先前的退款紀錄標為完成，但沒有綠界回覆的退款交易編號，這次沒有送出退款。請到綠界後台核對這筆退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '（這筆退款先前已經完成，這次沒有重複送出）' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '先前的退款紀錄標為完成，但內容不完整（%s），這次沒有送出退款。請到綠界後台核對這筆退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這個退款請求編號先前已經有一筆紀錄，但金額或綠界交易資料和這次不同，這次沒有送出退款。請重新整理訂單頁，核對退款紀錄；要另外退款時，重新建立一筆退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 沒有這筆退款請求的紀錄，這次沒有送出退款。請重新整理訂單頁，從訂單頁重新操作退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 記錄的這筆退款不是綠界信用卡的退款，這次沒有送出退款。請重新整理訂單頁，核對這張訂單的付款方式和退款紀錄。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款金額和 YS CART 記錄的不同，這次沒有送出退款。請重新整理訂單頁，核對退款紀錄後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 記錄的這筆退款狀態是「%s」，不是正在送出（submitting），這次沒有送出退款。請重新整理訂單頁，看過退款紀錄後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '付款紀錄裡的綠界交易資料和開始退款時讀到的不同（%s），這次沒有送出退款。請重新整理訂單頁，核對付款紀錄和退款紀錄後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 退款紀錄的「%s」欄位格式不對，這次沒有送出退款。請先到綠界後台核對這張訂單有沒有退款，再處理這筆退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 退款紀錄的金額不是整數，這次沒有送出退款。請先到綠界後台核對這張訂單有沒有退款，再處理這筆退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 已經把這筆退款記為處理完成，這次沒有送出退款。請重新整理訂單頁，查看退款紀錄。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, 'YS CART 已經記下這筆退款由綠界完成，這次沒有送出退款。請重新整理訂單頁，查看退款紀錄。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '這是只記在訂單上、不經過綠界的退款，這次沒有送出退款。要退回信用卡時，請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款金額超過剩餘可退額度（已退 %d 元／請款 %d 元），這次沒有送出退款。請修改退款金額後再操作一次。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有收到這筆退款紀錄寫入完成的回覆，這次沒有送出退款。請重新整理訂單頁，看過退款紀錄後再操作一次。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界已經接受 %s，但沒有收到下一步（%s）送出前紀錄寫入完成的回覆，所以下一步沒有送到綠界。請不要再退一次。本單退款已凍結，請到綠界後台核對這筆交易。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有收到退款送出前紀錄寫入完成的回覆，這次沒有送出退款。請重新整理訂單頁，看過退款紀錄後再操作一次。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款部分完成：綠界已經接受 %s，但 %s 沒有完成。請不要再退一次。本單退款已凍結，請到綠界後台核對這筆交易。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '退款步驟和這次算出的不同（紀錄 %s／這次 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '完成的步驟和計畫不同（完成 %s／計畫 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有步驟紀錄，或步驟紀錄格式不對' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '缺少第 %d 步（%s）的紀錄' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '第 %d 步的紀錄不符（紀錄 %s／計畫 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '第 %d 步的紀錄缺少 %s' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有綠界回覆的退款交易編號（response_trade_no）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '%s（退款開始時沒有值）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 2, '%s（退款開始時 %s／現在 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, 'charged_amount（退款開始時 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, 'charged_amount（退款開始時 %d／現在 %s）' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有值或格式不對' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有收到退款結果寫入完成的回覆，請不要再退一次。本單退款已凍結，請到綠界後台核對這筆退款。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '分期或紅利資料格式不對的交易' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '這些欄位不是 0 或正整數：' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有分期資料的交易' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '訂單付款紀錄和綠界的交易查詢都沒有 stage 欄位' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有紅利折抵資料的交易' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '訂單付款紀錄和綠界的交易查詢都沒有 red_* 欄位' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '沒有付款方式資料的交易' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '訂單付款紀錄和綠界的交易查詢都沒有 PaymentType' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '付款方式前後紀錄不同的交易' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, 'PaymentType 在訂單付款紀錄和綠界的交易查詢裡不同：' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 1, '訂單金額不是大於 0 的整數（新台幣，收到 %s），綠界不能收這筆款項，付款沒有送出，也沒有扣款。請改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayPaymentClient.php', 1, '這筆交易沒有授權單號（gwsr）或金額，這次沒有送出查詢。' ],
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '退款動作只能是 R、N 或 E，這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。' ],
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '這筆退款沒有綠界訂單編號或綠界交易編號，這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。' ],
	[ 'refund_step', 'src/Payment/EcpayPaymentClient.php', 1, '退款金額不是大於 0 的整數（收到 %s），這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '找不到這張訂單，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '綠界金流設定不完整，付款沒有送出，也沒有扣款。請改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次沒有讀到這張訂單的付款紀錄，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次沒有產生綠界訂單編號，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '找不到這張訂單，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '這次沒有讀到這張訂單的付款紀錄，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '這次沒有產生綠界訂單編號，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '訂單金額不是大於 0 的整數（新台幣），綠界不能收這筆款項，付款沒有送出，也沒有扣款。請改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '沒有收到付款資料寫入完成的回覆，付款沒有送出，也沒有扣款。請重新整理頁面後再付款一次，或改用其他付款方式。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '這個綠界付款方式不能從本站退款，這次沒有送出退款。請到綠界後台處理退款。' ],
	[ 'not_sent', 'src/Payment/EcpayGatewayBase.php', 1, '這個綠界付款方式不能自動扣款，這次沒有送出扣款。請改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '沒有讀到續訂單，或續訂單目前的狀態不是待付款，這次沒有送出扣款。請重新整理訂單頁，核對這張訂單的付款狀態。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次沒有讀到訂閱資料，沒有送出扣款。請重新整理訂單頁後再操作一次，或改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '讀到的綁定信用卡資料不完整，這次沒有送出扣款。請會員重新綁定信用卡，或改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '續訂單金額不是大於 0 的整數，綠界不能扣這筆款項，這次沒有送出扣款。請核對續訂單金額，或改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次要扣的金額和續訂單金額不同，這次沒有送出扣款。請核對續訂單金額後，改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次扣款用的卡片沒有記到續訂單上，這次沒有送出扣款。請重新整理訂單頁，核對會員的綁定信用卡，或改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '續訂單的付款資料格式不對，這次沒有送出扣款。請先到綠界後台核對這張續訂單有沒有扣款，再改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '這次沒有產生綠界訂單編號，沒有送出扣款。請改用人工付款。' ],
	[ 'not_sent', 'src/Payment/EcpayEcpgCreditGateway.php', 1, '續訂單上已經有另一個綠界訂單編號，這次沒有送出扣款。請先到綠界後台核對那一筆有沒有扣款，再決定要不要改用人工付款。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界的回覆不是站內付 2.0 的格式，沒有讀到處理結果。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界沒有接受這次傳送的資料（TransCode ' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回覆的 Data 用目前的 HashKey、HashIV 解不開，沒有讀到處理結果。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回覆這次沒有成功（RtnCode ' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 1, '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出任何資料給綠界。請到綠界設定頁確認已儲存，再重新操作一次。' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 1, '綠界金流設定不完整，這次沒有送出任何資料給綠界。請到綠界設定頁核對商店代號、HashKey 和 HashIV。' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 1, '送給綠界的資料沒有加密成功，這次沒有送出任何資料給綠界。' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 2, '送出前綠界設定正在儲存，所以這次沒有送出任何資料給綠界。請重新操作一次。' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 2, '沒有收到付款資料寫入完成的回覆，這次沒有送出任何資料給綠界。請重新整理訂單頁後再操作一次。' ],
	[ 'not_sent', 'src/Ecpg/EcpgClient.php', 1, '送給綠界的資料沒有組成，這次沒有送出任何資料給綠界。請重新操作一次。' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '綠界回覆 HTTP ' ],
	[ 'plain', 'src/Ecpg/EcpgClient.php', 1, '，沒有讀到處理結果。' ],
	[ 'plain', 'src/Ecpg/EcpgSettlement.php', 1, '，已向綠界查單確認，但訂單上沒有記下是由哪一筆付款付清，可能是重複付款。' ],
	[ 'plain', 'src/Payment/EcpayLatePaidNotify.php', 1, '，但訂單上沒有記下是由哪一筆付款付清，可能是重複付款。' ],
	[ 'plain', 'src/Api/EcpgPaymentController.php', 1, '這次付款沒有完成。綠界回覆的內容：「%1$s」（RtnCode %2$s）。請重新付款，或改用其他卡片。' ],
	// 改成事實加下一步，不寫內部用語：物流單與選店
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '綠界回覆已經建立物流單，但回覆裡沒有寄件要用的欄位（%s）。請先到綠界後台查看這張物流單，以及這個物流方式有沒有開通，再決定要不要重新建立。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '送來的訂單資料沒有訂單金額，沒有建立綠界物流單。請重新整理訂單頁，核對訂單金額後再建立一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '訂單金額是 %s 元，綠界物流單的金額至少要 1 元，所以沒有建立物流單。請核對訂單金額，或改用其他物流方式。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '送來的訂單資料沒有付款方式（payment_method），沒有建立綠界物流單。請重新整理訂單頁，核對付款方式後再建立一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '這張訂單還沒有選取貨門市（收件門市代號是空的），沒有建立綠界物流單。請在訂單頁按「重選超商」選好門市，再建立一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 2, '沒有讀到訂單的商品重量，中華郵政一定要有重量，所以沒有建立物流單。請重新操作一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, 'YS CART 沒有提供這次建單的特店交易編號（merchant_trade_no），所以沒有建立綠界物流單。請重新操作一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '特店交易編號 %s 超過綠界上限 20 字元，沒有建立綠界物流單。請到綠界後台處理這張訂單的出貨。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），這次沒有送出任何資料給綠界。請到綠界設定頁核對物流方式。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '訂單記下的代收方式和付款方式不一致，所以沒有建立綠界物流單。請核對訂單的付款方式和物流方式。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '這張訂單是貨到付款，但物流方式 %s 不支援代收貨款，所以沒有建立綠界物流單。請改用其他物流方式。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '原站的網址設定（home、permalink_structure）組不出綠界的物流通知網址，這次沒有送出任何資料給綠界。請核對 WordPress 的一般設定和永久連結設定後，再重新操作一次。' ],
	[ 'not_sent', 'src/Shipping/Ecpay/EcpayShippingRequester.php', 1, '這次出貨的時間格式不對，沒有送出任何資料給綠界。請重新操作一次。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次更換訂閱門市的資料沒有核對成功，門市沒有變更。請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的結果資料不完整，沒有帶入門市。請重新整理頁面，再重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的結果不存在或已經過期，沒有帶入門市。請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的結果不屬於目前這次購物，沒有帶入門市。請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '這次選店的結果已經用過或不存在，這次沒有帶入門市。請查看目前的取貨門市；沒有門市就重新選擇。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpayStoreSelector.php', 1, '送出的資料沒有這次選好的取貨門市。請重新選擇取貨門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 3, '沒有讀到會員已儲存的收件地址，這次沒有帶入門市。請重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 2, '已儲存門市的資料不完整或格式不對，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 1, '這個取貨方式不支援貨到付款，這次沒有帶入門市。請改用其他付款方式，或改選其他物流方式。' ],
	[ 'plain', 'src/Shipping/Ecpay/EcpaySavedStoreReauthorizer.php', 1, '找不到這筆已儲存的取貨門市，這次沒有帶入。請重新選擇門市。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '訂閱選店的資料不完整，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '瀏覽器沒有開啟綠界選店視窗，取貨門市沒有變更。請改用其他瀏覽器後再選一次。' ],
	[ 'plain', 'assets/js/ys-cart-ecpay-account-fulfillment.js', 1, '讀取選店結果逾時，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '找不到 YS CART，綠界的金流和物流沒有載入。請先安裝並啟用 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, '需要 YS CART %s 以上（目前 %s），綠界的金流和物流沒有載入。請先更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, 'YS CART 缺少加密儲存金鑰要用的功能，綠界的金流和物流沒有載入，也不會以明文儲存金鑰。請重新安裝或更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, 'YS CART 缺少綠界物流要用的功能（建單、貨態通知），綠界的金流和物流沒有載入。請重新安裝或更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, 'YS CART 缺少綠界金流要用的功能（付款紀錄、付款狀態），綠界的金流和物流沒有載入。請重新安裝或更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, 'YS CART 的資料表還沒有完成升級（物流單、地址），綠界的金流和物流沒有載入。YS CART 會自動繼續升級，請到 YS CART 後台查看升級提示，並照提示處理。' ],
	[ 'plain', 'src/Plugin.php', 1, '綠界站內付需要 YS CART %s 以上，目前沒有載入。請先更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, 'YS CART 缺少綠界站內付要用的功能（付款收據、訂閱卡片綁定），綠界站內付沒有載入。請重新安裝或更新 YS CART。' ],
	[ 'plain', 'src/Plugin.php', 1, '這個綠界物流方式目前不能用，這次沒有採用。請改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '訂單金額是 0 元，不能用貨到付款，這次沒有採用。請改用其他付款方式，再重新選擇物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '這個物流方式沒有設定溫層，這次沒有採用。請改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的門市資料不完整，這次沒有採用。請重新整理頁面，重新選擇門市後再送出一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的物流收件資料和訂單內容不同，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '綠界物流方式目前沒有啟用，選店頁沒有開啟。請改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的選店資料格式不對，選店頁沒有開啟。請重新整理頁面後再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 1, '沒有讀到這次購物的資料，選店頁沒有開啟。請重新整理頁面後再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的資料沒有物流方式，選店頁沒有開啟。請先選擇物流方式，再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 2, '送出的資料沒有付款方式，選店頁沒有開啟。請先選擇付款方式，再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 1, '這個綠界物流方式目前不能用，選店頁沒有開啟。請改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '購物車裡的商品不能用這個物流方式，或沒有讀到購物車，選店頁沒有開啟。請重新整理頁面，或改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '這次沒有產生綠界選店的資料，選店頁沒有開啟。請重新整理頁面後再選擇門市，或改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '目前的帳號沒有替訂單重選門市的權限，沒有開啟門市地圖。請改用有權限的管理員帳號登入。' ],
	[ 'plain', 'src/Plugin.php', 2, '送出的訂閱資料不完整或格式不對，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '這筆訂閱目前的狀態不能變更取貨門市，取貨門市沒有變更。請到訂閱頁查看訂閱狀態。' ],
	[ 'plain', 'src/Plugin.php', 1, '這筆訂閱沒有商品或付款方式的資料，取貨門市沒有變更。請到訂閱頁查看這筆訂閱。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的購物資料和這筆訂閱不同，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的付款方式和這筆訂閱不同，取貨門市沒有變更。請重新整理頁面後再選一次。' ],
	[ 'plain', 'src/Plugin.php', 1, '送出的資料沒有物流方式，取貨門市沒有變更。請先選擇物流方式，再選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 3, '這筆訂閱不能用這個物流方式，取貨門市沒有變更。請改選其他物流方式。' ],
	[ 'plain', 'src/Plugin.php', 1, '找不到這筆訂閱，取貨門市沒有變更。請回訂閱列表重新開啟。' ],
	[ 'plain', 'src/Plugin.php', 1, '這次選店的結果資料不完整，沒有帶入門市。請重新整理頁面，再重新選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 2, '已儲存門市的資料不完整或格式不對，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。' ],
	[ 'plain', 'src/Plugin.php', 1, '本站沒有這個付款方式，選店頁沒有開啟。請重新選擇付款方式，再選擇門市。' ],
	// 改成事實加下一步，不寫內部用語：後台與設定頁
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '目前的 YS CART 版本沒有續扣查詢補記的功能，請先更新 YS CART。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '目前的 YS CART 版本沒有續扣查詢補記的功能，這次沒有查詢綠界，訂單沒有變更。請先更新 YS CART。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '這張訂單沒有完整的綠界續扣紀錄，不能從這裡查詢補記。請到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '查詢前的資料庫連線檢查沒有通過，這次沒有查詢綠界，訂單沒有變更。請重新整理訂單頁後再查詢一次，或到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '查詢記錄有變更，或資料庫連線有變動，這次沒有查詢綠界。請重新整理訂單頁後再查詢一次。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '查詢期間訂單有變更、有另一次查詢，或資料庫連線有變動，這次查到的結果沒有採用，也沒有補記付款。請重新整理訂單頁後再查詢一次。' ],
	[ 'renewal', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '綠界確認這筆扣款已付款，但補記要用的扣款資料沒有建立成功，這次沒有補記付款，也沒有重新扣款。請不要再次扣款，請到綠界後台核對這筆扣款。' ],
	[ 'plain', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '綠界確認這筆扣款已付款，已經補記到這張訂單。' ],
	[ 'renewal', 'src/Payment/EcpayRenewalAdminResolution.php', 1, '綠界確認這筆扣款已付款，但沒有收到 YS CART 補記完成的回覆。這次沒有重新扣款，請不要再次扣款。請重新整理訂單頁，核對這張訂單的付款狀態。' ],
	[ 'plain', 'src/Admin/EcpayRenewalAdmin.php', 1, '目前的帳號沒有管理這張訂單的權限，這次沒有查詢綠界。請改用有權限的管理員帳號登入。' ],
	[ 'plain', 'src/Admin/EcpaySettings.php', 2, '找不到綠界設定頁的檔案，設定內容沒有顯示。請重新安裝綠界外掛（YS CART - ECPay）。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '「黑貓／郵局宅配使用」的選項無效，設定沒有變更。請重新選擇後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '金鑰沒有加密成功，這次沒有儲存，設定沒有變更。請重新輸入金鑰後再儲存一次；還是一樣時，請先更新 YS CART。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來儲存這一頁。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '綠界的啟用狀態沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '綠界的啟用狀態沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再核對綠界的啟用狀態。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '付款方式或物流方式的變更沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '付款方式或物流方式的變更沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來核對這一頁的設定。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '這次沒有讀到目前的綠界設定，所以沒有儲存，設定沒有變更。請重新整理頁面後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '這次沒有讀到付款方式清單，綠界的金流方式設定目前不能儲存。請重新整理頁面，這則提示不再出現後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-errors.php', 1, '設定沒有全部寫入，也沒有全部還原成儲存前的內容，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組憑證，再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '「黑貓／郵局宅配使用」的選項無效，設定沒有變更。請重新選擇後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '金鑰沒有加密成功，這次沒有儲存，設定沒有變更。請重新輸入金鑰後再儲存一次；還是一樣時，請先更新 YS CART。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '上一次儲存綠界設定沒有完成，所以這次沒有儲存，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來儲存這一頁。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '綠界的啟用狀態沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '綠界的啟用狀態沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再核對綠界的啟用狀態。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '付款方式或物流方式的變更沒有全部寫入，已經還原成儲存前的內容。請重新整理頁面，看過目前的設定後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '付款方式或物流方式的變更沒有全部寫入，也沒有全部還原，綠界作業（建單、查詢、回呼、列印）目前都暫停。請到 API 設定頁重新輸入每一組憑證並儲存，再回來核對這一頁的設定。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '這次沒有讀到目前的綠界設定，所以沒有儲存，設定沒有變更。請重新整理頁面後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '這次沒有讀到付款方式清單，綠界的金流方式設定目前不能儲存。請重新整理頁面，這則提示不再出現後再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 1, '設定沒有全部寫入，也沒有全部還原成儲存前的內容，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組憑證，再儲存一次。' ],
	[ 'plain', 'templates/admin/ecpay-settings-kh.php', 1, '上一次儲存綠界設定沒有完成，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次；儲存成功後就會恢復。' ],
	[ 'plain', 'templates/admin/ecpay-settings.php', 2, '🔴 上一次儲存綠界設定沒有完成，綠界作業（建單、查詢、回呼、列印）目前都暫停。請在 API 設定頁重新輸入每一組 MerchantID、HashKey 和 HashIV，沒有使用的那一組勾選「清除此組憑證」，再儲存一次；儲存成功後就會恢復。' ],
	// 退款凍結時訂單頁看得到的說明，以及解凍指令的回報
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '先前的退款紀錄標為完成，但內容不完整，這次沒有送出退款。請先到綠界後台查這筆有沒有退成功。' ],
	[ 'not_sent', 'src/Payment/EcpayCreditGateway.php', 1, '先前有一筆退款還沒有記下結果，這次沒有送出退款。請先到綠界後台查先前那一筆有沒有退成功。' ],
	[ 'plain', 'src/Payment/EcpayCreditGateway.php', 1, '再把請求編號換成這次的 %s、paid 換成 aborted 執行一次。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款要分兩步，綠界已經接受%s，下一步（%s）沒有送到綠界。請不要再退一次，先到綠界後台查這筆有沒有退成功。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '向綠界送出退款要求時，沒有收到可以採用的結果。請不要再退一次，先到綠界後台查這筆有沒有退成功。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '退款要分兩步，綠界已經接受%s，但%s沒有完成。請不要再退一次，先到綠界後台查這筆有沒有退成功。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '綠界回覆退款成功，但回覆的交易編號空白或和這張訂單不符。請不要再退一次，先到綠界後台查這筆有沒有退成功。' ],
	[ 'maybe_sent', 'src/Payment/EcpayCreditGateway.php', 1, '沒有收到退款結果寫入完成的回覆。請不要再退一次，先到綠界後台查這筆有沒有退成功。' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '綠界外掛沒有送出過這筆退款，請到綠界後台確認這筆錢實際有沒有退。' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '綠界外掛沒有這筆退款的送出紀錄。' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '這筆沒有凍結要解除' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '還凍結的是另一筆退款（請求 %1$s），它還沒有記下結果。請到綠界後台核對那一筆：已經完成時執行 %2$s，沒有完成時把指令裡的 paid 改成 aborted 再執行' ],
	[ 'plain', 'src/Cli/EcpayRefundAttemptCommand.php', 1, '還凍結的是另一筆退款，它還沒有記下結果。' ],
];
$rules = [
	'not_sent'    => [ '/沒有送出/u', '/不要重複付款/u' ],
	'maybe_sent'  => [ '/不要重複付款|不要再退一次|不要再次扣款/u', '/沒有扣款|沒有退款|沒有送出|再付款一次|重新付款|改用其他|再退款|再操作一次/u' ],
	'store_check' => [ '/本店核對.*聯絡本店/u', '/沒有扣款|再付款一次|改用其他/u' ],
	'label_sent'  => [ '/已經送出.*有沒有物流單/u', '/沒有送出|沒有建立/u' ],
	'refund_step' => [ '/這一步沒有送到綠界.*退款紀錄/u', '/沒有退款|再操作一次|再退/u' ],
	'renewal'     => [ '/沒有重新扣款/u', '/沒有扣款|可以再扣款/u' ],
	'plain'       => [ '/./u', '/沒有扣款|沒有退款/u' ],
];
$sources = [];
foreach ( $copies as [ $kind, $path, $count, $copy ] ) {
	$sources[ $path ] ??= $literals( $path );
	$actual = count( array_keys( $sources[ $path ], $copy, true ) );
	$check( "{$path}：{$copy}", $count === $actual, [ '應有' => $count, '實際' => $actual ] );
	[ $must, $never ] = $rules[ $kind ];
	$check( "寫出該寫的事實與下一步（{$kind}）：{$copy}", 1 === preg_match( $must, $copy ) && 0 === preg_match( $never, $copy ), $kind );
}

// 兩套設定頁樣板的錯誤說明要逐字相同：舊樣板裡的每一則都要在新樣板的共用訊息檔裡找得到，反過來也一樣。
$copy_of = static function ( string $path ) use ( $root ): array {
	preg_match_all( "/'([a-z_]+)'\s*=> __\( '([^']+)', 'ys-cart-ecpay' \)/u", (string) file_get_contents( $root . '/' . $path ), $found, PREG_SET_ORDER );
	return array_column( $found, 2, 1 );
};
$shared = $copy_of( 'templates/admin/ecpay-settings-errors.php' );
$legacy = array_intersect_key( $copy_of( 'templates/admin/ecpay-settings.php' ), $shared );
$check( '兩套設定頁樣板的 16 則錯誤說明逐字相同', 16 === count( $shared ) && $shared === $legacy, array_diff_assoc( $shared, $legacy ) );

// 全部產品字串再掃一次。例外只有三種：給綠界伺服器的回覆與紀錄檔（頁面上看不到）、內部判斷用而不顯示的說明、請店家找綠界辦開通。
$allowed = [
	'src/Api/EcpayLogisticsController.php' => [ 'CRITICAL: 物流 callback 的 pipeline 結果無法確認（不 ACK，等重送）' => 2 ],
	'src/Api/EcpayPaymentController.php'   => [ '0|Unable to verify request' => 2 ],
	'src/Api/EcpgPaymentController.php'    => [ 'ECPG OrderResultURL 無法驗證' => 1, 'ECPG 授權結果不明，等待綠界幕後通知' => 1 ],
	'src/Ecpg/EcpgSettlement.php'          => [ 'RtnCode 格式無法確認。' => 1, '失敗代碼格式或狀態無法確認。' => 1, 'ECPG 回呼查單結果不明，不變更訂單，交給收尾排程' => 1 ],
	'src/Payment/EcpayCreditGateway.php'   => [ 'CRITICAL: 退款成功回應 TradeNo 缺失或不符，無法驗證' => 1 ],
	'src/Payment/EcpayLatePaidNotify.php'  => [ '綠界通知晚到的付款查單結果不明，不變更訂單，等待綠界重送' => 1 ],
	'src/Support/InboundVerification.php'  => [ 'Unable to verify the ECPay callback.' => 1 ],
	'templates/admin/ecpay-settings-kh.php' => [
		'登入綠界廠商後台，向綠界業務或客服（02-2655-1775）申請開通「站內付 2.0」。' => 1,
		'訂單滿 1,000 元時綠界會在付款頁提供，手續費由消費者一次付清，商家收到全額，不需要我們加價。它是信用卡一次付清與分期的附加服務，預設就開著（一般前台會員無法申請關閉；特約會員要關閉請洽所屬業務）。' => 1,
	],
	'templates/admin/ecpay-settings.php'   => [
		'登入綠界廠商後台，向綠界業務或客服（02-2655-1775）申請開通「站內付 2.0」。' => 1,
		'訂單滿 1,000 元時綠界會在付款頁提供，手續費由消費者一次付清，商家收到全額，不需要我們加價。它是信用卡一次付清與分期的附加服務，預設就開著（一般前台會員無法申請關閉；特約會員要關閉請洽所屬業務）。' => 1,
	],
];
$vague = '/(?:無法|未能|不能|沒有辦法|無從)[^，。；\s]{0,8}?(?:確認|核對|核實|判斷|驗證)|稍後|稍候|稍等|晚點再|聯繫|洽詢|請洽|客服|技術(?:人員|支援)|維護人員|系統管理員|聯絡(?!本店)|unable to (?:confirm|verify)|try again|(?:結果|狀態|原因)(?:未明|不明|未定|未知)|未知(?:錯誤|原因|狀態)|待(?:人工|查單|確認|核對|查證)|正在確認|尚未確(?:定|認)/iu';
$scanned = [];
foreach ( [ 'src', 'templates', 'assets/js' ] as $folder ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( in_array( $file->getExtension(), [ 'php', 'js' ], true ) ) {
			$scanned[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		}
	}
}
$check( '掃到的產品檔不是空的', count( $scanned ) > 40, count( $scanned ) );
foreach ( $scanned as $path ) {
	$hits = [];
	foreach ( $literals( $path ) as $literal ) {
		if ( 1 === preg_match( $vague, $literal ) ) {
			$hits[ trim( $literal ) ] = ( $hits[ trim( $literal ) ] ?? 0 ) + 1;
		}
	}
	$expected = $allowed[ $path ] ?? [];
	ksort( $hits );
	ksort( $expected );
	if ( [] !== $hits || [] !== $expected ) {
		$check( "{$path} 沒有含糊、叫人等或叫人聯絡技術支援的句子", $hits === $expected, [ '掃到' => $hits, '允許' => $expected ] );
	}
}

// 內部用語不能出現在店家與顧客看得到的句子裡。紀錄檔的訊息（YSLogger）與命令列不算；例外只有回給綠界伺服器、不顯示的說明，
// 以及綠界規則原本的用字（卡號判定為簽帳金融卡）。
$inner_allowed = [
	'src/Api/EcpayLogisticsController.php' => [ 'CRITICAL: 物流 callback 缺少貨態代碼或核心物流服務（不 ACK，等重送）' => 1 ],
	// 0.5.15 具名放行（2026-12-16，12-16 裁定）：YS CART 3.0.6 編號統一在設定頁加的舊核心提示，
	// 「核心」指 YS CART 核心版本，是事實、裁定保留；只放這一句、一次。
	'src/Admin/EcpaySettings.php' => [ '編號統一需要核心 3.0.6，目前沿用舊格式。' => 1 ],
	'src/Ecpg/EcpgSettlement.php' => [ 'CRITICAL: ECPG 訂單已付款後，綠界又回報一筆查單證實的付款（可能重複付款，判斷不出訂單由哪一筆付清）；已在訂單留下備註，訂單沒有改變、不會自動退款，請到綠界後台核對，確認是重複付款再人工退款' => 1, 'ECPG 綁卡已存入卡片庫；初始訂閱已綁定或已交由 Core 以收據上的權威綁定' => 1 ],
	'src/Payment/EcpayLatePaidNotify.php' => [ 'CRITICAL: 綠界通知晚到的付款：訂單已付款，判斷不出由哪一筆付清（可能重複付款）；' => 1 ],
	'templates/admin/ecpay-settings-kh.php' => [ '綠界規則：分期不可與紅利折抵、定期定額同時設定；銀聯卡不支援分期；卡號判定為簽帳金融卡時綠界會擋下分期交易。' => 1 ],
	'templates/admin/ecpay-settings.php' => [ '⚠ 綠界規則：分期不可與紅利折抵、定期定額同時設定；銀聯卡不支援分期；卡號判定為簽帳金融卡時綠界會擋下分期交易。' => 1 ],
];
$inner = '/判定|證明|解讀|權威|原像|前像|指紋|冪等|持久化|落盤|信封|序列化|契約|認領|圍籬|隔離|全量|判斷不出|出網|身分寫入|交易識別|識別碼|維護窗|精確表示|提領碼|核心|lifecycle|canonical|fingerprint|replay/iu';
$log_text = '~YSLogger::\\w+\\(\\s*\'ecpay\',\\s*\'(?:\\\\.|[^\'\\\\])*\'(?:\\s*\\.\\s*\'(?:\\\\.|[^\'\\\\])*\')*~su';
foreach ( $scanned as $path ) {
	if ( str_starts_with( $path, 'src/Cli/' ) ) {
		continue;
	}
	$hits = [];
	foreach ( $literals( $path, $log_text ) as $literal ) {
		if ( 1 === preg_match( '/\p{Han}/u', $literal ) && 1 === preg_match( $inner, $literal ) ) {
			$hits[ trim( $literal ) ] = ( $hits[ trim( $literal ) ] ?? 0 ) + 1;
		}
	}
	$expected = $inner_allowed[ $path ] ?? [];
	ksort( $hits );
	ksort( $expected );
	if ( [] !== $hits || [] !== $expected ) {
		$check( "{$path} 沒有內部用語", $hits === $expected, [ '掃到' => $hits, '允許' => $expected ] );
	}
}

// 店家與顧客看得到的句子都用中文。例外：送給綠界的預設品名與交易描述、付款品牌名、綠界後台的欄位名、給綠界伺服器或紀錄檔的英文。
$english_allowed = [
	// SQL 字串內插會留下獨立片段。只列實際檔案、片段與次數。
	'src/Api/EcpayLogisticsController.php'              => [ 'LEFT JOIN' => 1 ],
	'src/Ecpg/EcpgOrderContext.php'                   => [ 'YS CART order' => 1, 'YS CART Order' => 2 ],
	'src/Payment/EcpayPaymentCatalog.php'             => [ 'Apple Pay' => 1 ],
	'src/Payment/EcpayPaymentClient.php'              => [ 'YS CART order' => 1, 'YS CART Order' => 2 ],
	'src/Shipping/Ecpay/EcpayShippingRequester.php'   => [ 'YS CART Order' => 2 ],
	'src/Support/CheckMacValue.php'                   => [ 'Unsupported ECPay CheckMacValue method.' => 1 ],
	'src/Support/InboundVerification.php'             => [ 'Unable to verify the ECPay callback.' => 1, 'Request body is too large.' => 1, 'Unsupported media type.' => 1, 'IP not allowed.' => 1, 'Too many requests.' => 1 ],
	'src/Support/ProviderMaintenanceLock.php'          => [ 'AS crashed' => 1, 'AS writer' => 1, 'INNER JOIN' => 1 ],
	'src/Support/Settings.php'                        => [ 'YS CART failed to encrypt the provider secret.' => 1 ],
	'templates/admin/ecpay-settings-kh.php'           => [ 'Hash Key' => 1, 'Hash IV' => 1 ],
	'templates/admin/ecpay-settings.php'              => [ 'Hash Key' => 2, 'Hash IV' => 2 ],
];
// 含變數的雙引號字串會被切成片段，SQL 開頭的片段不是句子。
// 0.5.15（12-16 裁定）：整段只有 SQL 關鍵字「UNION ALL」的片段也不是句子（EcpayPaymentOrderLookup 的兩段查詢合併）；
// 只放這個完整片段，後面接其他字的仍照句子判斷。
$english = '/^(?!(?:SELECT|INSERT|UPDATE|DELETE)\b|UNION ALL$)(?:Print|[A-Z][A-Za-z]*(?: [A-Za-z,]+)+\.?)$/';
foreach ( $scanned as $path ) {
	if ( ! str_ends_with( $path, '.php' ) ) {
		continue;
	}
	$hits = [];
	foreach ( $literals( $path ) as $literal ) {
		$text = trim( strip_tags( $literal ) );
		if ( 1 === preg_match( $english, $text ) ) {
			$hits[ $text ] = ( $hits[ $text ] ?? 0 ) + 1;
		}
	}
	$expected = $english_allowed[ $path ] ?? [];
	ksort( $hits );
	ksort( $expected );
	if ( [] !== $hits || [] !== $expected ) {
		$check( "{$path} 沒有英文句子", $hits === $expected, [ '掃到' => $hits, '允許' => $expected ] );
	}
}

echo "\nRESULT {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
