<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Shipping\Ecpay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSUsedPaymentCode;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\CoreShippingContract;
use YangSheep\YSCartEcpay\Support\ExactMaintenanceLease;
use YangSheep\YSCartEcpay\Support\ExactSettingsReader;
use YangSheep\YSCartEcpay\Support\HttpFormClient;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;
use YangSheep\YSCartEcpay\Support\Utf8Text;

/**
 * 綠界物流建單／列印
 *
 * 所有 wire 欄位一律由 {@see EcpayShippingCatalog} 的 descriptor 導出，
 * 沒有任何一個值是在這裡寫死的。
 */
final class EcpayShippingRequester {
	/** 核心讀這三個宣告，才會對綠界開放「放掉舊單直接重建」、共同列印與查回既有物流單。較舊的核心不讀。 */
	public static function local_abandonment_contract(): string { return CoreShippingContract::CONTRACT; }
	public static function print_coverage_contract(): string { return 'ys.shipping.ecpay_print:v1'; }
	public static function created_resolution_contract(): string { return 'ys.shipping.ecpay_created_resolution:v1'; }

	/** 核心的貨到付款金流 ID。 */
	private const COD_GATEWAY_ID = 'ys_ec_cod';

	private EcpayShipping $method;
	private HttpFormClient $http;
	private ?object $resolution_lease = null;
	private ?array $resolution_source = null;

	public function __construct( EcpayShipping $method, ?HttpFormClient $http = null ) {
		$this->method = $method;
		$this->http   = $http ?: new HttpFormClient();
	}

	/**
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed>
	 */
	public function create_order( array $order_data ): array {
		if ( ! ShippingMethodOperability::is_operable( $this->method->get_id() ) ) {
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => self::NOT_OPERABLE_MESSAGE,
			];
		}

