<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Support\EcpayAmount;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\HttpFormClient;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Support\Utf8Text;

final class EcpayPaymentClient {
	private int $last_http_status = 0;

	public function get_last_http_status(): int {
		return $this->last_http_status;
	}

	/**
	 * 建立 AIO 付款表單。
	 *
	 * v0.3.0：金額改為 **canonical TWD 正整數**，非整數一律拒絕。
	 * 舊寫法 `max( 1, (int) round( $order->total ) )` 會把 1000.5 送成 1001——
	 * 消費者實際被扣的是 1001，我們的訂單卻記著 1000.5；退款端以 `total` 判定
	 * 「是否全額」與可退餘額，於是永遠無法精確退回那一筆。`max(1, …)` 更會把
	 * 0 元訂單悄悄變成 1 元交易。
	 *
	 * @param object                $order
	 * @param array<string,string>  $extra_fields 方式專屬的額外 AIO 欄位（例如銀聯的
	 *                                            `UnionPay=1`、分期的 `CreditInstallment`）。
	 *                                            會在**簽章之前**併入，因此一定納入
	 *                                            CheckMacValue。
	 * @return array{action_url:string,fields:array<string,string>,charged_amount:int,credential_context:array{merchant_id:string,environment:string}}
	 * @throws \InvalidArgumentException 金額非 canonical TWD 正整數，或額外欄位不合法
	 */
	public function build_aio_form( object $order, string $merchant_trade_no, string $choose_payment, array $extra_fields = [] ): array {
		// 🔴 reader lease：付款表單以當下 payment 憑證簽 CMV——設定 commit
		// 期間簽出的表單可能帶著「隨後被回滾／被換掉」的 signer，顧客送回時
		// 必失驗。lease 拿不到＝丟例外，caller 以「未送出任何付款」語意拒絕。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			throw new \RuntimeException( '這次沒有建立綠界付款，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' );
		}

		$credentials = Settings::payment_credentials();
		$environment = ! empty( $credentials['test_mode'] ) ? 'stage' : 'live';

		$amount = EcpayAmount::from_core( $order->total ?? null );
		if ( null === $amount ) {
			throw new \InvalidArgumentException(
				sprintf( '訂單金額不是大於 0 的整數（新台幣，收到 %s），綠界不能收這筆款項，付款沒有送出，也沒有扣款。請改用其他付款方式。', var_export( $order->total ?? null, true ) )
			);
		}
		$item_name = $this->clean_item_name( $order );

		$fields = [
			'MerchantID'        => $credentials['merchant_id'],
			'MerchantTradeNo'   => $merchant_trade_no,
			'MerchantTradeDate' => current_time( 'Y/m/d H:i:s' ),
			'PaymentType'       => 'aio',
			'TotalAmount'       => (string) $amount,
			'TradeDesc'         => Utf8Text::truncate( 'YS CART order ' . (string) ( $order->order_number ?? $order->id ?? '' ), 200 ),
			'ItemName'          => $item_name,
			'ReturnURL'         => rest_url( 'ys-ecommerce/v1/ecpay/notify' ),
			'OrderResultURL'    => rest_url( 'ys-ecommerce/v1/ecpay/return' ),
			'ClientBackURL'     => EcpgOrderContext::thank_you_url( $order ),
			'ChoosePayment'     => $choose_payment,
			'EncryptType'       => '1',
			'PaymentInfoURL'    => rest_url( 'ys-ecommerce/v1/ecpay/payment-info' ),
			// v0.3.0：要求綠界回傳額外付款資訊（含信用卡授權單號 gwsr）——
			// 信用卡退款的關帳狀態查詢（CreditDetail/QueryTrade）以 gwsr 為 key。
			'NeedExtraPaidInfo' => 'Y',
		];