		// 🔴 v0.2.16 reader lease：與設定 commit **真互斥**（writer acquire 時
		// 讓步給活著的 reader；reader 註冊後 bracket 再查 writer）——不是先前做法的
		// 唯讀檢查（check → commit → HTTP 的窗口已封）。null＝設定變更進行中或
		// 前次變更 crash 未修復：拒送是明確失敗（一個 byte 都沒送出去，可重試）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出任何資料給綠界。請到綠界設定頁確認已儲存，再重新操作一次。',
			];
		}

		$method_id   = $this->method->get_id();
		$credentials = Settings::logistics_credentials_for_method( $method_id );
		$fields      = $this->build_create_fields( $order_data, $credentials );

		// 🔴 送出前 own-row fence：stalled 超過 READER_TTL 而被 writer 收割的
		// request 在這裡死掉——舊憑證簽好的請求一個 byte 都不出網。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return [
				'success'           => false,
				'outcome'           => 'provider_failed',
				'message'           => '建立物流單時綠界設定正在儲存，所以這次沒有送出任何資料給綠界。請重新操作一次。',
				'merchant_trade_no' => $fields['MerchantTradeNo'],
			];
		}

		// 🔴 建單走**一般** form decoder，不是 VerifiedEncodedStr。
		//
		// 官方 SDK 對 `/Express/Create` 用的是 `PostWithCmvStrResponseService`
		// （`example/Logistics/Domestic/CreateCvs.php`、`CreateHome.php`），
		// literal `+` 保留規則只適用於 `PostWithCmvVerifiedEncodedStrResponseService`
		// 的 `/Helper/QueryLogisticsTradeInfo`（見 query_status()）。
		//
		// 兩者共用同一個 decoder 的後果不是「解出來不好看」：建單回應帶空白的欄位
		// （`UpdateStatusDate` 等）會被解成 literal `+`，CheckMacValue 於是驗不過，
		// 綠界那邊已經成立的單在本站永遠停在 indeterminate。契約見
		// tests/regression/v030_logistics_response_decoder_routing.php。
		$result = $this->http->post( Settings::logistics_endpoint( '/Express/Create', $method_id ), $fields );
		if ( ! $result['success'] ) {
			// 🔴 傳輸層說不出「對方有沒有收到」，因此一律往上傳 indeterminate。
			// 缺 outcome 時也當 indeterminate——缺欄位不是「明確失敗」。
			return [
				'success'           => false,
				'outcome'           => (string) ( $result['outcome'] ?? 'indeterminate' ),
				'message'           => $result['message'],
				'merchant_trade_no' => $fields['MerchantTradeNo'],
			];
		}

		$params = $result['params'];

		// 🔴 官方的同步失敗回應是 `0|ErrorMessage`——**沒有簽章**，因為它根本沒有
		// key=value 可簽（官方 SDK 收建單回應用的是不驗簽的 `StrResponse`）。
		//
		// 舊版把它丟給 `verify_create_response()`，缺 `CheckMacValue` 就驗不過 →
		// 判成 `indeterminate` → 那張訂單從此卡住，要人去綠界後台確認一張
		// **根本沒建立**的單。但這不是第三方送來的訊息，是我們自己這一次 HTTP
		// 的直接回應，前綴 `0` 就是綠界明說「沒建立」。
		//
		// 因此：前綴不是 `1` 的**數字前綴**＝明確拒絕（可以安全地開下一次）。
		//
		// 🔴 v0.2.13：stage 實測到第二種拒絕形狀——`10500040|商品金額範圍為1~20000元`、
		// `10500057|該收件人地址…`（數字**錯誤碼**開頭，同樣無簽章、同樣是我們這一次
		// HTTP 的直接回應）。v0.2.12 只認 `0|`，錯誤碼開頭的會落到 indeterminate：
		// 安全（不會重複建單）但把常見的欄位錯誤都變成人工裁決。
		// 成功**只有** `1|`；完全沒有數字前綴的形狀維持 indeterminate（不知道≠沒建立）。
		$status_prefix = (string) ( $params['_status_prefix'] ?? '' );
		if ( '' !== $status_prefix && '1' !== $status_prefix ) {
			return [
				'success'           => false,
				'outcome'           => 'provider_failed',
				'message'           => (string) ( $params['RtnMsg'] ?? '綠界沒有建立這張物流單，也沒有附上原因。' ),
				'merchant_trade_no' => $fields['MerchantTradeNo'],
				'raw_response'      => $result['body'],
			];
		}

		// 🔴 驗不過簽章 ≠ 沒建單。我們收到了一份看不懂的回應，而綠界那邊很可能
		// 已經成立了一張單。當成明確失敗會放行下一次建單。
		if ( ! $this->verify_create_response( $params, $credentials ) ) {
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => '建單要求已經送出，但綠界的回覆沒有通過檢查碼（CheckMacValue）核對。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' . HttpFormClient::provider_reply( $params ),
				'raw_response' => $result['body'],
			];
		}

		// A valid signature proves who signed the response, not which concurrent request
		// it belongs to. Bind the returned logistics ID to the exact durable trade number.
		$returned_trade_no = trim( (string) ( $params['MerchantTradeNo'] ?? '' ) );
		if ( '' === $returned_trade_no || ! hash_equals( (string) $fields['MerchantTradeNo'], $returned_trade_no ) ) {
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => '建單要求已經送出，但綠界回覆的訂單編號和這次送出的不符。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' . HttpFormClient::provider_reply( $params ),
				'raw_response' => $params,
			];
		}

		// 這一條才是**明確拒絕**：簽章驗過、綠界明白說「沒建立」。
		$rtn_code = (string) ( $params['RtnCode'] ?? '' );
		if ( ! in_array( $rtn_code, [ '1', '300' ], true ) ) {
			return [
				'success'      => false,
				'outcome'      => 'provider_failed',
				'message'      => (string) ( $params['RtnMsg'] ?? '綠界沒有建立這張物流單，也沒有附上原因。' ),
				'raw_response' => $params,
			];
		}

		// 🔴 回應必須帶回這個方式的「貨才出得去」欄位，缺一個就當建單失敗。
		//
		// C2C 的流程是：賣家拿綠界回的 `CVSPaymentNo`（寄貨編號）＋ 7-ELEVEN 另需的
		// `CVSValidationNo`（驗證碼）到門市機台寄件。少了它們，訂單進得來、**貨出
		// 不去**——而且列印 C2C 託運單的 API 就是要這兩個欄位。
		//
		// 舊版只把 `CVSPaymentNo` 混進 tracking，驗證碼整個丟掉。
		$missing = $this->missing_required_fields( $params );
		if ( [] !== $missing ) {
			// 🔴 RtnCode 已經是成功——綠界那邊**確實建了一張單**，只是回來的資料
			// 不足以出貨。這不是「什麼都沒發生」，因此是 indeterminate 而不是失敗：
			// 當成失敗就會放行下一次建單，於是兩張單。
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => sprintf(
					'綠界回覆已經建立物流單，但回覆裡沒有寄件要用的欄位（%s）。請先到綠界後台查看這張物流單，以及這個物流方式有沒有開通，再決定要不要重新建立。',
					implode( '、', $missing )
				),
				'raw_response' => $params,
			];
		}

		$cvs_payment_no    = trim( (string) ( $params['CVSPaymentNo'] ?? '' ) );
		$cvs_validation_no = trim( (string) ( $params['CVSValidationNo'] ?? '' ) );

		// 🔴 追蹤碼**只**取託運單號（BookingNote）。
		//
		// 舊版沒有它時退回寄貨編號、再退回物流編號——三個語意完全不同的值被塞進
		// 同一個欄位：顧客拿去物流商網站查會查不到，而客服看到「有追蹤碼」就不會
		// 去查為什麼還沒出貨。沒有就是沒有（回單通知會補上）。
		$tracking = trim( (string) ( $params['BookingNote'] ?? '' ) );

		return [
			'success'           => true,
			'tracking_no'       => $tracking,
			'tracking_number'   => $tracking,
			'merchant_trade_no' => $fields['MerchantTradeNo'],
			// 🔴 只認明確的 AllPayLogisticsID。上面的 required_response_fields 已經
			// 保證它非空——不得 fallback 到 MerchantTradeNo，那會讓後續的查詢、
			// 取消、回呼比對全部指向一張不存在的單。
			'provider_trade_no' => trim( (string) $params['AllPayLogisticsID'] ),
			// 寄件代碼分開存：它們是「賣家怎麼把貨交出去」的依據，不是追蹤碼。
			'cvs_payment_no'    => $cvs_payment_no,
			'cvs_validation_no' => $cvs_validation_no,
			// 核心把它寫進 label，之後回呼要用它比對這張單到底是哪一個方式。
			'logistics_subtype' => $this->method->get_logistics_subtype(),
			'shipping_method'   => $this->method->get_id(),
			'is_c2c'            => $this->method->is_c2c(),
			'raw_response'      => $params,
			'message'           => (string) ( $params['RtnMsg'] ?? '' ),
		];
	}

	/**
	 * 回應裡缺了哪些「沒有它就出不了貨」的欄位。
	 *
	 * @param array<string,string> $params
	 * @return array<int,string>
	 */
	private function missing_required_fields( array $params ): array {
		$missing = [];
		foreach ( $this->method->required_response_fields() as $field ) {
			if ( '' === trim( (string) ( $params[ $field ] ?? '' ) ) ) {
				$missing[] = $field;
			}
		}

		return $missing;
	}

	/**
	 * @param array<string,string> $params
	 * @param array{merchant_id:string,hash_key:string,hash_iv:string,test_mode:bool} $credentials
	 */
	private function verify_create_response( array $params, array $credentials ): bool {
		if ( '' === $credentials['merchant_id']
			|| '' === $credentials['hash_key']
			|| '' === $credentials['hash_iv']
			|| empty( $params['CheckMacValue'] )
			|| (string) ( $params['MerchantID'] ?? '' ) !== $credentials['merchant_id'] ) {
			return false;
		}

		// 🔴 `_status_prefix` 是 HttpFormClient 解析 `1|Key=Val&…` 這種回應時**自己加**
		// 的欄位，綠界從來沒送過它，因此它不在簽章的計算範圍內。把它一起丟進
		// CheckMacValue::verify() 會讓每一筆帶前綴的回應都驗不過——症狀是建單其實
		// 成功了，本地卻判定「簽章驗證失敗」，於是物流單變成孤兒。
		//
		// 一律剔除底線開頭的合成欄位再驗。
		$signed = [];
		foreach ( $params as $key => $value ) {
			if ( 0 === strpos( (string) $key, '_' ) ) {
				continue;
			}
			$signed[ $key ] = $value;
		}

		return CheckMacValue::verify( $signed, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
	}

	/**
	 * @param array<string,mixed> $order_data
	 * @param array{merchant_id:string,hash_key:string,hash_iv:string,test_mode:bool} $credentials
	 * @return array<string,string>
	 */
	private function build_create_fields( array $order_data, array $credentials ): array {
		$logistics_type = $this->method->get_logistics_type();
		$is_collection  = $this->resolve_is_collection( $order_data );
		$amount         = $this->resolve_goods_amount( $order_data, $is_collection );

		$fields = [
			'MerchantID'        => $credentials['merchant_id'],
			'MerchantTradeNo'   => $this->make_trade_no( $order_data ),
			'MerchantTradeDate' => current_time( 'Y/m/d H:i:s' ),
			'LogisticsType'     => $logistics_type,
			'LogisticsSubType'  => $this->method->get_logistics_subtype(),
			'GoodsAmount'       => (string) $amount,
			'GoodsName'         => Utf8Text::truncate( wp_strip_all_tags( (string) ( $order_data['product_name'] ?? 'YS CART Order' ) ), 50 ),
			'SenderName'        => Utf8Text::truncate( (string) ( $order_data['sender_name'] ?? Settings::get( Settings::SENDER_KEYS['name'], '' ) ), 10 ),
			'SenderCellPhone'   => (string) ( $order_data['sender_phone'] ?? Settings::get( Settings::SENDER_KEYS['phone'], '' ) ),
			'ReceiverName'      => Utf8Text::truncate( (string) ( $order_data['receiver_name'] ?? '' ), 10 ),
			'ReceiverCellPhone' => (string) ( $order_data['receiver_phone'] ?? '' ),
			'ServerReplyURL'    => rest_url( 'ys-ecommerce/v1/ecpay/logistics-notify' ),
			// 🔴 代收與否由**訂單實際的付款方式**決定，不是物流方式的能力，
			// 也不是一個後台開關。見 resolve_is_collection()。
			'IsCollection'      => $is_collection ? 'Y' : 'N',
		];

		if ( 'CVS' === $logistics_type ) {
			$fields += $this->build_cvs_fields( $order_data );
		} else {
			$fields += $this->build_home_fields( $order_data );
		}

		// 綠界載明 UNIMART／UNIMARTC2C／UNIMARTFREEZE 需一併傳 CollectionAmount
		// （值等於 GoodsAmount），否則建單失敗；代收時所有方式都要帶。
		if ( $is_collection || $this->method->requires_collection_amount() ) {
			$fields['CollectionAmount'] = (string) $amount;
		}

		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		return array_map( 'strval', $fields );
	}

	/**
	 * 送出去的金額
	 *
	 * 🔴 **金額不得改寫。**
	 *
	 * 舊版是 `max( 1, min( 20000, $amount ) )`——對**所有**方式無條件夾住。
	 * 於是一張 25,000 元的黑貓貨到付款訂單，送出去的是
	 * `GoodsAmount=20000, CollectionAmount=20000`：貨照出，錢**少收 5,000**。
	 * 而且本地紀錄與訂單金額還是 25,000，對帳時看不出來。
	 *
	 * 上限是**契約**，不是可以裁切的參數。超過就是這個通路送不了，
	 * 必須在送出之前失敗，讓人去改運送方式或拆單。
	 *
	 * 上限來自型錄 descriptor（官方 guide：CVS 全系列 1~20,000；宅配無上限，
	 * 但 `IsCollection=Y` 一律 20,000）。
	 *
	 * 唯一的例外是 0 元又不代收的訂單，見 sends_goods_price()：沒有要收的錢，這一欄只是商品價值。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function resolve_goods_amount( array $order_data, bool $is_collection ): int {
		if ( ! array_key_exists( 'product_amount', $order_data ) && ! array_key_exists( 'total', $order_data ) ) {
			throw new \RuntimeException( '送來的訂單資料沒有訂單金額，沒有建立綠界物流單。請重新整理訂單頁，核對訂單金額後再建立一次。' );
		}

		$raw    = (float) ( $order_data['product_amount'] ?? $order_data['total'] ?? 0 );
		$amount = (int) round( $raw );

		if ( self::sends_goods_price( $order_data ) ) {
			global $wpdb;
			$items = YSOrder::get_items( (int) ( $order_data['order_id'] ?? 0 ) );
			if ( [] === $items && '' !== (string) $wpdb->last_error ) {
				throw new \RuntimeException( self::ORDER_ITEMS_UNREAD_MESSAGE );
			}
			return self::goods_price( $items, $this->method->amount_max( false ) );
		}

		if ( $amount < 1 ) {
			throw new \RuntimeException(
				sprintf( '訂單金額是 %s 元，綠界物流單的金額至少要 1 元，所以沒有建立物流單。請核對訂單金額，或改用其他物流方式。', (string) $amount )
			);
		}

		$max = $this->method->amount_max( $is_collection );
		if ( null !== $max && $amount > $max ) {
			throw new \RuntimeException(
				sprintf(
					'訂單金額 %1$s 元超過「%2$s」的上限 %3$s 元%4$s，已中止建立物流訂單（金額不會被改寫）。'
					. '請改用其他運送方式或拆單。',
					(string) $amount,
					$this->method->get_title(),
					(string) $max,
					$is_collection ? '（貨到付款）' : ''
				)
			);
		}

		return $amount;
	}

	/**
	 * 這張訂單是不是 0 元（四捨五入到整數）又不代收：綠界最少要填 1 元，這時改填商品原價。
	 *
	 * YS CART 3.0.7 起才這樣填（YSUsedPaymentCode 是那一版才有的類別）；更早的版本照舊不建立。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private static function sends_goods_price( array $order_data ): bool {
		return 0 === (int) round( (float) ( $order_data['product_amount'] ?? $order_data['total'] ?? -1 ) )
			&& self::COD_GATEWAY_ID !== trim( (string) ( $order_data['payment_method'] ?? self::COD_GATEWAY_ID ) )
			&& class_exists( YSUsedPaymentCode::class );
	}

	/**
	 * 商品原價合計：下單時的單價乘數量，訂單折扣、優惠碼、購物金扣掉之前的金額。最少 1 元，超過物流方式的上限就填上限。
	 *
	 * @param array<int,object> $items 訂單明細
	 */
	private static function goods_price( array $items, ?int $max ): int {
		$sum = 0.0;
		foreach ( $items as $item ) {
			$sum += (float) $item->unit_price * (int) $item->quantity;
		}
		$amount = max( 1, (int) round( $sum ) );

		return null === $max ? $amount : min( $amount, $max );
	}

	/**
	 * 本機前置驗證：把所有「不用送出去就知道不行」的檢查跑一次
	 *
	 * 🔴 核心會在 `mark_submitted()` **之前**呼叫這一支。
	 *
	 * 這些檢查本來就都在 `build_create_fields()` 裡（以例外表達），但那時候
	 * 授權列已經是 `submitted` 了，於是「一個 byte 都沒送出去」被記成
	 * 「送出後失去結果」——只能靠人工裁決才放得開。同一份檢查，早跑一次就好。
	 *
	 * @param array<string,mixed> $order_data
	 * @throws \RuntimeException 任何一項不合格
	 */
	public function preflight( array $order_data ): void {
		if ( ! ShippingMethodOperability::is_operable( $this->method->get_id() ) ) {
			throw new \RuntimeException( self::NOT_OPERABLE_MESSAGE );
		}

		// 🔴 v0.2.16 reader lease：在 mark_submitted() 之前就中止，
		// 訂單停在可重試狀態，不會有任何請求出網。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			throw new \RuntimeException( '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出任何資料給綠界。請到綠界設定頁確認已儲存，再重新操作一次。' );
		}

		$this->build_create_fields( $order_data, Settings::logistics_credentials_for_method( $this->method->get_id() ) );
	}

	/**
	 * 這張訂單要不要代收貨款？
	 *
	 * 🔴 這是**訂單的事實**，不是物流方式的能力，也不是一個後台開關。
	 *
	 * 舊版把兩者混在一起：`supports_cod()` 讀一個後台設定，requester 直接拿它當
	 * `IsCollection`。後果是——只要業主把那個開關打開，**線上已經刷卡付完的訂單
	 * 也會送出 `IsCollection=Y`**，顧客到門市取貨時被再收一次錢。
	 *
	 * 現在只認一件事：這張訂單的付款方式是不是貨到付款。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function resolve_is_collection( array $order_data ): bool {
		// 缺欄位不是 false，是「無法證明」。猜錯任一邊都會出事（漏收 or 重複收），
		// 所以寧可中止，讓呼叫端把訂單的付款方式帶進來。
		if ( ! array_key_exists( 'payment_method', $order_data ) ) {
			throw new \RuntimeException(
				'送來的訂單資料沒有付款方式（payment_method），沒有建立綠界物流單。請重新整理訂單頁，核對付款方式後再建立一次。'
			);
		}

		$payment_method = trim( (string) $order_data['payment_method'] );
		if ( array_key_exists( 'collection_mode', $order_data ) ) {
			$collection_mode = is_string( $order_data['collection_mode'] )
				? strtolower( trim( $order_data['collection_mode'] ) )
				: '';
			if ( ! in_array( $collection_mode, [ 'prepaid', 'collect' ], true )
				|| ( 'collect' === $collection_mode && self::COD_GATEWAY_ID !== $payment_method )
				|| ( 'prepaid' === $collection_mode && self::COD_GATEWAY_ID === $payment_method ) ) {
				throw new \RuntimeException( self::COLLECTION_MODE_MISMATCH_MESSAGE );
			}
			if ( 'collect' === $collection_mode && ! $this->method->supports_cod() ) {
				throw new \RuntimeException( sprintf( self::COD_UNSUPPORTED_MESSAGE, $this->method->get_id() ) );
			}
			return 'collect' === $collection_mode;
		}
		if ( self::COD_GATEWAY_ID !== $payment_method ) {
			return false;
		}

		// 訂單說要代收，但這個通路不能代收——這是矛盾，不是可以「盡力而為」的情況。
		if ( ! $this->method->supports_cod() ) {
			throw new \RuntimeException( sprintf( self::COD_UNSUPPORTED_MESSAGE, $this->method->get_id() ) );
		}

		return true;
	}

	/**
	 * 超商專屬欄位。
	 *
	 * @param array<string,mixed> $order_data
	 * @return array<string,string>
	 */
	private function build_cvs_fields( array $order_data ): array {
		$store_id = trim( (string) ( $order_data['receiver_store_id'] ?? '' ) );

		// 綠界明載門市代號必須來自電子地圖，不可手填猜測；空值送出去只會拿到
		// 一個難查的錯誤碼，不如在這裡就說清楚。
		if ( '' === $store_id ) {
			throw new \RuntimeException(
				'這張訂單還沒有選取貨門市（收件門市代號是空的），沒有建立綠界物流單。請在訂單頁按「重選超商」選好門市，再建立一次。'
			);
		}

		$fields = [ 'ReceiverStoreID' => $store_id ];

		// 🔴 `ReturnStoreID` 是**選填**，而且**只有 7-ELEVEN C2C（UNIMARTC2C）吃**
		// ——官方規格明載「未設定時退回原寄件門市」。
		//
		// 因此：不適用的 subtype 一個字都不送（送了是把別人的合約塞給它），
		// 適用但業主沒填也不是錯誤（綠界有預設行為），只在真的有值時才帶上去。
		if ( $this->method->supports_return_store() ) {
			$return_store = $this->method->get_return_store_id();
			if ( '' !== $return_store ) {
				$fields['ReturnStoreID'] = $return_store;
			}
		}

		return $fields;
	}

	/**
	 * 宅配專屬欄位。
	 *
	 * @param array<string,mixed> $order_data
	 * @return array<string,string>
	 */
	private function build_home_fields( array $order_data ): array {
		$fields = [
			'SenderZipCode'   => (string) ( $order_data['sender_zipcode'] ?? Settings::get( Settings::SENDER_KEYS['zipcode'], '' ) ),
			'SenderAddress'   => (string) ( $order_data['sender_address'] ?? Settings::get( Settings::SENDER_KEYS['address'], '' ) ),
			'ReceiverZipCode' => (string) ( $order_data['receiver_zipcode'] ?? '' ),
			'ReceiverAddress' => (string) ( $order_data['receiver_address'] ?? '' ),
		];

		// 🔴 溫層／距離／規格／指定時段是**黑貓的合約**。綠界官方明載中華郵政
		// 「請忽略」這些欄位，因此由 descriptor 決定送不送，而不是所有宅配一視同仁。
		//
		// 另外：溫層是**物流方式的屬性**。舊版讀 `$order_data['temperature_code']`，
		// 而那個 key 全 repo 只出現在讀取的那一行、沒有任何寫入點——因此宅配永遠
		// 送常溫（0001）。賣冷藏／冷凍商品時，貨到就已經退冰了。
		if ( $this->method->sends_home_conditions() ) {
			$fields['Temperature']   = $this->method->get_temperature_code();
			$fields['Distance']      = '00';
			$fields['Specification'] = '0001';
			// 🔴 取件與送達**兩個**時段都要送。官方 TCAT 範例
			// （`SDK_PHP/example/Logistics/Domestic/CreateHome.php:33-34`）兩個都在，
			// 舊版只送了 `ScheduledDeliveryTime`。`4` = 不限時。
			$fields['ScheduledPickupTime']   = '4';
			$fields['ScheduledDeliveryTime'] = '4';
		}

		// 🔴 綠界官方明載：LogisticsSubType=POST 時 GoodsWeight 必填（上限 20 公斤）。
		// 舊版完全沒送這個欄位，郵局宅配根本建不了單。
		if ( $this->method->requires_goods_weight() ) {
			$fields['GoodsWeight'] = $this->resolve_goods_weight( $order_data );
		}

		return $fields;
	}

	/**
	 * 包裹重量（公斤，最多三位小數，上限 20）。
	 *
	 * 優先用訂單算出來的重量；商品沒填重量的站台會算出 0，此時退回後台的預設值。
	 * 兩邊都沒有就中止——猜一個重量會讓郵資算錯，而且錯在賣家身上。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function resolve_goods_weight( array $order_data ): string {
		// 🔴 null＝核心讀取失敗（SQL error），不是「這張訂單沒有重量」。
		// 把它退回後台預設值，等於拿一個猜來的重量送單。
		if ( array_key_exists( 'goods_weight', $order_data ) && null === $order_data['goods_weight'] ) {
			throw new \RuntimeException(
				'沒有讀到訂單的商品重量，中華郵政一定要有重量，所以沒有建立物流單。請重新操作一次。'
			);
		}

		// 🔴 呼叫端**明確**給了重量就以它為準，給 0 或負數是明確的錯誤資料——
		// 不得悄悄換成後台預設值。0 的意思是「這批貨沒有重量」，那不是一個
		// 可以拿去報關／算郵資的事實；用一個猜來的預設值送出去，錯的是賣家的錢。
		//
		// 後台預設值只在呼叫端**根本沒提供**這個欄位時當後援（舊核心）。
		if ( array_key_exists( 'goods_weight', $order_data ) ) {
			$weight = (float) $order_data['goods_weight'];
		} else {
			$weight = $this->method->get_default_goods_weight();
		}

		if ( $weight <= 0.0 ) {
			throw new \RuntimeException(
				sprintf(
					'物流方式 %s 需要有效的包裹重量（綠界規定中華郵政必填），但取得的是 %s，已中止建立物流訂單。'
					. '請確認商品重量或後台的包裹預設重量。',
					$this->method->get_id(),
					number_format( $weight, 3, '.', '' )
				)
			);
		}

		// 🔴 超過上限一律中止，**不 clamp**。
		//
		// 把 25 公斤悄悄改成 20 公斤送出去，綠界收下的是一張錯的單：運費算錯、
		// 到了門市才發現超重被退，而系統這邊看起來一切正常。
		if ( $weight > 20.0 ) {
			throw new \RuntimeException(
				sprintf(
					'包裹重量 %s 公斤超過中華郵政上限 20 公斤，已中止建立物流訂單（請改用其他物流方式或分批出貨）。',
					number_format( $weight, 3, '.', '' )
				)
			);
		}

		return number_format( $weight, 3, '.', '' );
	}

	/**
	 * 特店交易編號。
	 *
	 * 🔴 **由核心的建單授權提供**，不是在這裡編的。
	 *
	 * 授權在打給綠界**之前**就把這個編號落盤了，因此「本地那一列」與「綠界那張單」
	 * 必然對得起來。供應商自己另外編一個的話，回應遺失時本地就查不到那張單——
	 * 而查不到的下一步通常是再送一次，也就是同一張訂單出兩次貨。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function make_trade_no( array $order_data ): string {
		$trade_no = trim( (string) ( $order_data['merchant_trade_no'] ?? '' ) );
		if ( '' === $trade_no ) {
			throw new \RuntimeException(
				'YS CART 沒有提供這次建單的特店交易編號（merchant_trade_no），所以沒有建立綠界物流單。請重新操作一次。'
			);
		}

		if ( strlen( $trade_no ) > 20 ) {
			throw new \RuntimeException(
				sprintf( '特店交易編號 %s 超過綠界上限 20 字元，沒有建立綠界物流單。請到綠界後台處理這張訂單的出貨。', $trade_no )
			);
		}

		return $trade_no;
	}

	/**
	 * Cancel a provider logistics order when an exact method contract exists.
	 *
	 * Only UNIMARTC2C has a documented cancellation endpoint.  Every other
	 * method returns `unsupported` before network I/O.  A request that could
	 * have reached the provider but lacks an exact terminal response remains
	 * indeterminate so the core keeps the order-level dispatch lock.
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function cancel_order( array $context = [] ): array {
		$method_id = $this->method->get_id();
		$spec      = EcpayShippingCatalog::cancel_spec( $method_id );
		if ( null === $spec ) {
			return [
				'success' => false,
				'outcome' => 'unsupported',
				'message' => '綠界沒有提供這個物流方式的線上取消，這次沒有送出取消請求。請到綠界後台處理這張物流單。',
			];
		}

		if ( ! ShippingMethodOperability::is_operable( $method_id ) ) {
			return $this->indeterminate_result( self::NOT_OPERABLE_MESSAGE );
		}

		// 🔴 v0.2.16 reader lease：設定 commit 期間不得以「可能隨後被回滾的
		// 簽章」出網。未送出任何請求；indeterminate 保留 dispatch lock，可重試。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return $this->indeterminate_result( '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出取消請求。請到綠界設定頁確認已儲存，再重新操作一次。' );
		}

		$provider_trade_no = trim( (string) ( $context['provider_trade_no'] ?? '' ) );
		$cvs_payment_no    = trim( (string) ( $context['cvs_payment_no'] ?? '' ) );
		$cvs_validation_no = trim( (string) ( $context['cvs_validation_no'] ?? '' ) );
		$merchant_trade_no = trim( (string) ( $context['merchant_trade_no'] ?? '' ) );
		$bound_provider     = trim( (string) ( $context['provider'] ?? '' ) );
		$bound_method       = trim( (string) ( $context['shipping_method'] ?? '' ) );
		$bound_subtype      = strtoupper( trim( (string) ( $context['logistics_subtype'] ?? '' ) ) );

		if ( '' === $provider_trade_no
			|| '' === $cvs_payment_no
			|| '' === $cvs_validation_no
			|| '' === $merchant_trade_no
			|| ! hash_equals( $this->method->get_provider(), $bound_provider )
			|| ! hash_equals( $method_id, $bound_method )
			|| ! hash_equals( $spec['logistics_subtype'], $bound_subtype ) ) {
			return $this->indeterminate_result( '這張物流單缺少取消要用的編號（綠界物流編號、寄貨編號、驗證碼或訂單編號），或記錄的物流方式不符，這次沒有送出取消請求。請到綠界後台處理這張物流單。' );
		}

		$credentials = Settings::logistics_credentials_for_method( $method_id );
		$fields      = [
			'MerchantID'         => $credentials['merchant_id'],
			'AllPayLogisticsID'  => $provider_trade_no,
			'CVSPaymentNo'       => $cvs_payment_no,
			'CVSValidationNo'    => $cvs_validation_no,
			'PlatformID'         => '',
		];
		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		// 🔴 pre-send fence（同 create_order）。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return $this->indeterminate_result( '取消物流單時綠界設定正在儲存，所以這次沒有送出取消請求。請重新操作一次。' );
		}

		$result = $this->http->post( Settings::logistics_endpoint( $spec['path'], $method_id ), $fields );
		if ( ! $result['success'] ) {
			return $this->indeterminate_result( (string) $result['message'], (string) $result['body'] );
		}

		$body = (string) $result['body'];
		if ( '1|OK' === $body ) {
			return [
				'success'      => true,
				'outcome'      => 'terminal_cancelled',
				'message'      => '綠界已經取消這張物流單。',
				'raw_response' => $body,
			];
		}

		if ( str_starts_with( $body, '0|' ) ) {
			$reply = trim( substr( $body, 2 ) );
			return [
				'success'      => false,
				'outcome'      => 'terminal_not_cancelled',
				'message'      => '' === $reply ? '綠界沒有取消這張物流單，也沒有附上原因。' : '綠界沒有取消這張物流單。' . HttpFormClient::provider_reply( [ 'RtnMsg' => $reply ] ),
				'raw_response' => $body,
			];
		}

		return $this->indeterminate_result( '取消請求已經送出，但綠界的回覆不是取消成功，也不是明確拒絕。請到綠界後台查看這張物流單有沒有取消。', $body );
	}

	/**
	 * Query the provider by logistics ID and bind the signed response back to
	 * both durable identifiers.  Query V5 declares AllPayLogisticsID and
	 * MerchantTradeNo mutually exclusive, so the local trade number must never
	 * appear on this request wire even though it remains mandatory for response
	 * correlation.
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function query_status( string $tracking_number, array $context = [] ): array {
		$method_id  = $this->method->get_id();
		$descriptor = EcpayShippingCatalog::get( $method_id );
		if ( ! ShippingMethodOperability::is_operable( $method_id ) ) {
			return $this->indeterminate_result( self::NOT_OPERABLE_MESSAGE );
		}

		// 🔴 v0.2.16 reader lease：同 create/cancel——設定 commit 期間不出網。
		$lease = $this->resolution_lease ?? ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return $this->indeterminate_result( '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出查詢。請到綠界設定頁確認已儲存，再重新操作一次。' );
		}

		$provider_trade_no = trim( $tracking_number );
		$merchant_trade_no = trim( (string) ( $context['merchant_trade_no'] ?? '' ) );
		$bound_provider     = trim( (string) ( $context['provider'] ?? '' ) );
		$bound_method       = trim( (string) ( $context['shipping_method'] ?? '' ) );
		$bound_subtype      = strtoupper( trim( (string) ( $context['logistics_subtype'] ?? '' ) ) );
		$expected_subtype   = strtoupper( trim( (string) ( $descriptor['logistics_subtype'] ?? '' ) ) );
		$expected_type      = strtoupper( trim( (string) ( $descriptor['logistics_type'] ?? '' ) ) ) . '_' . $expected_subtype;
		if ( ! is_array( $descriptor )
			|| '' === $provider_trade_no
			|| '' === $merchant_trade_no
			|| '' === $expected_subtype
			|| ! hash_equals( $this->method->get_provider(), $bound_provider )
			|| ! hash_equals( $method_id, $bound_method )
			|| ! hash_equals( $expected_subtype, $bound_subtype ) ) {
			return $this->indeterminate_result( '這張物流單缺少查詢要用的編號（綠界物流編號或訂單編號），或記錄的物流方式不符，這次沒有送出查詢。請到綠界後台查看這張物流單。' );
		}

		$credentials = Settings::logistics_credentials_for_method( $method_id );
		$fields      = [
			'MerchantID'        => $credentials['merchant_id'],
			'AllPayLogisticsID' => $provider_trade_no,
			'TimeStamp'         => (string) time(),
			'PlatformID'        => '',
		];
		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		// 🔴 pre-send fence（同 create_order）。查回既有物流單時另外核對原站連線沒有換。
		if ( null !== $this->resolution_source
			? ! \YangSheep\Ecommerce\Services\Shipping\YSEcpayPrintAdapter::lease_matches( $lease, $this->resolution_source['db'], $this->resolution_source['scope'], null )
			: ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return $this->indeterminate_result( '查詢物流單時綠界設定正在儲存，所以這次沒有送出查詢。請重新操作一次。' );
		}

		$result = $this->http->post_verified( Settings::logistics_endpoint( EcpayShippingCatalog::query_path(), $method_id ), $fields );
		if ( null !== $this->resolution_source && ! \YangSheep\Ecommerce\Services\Shipping\YSEcpayPrintAdapter::mutation_scope( $this->resolution_source['db'], $this->resolution_source['scope'] ) ) {
			return $this->indeterminate_result( '查詢途中資料庫連線已變更，沒有補記物流資料。請重新整理訂單頁後再查一次。' );
		}
		if ( ! $result['success'] ) {
			return $this->indeterminate_result( (string) $result['message'], (string) $result['body'] );
		}

		$params = (array) $result['params'];
		if ( ! CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' ) ) {
			return $this->indeterminate_result( '綠界的查詢回覆沒有通過檢查碼（CheckMacValue）核對，這次查到的內容沒有採用。請重新查詢一次，或到綠界後台查看這張物流單。' . HttpFormClient::provider_reply( $params ), (string) $result['body'] );
		}

		$returned_merchant_id = (string) ( $params['MerchantID'] ?? '' );
		$returned_provider_id = (string) ( $params['AllPayLogisticsID'] ?? '' );
		$returned_trade_no    = (string) ( $params['MerchantTradeNo'] ?? '' );
		$returned_type        = strtoupper( trim( (string) ( $params['LogisticsType'] ?? '' ) ) );
		$returned_status      = trim( (string) ( $params['LogisticsStatus'] ?? '' ) );
		if ( '' === $returned_merchant_id
			|| '' === $returned_provider_id
			|| '' === $returned_trade_no
			|| '' === $returned_status
			|| ! hash_equals( $credentials['merchant_id'], $returned_merchant_id )
			|| ! hash_equals( $provider_trade_no, $returned_provider_id )
			|| ! hash_equals( $merchant_trade_no, $returned_trade_no )
			|| ! hash_equals( $expected_type, $returned_type ) ) {
			return $this->indeterminate_result( '綠界回覆的編號或物流方式和這張物流單不符，或沒有貨態，這次查到的內容沒有採用。請到綠界後台查看這張物流單。' . HttpFormClient::provider_reply( $params ), (string) $result['body'] );
		}

		return [
			'success'      => true,
			'outcome'      => 'confirmed',
			'message'      => (string) ( $params['RtnMsg'] ?? '' ),
			'data'         => $params,
			'raw_response' => (string) $result['body'],
		];
	}

	/**
	 * 向綠界查一次已經建好的物流單，查到就記到訂單；不重新建單、也不重送。
	 *
	 * $expected 是核心伺服器端交來的建單紀錄，不接受顧客送來的資料。
	 */
	public function resolve_created_operation( object $expected, string $provider_trade_no, string $note ): array {
		$failure = static fn( string $code ): array => [ 'success' => false, 'outcome' => $code,
			'message' => '沒有取得綠界這張物流單的完整資料，所以沒有補記到訂單。請到綠界後台核對這張物流單，或從訂單頁重新建立物流單；重新建立不會作廢綠界那邊的舊單，舊單請到綠界後台處理。' ];
		$reader = CoreShippingContract::READER; $authority = CoreShippingContract::AUTHORITY;
		$adapter = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSEcpayPrintAdapter';
		if ( ! CoreShippingContract::available() || ! CoreShippingContract::print_available() || $provider_trade_no === '' || trim( $provider_trade_no ) !== $provider_trade_no ) { return $failure( 'unsupported_descriptor_pair' ); }
		try {
			$api = new \ReflectionMethod( $authority, 'resolve_ecpay_created' );
			if ( ! $api->isPublic() || ! $api->isStatic() || $api->getNumberOfParameters() !== 4 ) { return $failure( 'unsupported_descriptor_pair' ); }
		} catch ( \Throwable $error ) { return $failure( 'unsupported_descriptor_pair' ); }
		$db = $GLOBALS['wpdb'] ?? null; $scope = is_object( $db ) ? $reader::capture_scope( $db ) : null;
		$order_id = $reader::id( $expected->order_id ?? null );
		if ( null === $scope || null === $order_id || ! $adapter::mutation_scope( $db, $scope ) ) { return $failure( 'source_unavailable' ); }
		try {
			$guard = $authority::with_order_serialization( $order_id, function () use ( $expected, $provider_trade_no, $note, $reader, $authority, $adapter, $db, $scope, $order_id, $failure ): array {
				try {
					if ( ! $adapter::mutation_scope( $db, $scope ) ) { return $failure( 'source_unavailable' ); }
					$rows = $reader::rows( $db, $scope, 'shipping_label_attempts', $order_id );
					$barrier = false === $rows ? false : $reader::barrier( $db, $scope, $order_id, null, $rows );
					if ( false === $barrier ) { return $failure( 'history_unavailable' ); }
					$found = array_values( array_filter( $rows, static fn( $row ): bool => ( $row->operation_key ?? null ) === ( $expected->operation_key ?? null ) ) );
					if ( count( $found ) !== 1 ) { return $failure( 'attempt_ambiguous' ); }
					$row = $found[0];
					foreach ( [ 'id', 'order_id', 'operation_key', 'provider', 'shipping_method', 'merchant_trade_no' ] as $key ) {
						if ( ! property_exists( $expected, $key ) || ! property_exists( $row, $key ) || (string) $row->{$key} !== (string) $expected->{$key} ) { return $failure( 'attempt_binding_changed' ); }
					}
					if ( $reader::retired( $barrier, $row ) || ( $row->provider ?? null ) !== 'ecpay' || ( $row->shipping_method ?? null ) !== $this->method->get_id()
						|| ! in_array( $row->state ?? null, [ 'indeterminate', 'created' ], true ) || ( $row->active_order_key ?? null ) !== $authority::active_order_key( $order_id ) ) { return $failure( 'attempt_not_current' ); }
					$active = $authority::active_attempt( $order_id );
					if ( ! $adapter::mutation_scope( $db, $scope ) || ! is_object( $active ) || $reader::id( $active->id ?? null ) !== (int) $row->id ) { return $failure( 'attempt_not_current' ); }
					$root = $scope['table_prefix'] . YS_ECOMMERCE_TABLE_PREFIX;
					if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $root ) ) { return $failure( 'source_unavailable' ); }
					$db->last_error = '';
					$holder = $db->get_row( $db->prepare( 'SELECT order_id, active_attempt_id FROM ' . $root . 'shipping_dispatch_guards WHERE order_id = %d', $order_id ) );
					if ( ! $adapter::mutation_scope( $db, $scope ) || '' !== (string) ( $db->last_error ?? '' ) || ! is_object( $holder )
						|| $reader::id( $holder->order_id ?? null ) !== $order_id || $reader::id( $holder->active_attempt_id ?? null ) !== (int) $row->id ) { return $failure( 'attempt_holder_changed' ); }
					$spec = EcpayShippingCatalog::get( $this->method->get_id() );
					if ( null === $spec ) { return $failure( 'method_unknown' ); }
					$descriptor = [ 'order_id' => $order_id, 'operation_key' => $row->operation_key, 'provider' => 'ecpay',
						'shipping_method' => $row->shipping_method, 'logistics_subtype' => $spec['logistics_subtype'],
						'merchant_trade_no' => $row->merchant_trade_no, 'provider_trade_no' => $provider_trade_no ];
					$this->resolution_source = [ 'db' => $db, 'scope' => $scope ];
					$this->resolution_lease = $adapter::acquire_lease( $db, $scope );
					if ( null === $this->resolution_lease ) { return $failure( 'provider_maintenance' ); }
					$answer = $this->query_status( $provider_trade_no, $descriptor );
					$params = $answer['data'] ?? null;
					if ( true !== ( $answer['success'] ?? false ) || ! is_array( $params ) || ! self::validate_created_resolution_descriptor( $descriptor, $params ) ) { return $failure( 'verified_codes_unavailable' ); }
					$lease = $this->resolution_lease; $this->resolution_lease = null; $this->resolution_source = null;
					if ( ! $adapter::close_lease( $lease, $db, $scope ) ) { return $failure( 'provider_lease_close_unproven' ); }
					if ( ! $authority::resolve_ecpay_created( $row->operation_key, $note, $descriptor, $params ) ) { return $failure( 'descriptor_not_committed' ); }
					return [ 'success' => true, 'outcome' => 'pending_reconciliation', 'message' => '已向綠界查到這張物流單並記到訂單。沒有重新建單，訂單與付款狀態沒有變更。' ];
				} finally {
					$lease = $this->resolution_lease; $this->resolution_lease = null; $this->resolution_source = null;
					if ( null !== $lease ) { $adapter::close_lease( $lease, $db, $scope ); }
					if ( ! $adapter::mutation_scope( $db, $scope ) ) { $authority::abandon_owned_serialization_session( $order_id, $db, [], $scope['handle'], true ); }
				}
			} );
			return true === ( $guard['guard'] ?? false ) && is_array( $guard['result'] ?? null ) && in_array( $guard['serialization_release'] ?? null, [ 'released', 'reentrant' ], true )
				&& $adapter::mutation_scope( $db, $scope ) ? $guard['result'] : $failure( 'source_or_guard_release_unproven' );
		} catch ( \Throwable $error ) { return $failure( 'provider_resolution_failed' ); }
	}

	/** 核對綠界查詢回應的簽章與每一個編號；綠界沒回的必要編號就算不符，不拿本站資料補。 */
	public static function validate_created_resolution_descriptor( array $descriptor, array $params ): bool {
		$method = $descriptor['shipping_method'] ?? null;
		$spec = is_string( $method ) ? EcpayShippingCatalog::get( $method ) : null;
		if ( null === $spec || ( $descriptor['provider'] ?? null ) !== 'ecpay' || ( $descriptor['logistics_subtype'] ?? null ) !== $spec['logistics_subtype'] ) { return false; }
		foreach ( $params as $key => $value ) { if ( ! is_string( $key ) || ! is_scalar( $value ) ) { return false; } }
		foreach ( [ 'MerchantID', 'MerchantTradeNo', 'AllPayLogisticsID', 'LogisticsType', 'LogisticsStatus', 'CheckMacValue' ] as $key ) {
			if ( ! is_string( $params[ $key ] ?? null ) || '' === $params[ $key ] ) { return false; }
		}
		foreach ( [ 'CVSPaymentNo', 'CVSValidationNo' ] as $key ) { if ( array_key_exists( $key, $params ) && ! is_string( $params[ $key ] ) ) { return false; } }
		foreach ( $spec['required_response_fields'] as $key ) { if ( ! is_string( $params[ $key ] ?? null ) || '' === $params[ $key ] || trim( $params[ $key ] ) !== $params[ $key ] ) { return false; } }
		$credentials = Settings::logistics_credentials_for_method( $method );
		return $params['MerchantID'] === $credentials['merchant_id'] && $params['MerchantTradeNo'] === ( $descriptor['merchant_trade_no'] ?? null )
			&& $params['AllPayLogisticsID'] === ( $descriptor['provider_trade_no'] ?? null )
			&& $params['LogisticsType'] === $spec['logistics_type'] . '_' . $spec['logistics_subtype']
			&& CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
	}

	/**
	 * @return array{success:false,outcome:string,message:string,raw_response:string}
	 */
	private function indeterminate_result( string $message, string $raw_response = '' ): array {
		return [
			'success'      => false,
			'outcome'      => 'indeterminate',
			'message'      => $message,
			'raw_response' => $raw_response,
		];
	}

	/**
	 * 產生託運單列印網址。
	 *
	 * 🔴 C2C 與 B2C／宅配打的是**不同的端點**，需要的欄位也不同（C2C 要寄貨編號，
	 * 7-ELEVEN 還要驗證碼）。專屬端點與批次能力是獨立契約：FAMIC2C／
	 * UNIMARTC2C／HILIFEC2C 都能以各欄等長的逗號清單批次。
	 *
	 * @param string|array<int,mixed>|array<int,array<string,string>> $provider_trade_no
	 * @param array<string,mixed>                                    $context
	 */
	public function get_print_url( $provider_trade_no, array $context = [] ): string {
		// 核心支援「放掉舊單」時，列印資料要綁定目前使用的物流單；較舊的核心沒有這份資料，維持原本的列印流程。
		$paired      = CoreShippingContract::available();
		$reader      = CoreShippingContract::READER;
		$print_db    = $paired ? ( $GLOBALS['wpdb'] ?? null ) : null;
		$print_scope = is_object( $print_db ) ? $reader::capture_scope( $print_db ) : null;
		if ( $paired && null === $print_scope ) { return ''; }
		if ( $paired && CoreShippingContract::print_available() ) {
			$source = isset( $context['labels'] ) && is_array( $context['labels'] ) && [] !== $context['labels'] ? $context['labels'] : $provider_trade_no;
			$items = is_array( $source ) ? array_values( $source ) : [ $source ]; $ids = [];
			foreach ( $items as $item ) {
				$id = is_array( $item ) ? ( $item['provider_trade_no'] ?? $item['AllPayLogisticsID'] ?? null ) : $item;
				if ( ! is_string( $id ) || '' === $id || trim( $id ) !== $id || sanitize_text_field( $id ) !== $id || str_contains( $id, ',' ) || in_array( $id, $ids, true ) ) { return ''; }
				if ( is_array( $item ) && ( ( isset( $item['shipping_method'] ) && $item['shipping_method'] !== $this->method->get_id() )
					|| ( isset( $item['logistics_subtype'] ) && $item['logistics_subtype'] !== $this->method->get_logistics_subtype() ) ) ) { return ''; }
				$ids[] = $id;
			}
			if ( [] === $ids ) { return ''; }
			$binding = CoreShippingContract::print_bindings( $print_db, $print_scope, $this->method->get_id(), $ids );
			if ( false === $binding || ! $reader::scope_matches( $print_db, $print_scope ) ) { return ''; }
			$handler = '\\YangSheep\\Ecommerce\\Handlers\\YSShippingHandler';
			$result = $handler::batch_print_labels( array_column( $binding['labels'], 'label_id' ) );
			$key = $result['print_key'] ?? null;
			if ( ! $reader::scope_matches( $print_db, $print_scope ) || ! is_string( $key )
				|| 1 !== preg_match( '/\Ays_ec_print_verified_ecpay_[a-f0-9]{32}\z/D', $key ) ) { return ''; }
			return add_query_arg( [ 'action' => 'ys_cart_ecpay_print', 'key' => $key ], admin_url( 'admin-post.php' ) );
		}
		$spec = EcpayShippingCatalog::print_spec( $this->method->get_id() );
		if ( null === $spec || ! ShippingMethodOperability::is_operable( $this->method->get_id() ) ) {
			return '';
		}

		// 🔴 v0.2.16 reader lease：列印 payload 同樣以當下憑證簽章——設定
		// commit 期間不產生（空字串＝按鈕無效，維護結束後重新整理即恢復）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return '';
		}

		// 核心會以 context 附帶完整 label 列（含寄貨編號／驗證碼）——C2C 只有
		// 這條路印得出來。沒有 context 時退回舊行為（只有物流編號）。
		$has_bound_labels = isset( $context['labels'] ) && is_array( $context['labels'] ) && [] !== $context['labels'];
		$source = $has_bound_labels
			? $context['labels']
			: $provider_trade_no;

		$rows = $this->normalize_print_rows( $source );
		if ( [] === $rows ) {
			return '';
		}

		$method_id   = $this->method->get_id();
		$credentials = Settings::logistics_credentials_for_method( $method_id );

		if ( count( $rows ) > 1 && ! $spec['supports_batch'] ) {
			return '';
		}
		if ( is_int( $spec['max_batch'] ) && count( $rows ) > $spec['max_batch'] ) {
			return '';
		}

		$expected_method  = $this->method->get_id();
		$expected_subtype = $this->method->get_logistics_subtype();
		foreach ( $rows as $row ) {
			$id = trim( (string) ( $row['AllPayLogisticsID'] ?? '' ) );
			if ( '' === $id || str_contains( $id, ',' ) ) {
				return '';
			}
			if ( $has_bound_labels ) {
				$row_method  = (string) ( $row['ShippingMethod'] ?? '' );
				$row_subtype = (string) ( $row['LogisticsSubType'] ?? '' );
				if ( $expected_method !== $row_method
					|| ( '' !== $row_subtype && $expected_subtype !== $row_subtype ) ) {
					return '';
				}
			}
		}

		$fields = self::build_print_fields( $rows, $spec, $credentials );
		if ( null === $fields ) {
			return '';
		}
		$payload = [
			'api_url'   => Settings::logistics_endpoint( $spec['path'], $method_id ),
			'fields'    => $fields,
			'method_id' => $this->method->get_id(),
		];
		if ( $paired ) {
			$binding = CoreShippingContract::print_bindings( $print_db, $print_scope, $method_id, array_map( static fn( array $row ): string => (string) $row['AllPayLogisticsID'], $rows ) );
			if ( false === $binding ) {
				return '';
			}
			$payload['local_binding'] = $binding;
		}

		// 🔴 payload 交付（transient）＝這條路徑的「送出」——之後任何人打開
		// 列印 URL 都會 POST 這份簽章。交付前 fence。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) || ( $paired && ! $reader::scope_matches( $print_db, $print_scope ) ) ) {
			return '';
		}

		$key    = wp_generate_password( 24, false, false );
		$stored = set_transient( 'ys_ec_ecpay_print_' . $key, $payload, 10 * MINUTE_IN_SECONDS );
		if ( ! $stored || ( $paired && ! $reader::scope_matches( $print_db, $print_scope ) ) ) {
			return '';
		}

		return add_query_arg(
			[
				'action' => 'ys_cart_ecpay_print',
				'key'    => rawurlencode( $key ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/** 共同列印：回傳的設定讀取權杖只在這次請求內使用，對外回應之前由核心收回。 */
	public function get_print_bundle_with_coverage( array $server_context ): array {
		$empty = [ 'print_key' => '', 'coverage' => null, 'rejected' => [] ];
		if ( ! CoreShippingContract::print_available() ) { return $empty; }
		$coverage = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingPrintCoverage';
		$adapter = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSEcpayPrintAdapter';
		$reader = CoreShippingContract::READER;
		if ( ! $coverage::context( $server_context ) || 'ecpay' !== $server_context['provider']
			|| $this->method->get_id() !== $server_context['method'] || [] === $server_context['items']
			|| ! ShippingMethodOperability::is_operable( $this->method->get_id() ) ) { return $empty; }
		global $wpdb;
		$db = $wpdb; $scope = $reader::capture_scope( $db );
		if ( null === $scope || hash( 'sha256', $scope['database'] . '|' . $scope['table_prefix'] ) !== $server_context['site'] ) { return $empty; }
		$lease = $adapter::acquire_lease( $db, $scope ); $handed = false;
		if ( null === $lease ) { return $empty; }
		try {
			foreach ( $server_context['items'] as $tuple ) {
				$current = $reader::current_label( $db, $scope, $tuple['order_id'] );
				if ( ! $reader::scope_matches( $db, $scope ) || ! is_object( $current )
					|| \YangSheep\Ecommerce\Services\Shipping\YSShippingPrintMarker::tuple( $current ) !== $tuple
					|| $adapter::facts( $current ) !== $adapter::context_facts( $server_context, $tuple['label_id'] ) ) { return $empty; }
			}
			$form = self::covered_print_form( $server_context );
			if ( null === $form || ! $adapter::lease_matches( $lease, $db, $scope ) ) { return $empty; }
			$payload = [ 'print_form' => $form, 'ecpay_context' => $server_context ];
			$bundle = [ 'print_key' => 'ys_ec_ecpay_job_' . bin2hex( random_bytes( 16 ) ), 'payload' => $payload,
				'coverage' => $coverage::proof( $server_context, $server_context['items'], $payload ), 'rejected' => [], '_lease' => $lease ];
			$handed = true;
			return $bundle;
		} finally { if ( ! $handed ) { $adapter::close_lease( $lease, $db, $scope ); } }
	}

	/** 用這個物流方式目前的憑證重組列印表單；換過金鑰後不沿用舊的檢查碼。 */
	private static function covered_print_form( array $context ): ?array {
		$coverage = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingPrintCoverage';
		$adapter = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSEcpayPrintAdapter';
		if ( ! CoreShippingContract::print_available() || ! $coverage::context( $context ) || 'ecpay' !== $context['provider'] || [] === $context['items'] ) { return null; }
		$method = $context['method']; $spec = EcpayShippingCatalog::print_spec( $method ); $descriptor = EcpayShippingCatalog::get( $method );
		if ( null === $spec || null === $descriptor || ! ShippingMethodOperability::is_operable( $method )
			|| ( count( $context['items'] ) > 1 && ! $spec['supports_batch'] )
			|| ( is_int( $spec['max_batch'] ) && count( $context['items'] ) > $spec['max_batch'] ) ) { return null; }
		$credentials = Settings::logistics_credentials_for_method( $method );
		foreach ( [ 'merchant_id', 'hash_key', 'hash_iv' ] as $key ) { if ( ! is_string( $credentials[ $key ] ?? null ) || '' === $credentials[ $key ] ) { return null; } }
		$rows = []; $seen = [];
		foreach ( $context['items'] as $tuple ) {
			$facts = $adapter::context_facts( $context, $tuple['label_id'] );
			if ( null === $facts || $facts['merchant_id'] !== $credentials['merchant_id'] || $tuple['logistics_subtype'] !== $descriptor['logistics_subtype']
				|| $tuple['shipping_method'] !== $method || $tuple['provider'] !== 'ecpay' || isset( $seen[ $tuple['provider_trade_no'] ] ) ) { return null; }
			$row = [ 'AllPayLogisticsID' => $tuple['provider_trade_no'], 'CVSPaymentNo' => $facts['cvs_payment_no'], 'CVSValidationNo' => $facts['validation_no'] ];
			foreach ( $spec['fields'] as $field ) {
				$value = $row[ $field ];
				if ( ! $coverage::wire_number( $value ) ) { return null; }
			}
			$seen[ $tuple['provider_trade_no'] ] = true; $rows[] = $row;
		}
		$fields = self::build_print_fields( $rows, $spec, $credentials );
		$api = Settings::logistics_endpoint( $spec['path'], $method ); $parts = parse_url( $api );
		if ( null === $fields || ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? null )
			|| ! in_array( $parts['host'] ?? null, $adapter::HOSTS, true ) || ( $parts['path'] ?? null ) !== $spec['path']
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['port'] ) ) { return null; }
		return [ 'api_url' => $api, 'fields' => $fields ];
	}

	/** 核心輸出列印表單前呼叫：表單必須和目前憑證、目前物流單重組出來的完全一樣。 */
	public static function validate_print_payload( array $payload ): bool {
		if ( count( $payload ) !== 2 || ! is_array( $payload['ecpay_context'] ?? null ) || ! is_array( $payload['print_form'] ?? null ) ) { return false; }
		global $wpdb;
		$reader = CoreShippingContract::READER;
		if ( ! CoreShippingContract::print_available() ) { return false; }
		$db = $wpdb; $scope = $reader::capture_scope( $db );
		if ( null === $scope || hash( 'sha256', $scope['database'] . '|' . $scope['table_prefix'] ) !== ( $payload['ecpay_context']['site'] ?? null ) ) { return false; }
		$adapter = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSEcpayPrintAdapter';
		$lease = $adapter::acquire_lease( $db, $scope );
		if ( null === $lease ) { return false; }
		try {
			$expected = self::covered_print_form( $payload['ecpay_context'] );
			$valid = null !== $expected && $payload['print_form'] === $expected
				&& $adapter::lease_matches( $lease, $db, $scope );
		} finally { $closed = $adapter::close_lease( $lease, $db, $scope ); }
		return $valid && $closed;
	}

	/** 一般列印網址與共同列印表單共用的欄位組法。 */
	private static function build_print_fields( array $rows, array $spec, array $credentials ): ?array {
		$fields = [ 'MerchantID' => $credentials['merchant_id'] ];
		if ( 'generic' === $spec['endpoint_kind'] ) {
			$ids = array_values( array_map(
				static fn( array $row ): string => (string) ( $row['AllPayLogisticsID'] ?? '' ),
				$rows
			) );

			$fields['AllPayLogisticsID'] = implode( ',', $ids );
			$fields['PlatformID']        = '';
			$fields['PrintMode']         = '1';
		} elseif ( 'specific' === $spec['endpoint_kind'] ) {
			// C2C 專屬端點：每一列的每一個必要欄位都要先驗完。
			// 批次時各欄各自串成逗號清單，因為是從同一組 rows 建立，
			// 數量必然相同；任一格空白就整批 fail-closed，不能只印 row0。
			foreach ( $spec['fields'] as $field ) {
				$values = [];
				foreach ( $rows as $row ) {
					$value = trim( (string) ( $row[ $field ] ?? '' ) );
					if ( '' === $value || str_contains( $value, ',' ) ) {
						return null;
					}
					$values[] = $value;
				}

				$fields[ $field ] = $spec['supports_batch'] ? implode( ',', $values ) : $values[0];
			}
		} else {
			return null;
		}

		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		return $fields;
	}

	/**
	 * 把呼叫端傳來的各種形狀正規化成 [{AllPayLogisticsID, CVSPaymentNo, CVSValidationNo}, ...]。
	 *
	 * 相容三種輸入：單一字串、字串陣列（舊行為，只有物流編號），以及核心新契約
	 * 傳進來的 label 陣列（含寄件代碼）。
	 *
	 * @param string|array<int|string,mixed> $input
	 * @return array<int,array<string,string>>
	 */
	private function normalize_print_rows( $input ): array {
		$items = is_array( $input ) ? array_values( $input ) : [ $input ];
		$rows  = [];

		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				$row = [
					'AllPayLogisticsID' => sanitize_text_field( (string) ( $item['provider_trade_no'] ?? $item['AllPayLogisticsID'] ?? '' ) ),
					'CVSPaymentNo'      => sanitize_text_field( (string) ( $item['cvs_payment_no'] ?? $item['CVSPaymentNo'] ?? '' ) ),
					'CVSValidationNo'   => sanitize_text_field( (string) ( $item['cvs_validation_no'] ?? $item['CVSValidationNo'] ?? '' ) ),
					'ShippingMethod'    => sanitize_key( (string) ( $item['shipping_method'] ?? $item['ShippingMethod'] ?? '' ) ),
					'LogisticsSubType'  => strtoupper( trim( sanitize_text_field( (string) ( $item['logistics_subtype'] ?? $item['LogisticsSubType'] ?? '' ) ) ) ),
				];
			} else {
				$row = [
					'AllPayLogisticsID' => sanitize_text_field( (string) $item ),
					'CVSPaymentNo'      => '',
					'CVSValidationNo'   => '',
					'ShippingMethod'    => '',
					'LogisticsSubType'  => '',
				];
			}

			if ( '' === $row['AllPayLogisticsID'] ) {
				return [];
			}
			$rows[] = $row;
		}

		return $rows;
	}

	// ── 核心 exact 出貨契約（付款後自動取號） ─────────────────────────────────
	//
	// 核心 2.60.0 起，付款後自動取號只走 exact 契約：post-commit worker 把原站 A 的連線（$db）與
	// fence 交給 requester，核心先呼叫 preflight_effect_exact()，取得出貨授權後再呼叫
	// create_order_effect_exact()。後台手動建單仍走上面的 create_order()／preflight()。
	//
	// exact 版與一般路徑只有五個差別；其餘欄位規則、欄位驗證與回應判讀逐條相同
	// （tests/regression/v069_shipping_exact_effect_contract.php 逐方式、逐情境對拍）：
	//   1. 憑證與環境：經 ExactSettingsReader 只讀原站 fenced 設定表，不讀 Settings／設定快取；
	//      寄件人預設、退貨門市、郵局預設重量、物流方式啟用狀態也一樣。
	//   2. ServerReplyURL：由原站 options 表的 home 與 permalink_structure 組成，不呼叫 rest_url()。
	//   3. MerchantTradeDate：取 fence 的 effect_time，不呼叫 current_time()。
	//   4. 設定維護鎖：ExactMaintenanceLease 在原站 options 表以 fence 登記、續約、刪除讀取者列。
	//   5. 每呼叫一次物流方式物件就證明一次原站連線仍是這個請求的閒置原連線；送出前再證明一次。
	// 送出前任何一項不成立都回 rejected_before_send／not_sent（核心放掉授權），不丟例外。
	// 確定送不成、要人修好才能再送的（物流方式不能用、訂單資料不合格）帶 automatic_retry_allowed=false：
	// 核心 3.0.2 起不再重試、在訂單頁提示改手動建立；其餘（連線證明、設定讀不到、維護鎖、讀不到商品重量…）照舊允許重試。

	/** 物流狀態通知的 REST 路由（與一般路徑 rest_url() 用的同一條）。 */
	private const EXACT_REPLY_ROUTE = 'ys-ecommerce/v1/ecpay/logistics-notify';

	private const EXACT_CUSTODY_MESSAGE = '送出前核對不到原本的網站設定與資料庫連線，所以這次沒有送出任何資料給綠界。請重新操作一次。';

	private const EXACT_SETTINGS_MESSAGE = '讀不到原站的綠界物流設定，所以這次沒有送出任何資料給綠界。請到綠界設定頁核對物流設定，再重新操作一次。';

	private const EXACT_MAINTENANCE_MESSAGE = '綠界設定維護中：設定正在儲存，或上一次儲存沒有完成，這次沒有送出任何資料給綠界。請到綠界設定頁確認已儲存，再重新操作一次。';

	/** 物流方式不能用（一般路徑與 exact 路徑同一句；店家在訂單頁看得到，原本是英文）。 */
	private const NOT_OPERABLE_MESSAGE = '綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），這次沒有送出任何資料給綠界。請到綠界設定頁核對物流方式。';

	/** 0 元訂單要填商品原價、訂單明細卻讀不到（兩條路徑同一句）。再操作一次就會再讀，所以可以重試。 */
	private const ORDER_ITEMS_UNREAD_MESSAGE = '這張訂單是 0 元，綠界物流單要填商品原價，但這次沒有讀到訂單的商品，所以沒有建立物流單。請重新操作一次。';

	/** 訂單記下的代收方式和付款方式對不上（兩條路徑同一句；原本是英文）。 */
	private const COLLECTION_MODE_MISMATCH_MESSAGE = '訂單記下的代收方式和付款方式不一致，所以沒有建立綠界物流單。請核對訂單的付款方式和物流方式。';

	/** 訂單要代收、物流方式不支援代收（兩條路徑同一句；%s 是物流方式 ID）。 */
	private const COD_UNSUPPORTED_MESSAGE = '這張訂單是貨到付款，但物流方式 %s 不支援代收貨款，所以沒有建立綠界物流單。請改用其他物流方式。';

	/**
	 * exact 欄位驗證「確定送不成、要人修好才能再送」時，例外帶的代碼（訂單資料不合格）。
	 *
	 * 帶這個代碼的：前置驗證改丟核心的 YSShippingRequestRejected（核心 3.0.2 起有；核心記 preflight_rejected、不重試），
	 * 建單時回 rejected_before_send＋automatic_retry_allowed=false。沒帶的（例如讀不到商品重量）照舊可重試。
	 */
	private const EXACT_FIELD_REJECTED_CODE = 4220;

	/**
	 * exact 前置驗證用的特店交易編號占位值。
	 *
	 * 核心在發出特店交易編號之前就呼叫 preflight_effect_exact()（YSShippingHandler 650-659 驗證；
	 * 取得授權後 913-915 才補上編號）。這個值與核心發的編號同形（YSL＋17 碼，共 20 字元，
	 * YSShippingDispatchAuthority::merchant_trade_no()），只用來驗格式與長度，不會送出。
	 */
	private const EXACT_PREFLIGHT_TRADE_NO = 'YSL' . '0000000000' . '0000000';

	/**
	 * 付款後自動取號的前置驗證（核心 exact 契約；核心在建立出貨授權之前呼叫）。
	 *
	 * 檢查與 preflight() 相同（可操作性、維護鎖、全部欄位驗證），但設定、憑證、回呼網址與時間都只從
	 * 原站連線與 fence 讀；不送出任何請求，結束時刪掉自己的讀取者列。
	 *
	 * 這時核心還沒發特店交易編號：訂單沒有 merchant_trade_no 時，以同形的占位值組欄位
	 * （只驗格式與長度）；有帶就照原值驗。真正的編號在 create_order_effect_exact() 一律要求。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $fence
	 * @throws \RuntimeException 任何一項不合格。物流方式不能用、訂單資料不合格時，核心有 YSShippingRequestRejected（3.0.2 起）
	 *                           就丟它（核心記 preflight_rejected：未送出、不重試、訂單頁提示改手動建立）；其餘照舊是
	 *                           \RuntimeException（核心記 preflight_failed：未送出、可重試）。
	 */
	public function preflight_effect_exact( array $order_data, object $db, array $fence ): void {
		$site = ExactSettingsReader::for_dispatch( $db, $fence );
		if ( null === $site || ! $site->custody_idle() ) {
			throw new \RuntimeException( self::EXACT_CUSTODY_MESSAGE );
		}

		$method = $this->exact_method_snapshot( $site );
		if ( null === $method ) {
			throw new \RuntimeException( self::EXACT_CUSTODY_MESSAGE );
		}

		$token = ExactMaintenanceLease::begin( $site );
		if ( null === $token ) {
			throw new \RuntimeException( self::EXACT_MAINTENANCE_MESSAGE );
		}
		try {
			$material = $this->exact_material( $site, $method, $order_data );
			if ( isset( $material['failure'] ) ) {
				$message = (string) $material['failure']['message'];
				throw false === ( $material['failure']['automatic_retry_allowed'] ?? true )
					? self::exact_rejection( $message )
					: new \RuntimeException( $message );
			}
			try {
				$this->build_create_fields_exact( self::exact_preflight_order( $order_data ), $method, $material );
			} catch ( \RuntimeException $error ) {
				throw self::EXACT_FIELD_REJECTED_CODE === $error->getCode() ? self::exact_rejection( $error->getMessage(), $error ) : $error;
			}
		} finally {
			ExactMaintenanceLease::end( $site, $token );
		}

		if ( ! $site->custody_idle() ) {
			throw new \RuntimeException( self::EXACT_CUSTODY_MESSAGE );
		}
	}

	/**
	 * 付款後自動取號的建單（核心 exact 契約）。
	 *
	 * 回傳形狀與 create_order() 相同（成功的鍵逐一相同，核心以同一套邏輯落盤）；
	 * 送出前的失敗改回核心 exact 契約的 rejected_before_send／not_sent。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $fence
	 * @return array<string,mixed>
	 */
	public function create_order_effect_exact( array $order_data, object $db, array $fence ): array {
		$site = ExactSettingsReader::for_dispatch( $db, $fence );
		if ( null === $site || ! $site->custody_idle() ) {
			return self::exact_pre_send_failure( 'exact_custody_unavailable', self::EXACT_CUSTODY_MESSAGE );
		}

		$method = $this->exact_method_snapshot( $site );
		if ( null === $method ) {
			return self::exact_pre_send_failure( 'exact_method_snapshot_unavailable', self::EXACT_CUSTODY_MESSAGE );
		}

		$token = ExactMaintenanceLease::begin( $site );
		if ( null === $token ) {
			return self::exact_pre_send_failure( 'exact_maintenance_locked', self::EXACT_MAINTENANCE_MESSAGE );
		}
		try {
			return $this->create_order_exact_leased( $order_data, $site, $method, $token );
		} finally {
			ExactMaintenanceLease::end( $site, $token );
		}
	}

	/**
	 * 持有讀取者列期間：讀原站設定、組欄位、送出前 fence 與連線證明、送出、判讀回應。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @return array<string,mixed>
	 */
	private function create_order_exact_leased( array $order_data, ExactSettingsReader $site, array $method, string $token ): array {
		$material = $this->exact_material( $site, $method, $order_data );
		if ( isset( $material['failure'] ) ) {
			return $material['failure'];
		}

		try {
			$fields = $this->build_create_fields_exact( $order_data, $method, $material );
		} catch ( \Throwable $error ) {
			// 訂單資料不合格（帶 EXACT_FIELD_REJECTED_CODE）確定送不成：不讓核心重試；其餘照舊可重試。
			return self::exact_pre_send_failure( 'exact_preflight_failed', $error->getMessage(), self::EXACT_FIELD_REJECTED_CODE !== $error->getCode() );
		}

		// 送出前：讀取者列仍屬於自己（沒被 writer 收割），而且原站連線仍是這個請求的閒置原連線。
		if ( ! ExactMaintenanceLease::fence( $site, $token ) ) {
			return self::exact_pre_send_failure( 'exact_maintenance_overlap', '建立物流單時綠界設定正在儲存，所以這次沒有送出任何資料給綠界。請重新操作一次。' );
		}
		if ( ! $site->custody_idle() ) {
			return self::exact_pre_send_failure( 'exact_custody_lost_before_http', self::EXACT_CUSTODY_MESSAGE );
		}

		$credentials = $material['credentials'];
		$result      = $this->http->post( ExactSettingsReader::logistics_endpoint( '/Express/Create', $credentials ), $fields );

		return $this->interpret_create_response_exact( $result, $fields, $credentials, $method );
	}

	/**
	 * 前置驗證要組的訂單：沒有 merchant_trade_no（核心還沒發）時補同形占位值；有帶就原樣，照常驗。
	 *
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed>
	 */
	private static function exact_preflight_order( array $order_data ): array {
		if ( ! array_key_exists( 'merchant_trade_no', $order_data ) ) {
			$order_data['merchant_trade_no'] = self::EXACT_PREFLIGHT_TRADE_NO;
		}

		return $order_data;
	}

	/**
	 * 一次取齊建單要用的物流方式事實。
	 *
	 * 每呼叫一次物流方式物件就證明一次原站連線仍是這個請求的閒置原連線：呼叫裡把全域連線換成別站，
	 * 下一次呼叫之前就被擋下，後面的呼叫沒有機會再把它換回來（不能洗白）。送出之後不再呼叫物流方式物件。
	 * 會讀設定的兩個方法（get_return_store_id()、get_default_goods_weight()）不在這裡呼叫，改由原站設定讀。
	 *
	 * @return array<string,mixed>|null null＝呼叫丟例外、回傳不合用，或呼叫之後連線證明失敗
	 */
	private function exact_method_snapshot( ExactSettingsReader $site ): ?array {
		$method = $this->method;
		$reads  = [
			'id'                         => static fn() => $method->get_id(),
			'title'                      => static fn() => $method->get_title(),
			'logistics_type'             => static fn() => $method->get_logistics_type(),
			'logistics_subtype'          => static fn() => $method->get_logistics_subtype(),
			'supports_cod'               => static fn() => $method->supports_cod(),
			'supports_return_store'      => static fn() => $method->supports_return_store(),
			'return_store_option'        => static fn() => $method->get_return_store_option(),
			'requires_collection_amount' => static fn() => $method->requires_collection_amount(),
			'amount_max_collect'         => static fn() => $method->amount_max( true ),
			'amount_max_prepaid'         => static fn() => $method->amount_max( false ),
			'sends_home_conditions'      => static fn() => $method->sends_home_conditions(),
			'temperature_code'           => static fn() => $method->get_temperature_code(),
			'requires_goods_weight'      => static fn() => $method->requires_goods_weight(),
			'required_response_fields'   => static fn() => $method->required_response_fields(),
			'is_c2c'                     => static fn() => $method->is_c2c(),
		];

		$snapshot = [];
		foreach ( $reads as $key => $read ) {
			try {
				$snapshot[ $key ] = $read();
			} catch ( \Throwable $error ) {
				unset( $error );
				return null;
			}
			if ( ! $site->custody_idle() ) {
				return null;
			}
		}

		$required = [];
		foreach ( (array) $snapshot['required_response_fields'] as $field ) {
			if ( ! is_scalar( $field ) ) {
				return null;
			}
			$required[] = (string) $field;
		}
		$snapshot['required_response_fields'] = $required;

		return '' !== $snapshot['id'] && null !== EcpayShippingCatalog::get( $snapshot['id'] ) ? $snapshot : null;
	}

	/**
	 * 這次派送要用的原站資料：可操作性、憑證、寄件人預設、退貨門市、郵局預設重量、回呼網址與時間；0 元訂單另讀訂單明細。
	 *
	 * @param array<string,mixed> $method
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed> 失敗時只有 `failure` 一個鍵（送出前失敗的回傳值）
	 */
	private function exact_material( ExactSettingsReader $site, array $method, array $order_data ): array {
		$method_id = (string) $method['id'];

		// 可操作性：與 ShippingMethodOperability::is_operable() 同義（生命週期、憑證完整、郵局要有預設重量）。
		$lifecycle   = $site->shipping_method_lifecycle_allows( $method_id );
		$credentials = null === $lifecycle ? null : $site->logistics_credentials_for_method( $method_id );
		$weight      = null === $credentials ? null : $site->setting( 'shipping_' . $method_id . '_goods_weight', '0' );
		if ( null === $lifecycle || null === $credentials || null === $weight ) {
			return [ 'failure' => self::exact_pre_send_failure( 'exact_settings_unavailable', self::EXACT_SETTINGS_MESSAGE ) ];
		}
		if ( ! $lifecycle
			|| ! ExactSettingsReader::credentials_complete( $credentials )
			|| ( $method['requires_goods_weight'] && (float) $weight <= 0.0 ) ) {
			// 設定讀得到、但確定不能用（店家要先改設定）：不讓核心重試。
			return [ 'failure' => self::exact_pre_send_failure( 'exact_method_not_operable', self::NOT_OPERABLE_MESSAGE, false ) ];
		}

		$sender = [];
		foreach ( Settings::SENDER_KEYS as $field => $key ) {
			$value = $site->setting( $key, '' );
			if ( null === $value ) {
				return [ 'failure' => self::exact_pre_send_failure( 'exact_settings_unavailable', self::EXACT_SETTINGS_MESSAGE ) ];
			}
			$sender[ $field ] = $value;
		}

		$return_store = '';
		if ( $method['supports_return_store'] && '' !== (string) $method['return_store_option'] ) {
			$stored = $site->setting( (string) $method['return_store_option'], '' );
			if ( null === $stored ) {
				return [ 'failure' => self::exact_pre_send_failure( 'exact_settings_unavailable', self::EXACT_SETTINGS_MESSAGE ) ];
			}
			$return_store = trim( $stored );
		}

		$reply_url = $site->rest_url( self::EXACT_REPLY_ROUTE );
		if ( null === $reply_url ) {
			return [ 'failure' => self::exact_pre_send_failure(
				'exact_notify_url_unavailable',
				'原站的網址設定（home、permalink_structure）組不出綠界的物流通知網址，這次沒有送出任何資料給綠界。請核對 WordPress 的一般設定和永久連結設定後，再重新操作一次。'
			) ];
		}

		$effect_time = $site->effect_time();
		$trade_date  = null === $effect_time
			? false
			: \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $effect_time, new \DateTimeZone( 'UTC' ) );
		if ( ! $trade_date instanceof \DateTimeImmutable ) {
			return [ 'failure' => self::exact_pre_send_failure( 'exact_effect_time_unavailable', '這次出貨的時間格式不對，沒有送出任何資料給綠界。請重新操作一次。' ) ];
		}

		$items = [];
		if ( self::sends_goods_price( $order_data ) ) {
			$read = YSOrder::get_items_fenced( (int) ( $order_data['order_id'] ?? 0 ), $site->fence(), $site->db() );
			if ( 'error' === $read['status'] || ! $site->custody_intact() ) {
				return [ 'failure' => self::exact_pre_send_failure( 'exact_order_items_unavailable', self::ORDER_ITEMS_UNREAD_MESSAGE ) ];
			}
			$items = $read['items'] ?? [];
		}

		return [
			'credentials'          => $credentials,
			'order_items'          => $items,
			'default_goods_weight' => max( 0.0, (float) $weight ),
			'sender'               => $sender,
			'return_store_id'      => $return_store,
			'server_reply_url'     => $reply_url,
			'merchant_trade_date'  => $trade_date->format( 'Y/m/d H:i:s' ),
		];
	}

	/**
	 * 與 build_create_fields() 同一組欄位、同一個順序、同一組驗證與訊息；值只取自
	 * exact_method_snapshot() 與 exact_material()，不呼叫物流方式物件、不讀任何設定。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @param array<string,mixed> $material
	 * @return array<string,string>
	 * @throws \RuntimeException 欄位不合格
	 */
	private function build_create_fields_exact( array $order_data, array $method, array $material ): array {
		$credentials    = $material['credentials'];
		$logistics_type = (string) $method['logistics_type'];
		$is_collection  = self::exact_is_collection( $order_data, $method );
		$amount         = self::exact_goods_amount( $order_data, $is_collection, $method, $material['order_items'] );

		$fields = [
			'MerchantID'        => $credentials['merchant_id'],
			'MerchantTradeNo'   => $this->make_trade_no( $order_data ),
			'MerchantTradeDate' => (string) $material['merchant_trade_date'],
			'LogisticsType'     => $logistics_type,
			'LogisticsSubType'  => (string) $method['logistics_subtype'],
			'GoodsAmount'       => (string) $amount,
			'GoodsName'         => Utf8Text::truncate( wp_strip_all_tags( (string) ( $order_data['product_name'] ?? 'YS CART Order' ) ), 50 ),
			'SenderName'        => Utf8Text::truncate( (string) ( $order_data['sender_name'] ?? $material['sender']['name'] ), 10 ),
			'SenderCellPhone'   => (string) ( $order_data['sender_phone'] ?? $material['sender']['phone'] ),
			'ReceiverName'      => Utf8Text::truncate( (string) ( $order_data['receiver_name'] ?? '' ), 10 ),
			'ReceiverCellPhone' => (string) ( $order_data['receiver_phone'] ?? '' ),
			'ServerReplyURL'    => (string) $material['server_reply_url'],
			'IsCollection'      => $is_collection ? 'Y' : 'N',
		];

		if ( 'CVS' === $logistics_type ) {
			$fields += self::exact_cvs_fields( $order_data, $method, $material );
		} else {
			$fields += self::exact_home_fields( $order_data, $method, $material );
		}

		if ( $is_collection || $method['requires_collection_amount'] ) {
			$fields['CollectionAmount'] = (string) $amount;
		}

		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		return array_map( 'strval', $fields );
	}

	/**
	 * 與 resolve_is_collection() 同義（訂單的付款方式決定代收；矛盾就中止）。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 */
	private static function exact_is_collection( array $order_data, array $method ): bool {
		if ( ! array_key_exists( 'payment_method', $order_data ) ) {
			throw new \RuntimeException(
				'送來的訂單資料沒有付款方式（payment_method），沒有建立綠界物流單。請重新整理訂單頁，核對付款方式後再建立一次。',
				self::EXACT_FIELD_REJECTED_CODE
			);
		}

		$payment_method = trim( (string) $order_data['payment_method'] );
		if ( array_key_exists( 'collection_mode', $order_data ) ) {
			$collection_mode = is_string( $order_data['collection_mode'] )
				? strtolower( trim( $order_data['collection_mode'] ) )
				: '';
			if ( ! in_array( $collection_mode, [ 'prepaid', 'collect' ], true )
				|| ( 'collect' === $collection_mode && self::COD_GATEWAY_ID !== $payment_method )
				|| ( 'prepaid' === $collection_mode && self::COD_GATEWAY_ID === $payment_method ) ) {
				throw new \RuntimeException( self::COLLECTION_MODE_MISMATCH_MESSAGE, self::EXACT_FIELD_REJECTED_CODE );
			}
			if ( 'collect' === $collection_mode && ! $method['supports_cod'] ) {
				throw new \RuntimeException( sprintf( self::COD_UNSUPPORTED_MESSAGE, (string) $method['id'] ), self::EXACT_FIELD_REJECTED_CODE );
			}
			return 'collect' === $collection_mode;
		}
		if ( self::COD_GATEWAY_ID !== $payment_method ) {
			return false;
		}
		if ( ! $method['supports_cod'] ) {
			throw new \RuntimeException( sprintf( self::COD_UNSUPPORTED_MESSAGE, (string) $method['id'] ), self::EXACT_FIELD_REJECTED_CODE );
		}

		return true;
	}

	/**
	 * 與 resolve_goods_amount() 同義（金額不改寫；超過上限就中止；0 元又不代收填商品原價）。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @param array<int,object> $items
	 */
	private static function exact_goods_amount( array $order_data, bool $is_collection, array $method, array $items ): int {
		if ( ! array_key_exists( 'product_amount', $order_data ) && ! array_key_exists( 'total', $order_data ) ) {
			throw new \RuntimeException( '送來的訂單資料沒有訂單金額，沒有建立綠界物流單。請重新整理訂單頁，核對訂單金額後再建立一次。', self::EXACT_FIELD_REJECTED_CODE );
		}

		$raw    = (float) ( $order_data['product_amount'] ?? $order_data['total'] ?? 0 );
		$amount = (int) round( $raw );
		if ( self::sends_goods_price( $order_data ) ) {
			return self::goods_price( $items, $method['amount_max_prepaid'] );
		}
		if ( $amount < 1 ) {
			throw new \RuntimeException(
				sprintf( '訂單金額是 %s 元，綠界物流單的金額至少要 1 元，所以沒有建立物流單。請核對訂單金額，或改用其他物流方式。', (string) $amount ),
				self::EXACT_FIELD_REJECTED_CODE
			);
		}

		$max = $is_collection ? $method['amount_max_collect'] : $method['amount_max_prepaid'];
		if ( null !== $max && $amount > $max ) {
			throw new \RuntimeException(
				sprintf(
					'訂單金額 %1$s 元超過「%2$s」的上限 %3$s 元%4$s，已中止建立物流訂單（金額不會被改寫）。'
					. '請改用其他運送方式或拆單。',
					(string) $amount,
					(string) $method['title'],
					(string) $max,
					$is_collection ? '（貨到付款）' : ''
				),
				self::EXACT_FIELD_REJECTED_CODE
			);
		}

		return $amount;
	}

	/**
	 * 與 build_cvs_fields() 同義；退貨門市取自原站設定。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @param array<string,mixed> $material
	 * @return array<string,string>
	 */
	private static function exact_cvs_fields( array $order_data, array $method, array $material ): array {
		$store_id = trim( (string) ( $order_data['receiver_store_id'] ?? '' ) );
		if ( '' === $store_id ) {
			throw new \RuntimeException(
				'這張訂單還沒有選取貨門市（收件門市代號是空的），沒有建立綠界物流單。請在訂單頁按「重選超商」選好門市，再建立一次。',
				self::EXACT_FIELD_REJECTED_CODE
			);
		}

		$fields = [ 'ReceiverStoreID' => $store_id ];
		if ( $method['supports_return_store'] && '' !== (string) $material['return_store_id'] ) {
			$fields['ReturnStoreID'] = (string) $material['return_store_id'];
		}

		return $fields;
	}

	/**
	 * 與 build_home_fields() 同義；寄件人預設與預設重量取自原站設定。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @param array<string,mixed> $material
	 * @return array<string,string>
	 */
	private static function exact_home_fields( array $order_data, array $method, array $material ): array {
		$fields = [
			'SenderZipCode'   => (string) ( $order_data['sender_zipcode'] ?? $material['sender']['zipcode'] ),
			'SenderAddress'   => (string) ( $order_data['sender_address'] ?? $material['sender']['address'] ),
			'ReceiverZipCode' => (string) ( $order_data['receiver_zipcode'] ?? '' ),
			'ReceiverAddress' => (string) ( $order_data['receiver_address'] ?? '' ),
		];

		if ( $method['sends_home_conditions'] ) {
			$fields['Temperature']           = (string) $method['temperature_code'];
			$fields['Distance']              = '00';
			$fields['Specification']         = '0001';
			$fields['ScheduledPickupTime']   = '4';
			$fields['ScheduledDeliveryTime'] = '4';
		}

		if ( $method['requires_goods_weight'] ) {
			$fields['GoodsWeight'] = self::exact_goods_weight( $order_data, $method, $material );
		}

		return $fields;
	}

	/**
	 * 與 resolve_goods_weight() 同義；訂單沒帶重量時才用原站的預設重量。
	 *
	 * @param array<string,mixed> $order_data
	 * @param array<string,mixed> $method
	 * @param array<string,mixed> $material
	 */
	private static function exact_goods_weight( array $order_data, array $method, array $material ): string {
		// 讀不到重量是資料庫一時失敗，不帶 EXACT_FIELD_REJECTED_CODE（照舊可重試）。
		if ( array_key_exists( 'goods_weight', $order_data ) && null === $order_data['goods_weight'] ) {
			throw new \RuntimeException(
				'沒有讀到訂單的商品重量，中華郵政一定要有重量，所以沒有建立物流單。請重新操作一次。'
			);
		}

		$weight = array_key_exists( 'goods_weight', $order_data )
			? (float) $order_data['goods_weight']
			: (float) $material['default_goods_weight'];
		if ( $weight <= 0.0 ) {
			throw new \RuntimeException(
				sprintf(
					'物流方式 %s 需要有效的包裹重量（綠界規定中華郵政必填），但取得的是 %s，已中止建立物流訂單。'
					. '請確認商品重量或後台的包裹預設重量。',
					(string) $method['id'],
					number_format( $weight, 3, '.', '' )
				),
				self::EXACT_FIELD_REJECTED_CODE
			);
		}
		if ( $weight > 20.0 ) {
			throw new \RuntimeException(
				sprintf(
					'包裹重量 %s 公斤超過中華郵政上限 20 公斤，已中止建立物流訂單（請改用其他物流方式或分批出貨）。',
					number_format( $weight, 3, '.', '' )
				),
				self::EXACT_FIELD_REJECTED_CODE
			);
		}

		return number_format( $weight, 3, '.', '' );
	}

	/**
	 * 與 create_order() 送出之後的判讀逐條相同；物流方式的值取自送出前的快照，送出之後不再呼叫物流方式物件。
	 * 只有一處不同：綠界退回建單而沒有附上原因時，message 留空。YS CART 會把這個 message 寫成物流商的回覆，本站自己的說明不能放進去。
	 *
	 * @param array<string,mixed>  $result      HttpFormClient::post() 的結果
	 * @param array<string,string> $fields      送出的欄位
	 * @param array<string,mixed>  $credentials 這次簽章用的原站憑證
	 * @param array<string,mixed>  $method      exact_method_snapshot()
	 * @return array<string,mixed>
	 */
	private function interpret_create_response_exact( array $result, array $fields, array $credentials, array $method ): array {
		if ( ! $result['success'] ) {
			return [
				'success'           => false,
				'outcome'           => (string) ( $result['outcome'] ?? 'indeterminate' ),
				'message'           => $result['message'],
				'merchant_trade_no' => $fields['MerchantTradeNo'],
			];
		}

		$params = $result['params'];

		$status_prefix = (string) ( $params['_status_prefix'] ?? '' );
		if ( '' !== $status_prefix && '1' !== $status_prefix ) {
			return [
				'success'           => false,
				'outcome'           => 'provider_failed',
				'message'           => (string) ( $params['RtnMsg'] ?? '' ),
				'merchant_trade_no' => $fields['MerchantTradeNo'],
				'raw_response'      => $result['body'],
			];
		}

		if ( ! $this->verify_create_response( $params, $credentials ) ) {
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => '建單要求已經送出，但綠界的回覆沒有通過檢查碼（CheckMacValue）核對。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' . HttpFormClient::provider_reply( $params ),
				'raw_response' => $result['body'],
			];
		}

		$returned_trade_no = trim( (string) ( $params['MerchantTradeNo'] ?? '' ) );
		if ( '' === $returned_trade_no || ! hash_equals( (string) $fields['MerchantTradeNo'], $returned_trade_no ) ) {
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => '建單要求已經送出，但綠界回覆的訂單編號和這次送出的不符。請先到綠界後台查看這張訂單有沒有物流單，再決定要不要重新建立。' . HttpFormClient::provider_reply( $params ),
				'raw_response' => $params,
			];
		}

		$rtn_code = (string) ( $params['RtnCode'] ?? '' );
		if ( ! in_array( $rtn_code, [ '1', '300' ], true ) ) {
			return [
				'success'      => false,
				'outcome'      => 'provider_failed',
				'message'      => (string) ( $params['RtnMsg'] ?? '' ),
				'raw_response' => $params,
			];
		}

		$missing = [];
		foreach ( $method['required_response_fields'] as $field ) {
			if ( '' === trim( (string) ( $params[ $field ] ?? '' ) ) ) {
				$missing[] = $field;
			}
		}
		if ( [] !== $missing ) {
			return [
				'success'      => false,
				'outcome'      => 'indeterminate',
				'message'      => sprintf(
					'綠界回覆已經建立物流單，但回覆裡沒有寄件要用的欄位（%s）。請先到綠界後台查看這張物流單，以及這個物流方式有沒有開通，再決定要不要重新建立。',
					implode( '、', $missing )
				),
				'raw_response' => $params,
			];
		}

		$cvs_payment_no    = trim( (string) ( $params['CVSPaymentNo'] ?? '' ) );
		$cvs_validation_no = trim( (string) ( $params['CVSValidationNo'] ?? '' ) );
		$tracking          = trim( (string) ( $params['BookingNote'] ?? '' ) );

		return [
			'success'           => true,
			'tracking_no'       => $tracking,
			'tracking_number'   => $tracking,
			'merchant_trade_no' => $fields['MerchantTradeNo'],
			'provider_trade_no' => trim( (string) ( $params['AllPayLogisticsID'] ?? '' ) ),
			'cvs_payment_no'    => $cvs_payment_no,
			'cvs_validation_no' => $cvs_validation_no,
			'logistics_subtype' => (string) $method['logistics_subtype'],
			'shipping_method'   => (string) $method['id'],
			'is_c2c'            => (bool) $method['is_c2c'],
			'raw_response'      => $params,
			'message'           => (string) ( $params['RtnMsg'] ?? '' ),
		];
	}

	/**
	 * 核心 exact 契約的送出前失敗：核心見到 rejected_before_send＋not_sent 會放掉這次授權。
	 *
	 * $automatic_retry_allowed 傳 false＝確定送不成、要人修好才能再送：核心 3.0.2 起不再重試，並在訂單頁提示改手動建立；
	 * 舊核心照舊一律重試。
	 *
	 * @return array<string,mixed>
	 */
	private static function exact_pre_send_failure( string $reason, string $message, bool $automatic_retry_allowed = true ): array {
		return [
			'success'                 => false,
			'outcome'                 => 'rejected_before_send',
			'reason'                  => $reason,
			'provider_effect'         => 'not_sent',
			'automatic_retry_allowed' => $automatic_retry_allowed,
			'message'                 => $message,
		];
	}

	/**
	 * 前置驗證確定送不成時丟的例外：核心有 YSShippingRequestRejected（3.0.2 起）就用它（核心記 preflight_rejected、
	 * 不重試、訂單頁提示改手動建立）；沒有就照舊丟 \RuntimeException（舊核心記 preflight_failed、可重試）。
	 */
	private static function exact_rejection( string $message, ?\Throwable $previous = null ): \RuntimeException {
		$class = \YangSheep\Ecommerce\Services\Shipping\YSShippingRequestRejected::class;
		return class_exists( $class ) ? new $class( $message, 0, $previous ) : new \RuntimeException( $message, 0, $previous );
	}
}