		// 🔴 方式專屬欄位只能**新增**，不能覆寫上面任何一欄。
		//
		// 覆寫的後果不是「多送一個參數」：`TotalAmount` 被換掉＝顧客被扣的金額
		// 與我們記下的 `charged_amount` 不一致（退款端據此判定全額／部分）；
		// `ReturnURL` 被換掉＝付款通知不會回到我們手上。這兩者都是簽得出合法
		// CheckMacValue、卻靜默錯掉的失敗。因此撞名一律拒絕建單。
		//
		// 併入必須在簽章之前——簽完再加的欄位不在 CheckMacValue 裡，綠界會直接
		// 判為驗章失敗。
		foreach ( $extra_fields as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || ! is_scalar( $value ) ) {
				throw new \InvalidArgumentException( '綠界付款方式的額外欄位必須是非空欄位名對應純量值。' );
			}
			if ( array_key_exists( $name, $fields ) ) {
				throw new \InvalidArgumentException(
					sprintf( '綠界付款方式的額外欄位 %s 與建單欄位撞名，已拒絕建立付款表單。', $name )
				);
			}
			$fields[ $name ] = (string) $value;
		}

		$fields['CheckMacValue'] = CheckMacValue::generate(
			$fields,
			$credentials['hash_key'],
			$credentials['hash_iv'],
			'sha256'
		);

		// 🔴 表單交付＝這條路徑的「送出」（顧客瀏覽器隨後 POST 給綠界）——交付前
		// own-row fence：stalled 而被 writer 收割的 request 不得再交出舊簽章表單。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			throw new \RuntimeException( '這次沒有建立綠界付款，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。' );
		}

		return [
			// action 與 CMV 必須來自同一份 snapshot；不可在 lease fence 後重讀設定。
			'action_url'     => 'stage' === $environment
				? 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5'
				: 'https://payment.ecpay.com.tw/Cashier/AioCheckOut/V5',
			'fields'         => $fields,
			// 呼叫端必須把這個值持久化：它是**實際送出的金額**，退款端據此判定
			// 全額／部分，不得再回頭讀 $order->total（可能已被其他流程改動）。
			'charged_amount' => $amount,
			// 非機密內部 handoff：caller 用與表單簽章相同的商店身分做 attempt CAS。
			'credential_context' => [
				'merchant_id' => (string) $credentials['merchant_id'],
				'environment' => $environment,
			],
		];
	}

	/**
	 * Query ECPay before YS CART times out a pending payment.
	 *
	 * @return array{success:bool,data:array<string,string>|null,message:string}
	 */
	public function query_trade( string $merchant_trade_no ): array {
		// 🔴 reader lease（同 build_aio_form；查詢請求簽章＋回應驗章都用
		// 當下憑證）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return [
				'success'      => false,
				'data'         => null,
				'mac_verified' => false,
				'message'      => '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出查詢。請到綠界設定頁確認已儲存，再重新操作一次。',
			];
		}

		$credentials       = Settings::payment_credentials();
		$merchant_trade_no = trim( $merchant_trade_no );
		if ( '' === $merchant_trade_no
			|| '' === $credentials['merchant_id']
			|| '' === $credentials['hash_key']
			|| '' === $credentials['hash_iv'] ) {
			return [
				'success'      => false,
				'data'         => null,
				'mac_verified' => false,
				'message'      => '綠界金流設定不完整，或這張訂單沒有綠界訂單編號，這次沒有送出查詢。請到綠界設定頁核對商店代號、HashKey 和 HashIV。',
			];
		}

		$fields = [
			'MerchantID'      => $credentials['merchant_id'],
			'MerchantTradeNo' => $merchant_trade_no,
			'TimeStamp'       => (string) time(),
			'PlatformID'      => '',
		];
		$fields['CheckMacValue'] = CheckMacValue::generate(
			$fields,
			$credentials['hash_key'],
			$credentials['hash_iv'],
			'sha256'
		);

		// 🔴 pre-send fence。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return [
				'success'      => false,
				'data'         => null,
				'mac_verified' => false,
				'message'      => '查詢綠界時設定正在儲存，所以這次沒有送出查詢。請重新操作一次。',
			];
		}

		$query_endpoint = Settings::payment_query_endpoint();
		// Preserve the exact signer and destination used for this request, not a
		// later Settings read after HTTP returned. Unknown destinations prove no environment.
		$query_environment = match ( $query_endpoint ) {
			'https://payment-stage.ecpay.com.tw/Cashier/QueryTradeInfo/V5' => 'stage',
			'https://payment.ecpay.com.tw/Cashier/QueryTradeInfo/V5' => 'live',
			default => '',
		};
		$query_metadata = [ 'queried' => true, 'credential_context' => [
			'merchant_id' => (string) $credentials['merchant_id'], 'environment' => $query_environment,
		] ];
		$response = wp_remote_post(
			$query_endpoint,
			[
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'        => http_build_query( $fields ),
			]
		);

		if ( is_wp_error( $response ) ) {
			$this->last_http_status = 0;
			return [
				'success' => false,
				'data'    => null,
				'message' => sprintf( '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「%s」。', $response->get_error_message() ),
			] + $query_metadata;
		}

		$this->last_http_status = (int) wp_remote_retrieve_response_code( $response );
		$raw                    = (string) wp_remote_retrieve_body( $response );
		$data                   = HttpFormClient::parse_verified_body( $raw );

		if ( $this->last_http_status < 200 || $this->last_http_status >= 300 ) {
			return [
				'success' => false,
				'data'    => $data,
				'message' => sprintf( '綠界回覆 HTTP %d，沒有讀到查詢結果。', $this->last_http_status ) . HttpFormClient::provider_reply( $data ),
			] + $query_metadata;
		}

		// 🔴 0.2.16（main 合流）：QueryTradeInfo/V5 官方回應**必帶** CheckMacValue——
		// 缺 MAC 或驗不過一律 fail-closed，不再「有帶就驗、沒帶就算了」。退款是
		// 不可逆的動作，它的依據不能是一份無法證明來源的回應；`mac_verified` 契約
		// 保留給呼叫端（成功路徑恆為 true）。
		if ( '' === (string) ( $data['CheckMacValue'] ?? '' )
			|| ! CheckMacValue::verify( $data, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' ) ) {
			return [
				'success'      => false,
				'data'         => $data,
				'mac_verified' => false,
				'message'      => '綠界的回覆沒有檢查碼（CheckMacValue），或檢查碼核對不符，這次查詢結果沒有採用。' . HttpFormClient::provider_reply( $data ),
			] + $query_metadata;
		}

		// 🔴 0.2.16（main 合流）：回應身分綁定——MerchantID／MerchantTradeNo 必須
		// 與送出的請求一致；已付款（TradeStatus=1）還必須帶完整 TradeNo／TradeAmt。
		$returned_merchant_id = (string) ( $data['MerchantID'] ?? '' );
		$returned_trade_no    = (string) ( $data['MerchantTradeNo'] ?? '' );
		$trade_status         = (string) ( $data['TradeStatus'] ?? '' );
		$provider_trade_no    = (string) ( $data['TradeNo'] ?? '' );
		$trade_amount         = EcpayAmount::from_wire( $data['TradeAmt'] ?? null );

		if ( '' === $returned_merchant_id
			|| ! hash_equals( $credentials['merchant_id'], $returned_merchant_id )
			|| '' === $returned_trade_no
			|| ! hash_equals( $merchant_trade_no, $returned_trade_no )
			|| '' === $trade_status ) {
			return [
				'success'      => false,
				'data'         => $data,
				'mac_verified' => true,
				'message'      => '綠界回覆的商店代號或訂單編號和這次查詢不符，或沒有付款狀態，這次查詢結果沒有採用。' . HttpFormClient::provider_reply( $data ),
			] + $query_metadata;
		}

		if ( '1' === $trade_status && ( '' === $provider_trade_no || null === $trade_amount ) ) {
			return [
				'success'      => false,
				'data'         => $data,
				'mac_verified' => true,
				'message'      => '綠界回覆這筆交易已付款，但沒有附可以使用的交易編號或金額，這次查詢結果沒有採用。',
			] + $query_metadata;
		}

		return [
			'success'      => true,
			'data'         => $data,
			'mac_verified' => true,
			'message'      => '',
		] + $query_metadata;
	}

	/**
	 * 信用卡交易關帳狀態查詢（CreditDetail/QueryTrade/V2）— query-first 退款分流用
	 *
	 * 回應 schema 依綠界官方現行文件（https://developers.ecpay.com.tw/2894/）：
	 * 成功時 `RtnMsg` 為空值，`RtnValue` 內含 `TradeID`、`amount`、`clsamt`、
	 * `authtime`、`status` 與 `close_data[]`（`status`／`sno`／`amount`／`datetime`）。
	 * 下方的 identity gate 就是照這份 schema 做 fail-closed 綁定。
	 *
	 * @deferred-live-verification：**真實的關帳狀態流轉與重試行為**（哪一種交易
	 * 會落在已授權／要關帳／已關帳／操作取消，以及分期／紅利／銀聯的例外）仍須
	 * 以受控正式商店實測鎖定（gate G-Q）；綠界測試環境無等價服務。未知/未映射
	 * 狀態一律回 `unknown`——caller 必須拒絕操作（fail-closed）。
	 *
	 * @param string $gwsr   綠界授權單號（QueryTradeInfo 回應的 gwsr）
	 * @param int    $amount 交易金額（元）
	 * @return array{success:bool, state:string, raw:?array, message:string}
	 *               state ∈ authorized|to_close|closed|unknown
	 */
	public function query_credit_close_status( string $gwsr, int $amount ): array {
		// 🔴 v0.2.16 reader lease：關帳查詢同樣以當下 payment 憑證簽 CMV，
		// 且其結果是退款 action 仲裁的依據——不得在設定 commit 窗口內出網。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出查詢。請到綠界設定頁確認已儲存，再重新操作一次。' ];
		}

		$credentials = Settings::payment_credentials();
		if ( '' === $credentials['merchant_id'] || '' === $credentials['hash_key'] || '' === $credentials['hash_iv'] ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => '綠界金流設定不完整，這次沒有送出查詢。請到綠界設定頁核對商店代號、HashKey 和 HashIV。' ];
		}

		// CreditCheckCode 是信用卡明細查詢的商家檢查碼，非一般收款必填設定。
		$credit_check_code = (string) ( $credentials['credit_check_code'] ?? '' );
		if ( '' === $credit_check_code ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => '本站信用卡退款查詢尚未設定商家檢查碼；可在綠界設定的「信用卡退款進階設定」填入，或至綠界後台處理退款。一般收款不受影響。' ];
		}
		if ( '' === $gwsr || $amount <= 0 ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => '這筆交易沒有授權單號（gwsr）或金額，這次沒有送出查詢。' ];
		}

		$fields = [
			'MerchantID'      => $credentials['merchant_id'],
			'CreditRefundId'  => $gwsr,
			'CreditAmount'    => (string) $amount,
			'CreditCheckCode' => $credit_check_code,
		];
		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' );

		// 🔴 pre-send fence。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => '查詢綠界時設定正在儲存，所以這次沒有送出查詢。請重新操作一次。' ];
		}

		$response = wp_remote_post(
			Settings::payment_credit_query_endpoint(),
			[
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'        => http_build_query( $fields ),
			]
		);

		if ( is_wp_error( $response ) ) {
			$this->last_http_status = 0;
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => sprintf( '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「%s」。', $response->get_error_message() ) ];
		}

		$this->last_http_status = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( $this->last_http_status < 200 || $this->last_http_status >= 300 || ! is_array( $data ) ) {
			return [ 'success' => false, 'state' => 'unknown', 'raw' => null, 'message' => sprintf( '綠界回覆 HTTP %d，沒有讀到關帳資料。', $this->last_http_status ) . ( is_array( $data ) ? HttpFormClient::provider_reply( $data ) : '' ) ];
		}

		$rtn_value = is_array( $data['RtnValue'] ?? null ) ? $data['RtnValue'] : [];
		$rtn_msg   = $data['RtnMsg'] ?? null;
		$trade_id  = $rtn_value['TradeID'] ?? null;
		$reported_amount = EcpayAmount::from_wire( $rtn_value['amount'] ?? null );

		$trade_id_text = is_int( $trade_id ) || is_string( $trade_id )
			? (string) $trade_id
			: '';

		// QueryTrade/V2 decides which irreversible DoAction plan is allowed. A
		// mapped status is not enough: the response must also report success and
		// bind to this exact authorization id and canonical TWD amount.
		if ( ! is_string( $rtn_msg )
			|| '' !== $rtn_msg
			|| '' === $trade_id_text
			|| ! hash_equals( $gwsr, $trade_id_text )
			|| $amount !== $reported_amount ) {
			return [
				'success' => false,
				'state'   => 'unknown',
				'raw'     => $data,
				'message' => is_string( $rtn_msg ) && '' !== $rtn_msg
					? '綠界回報這次關帳查詢沒有成功。' . HttpFormClient::provider_reply( $data )
					: '綠界回覆的關帳資料不完整，或授權單號、金額和這筆交易不符，這次查詢結果沒有採用。',
			];
		}

		// 官方判定規則：以 close_data 中「最後一筆**正金額**紀錄」的 status 為準
		// （「要關帳」等狀態位於 close_data；頂層 status 僅作 fallback）。
		$close_rows = is_array( $rtn_value['close_data'] ?? null ) ? $rtn_value['close_data'] : [];

		$status_text = '';
		foreach ( $close_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row_value  = $row['amount'] ?? null;
			$row_status = (string) ( $row['status'] ?? '' );
			// 0 與負金額紀錄（佔位、退刷）照規則略過，但只認格式明確的整數拼法。
			if ( '' === $row_status || EcpayAmount::is_wire_non_positive( $row_value ) ) {
				continue;
			}
			// 格式不明的貨幣紀錄不能降回較早的狀態，否則可能選錯不可逆的退款動作。
			if ( null === EcpayAmount::from_wire( $row_value ) ) {
				return [
					'success' => false,
					'state'   => 'unknown',
					'raw'     => $data,
					'message' => '綠界回覆的關帳明細裡有一筆金額格式不對，這次查詢結果沒有採用。',
				];
			}
			$status_text = $row_status; // 迭代到最後一筆正金額紀錄
		}
		if ( '' === $status_text ) {
			$status_text = (string) ( $rtn_value['status'] ?? '' );
		}

		$state_map = [
			'已授權'  => 'authorized',
			'要關帳'  => 'to_close',
			'已關帳'  => 'closed',
			'操作取消' => 'cancelled', // 前次操作已取消 → 可執行 N（放棄請款）
		];
		$state = $state_map[ $status_text ] ?? 'unknown';
		$unmapped = '' === $status_text ? '綠界的回覆裡沒有關帳狀態。' : sprintf( '綠界回覆的關帳狀態是「%s」，本站沒有對應的退款方式。', $status_text );

		return [
			'success' => 'unknown' !== $state,
			'state'   => $state,
			'raw'     => $data,
			'message' => 'unknown' === $state ? $unmapped : '',
		];
	}

	/**
	 * 信用卡請退款操作（CreditDetail/DoAction）
	 *
	 * Action 語意（依 query-first 關帳狀態，caller 決定；官方流程）：
	 *   - N＝放棄請款／取消授權（已授權未關帳；僅全額）
	 *   - E＝取消關帳（要關帳狀態、全額退款時先 E 再 N）
	 *   - R＝退刷（要關帳的部分退款、或已關帳交易）
	 *
	 * 回傳 `indeterminate`：**傳輸層不確定**（wp_error／非 2xx／回應無 RtnCode）＝
	 * 綠界端可能已生效——caller 必須維持 pending、禁止盲重送；只有 RtnCode 明確
	 * 非 1 才是 provider 明確拒絕（可重試）。
	 *
	 * 回應 schema 依綠界官方現行文件（https://developers.ecpay.com.tw/2885/）：
	 * URL-encoded key=value，欄位為 `MerchantID`、`MerchantTradeNo`、`TradeNo`、
	 * `RtnCode`、`RtnMsg`。因此這裡用一般 form decoder（官方 SDK 亦為
	 * `PostWithCmvEncodedStrResponseService`），並以那三個欄位做 identity 綁定。
	 *
	 * @deferred-live-verification：**真實的 action 結果、狀態流轉與重試行為**
	 * （R／N／E 各自在真交易上的回應碼與後續狀態）仍未驗證——stage 環境官方明載
	 * DoAction 不可用，驗證一律走受控正式商店（docs/credit-refund-sandbox-gate.md）。
	 *
	 * @param string $merchant_trade_no 商店訂單編號（建單時的 MerchantTradeNo）
	 * @param string $trade_no          綠界交易編號（付款回調存的 TradeNo）
	 * @param float  $amount            金額（元；綠界信用卡以整數新台幣計）
	 * @param string $action            'R'／'N'／'E'
	 * @return array{success:bool, indeterminate:bool, data:?array, message:string}
	 */
	public function do_action_refund( string $merchant_trade_no, string $trade_no, float $amount, string $action = 'R' ): array {
		// 🔴 v0.2.16 reader lease：退刷是**不可逆出網動作**，簽章憑證絕不可在
		// 設定 commit 窗口內讀取。lease 拿不到＝本次未送出（非 indeterminate）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這一步沒有送到綠界。請到綠界設定頁確認已儲存，再看這張訂單的退款紀錄。',
			];
		}

		$credentials = Settings::payment_credentials();
		if ( '' === $credentials['merchant_id'] || '' === $credentials['hash_key'] || '' === $credentials['hash_iv'] ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => '綠界金流設定不完整，這一步沒有送到綠界。請到綠界設定頁核對商店代號、HashKey 和 HashIV，再看這張訂單的退款紀錄。',
			];
		}

		// fail-closed 前置驗證：識別碼、金額、動作缺一不可。
		if ( ! in_array( $action, [ 'R', 'N', 'E' ], true ) ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => '退款動作只能是 R、N 或 E，這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。',
			];
		}
		if ( '' === $merchant_trade_no || '' === $trade_no ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => '這筆退款沒有綠界訂單編號或綠界交易編號，這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。',
			];
		}
		// v0.3.0：canonical TWD 整數契約。先前 `(int) round( $amount )` 會把 100.4 靜默
		// 變成 100、100.5 變成 101——送出去的金額與呼叫端要求的**不是同一個數字**，而
		// 這是一筆不可逆的金流動作。任何非整數一律在送出前拒絕，不四捨五入。
		$total_amount = EcpayAmount::from_core( $amount );
		if ( null === $total_amount ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => sprintf( '退款金額不是大於 0 的整數（收到 %s），這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。', var_export( $amount, true ) ),
			];
		}

		$fields = [
			'MerchantID'      => $credentials['merchant_id'],
			'MerchantTradeNo' => $merchant_trade_no,
			'TradeNo'         => $trade_no,
			'Action'          => $action,
			'TotalAmount'     => (string) $total_amount,
			'PlatformID'      => '',
		];
		$fields['CheckMacValue'] = CheckMacValue::generate(
			$fields,
			$credentials['hash_key'],
			$credentials['hash_iv'],
			'sha256'
		);

		// 🔴 pre-send fence：被 writer 收割的 request 不得把舊簽章的退刷送出網。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => null,
				'message' => '送出退刷時綠界設定正在儲存，所以這一步沒有送到綠界。請重新整理頁面，看過這張訂單的退款紀錄。',
			];
		}

		$response = wp_remote_post(
			Settings::payment_do_action_endpoint(),
			[
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'        => http_build_query( $fields ),
			]
		);

		if ( is_wp_error( $response ) ) {
			// 傳輸層失敗：請求可能已抵達綠界並生效 → indeterminate（禁止盲重送）。
			$this->last_http_status = 0;
			return [
				'success' => false,
				'indeterminate' => true,
				'data'    => null,
				'message' => sprintf( '連線綠界時發生錯誤，沒有收到綠界完整的回覆。連線時的錯誤：「%s」。', $response->get_error_message() ),
			];
		}

		$this->last_http_status = (int) wp_remote_retrieve_response_code( $response );
		$raw                    = (string) wp_remote_retrieve_body( $response );
		$data                   = HttpFormClient::parse_body( $raw );

		if ( $this->last_http_status < 200 || $this->last_http_status >= 300 ) {
			// 非 2xx：結果不確定（可能已處理）→ indeterminate。
			return [
				'success' => false,
				'indeterminate' => true,
				'data'    => $data,
				'message' => sprintf( '綠界回覆 HTTP %d，沒有讀到退款結果。', $this->last_http_status ) . HttpFormClient::provider_reply( $data ),
			];
		}

		// 回應無 RtnCode（無法解析）：不確定 → indeterminate。
		if ( ! isset( $data['RtnCode'] ) || '' === (string) $data['RtnCode'] ) {
			return [
				'success' => false,
				'indeterminate' => true,
				'data'    => $data,
				'message' => '綠界的回覆裡沒有結果代碼（RtnCode），沒有讀到退款結果。' . HttpFormClient::provider_reply( $data ),
			];
		}

		$returned_merchant_id = (string) ( $data['MerchantID'] ?? '' );
		$returned_trade_no    = (string) ( $data['MerchantTradeNo'] ?? '' );
		$returned_provider_id = (string) ( $data['TradeNo'] ?? '' );
		if ( '' === $returned_merchant_id
			|| ! hash_equals( $credentials['merchant_id'], $returned_merchant_id )
			|| '' === $returned_trade_no
			|| ! hash_equals( $merchant_trade_no, $returned_trade_no )
			|| '' === $returned_provider_id
			|| ! hash_equals( $trade_no, $returned_provider_id ) ) {
			// A 2xx response with a different or incomplete identity cannot prove
			// whether this irreversible request succeeded. Freeze it; never classify
			// the unrelated RtnCode as a safe provider rejection.
			return [
				'success'       => false,
				'indeterminate' => true,
				'data'          => $data,
				'message'       => '綠界回覆的商店代號、訂單編號或交易編號空白，或和這筆退款不符，這份回覆沒有採用。' . HttpFormClient::provider_reply( $data ),
			];
		}

		// provider 明確拒絕（RtnCode 存在且非 1）：可安全重試。
		if ( '1' !== (string) $data['RtnCode'] ) {
			return [
				'success' => false,
				'indeterminate' => false,
				'data'    => $data,
				'message' => (string) ( $data['RtnMsg'] ?? '綠界沒有附上原因。' ),
			];
		}

		return [
			'success' => true,
			'indeterminate' => false,
			'data'    => $data,
			'message' => '',
		];
	}

	/**
	 * 金額是否為 canonical TWD 正整數（v0.3.0）
	 *
	 * 綠界信用卡的 TotalAmount 只接受整數新台幣。float 在此是「呼叫端表達整數的載體」，
	 * 不是可四捨五入的近似值——100.4 與 100.5 是呼叫端算錯了，不是我們該替它決定要送
	 * 100 還是 101。非整數一律拒絕。
	 *
	 * @param float|int $amount
	 */
	public static function is_canonical_twd( $amount ): bool {
		return ( is_int( $amount ) || is_float( $amount ) ) && null !== EcpayAmount::from_core( $amount );
	}

	private function clean_item_name( object $order ): string {
		$base = 'YS CART Order ' . (string) ( $order->order_number ?? $order->id ?? '' );
		$base = wp_strip_all_tags( $base );
		$base = preg_replace( '/[\x00-\x1F\x7F]/u', '', $base ) ?: $base;
		$base = Utf8Text::truncate( $base, 190 );

		return '' !== trim( $base ) ? $base : 'YS CART Order';
	}
}
