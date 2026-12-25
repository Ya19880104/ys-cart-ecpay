<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Shipping\Ecpay;

defined( 'ABSPATH' ) || exit;

use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\CoreShippingContract;
use YangSheep\YSCartEcpay\Support\InboundVerification;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;
use YangSheep\Ecommerce\Api\Storefront\YSRestAuth;
use YangSheep\Ecommerce\Services\Setup\YSPageResolver;

final class EcpayStoreSelector {
	public const CALLBACK_CONTEXT = 'ecpay_store_callback';
	public const CALLBACK_RATE = [ 300, 60 ];

	private const MAP_PATH = '/Express/map';

	/** 核心的貨到付款金流 ID（與 requester 用同一個常數語意）。 */
	public const COD_GATEWAY_ID = 'ys_ec_cod';

	/** 代收與不代收之間換了付款方式時要重選門市的說明；結帳頁的門市卡和送出結帳用同一份。 */
	public const RESELECT_FOR_COLLECTION = '付款方式改成貨到付款，請重新選擇門市。';
	public const RESELECT_FOR_PREPAID    = '付款方式從貨到付款改成其他方式，請重新選擇門市。';

	/**
	 * 物流方式 → 綠界 LogisticsSubType。
	 *
	 * 🔴 這裡**不再**自己維護一份清單，一律向 {@see EcpayShippingCatalog} 查。
	 * 舊版在這裡抄了第二份 subtype 表，於是「型錄加了方式、地圖沒加」就成了
	 * 一種可能——症狀是後台開得起來、按下選擇門市卻回 false，看起來像設定沒存好。
	 *
	 * @return array<string,string>
	 */
	private static function subtypes(): array {
		return EcpayShippingCatalog::map_subtypes();
	}

	/**
	 * 電子地圖表單資料。
	 *
	 * @param string $shipping_id    物流方式 ID。
	 * @param string $payment_method 顧客**當下選定的付款方式**；決定 IsCollection。
	 * @param int    $page_order_id  後台沒有帶訂單編號時，按下去的訂單頁網址上的編號；沒有核對過，只給選完回來的視窗用。
	 *
	 * @return array{action_url:string,fields:array<string,string>,temp_id:string,collection_mode:string}|false
	 */
	public static function build_map_form_data(
		string $shipping_id,
		string $context = 'checkout',
		int $order_id = 0,
		string $cart_scope = 'default',
		string $return_url = '',
		string $payment_method = '',
		int $subscription_id = 0,
		int $page_order_id = 0
	) {
		$descriptor = EcpayShippingCatalog::get( $shipping_id );
		$subtypes   = self::subtypes();

		if ( null === $descriptor
			|| ! isset( $subtypes[ $shipping_id ] )
			|| ! ShippingMethodOperability::is_operable( $shipping_id ) ) {
			return false;
		}

		// C2C 沒填退貨門市時連地圖都不要開：顧客選完門市、結帳完成，送單那一刻
		// 才失敗，善後成本高得多。
		$method = self::instantiate( $shipping_id );
		if ( null === $method ) {
			return false;
		}

		$is_collection = self::resolve_collection_mode( $method, $payment_method );
		$cart_scope    = self::sanitize_cart_scope( $cart_scope );
		$authority     = self::scope_authority( $context, $cart_scope, $subscription_id );
		if ( null === $authority ) {
			return false;
		}

		// 🔴 身分要在**這裡**算，不能等到回呼。
		//
		// 這個請求是顧客的瀏覽器打給我們自己的（同源），cookie 一定在。
		// 選店回呼則是綠界從**它們的**伺服器 POST 過來的跨站請求，而購物車
		// cookie 是 SameSite=Lax——跨站 POST 不會帶。在回呼那一刻重算身分，
		// 訪客一律算出空字串，於是簽出一張「無法識別擁有者」的憑證：顧客帶著
		// 它回到結帳頁，反而被自己的守門擋下來（正常流程 100% 失敗）。
		//
		// 因此身分在同源這一側算好、存進 map session，回呼只能**複製**它。
		$actor = self::current_principal( $cart_scope );
		if ( '' === $actor ) {
			// 算不出身分就不要開地圖。讓顧客在選完門市之後才失敗，比在這裡
			// 直接說「請重新整理」糟得多。
			return false;
		}

		$return_url = self::sanitize_return_url( $return_url, $cart_scope );

		// 🔴 reader lease：地圖表單以當下物流憑證簽章——設定 commit 期間
		// 不開地圖（回 false＝既有「暫時不可用」語意，稍後重試即可）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return false;
		}

		$credentials = Settings::logistics_credentials_for_method( $shipping_id );
		// 🔴 `ExtraData` 是**一次性 nonce**，長度 20 個英數字。
		//
		// 舊版放的是 `wp_generate_uuid4()`——36 個字元，超過官方對 `ExtraData` 的
		// 20 字上限。綠界端是拒絕還是截斷未經實測，但截斷之後回呼帶回來的值
		// 就對不上任何一份 map session，選店結果直接掉在地上。
		// 20 個英數字 = 62^20，撞不到，也不需要更長。
		$temp_id = self::generate_nonce();
		// 地圖用的交易編號只用於這一次選店的來回比對，與送單的 MerchantTradeNo
		// 無關，因此可以是隨機值；重點是回呼必須**帶回同一個**。
		$merchant_trade_no = substr(
			(string) preg_replace( '/[^A-Za-z0-9]/', '', 'YSMAP' . wp_generate_password( 20, false, false ) ),
			0,
			20
		);

		$map_record = [
			'shipping_id'       => $shipping_id,
			'logistics_subtype' => $subtypes[ $shipping_id ],
			'user_id'           => get_current_user_id(),
			// 🔴 憑證的擁有者。在這個同源請求裡算好，回呼只准複製、不准重算。
			'actor'             => $actor,
			'context'           => $context,
			'order_id'          => $order_id,
			'page_order_id'     => $page_order_id,
			'cart_scope'        => $cart_scope,
			'return_url'        => $return_url,
			'merchant_trade_no' => $merchant_trade_no,
			// 🔴 這次選店是在「要不要代收」的哪一種前提下做的。綠界會依此篩門市，
			// 因此它必須跟著這次 session 走，之後才驗得出「選店與送單前提不同」。
			'payment_method'    => $payment_method,
			'is_collection'     => $is_collection,
			'created_at'        => current_time( 'timestamp' ),
			'authority_marker'  => $authority['authority_marker'],
			'subscription_id'   => $authority['subscription_id'],
		];
		if ( ! set_transient( 'ys_ec_ecpay_map_' . $temp_id, $map_record, 30 * MINUTE_IN_SECONDS ) ) {
			return false;
		}

		$fields = [
			'MerchantID'        => $credentials['merchant_id'],
			'MerchantTradeNo'   => $merchant_trade_no,
			'LogisticsType'     => 'CVS',
			'LogisticsSubType'  => $subtypes[ $shipping_id ],
			// 🔴 代收與否要與送單一致。地圖送 'N'、送單送 'Y' 時，綠界會依
			// 「不代收」篩門市——顧客選得了的門市卻可能不支援代收，建單就失敗。
			'IsCollection'      => $is_collection ? 'Y' : 'N',
			'ServerReplyURL'    => rest_url( 'ys-ecommerce/v1/ecpay/store-callback' ),
			'ExtraData'         => $temp_id,
			'Device'            => wp_is_mobile() ? '1' : '0',
			'MerchantTradeDate' => current_time( 'Y/m/d H:i:s' ),
		];

		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );

		// 🔴 表單交付前 own-row fence（stalled 被收割的 request 不交出舊簽章）。
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return false;
		}

		return [
			'action_url'      => Settings::logistics_endpoint( self::MAP_PATH, $shipping_id ),
			'fields'          => $fields,
			'temp_id'         => $temp_id,
			'collection_mode' => $is_collection ? 'Y' : 'N',
		];
	}

	/**
	 * 這次選店是不是在「代收」前提下進行。
	 *
	 * 與 requester 的 `resolve_is_collection()` 是同一條規則：只認訂單／購物車
	 * **實際的付款方式**，不看任何後台開關。兩邊用同一條規則，才不會出現
	 * map=N、create=Y。
	 */
	private static function resolve_collection_mode( EcpayShipping $method, string $payment_method ): bool {
		if ( self::COD_GATEWAY_ID !== trim( $payment_method ) ) {
			return false;
		}

		return $method->supports_cod();
	}

	/** 門市選擇 token 的 transient 前綴。 */
	/** 一次性提領證（headless 跨 origin 取回選店結果）。 */
	private const RESULT_PREFIX = 'ys_ec_ecpay_result_';

	/** 綠界 `ExtraData` 的長度上限。 */
	public const NONCE_LENGTH = 20;

	private const SELECTION_PREFIX = 'ys_ec_ecpay_sel_';

	/** Server-only version marker for subscription-owned map and selection authority. */
	private const SUBSCRIPTION_AUTHORITY_MARKER = 'subscription_fulfillment_v1';

	/** 門市選擇的有效期（秒）。與地圖 session 一致。 */
	private const SELECTION_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Issue a fresh, one-use authority token for a canonical saved-store tuple.
	 *
	 * Saved address rows are display data only.  This entry point accepts a tuple
	 * only after the caller has resolved it through {@see EcpayStoreDirectory}; it
	 * then re-binds every checkout condition to the same server-side transient
	 * used by a new ECPay map selection.
	 *
	 * @param array{name?:string,address?:string,phone?:string} $canonical
	 */
	public static function issue_canonical_saved_selection(
		string $shipping_id,
		string $logistics_subtype,
		string $store_id,
		array $canonical,
		string $payment_method,
		string $cart_scope,
		string $principal,
		string $context = 'checkout',
		int $subscription_id = 0
	): string {
		$shipping_id       = trim( $shipping_id );
		$logistics_subtype = trim( $logistics_subtype );
		$store_id          = trim( $store_id );
		$payment_method    = trim( $payment_method );
		$cart_scope        = self::sanitize_cart_scope( $cart_scope );
		$principal         = trim( $principal );
		$store_name        = trim( (string) ( $canonical['name'] ?? '' ) );
		$store_address     = trim( (string) ( $canonical['address'] ?? '' ) );
		$authority         = self::scope_authority( $context, $cart_scope, $subscription_id );

		$descriptor = EcpayShippingCatalog::get( $shipping_id );
		$method     = self::instantiate( $shipping_id );
		if ( null === $authority
			|| null === $descriptor
			|| null === $method
			|| empty( $descriptor['requires_store'] )
			|| $logistics_subtype !== (string) ( $descriptor['logistics_subtype'] ?? '' )
			|| ! ShippingMethodOperability::is_operable( $shipping_id )
			|| '' === $store_id
			|| '' === $store_name
			|| '' === $store_address
			|| '' === $payment_method
			|| '' === $principal
			|| $principal !== self::current_principal( $cart_scope )
			|| ( self::COD_GATEWAY_ID === $payment_method && ! $method->supports_cod() ) ) {
			return '';
		}

		return self::issue_selection_token(
			[
				'shipping_id'       => $shipping_id,
				'cvs_type'          => $logistics_subtype,
				'store_id'          => $store_id,
				'store_name'        => $store_name,
				'store_address'     => $store_address,
				'store_verified'    => 1,
				'collection_mode'   => self::resolve_collection_mode( $method, $payment_method ) ? 'Y' : 'N',
				'payment_method'    => $payment_method,
				'cart_scope'        => $cart_scope,
				'context'           => $context,
				'authority_marker'  => $authority['authority_marker'],
				'subscription_id'   => $authority['subscription_id'],
			],
			$principal
		);
	}

	/**
	 * 發出一張不透明的門市選擇 token，並把**權威資料留在伺服器**。
	 *
	 * 🔴 前端拿到的只是一個沒有意義的字串。門市代號、subtype、代收前提、擁有者、
	 * 購物車 scope 全部存在伺服器這一側——前端改不了，也偽造不出來。
	 *
	 * 舊做法是把整包門市資料丟進 localStorage 再由結帳送回來，於是
	 * 「這個門市是在哪一種前提下選的」變成一個可竄改的欄位，等於沒有守門。
	 *
	 * @param array<string,mixed> $selection
	 * @param string              $principal 由 map session **複製**而來的擁有者識別
	 */
	private static function issue_selection_token( array $selection, string $principal ): string {
		$record = [
			'shipping_id'       => (string) ( $selection['shipping_id'] ?? '' ),
			'logistics_subtype' => (string) ( $selection['cvs_type'] ?? '' ),
			'store_id'          => (string) ( $selection['store_id'] ?? '' ),
			'store_name'        => (string) ( $selection['store_name'] ?? '' ),
			'store_address'     => (string) ( $selection['store_address'] ?? '' ),
			'store_verified'    => 1 === (int) ( $selection['store_verified'] ?? 0 ) ? 1 : 0,
			'collection_mode'   => (string) ( $selection['collection_mode'] ?? 'N' ),
			// 選店當下的付款方式只留作紀錄；門市能不能用只看上面的 collection_mode，見 verify_selection()。
			'payment_method'    => (string) ( $selection['payment_method'] ?? '' ),
			'cart_scope'        => (string) ( $selection['cart_scope'] ?? 'default' ),
			'context'           => (string) ( $selection['context'] ?? 'checkout' ),
			'authority_marker'  => (string) ( $selection['authority_marker'] ?? '' ),
			'subscription_id'   => (int) ( $selection['subscription_id'] ?? 0 ),
			// 🔴 訪客也要綁。登入者綁 user id；訪客綁購物車 session——沒有它，
			// 一張 token 誰撿到都能用。
			//
			// 這個值是**傳進來的**，不是在這裡重算的：這支函式跑在綠界的跨站
			// 回呼裡，SameSite=Lax 的購物車 cookie 根本不會出現。重算的結果是
			// 每一次正常的訪客選店都簽出一張擁有者為空的憑證。
			'principal'         => $principal,
			'issued_at'         => current_time( 'timestamp' ),
		];
		// 後台替訂單重選門市：記下是哪一張訂單，認領時核對。訂單編號來自開地圖時存在伺服器的紀錄，
		// 不取綠界回呼帶的欄位。開地圖時沒有帶訂單編號就不記，認領規則見 CoreShippingContract::admin_claim_matches()。
		if ( 'admin' === $record['context'] ) {
			$order_id = $selection['order_id'] ?? 0;
			if ( ! is_int( $order_id ) || $order_id < 0 ) {
				return '';
			}
			if ( $order_id > 0 ) {
				$record['order_id'] = $order_id;
			}
		}
		if ( ! self::has_valid_scope_authority( $record ) ) {
			return '';
		}

		$token = wp_generate_password( 32, false, false );

		// 🔴 訂閱綁定的選店 authority 走 durable 路徑（fresh map 與 saved reauth
		// 都會走到這裡）：transient／object cache 的刪除是 ROLLBACK 救不回來的
		// 外部耐久寫，一次性認領必須能騎乘 Core profile 交易一起 commit/rollback。
		// 一般結帳維持既有 transient 行為，一個位元組都不動。
		if ( self::SUBSCRIPTION_AUTHORITY_MARKER === (string) $record['authority_marker'] ) {
			EcpaySubscriptionSelectionStore::cleanup_expired();
			$record['expires_at'] = time() + self::SELECTION_TTL;
			if ( ! EcpaySubscriptionSelectionStore::issue( $token, $record ) ) {
				return '';
			}
			return $token;
		}

		if ( ! set_transient( self::SELECTION_PREFIX . $token, $record, self::SELECTION_TTL ) ) {
			return '';
		}

		return $token;
	}

	/**
	 * 目前這個請求的身分識別（登入者或購物車 session）。
	 *
	 * 回空字串＝**無法識別**。那不是「訪客」，而是「證明不了是誰」——
	 * consume 端據此拒絕（正常結帳一定有購物車 session）。
	 */
	public static function current_principal( string $cart_scope ): string {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return 'u:' . $user_id;
		}

		return self::guest_principal( $cart_scope );
	}

	/** 這個請求自己帶著的訪客購物車密鑰（cookie，或 headless 的 X-YS-Guest-Token）算出的身分；沒有就是空字串。 */
	private static function guest_principal( string $cart_scope ): string {
		$cookie = 'default' === $cart_scope ? 'ys_ec_session' : 'ys_ec_session_' . $cart_scope;
		$value  = isset( $_COOKIE[ $cookie ] ) ? (string) $_COOKIE[ $cookie ] : '';
		if ( '' !== $value
			&& class_exists( YSRestAuth::class )
			&& method_exists( YSRestAuth::class, 'validate_guest_token' )
			&& YSRestAuth::validate_guest_token( $value ) ) {
			return 'g:' . hash( 'sha256', $value );
		}

		// headless 的訪客沒有我方 cookie（前端可能在另一個 origin），身分來自
		// 核心既有的 `X-YS-Guest-Token`。少了這一條，headless 站的訪客一律算不出
		// 身分——地圖根本開不起來。
		if ( class_exists( YSRestAuth::class ) && method_exists( YSRestAuth::class, 'get_guest_token' ) ) {
			$guest = (string) ( YSRestAuth::get_guest_token() ?? '' );
			if ( '' !== $guest
				&& method_exists( YSRestAuth::class, 'validate_guest_token' )
				&& YSRestAuth::validate_guest_token( $guest ) ) {
				return 'g:' . hash( 'sha256', $guest );
			}
		}

		return '';
	}

	/**
	 * 這次選店是不是目前這個人選的：登入者比會員編號，訪客比購物車 session。算不出身分就是證明不了是誰，一律不認。
	 *
	 * 訪客選好門市、結帳時才建立帳號或登入，紀錄上還是訪客身分，而訪客購物車已經併給會員。核心登入後不換掉訪客購物車的
	 * cookie，所以要求這個請求自己帶著選店當時那台訪客購物車的密鑰，算出來和紀錄完全相同才認；只拿到憑證、沒有那把
	 * 密鑰的人照樣不認。只用在結帳的選店；會員選的門市不反過來給登出後的訪客用。
	 *
	 * @param array<string,mixed> $record
	 */
	private static function owns_selection( array $record, string $scope ): bool {
		$issued  = (string) ( $record['principal'] ?? '' );
		$current = self::current_principal( $scope );
		if ( '' === $issued || '' === $current ) {
			return false;
		}

		return $issued === $current
			|| ( 'checkout' === (string) ( $record['context'] ?? 'checkout' ) && $issued === self::guest_principal( $scope ) );
	}

	/**
	 * Return the positive subscription id reserved by an exact `sub_<digits>` scope.
	 *
	 * Leading-zero spellings remain reserved but cannot become valid authority:
	 * the exact authority scope is always `sub_` plus the canonical integer.
	 */
	public static function subscription_id_from_scope( string $scope ): int {
		if ( 1 !== preg_match( '/^sub_([0-9]+)$/D', $scope, $matches ) ) {
			return 0;
		}

		$subscription_id = (int) $matches[1];
		return $subscription_id > 0 ? $subscription_id : 0;
	}

	/**
	 * Derive server-owned authority fields for a mint boundary.
	 *
	 * @return array{authority_marker:string,subscription_id:int}|null
	 */
	private static function scope_authority( string $context, string $cart_scope, int $subscription_id ): ?array {
		$reserved_id = self::subscription_id_from_scope( $cart_scope );
		if ( $reserved_id > 0 ) {
			if ( 'subscription' !== $context
				|| $subscription_id !== $reserved_id
				|| $cart_scope !== 'sub_' . $subscription_id ) {
				return null;
			}

			return [
				'authority_marker' => self::SUBSCRIPTION_AUTHORITY_MARKER,
				'subscription_id'  => $subscription_id,
			];
		}

		if ( 'subscription' === $context || $subscription_id > 0 ) {
			return null;
		}

		return [
			'authority_marker' => '',
			'subscription_id'  => 0,
		];
	}

	/** @param array<string,mixed> $record */
	private static function has_valid_scope_authority( array $record ): bool {
		$context         = (string) ( $record['context'] ?? 'checkout' );
		$cart_scope      = (string) ( $record['cart_scope'] ?? 'default' );
		$subscription_id = (int) ( $record['subscription_id'] ?? 0 );
		$marker          = (string) ( $record['authority_marker'] ?? '' );
		$authority       = self::scope_authority( $context, $cart_scope, $subscription_id );

		return null !== $authority
			&& $marker === $authority['authority_marker']
			&& $subscription_id === $authority['subscription_id'];
	}

	/**
	 * 讀出這張 token 的 authority 紀錄——**由結帳資料的 cart_scope 決定唯一的
	 * 儲存來源**：訂閱保留 scope（sub_<id>）只查 durable options 列；其他 scope
	 * 只查 transient。絕不雙查（雙 authority＝訂閱選店 token 遺失問題的根因形狀）。
	 *
	 * @param array<string,mixed> $data
	 * @return array{record:?array,durable:bool,state:string,bytes:string,token:string,reject:?string}
	 */
	private static function read_selection_authority( array $data ): array {
		$token   = trim( (string) ( $data['ecpay_store_token'] ?? '' ) );
		$scope   = self::sanitize_cart_scope( (string) ( $data['cart_scope'] ?? 'default' ) );
		$durable = self::subscription_id_from_scope( $scope ) > 0;
		$missing = [
			'record'  => null,
			'durable' => $durable,
			'state'   => '',
			'bytes'   => '',
			'token'   => $token,
			'reject'  => '取貨門市的選擇已逾時或無效，請重新選擇門市。',
		];
		if ( '' === $token ) {
			return $missing;
		}

		if ( ! $durable ) {
			$record = get_transient( self::SELECTION_PREFIX . $token );
			if ( ! is_array( $record ) ) {
				return $missing;
			}
			return [
				'record'  => $record,
				'durable' => false,
				'state'   => '',
				'bytes'   => '',
				'token'   => $token,
				'reject'  => null,
			];
		}

		$row = EcpaySubscriptionSelectionStore::read( $token );
		if ( null === $row ) {
			return $missing;
		}
		if ( EcpaySubscriptionSelectionStore::STATE_CONSUMED === $row['state'] ) {
			$missing['reject'] = '這次的取貨門市選擇已被使用，請重新選擇門市。';
			return $missing;
		}
		if ( (int) ( $row['record']['expires_at'] ?? 0 ) <= time() ) {
			return $missing;
		}
		return [
			'record'  => $row['record'],
			'durable' => true,
			'state'   => $row['state'],
			'bytes'   => $row['bytes'],
			'token'   => $token,
			'reject'  => null,
		];
	}

	/**
	 * 驗證一張門市選擇 token（**只讀，不消耗**）。
	 *
	 * 回 `null` 代表通過；回字串代表拒絕的理由，呼叫端據此要求重選。
	 *
	 * 逐項比對：擁有者、購物車 scope、物流方式、subtype、門市代號，以及最終的付款方式
	 * 「要不要代收」是否與選店時一致。任何一項對不上就重選——包含 token 不存在（過期或偽造）。
	 *
	 * 🔴 這裡刻意不刪。結帳驗證會因為**其他欄位**（電話格式、地址沒填）整批失敗，
	 * 而顧客會照著訊息補好再送一次——上一版在這裡就把憑證刪掉了，於是那第二次
	 * 送出必然收到「請重新選擇門市」，而他從頭到尾沒動過門市。
	 * 真正的一次性消耗在 {@see self::claim_selection()}，時機是訂單成立那一刻。
	 *
	 * @param array<string,mixed> $data 結帳送出的資料
	 */
	public static function verify_selection( array $data, string $shipping_id, string $payment_method ): ?string {
		$token = trim( (string) ( $data['ecpay_store_token'] ?? '' ) );
		if ( '' === $token ) {
			return '送出的資料沒有這次選好的取貨門市。請重新選擇取貨門市。';
		}

		$authority = self::read_selection_authority( $data );
		if ( null !== $authority['reject'] || ! is_array( $authority['record'] ) ) {
			return $authority['reject'] ?? '取貨門市的選擇已逾時或無效，請重新選擇門市。';
		}
		$record = $authority['record'];
		if ( ! self::has_valid_scope_authority( $record ) ) {
			return '取貨門市的選擇已逾時或無效，請重新選擇門市。';
		}

		$method = self::instantiate( $shipping_id );
		if ( null === $method ) {
			return '所選的物流方式無效，請重新選擇。';
		}

		$raw_scope = $data['cart_scope'] ?? 'default';
		$scope     = self::sanitize_cart_scope( (string) $raw_scope );
		if ( self::subscription_id_from_scope( $scope ) > 0
			&& ( ! is_string( $raw_scope ) || $raw_scope !== $scope ) ) {
			return '取貨門市與目前的購物車不符，請重新選擇門市。';
		}

		if ( ! self::owns_selection( $record, $scope ) ) {
			return '取貨門市的選擇無效，請重新選擇門市。';
		}

		if ( (string) ( $record['shipping_id'] ?? '' ) !== $shipping_id ) {
			return '取貨門市與所選的物流方式不符，請重新選擇門市。';
		}

		if ( (string) ( $record['logistics_subtype'] ?? '' ) !== $method->get_logistics_subtype() ) {
			return '取貨門市與所選的物流方式不符，請重新選擇門市。';
		}

		$submitted_store = trim( (string) ( $data['cvs_store_id'] ?? '' ) );
		if ( '' === $submitted_store || $submitted_store !== (string) ( $record['store_id'] ?? '' ) ) {
			return '取貨門市資料已變更，請重新選擇門市。';
		}

		if ( (string) ( $record['cart_scope'] ?? 'default' ) !== $scope ) {
			return '取貨門市與目前的購物車不符，請重新選擇門市。';
		}

		// 付款方式只比「要不要代收」，不比是哪一種付款方式。
		//
		// 綠界電子地圖和付款有關的參數只有 `IsCollection`（要不要代收）：信用卡、ATM、LINE Pay
		// 開出來的是同一張地圖，選到的門市互相通用。先選門市、再決定怎麼付款是正常順序，
		// 比付款方式的名稱會讓顧客在「確認下單」一直被擋，畫面上的門市卻還是已選。
		//
		// 代收與不代收之間真的換了才要重選：不代收時選的門市可能不收貨到付款，送單會被綠界退回。
		if ( self::COD_GATEWAY_ID === trim( $payment_method ) && ! $method->supports_cod() ) {
			return '這個物流方式不支援貨到付款，這次沒有採用。請改選其他物流方式，或改用其他付款方式。';
		}
		$was = 'Y' === (string) ( $record['collection_mode'] ?? 'N' );
		$now = self::resolve_collection_mode( $method, $payment_method );
		if ( $was !== $now ) {
			return $now ? self::RESELECT_FOR_COLLECTION : self::RESELECT_FOR_PREPAID;
		}

		return null;
	}

	/**
	 * Read the server-owned canonical store tuple without consuming its token.
	 *
	 * The callback may retain browser values as an explicitly unverified display
	 * hint when the directory cache is unavailable. Such hints are never allowed
	 * to become the immutable order destination.
	 *
	 * @return array{error:?string,store:array<string,string>}
	 */
	public static function inspect_selection_authoritative( array $data, string $shipping_id, string $payment_method ): array {
		$rejection = self::verify_selection( $data, $shipping_id, $payment_method );
		if ( null !== $rejection ) {
			return [ 'error' => $rejection, 'store' => [] ];
		}

		$authority = self::read_selection_authority( $data );
		$record    = $authority['record'];
		if ( null !== $authority['reject'] || ! is_array( $record ) ) {
			return [
				'error' => $authority['reject'] ?? '取貨門市的選擇已逾時或無效，請重新選擇門市。',
				'store' => [],
			];
		}

		$store = [
			'store_id'      => trim( (string) ( $record['store_id'] ?? '' ) ),
			'store_name'    => trim( (string) ( $record['store_name'] ?? '' ) ),
			'store_address' => trim( (string) ( $record['store_address'] ?? '' ) ),
		];

		// 🔴 v0.5.2：只有 `store_id` 缺席才是硬錯，不再要求 `store_verified===1`。
		//
		// 上 wire 的只有 `CVSStoreID`（建單的 `ReceiverStoreID`），它由一次性 nonce
		// 綁定在這張 token 裡、綠界建單時自行驗證——瀏覽器偽造不了它（見 verify_selection）。
		// `store_verified` 只反映「我方門市目錄查不查得到這間店的**顯示名稱**」，目錄還沒
		// 建好時名稱／地址來自綠界回呼本身。訂單成立那一刻的 claim_selection_authoritative
		// 從來就只認 store_id、不看 store_verified；這裡的欄位驗證卻更嚴，把合法訂單擋在
		// 「稍後重新選擇門市」——顧客再選一百次也一樣，因為目錄空不空跟這次選店無關。
		// 現在兩條路徑一致：有店號就過，名稱缺了只影響顯示。
		if ( '' === $store['store_id'] ) {
			return [ 'error' => '門市資料不完整，請重新選擇門市。', 'store' => [] ];
		}

		return [ 'error' => null, 'store' => $store ];
	}

	/**
	 * 認領（消耗）一張門市選擇 token。
	 *
	 * 回 `null` 代表認領成功；回字串代表拒絕的理由。
	 *
	 * 呼叫時機是**訂單成立那一刻**，不是欄位驗證的時候——驗證會因為別的欄位失敗，
	 * 那時候把憑證用掉等於懲罰一個什麼都沒做錯的顧客。
	 *
	 * 認領前會再驗一次：從驗證到成立之間，付款方式可能被改、設定可能被動過。
	 *
	 * @param array<string,mixed> $data 結帳送出的資料
	 */
	public static function claim_selection( array $data, string $shipping_id, string $payment_method ): ?string {
		return self::claim_selection_authoritative( $data, $shipping_id, $payment_method )['error'];
	}

	/**
	 * 訂閱 durable 認領的交易圍籬。
	 *
	 * Core coordinator 在「已鎖訂閱列＋profile CAS N→N+1 成功」之後、COMMIT 之前
	 * 呼叫認領，並把目標世代（N+1）與訂閱 id 傳進來。圍籬缺席或不符＝fail
	 * closed：任何沒有 Core 交易脈絡的呼叫（含 legacy 一般結帳 filter）都不得
	 * 消耗訂閱綁定的 durable token。
	 *
	 * @param array<string,mixed> $claim_context
	 * @return array{subscription_id:int,target_generation:int,transaction_db:object,connection_id:string,database:string,owner_nonce:string}|null
	 */
	private static function subscription_claim_fence( array $claim_context, array $record ): ?array {
		$subscription_id   = $claim_context['subscription_id'] ?? null;
		$target_generation = $claim_context['profile_generation'] ?? null;
		$transaction_db    = $claim_context['transaction_db'] ?? null;
		// 實體 session 原始值：物件不是 session 證明（2006 重連＝同物件、新
		// session），凍結的 CONNECTION_ID／DATABASE／owner nonce 缺一即 fail closed。
		$connection_id = $claim_context['session_connection_id'] ?? null;
		$database      = $claim_context['session_database'] ?? null;
		$owner_nonce   = $claim_context['session_owner_nonce'] ?? null;
		if ( ! is_int( $subscription_id ) || ! is_int( $target_generation )
			|| ! is_object( $transaction_db )
			|| $subscription_id < 1 || $target_generation < 1
			|| $subscription_id !== (int) ( $record['subscription_id'] ?? 0 )
			|| ! is_string( $connection_id ) || 1 !== preg_match( '/^[0-9]{1,20}$/D', $connection_id )
			|| ! is_string( $database ) || '' === $database || strlen( $database ) > 64
			|| ! is_string( $owner_nonce ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $owner_nonce ) ) {
			return null;
		}
		return [
			'subscription_id'   => $subscription_id,
			'target_generation' => $target_generation,
			'transaction_db'    => $transaction_db,
			'connection_id'     => $connection_id,
			'database'          => $database,
			'owner_nonce'       => $owner_nonce,
		];
	}

	/**
	 * 認領，並把**伺服器保存的門市資料**一起交回去。
	 *
	 * 🔴 只比對門市代號是不夠的。名稱與地址是跟著代號一起從綠界回來的，但結帳
	 * 送上來的是前端 localStorage 裡那一份——代號對得上、名稱地址卻可以被改成
	 * 任何字串，而那兩個欄位會原樣印在出貨單與通知信上。權威資料一直都存在
	 * 伺服器這一側，用它覆寫就沒有這個問題。
	 *
	 * @param array<string,mixed> $data
	 * @return array{error:?string,store:array<string,string>}
	 */
	public static function claim_selection_authoritative( array $data, string $shipping_id, string $payment_method, array $claim_context = [] ): array {
		$rejection = self::verify_selection( $data, $shipping_id, $payment_method );
		if ( null !== $rejection ) {
			return [ 'error' => $rejection, 'store' => [] ];
		}

		$authority = self::read_selection_authority( $data );
		$record    = $authority['record'];
		if ( null !== $authority['reject'] || ! is_array( $record ) ) {
			return [
				'error' => $authority['reject'] ?? '取貨門市的選擇已逾時或無效，請重新選擇門市。',
				'store' => [],
			];
		}
		if ( ! CoreShippingContract::admin_claim_matches( $record, $claim_context ) ) {
			return [ 'error' => '這次選的門市不是替這張訂單選的。請回這張訂單的後台頁，重新按「重選超商」選門市。', 'store' => [] ];
		}
		$store = [
			'cvs_store_id'   => (string) ( $record['store_id'] ?? '' ),
			'cvs_store_name' => (string) ( $record['store_name'] ?? '' ),
			'cvs_store_addr' => (string) ( $record['store_address'] ?? '' ),
		];

		if ( $authority['durable'] ) {
			// 🔴 訂閱 durable 認領＝同一 global $wpdb、同一 InnoDB 交易內的
			// issued→consumed exact BINARY bytes CAS，由 Core 的交易圍籬守門：
			// Core ROLLBACK 會把這次消耗一起回滾（token 回到 issued），COMMIT 則
			// 讓 generation N+1 與 consumed 一起耐久——避免訂閱選店 token 遺失的原子性邊界在這裡。
			$fence = self::subscription_claim_fence( $claim_context, $record );
			if ( null === $fence ) {
				return [ 'error' => '這次更換訂閱門市的資料沒有核對成功，門市沒有變更。請重新選擇門市。', 'store' => [] ];
			}
			if ( ! EcpaySubscriptionSelectionStore::claim(
				$authority['token'],
				$authority['bytes'],
				$fence['subscription_id'],
				$fence['target_generation'],
				[
					'transaction_db' => $fence['transaction_db'],
					'connection_id'  => $fence['connection_id'],
					'database'       => $fence['database'],
					'owner_nonce'    => $fence['owner_nonce'],
				]
			) ) {
				return [ 'error' => '這次的取貨門市選擇已被使用，請重新選擇門市。', 'store' => [] ];
			}
			return [ 'error' => null, 'store' => $store ];
		}

		// 🔴 一般結帳：一次性消耗必須是**原子的**。
		//
		// 先 `get_transient()` 驗、再 `delete_transient()` 刪的話，兩個併發的結帳
		// 會同時通過驗證、同時刪除，兩張訂單共用一次選店。
		// `delete_transient()` 只有在真的刪掉一列時才回 true——把它當成「認領」，
		// 搶不到的那一個就是慢的那一個。
		//
		// 這一條在真實的 object cache（Redis／Memcached）與多 process 之下同樣成立：
		// WordPress 的 `delete_transient()` 最終走到 `wp_cache_delete()` 或
		// `delete_option()`，兩者對「那一列本來就不在」都回 false。
		if ( ! delete_transient( self::SELECTION_PREFIX . $authority['token'] ) ) {
			return [ 'error' => '這次的取貨門市選擇已被使用，請重新選擇門市。', 'store' => [] ];
		}

		return [ 'error' => null, 'store' => $store ];
	}

	/**
	 * 既有的門市選擇，在付款方式變成 $payment_method 之後還算不算數。
	 *
	 * 這是給**前端**用的提示述詞（讓使用者在按下結帳之前就看到要重選），
	 * 不是守門本身——守門是 {@see self::consume_selection()}，在伺服器端。
	 *
	 * @param array<string,mixed> $selection 門市選擇（store callback 的 payload）。
	 */
	public static function selection_requires_reselect( array $selection, string $payment_method ): bool {
		$shipping_id = (string) ( $selection['shipping_id'] ?? '' );
		$method      = self::instantiate( $shipping_id );
		if ( null === $method ) {
			return true;
		}

		// 缺少當初的前提就是無法證明它相符——重選比猜安全。
		if ( ! array_key_exists( 'collection_mode', $selection ) ) {
			return true;
		}

		$was = 'Y' === (string) $selection['collection_mode'];
		$now = self::resolve_collection_mode( $method, $payment_method );

		return $was !== $now;
	}

	public static function handle_store_callback( \WP_REST_Request $request ): void {
		$params  = self::params( $request );
		$temp_id = (string) ( $params['ExtraData'] ?? $params['TempId'] ?? '' );

		// Read first, validate every browser-carried field, then atomically claim the map
		// session. A malformed callback must not burn the shopper's valid nonce.
		$map_data = '' !== $temp_id ? get_transient( 'ys_ec_ecpay_map_' . $temp_id ) : false;
		if ( ! is_array( $map_data ) ) {
			if ( '' !== $temp_id ) {
				InboundVerification::unknown( self::CALLBACK_CONTEXT, 'map_session_unavailable' );
			}
			wp_die( '這次選店的資料不存在、已經用過或過期。請回到原本的頁面查看取貨門市；沒有帶入就重新選擇門市。', '綠界門市選擇', [ 'response' => 400 ] );
		}
		if ( ! self::has_valid_scope_authority( $map_data ) ) {
			InboundVerification::unknown( self::CALLBACK_CONTEXT, 'map_session_authority' );
			wp_die( '這次選店的資料不完整或內容不符，沒有選到門市。請回到原本的頁面，重新選擇門市。', '綠界門市選擇', [ 'response' => 400 ] );
		}

		if ( ! self::validate_map_owner( $map_data ) ) {
			self::reject_callback( $request, '目前登入的會員和開始選店時不同，這次沒有選到門市。請回到原本的頁面，重新選擇門市。', 403, InboundVerification::INVALID );
			return;
		}

		// 🔴 擁有者只能從 map session **複製**。這個請求是綠界跨站 POST 過來的，
		// 沒有我方 cookie；在這裡重算的話訪客一律算出空字串。
		// map session 一定有它（開圖時就 gate 掉了），沒有代表這份 session 不是
		// 本版寫的——拒絕比簽出一張不能用的憑證好。
		$actor = (string) ( $map_data['actor'] ?? '' );
		if ( '' === $actor ) {
			wp_die( '這次選店的資料不完整，沒有選到門市。請回到原本的頁面，重新選擇門市。', '綠界門市選擇', [ 'response' => 400 ] );
		}

		$shipping_id = (string) ( $map_data['shipping_id'] ?? '' );
		if ( '' === $shipping_id || ! isset( self::subtypes()[ $shipping_id ] ) || ! ShippingMethodOperability::is_operable( $shipping_id ) ) {
			wp_die( '這個取貨方式目前不能用，這次沒有選到門市。請回到原本的頁面，改選其他物流方式。', '綠界門市選擇', [ 'response' => 403 ] );
		}

		$failure = null;
		if ( ! self::verify_map_payload( $params, $map_data, $failure ) ) {
			self::reject_callback( $request, '綠界送回的門市資料沒有通過驗證，這次沒有選到門市。請回到原本的頁面，重新選擇門市。', 400, $failure );
			return;
		}
		$params = self::sanitize_params( $params );

		$store_id = trim( (string) ( $params['CVSStoreID'] ?? '' ) );
		if ( '' === $store_id ) {
			wp_die( '綠界送回的資料沒有門市編號，這次沒有選到門市。請回到原本的頁面，重新選擇門市。', '綠界門市選擇', [ 'response' => 400 ] );
		}

		if ( ! delete_transient( 'ys_ec_ecpay_map_' . $temp_id ) ) {
			wp_die( '這次選店的結果已經處理過。請回到原本的頁面查看取貨門市；沒有帶入就重新選擇門市。', '綠界門市選擇', [ 'response' => 409 ] );
		}

		// 🔴 門市**名稱與地址**是瀏覽器帶回來的，不可信。
		//
		// 上 wire 的只有 `CVSStoreID`（建單的 `ReceiverStoreID`），它由一次性 nonce
		// 綁定；名稱與地址只用於顯示與紀錄。因此改成：能從綠界的門市清單查到
		// canonical 就用 canonical 並標 `store_verified=1`；查不到就把瀏覽器帶回來的
		// 值存成**明確標示未驗證**的 hint，絕不冒充已驗證資料。
		$canonical = EcpayStoreDirectory::lookup(
			(string) ( $map_data['logistics_subtype'] ?? '' ),
			$store_id
		);
		$verified  = [] !== $canonical;

		// 目錄查不到＝快取還沒建（或過期）。排一次近期補抓，**不在回呼內同步打 API**
		// ——這一位顧客的選擇仍標 unverified，但目錄一分鐘內補起來，不會永遠空著。
		if ( ! $verified ) {
			EcpayStoreDirectory::schedule_refresh_soon();
		}

		$store_name = $verified
			? (string) ( $canonical['name'] ?? '' )
			: (string) ( $params['CVSStoreName'] ?? '' );
		$store_addr = $verified
			? (string) ( $canonical['address'] ?? '' )
			: (string) ( $params['CVSAddress'] ?? '' );

		$store_info = [
			'store_id'        => $store_id,
			'store_name'      => $store_name,
			'store_address'   => $store_addr,
			'store_phone'     => $verified ? (string) ( $canonical['phone'] ?? '' ) : (string) ( $params['CVSTelephone'] ?? '' ),
			'store_verified'  => $verified ? 1 : 0,
			'cvs_type'        => (string) ( $map_data['logistics_subtype'] ?? '' ),
			'cvs_store_id'    => $store_id,
			'cvs_store_name'  => $store_name,
			'cvs_store_addr'  => $store_addr,
			'shipping_id'     => $shipping_id,
			// 🔴 這次選店的前提跟著結果一起回去。前端據此判斷「顧客改了付款方式
			// 之後這個門市還能不能用」（見 selection_requires_reselect()）。
			'collection_mode' => ( ! empty( $map_data['is_collection'] ) ) ? 'Y' : 'N',
			'payment_method'  => (string) ( $map_data['payment_method'] ?? '' ),
			'context'         => (string) ( $map_data['context'] ?? 'checkout' ),
			'order_id'        => (int) ( $map_data['order_id'] ?? 0 ),
			'cart_scope'      => self::sanitize_cart_scope( (string) ( $map_data['cart_scope'] ?? 'default' ) ),
			'return_url'      => self::sanitize_return_url(
				(string) ( $map_data['return_url'] ?? '' ),
				(string) ( $map_data['cart_scope'] ?? 'default' )
			),
			'selected_at'     => current_time( 'mysql' ),
		];

		// 🔴 發 token，權威資料留伺服器。前端只帶這個字串回結帳。
		// 擁有者識別不放進 $store_info——那份資料會被 JSON 印進回呼頁面。
		$token_selection = $store_info;
		$token_selection['authority_marker'] = (string) ( $map_data['authority_marker'] ?? '' );
		$token_selection['subscription_id']  = (int) ( $map_data['subscription_id'] ?? 0 );
		$store_info['selection_token'] = self::issue_selection_token( $token_selection, $actor );
		if ( '' === $store_info['selection_token'] ) {
			wp_die( '門市選擇沒有存成功，這次沒有選到門市。請回到原本的頁面，重新選擇門市。', '綠界門市選擇', [ 'response' => 503 ] );
		}

		// 🔴 結果留在伺服器，用一次性 result code 交換。
		//
		// 舊版把結果寫進**WordPress origin** 的 localStorage 再 redirect，而
		// `sanitize_return_url()` 又用 `wp_validate_redirect()` 把外部 return URL
		// 換成本站的 `/checkout/`——另一個 origin 的 headless app 既讀不到那份
		// storage、也回不到自己的頁面。文件寫得出來的流程，實際上跑不起來。
		//
		// 現在：結果存在伺服器，前端拿 code 到 `/ecpay/store-result` 換，
		// 而且要用**同一個 principal** 才換得到、且只能換一次。
		$result_code = self::issue_result_code( $store_info, $actor );
		if ( '' === $result_code ) {
			// 補償要對準這張 token 實際使用的儲存：訂閱 durable 列 vs 一般 transient。
			// 判斷用 exact marker——任意非空字串不是 durable 的證據。
			if ( self::SUBSCRIPTION_AUTHORITY_MARKER === (string) ( $token_selection['authority_marker'] ?? '' ) ) {
				EcpaySubscriptionSelectionStore::delete( (string) $store_info['selection_token'] );
			} else {
				delete_transient( self::SELECTION_PREFIX . $store_info['selection_token'] );
			}
			wp_die( '門市選擇沒有存成功，這次沒有選到門市。請回到原本的頁面，重新選擇門市。', '綠界門市選擇', [ 'response' => 503 ] );
		}

		self::render_callback_page( $store_info, $result_code, (int) ( $map_data['page_order_id'] ?? 0 ) );
	}

	/**
	 * 依 method_id 取得物流方式實例（只認型錄裡的類別）。
	 */
	private static function instantiate( string $shipping_id ): ?EcpayShipping {
		$descriptor = EcpayShippingCatalog::get( $shipping_id );
		if ( null === $descriptor ) {
			return null;
		}

		$class = (string) $descriptor['class'];
		if ( ! class_exists( $class ) ) {
			return null;
		}

		$method = new $class();

		return $method instanceof EcpayShipping ? $method : null;
	}

	/**
	 * @return array<string,string>
	 */
	private static function params( \WP_REST_Request $request ): array {
		$out = [];
		$source = method_exists( $request, 'get_body_params' )
			? $request->get_body_params()
			: $request->get_params();
		foreach ( $source as $key => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}
			// WP REST has already unslashed request parameters. Preserve the resulting
			// scalar bytes exactly for optional CheckMacValue verification.
			$out[ (string) $key ] = (string) $value;
		}
		return $out;
	}

	/** @param array<string,string> $params @return array<string,string> */
	private static function sanitize_params( array $params ): array {
		return array_map(
			static fn ( string $value ): string => sanitize_text_field( $value ),
			$params
		);
	}

	/**
	 * @param array<string,mixed> $map_data
	 */
	private static function validate_map_owner( array $map_data ): bool {
		$stored_user_id  = (int) ( $map_data['user_id'] ?? 0 );
		$current_user_id = get_current_user_id();

		if ( $stored_user_id <= 0 || $current_user_id <= 0 ) {
			return true;
		}

		return $stored_user_id === $current_user_id;
	}

	/**
	 * 驗證選店回呼。
	 *
	 * 🔴 每一項都是**必須帶回**，不是「有帶才比」。
	 *
	 * 舊版寫成 `isset($params['MerchantTradeNo']) && $params['MerchantTradeNo'] !== ...`
	 * ——攻擊者（或任何一個壞掉的中介）只要**不送**那個欄位，這一關就自動通過。
	 * subtype 尤其致命：不送 subtype 就能把 B2C 的選店結果掛到 C2C 的 session 上。
	 *
	 * @param array<string,string> $params
	 * @param array<string,mixed>  $map_data
	 */
	private static function verify_map_payload( array $params, array $map_data, ?string &$failure = null ): bool {
		$failure = null;
		// 🔴 reader lease：選店回呼驗章讀當下憑證——設定 commit 期間拒驗
		// （false＝回呼失敗，顧客重開地圖即可；不會用半套用 tuple 誤判）。
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			$failure = 'credentials_lease';
			return false;
		}

		$shipping_id = (string) ( $map_data['shipping_id'] ?? '' );
		$credentials = Settings::logistics_credentials_for_method( $shipping_id );
		if ( '' === $credentials['merchant_id']
			|| '' === $credentials['hash_key']
			|| '' === $credentials['hash_iv'] ) {
			$failure = 'credentials_missing';
			return false;
		}
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			$failure = 'credentials_fence';
			return false;
		}

		$expected = [
			'MerchantID'       => $credentials['merchant_id'],
			'MerchantTradeNo'  => (string) ( $map_data['merchant_trade_no'] ?? '' ),
			'LogisticsSubType' => (string) ( $map_data['logistics_subtype'] ?? '' ),
		];

		if ( in_array( '', $expected, true ) ) {
			$failure = 'map_identity_incomplete';
			return false;
		}
		foreach ( $expected as $field => $value ) {
			if ( '' === ( $params[ $field ] ?? '' ) ) {
				return false;
			}
		}
		foreach ( $expected as $field => $value ) {
			if ( (string) $params[ $field ] !== $value ) {
				$failure = InboundVerification::INVALID;
				return false;
			}
		}

		// 🔴🔴 **不得要求 `CheckMacValue`**。
		//
		// 綠界的電子地圖回呼**不送簽章**：官方 SDK 的 map response 範例用的是
		// 不驗簽的 `ArrayResponse`，而且它的 `Factory` 連 hashKey／hashIv 都沒帶
		// （`SDK_PHP/example/Logistics/Domestic/GetMapResponse.php:8-11`）；
		// 對照組——物流狀態通知的範例用的是 `VerifiedArrayResponse`
		// （`GetLogisticStatueResponse.php:4,8-15`）。官方鏡像列出的 map 回應欄位表
		// 也沒有 `CheckMacValue`（`guides/21-webhook-events-reference.md:849-857`），
		// 而狀態通知與逆物流的欄位表都有（`:720`、`:822`）。
		//
		// 舊版強制要求它，於是**合法的官方回呼一律被打成 400**——選店在正式環境
		// 根本走不完。而測試看不出來，因為 v033 自己替回呼簽了一個 CMV。
		//
		// 那這個回呼靠什麼認證？靠**一次性 nonce**：`ExtraData` 對得上一份還沒被
		// 消耗的 map session，而那份 session 是我們自己在同源請求裡建立並
		// 綁好身分的，且在 handle_store_callback() 進來時就被原子地消耗掉。
		//
		// 若對方**確實帶了**簽章，那就驗它（帶錯＝拒絕）——多一層不會有壞處，
		// 但**缺席不得成為拒絕的理由**。
		if ( '' !== ( $params['CheckMacValue'] ?? '' )
			&& ! CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' ) ) {
			$failure = InboundVerification::INVALID;
			return false;
		}

		return true;
	}

	private static function reject_callback( \WP_REST_Request $request, string $message, int $status, ?string $failure ): void {
		$limited = InboundVerification::rejection( $request, self::CALLBACK_CONTEXT, self::CALLBACK_RATE, $failure );
		if ( null !== $limited ) {
			$message = '綠界送回的門市資料沒有通過驗證，這次沒有選到門市。請回到原本的頁面，重新選擇門市。';
			$status = InboundVerification::error_status( $limited );
		}
		wp_die( $message, '綠界門市選擇', [ 'response' => $status ] );
	}

	/**
	 * 一次性 nonce：20 個英數字
	 *
	 * 綠界 `ExtraData` 的長度上限是 20，所以這個值不能更長；
	 * `wp_generate_password( 20, false, false )` 產出的就是 [A-Za-z0-9]。
	 */
	public static function generate_nonce(): string {
		$nonce = (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 32, false, false ) );

		// 極端情況下濾完不足 20 字就補到滿，長度必須是穩定的。
		while ( strlen( $nonce ) < self::NONCE_LENGTH ) {
			$nonce .= (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 32, false, false ) );
		}

		return substr( $nonce, 0, self::NONCE_LENGTH );
	}

	/**
	 * 發一張一次性的「選店結果提領證」
	 *
	 * 🔴 為什麼需要它：headless 的 SPA 在**另一個 origin**。
	 * 回呼頁面是我們這個 origin 輸出的，它寫的 localStorage 對方讀不到；
	 * 而 `sanitize_return_url()` 又會把外部 return URL 換掉，連跳回去都做不到。
	 *
	 * 所以結果**留在伺服器**，只把一個短字串交出去。前端拿它到
	 * `/ecpay/store-result` 換，而且必須是**同一個 principal**、**只能換一次**。
	 *
	 * @param array<string,mixed> $store_info
	 */
	public static function issue_result_code( array $store_info, string $principal ): string {
		$code = self::generate_result_code();

		$stored = set_transient(
			self::RESULT_PREFIX . $code,
			[
				'principal' => $principal,
				'store'     => $store_info,
				'issued_at' => current_time( 'timestamp' ),
			],
			self::SELECTION_TTL
		);

		return $stored ? $code : '';
	}

	/**
	 * 提領選店結果（一次性、綁 principal）
	 *
	 * @return array{error:?string,store:array<string,mixed>}
	 */
	public static function claim_result_code( string $code, string $principal ): array {
		$code = trim( $code );
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{32}$/', $code ) || '' === $principal ) {
			return [ 'error' => '這次選店的結果資料不完整，沒有帶入門市。請重新整理頁面，再重新選擇門市。', 'store' => [] ];
		}

		$record = get_transient( self::RESULT_PREFIX . $code );
		if ( ! is_array( $record ) ) {
			return [ 'error' => '這次選店的結果不存在或已經過期，沒有帶入門市。請重新選擇門市。', 'store' => [] ];
		}

		// 🔴 先比身分再消耗。反過來的話，別人拿著 code 猜一次就能把它燒掉
		// （即使他拿不到內容），顧客那一邊就得重選。
		if ( ! hash_equals( (string) ( $record['principal'] ?? '' ), $principal ) ) {
			return [ 'error' => '這次選店的結果不屬於目前這次購物，沒有帶入門市。請重新選擇門市。', 'store' => [] ];
		}

		if ( ! delete_transient( self::RESULT_PREFIX . $code ) ) {
			return [ 'error' => '這次選店的結果已經用過或不存在，這次沒有帶入門市。請查看目前的取貨門市；沒有門市就重新選擇。', 'store' => [] ];
		}

		return [ 'error' => null, 'store' => (array) ( $record['store'] ?? [] ) ];
	}

	private static function generate_result_code(): string {
		$code = (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 48, false, false ) );
		while ( strlen( $code ) < 32 ) {
			$code .= (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 48, false, false ) );
		}
		return substr( $code, 0, 32 );
	}

	private static function sanitize_cart_scope( string $scope ): string {
		$scope = sanitize_key( $scope );
		if ( '' === $scope || ! preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ) {
			return 'default';
		}

		return $scope;
	}

	private static function sanitize_return_url( string $return_url, string $cart_scope = 'default' ): string {
		$fallback = self::checkout_url();
		if ( 'default' !== $cart_scope ) {
			$fallback = add_query_arg( [ 'cart_scope' => $cart_scope ], $fallback );
		}

		$return_url = trim( $return_url );
		if ( '' === $return_url ) {
			return $fallback;
		}

		$raw_return = esc_url_raw( $return_url );
		$origin     = self::url_origin( $raw_return );
		$home       = self::url_origin( home_url() );
		$allowed    = '' !== $origin && $origin === $home;

		if ( ! $allowed && '' !== $origin ) {
			$configured = (string) Settings::get( 'headless_cors_origins', '' );
			foreach ( array_filter( array_map( 'trim', preg_split( '/\R/', $configured ) ?: [] ) ) as $candidate ) {
				if ( $origin === self::url_origin( (string) $candidate ) ) {
					$allowed = true;
					break;
				}
			}
		}

		$return_url = $allowed ? $raw_return : $fallback;
		if ( 'default' !== $cart_scope ) {
			$return_url = add_query_arg( [ 'cart_scope' => $cart_scope ], $return_url );
		}

		return $return_url ?: $fallback;
	}

	private static function url_origin( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		return $scheme . '://' . $host . ( $port > 0 ? ':' . $port : '' );
	}

	private static function checkout_url(): string {
		if ( class_exists( YSPageResolver::class ) ) {
			return YSPageResolver::checkout_url();
		}

		return home_url( '/checkout/' );
	}

	/**
	 * 後台訂單頁更換門市，選完回來的那一頁：把門市和訂單編號交給原本的訂單頁。
	 *
	 * 同一個分頁這時可能已經換成別張訂單，那一張不可以收下。YS CART 3.0.7 起訂單頁會核對訂單編號、收下之後回覆，
	 * 這裡等到回覆才說完成。之前的版本不核對也不回覆，所以先看那一頁現在是不是同一張訂單，不是就不送。
	 *
	 * @param array<string,mixed> $store_info
	 */
	private static function render_order_page( array $store_info, int $order_id ): never {
		$replies   = defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.7', '>=' );
		$json_data = wp_json_encode( [ 'order_id' => $order_id ] + $store_info, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );

		$done        = '門市選擇完成，正在關閉視窗...';
		$not_changed = '門市沒有改成功，請回訂單頁再選一次。';
		$no_reply    = '沒有收到訂單頁的回覆。請回訂單頁看目前的取貨門市；還沒有換的話，請再選一次。';
		?>
<!DOCTYPE html>
<html lang="zh-TW">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>更換取貨門市</title></head>
<body>
<p id="ys-ec-store-result" role="status">處理中…</p>
<script>
(function () {
	var store = <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
	var orderId = <?php echo (int) $order_id; ?>;
	var replies = <?php echo $replies ? 'true' : 'false'; ?>;
	var site = <?php echo wp_json_encode( home_url() ); ?>;
	var line = document.getElementById('ys-ec-store-result');
	var orderPage = window.opener;

	function say(text) { line.textContent = text; }
	function sameOrder() {
		try {
			return orderId === 0 || Number(new URLSearchParams(orderPage.location.search).get('id')) === orderId;
		} catch (e) {
			return false; // 那一頁已經換到別的網站，讀不到網址。
		}
	}

	if (!orderPage || orderPage.closed || (!replies && !sameOrder())) {
		say(<?php echo wp_json_encode( $not_changed ); ?>);
		return;
	}

	if (replies) {
		var waiting = setTimeout(function () { say(<?php echo wp_json_encode( $no_reply ); ?>); }, 3000);
		window.addEventListener('message', function (e) {
			if (e.source !== orderPage || e.origin !== window.location.origin || !e.data || e.data.action !== 'ys_ec_store_received') { return; }
			clearTimeout(waiting);
			say(<?php echo wp_json_encode( $done ); ?>);
			setTimeout(function () { window.close(); }, 1500);
		});
	}
	orderPage.postMessage({ action: 'ys_ec_store_selected', provider: 'ecpay', data: store }, site);
	if (!replies) { setTimeout(function () { window.close(); }, 600); }
})();
</script>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * @param array<string,mixed> $store_info
	 */
	private static function render_callback_page( array $store_info, string $result_code = '', int $page_order_id = 0 ): void {
		$checkout_url = esc_url_raw( $store_info['return_url'] ?? self::checkout_url() );
		$context      = (string) ( $store_info['context'] ?? 'checkout' );

		if ( '' !== $result_code ) {
			$checkout_url = add_query_arg( [ 'ys_ec_store_result' => rawurlencode( $result_code ) ], $checkout_url );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 200 );
		header_remove( 'Content-Type' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		nocache_headers();

		// Subscription account selection never serializes provider/store bytes into
		// callback HTML. The popup receives only a short-lived result code and the
		// root-bound account client exchanges it exactly once on our REST endpoint.
		if ( 'subscription' === $context ) {
			?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
	<meta charset="utf-8">
	<title>已選擇綠界門市</title>
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<noscript><meta http-equiv="refresh" content="0;url=<?php echo esc_attr( $checkout_url ); ?>"></noscript>
</head>
<body>
<script>window.location.replace(<?php echo wp_json_encode( $checkout_url ); ?>);</script>
</body>
</html>
			<?php
			exit;
		}

		if ( 'admin' === $context ) {
			$order_id = (int) ( $store_info['order_id'] ?? 0 );
			self::render_order_page( $store_info, $order_id > 0 ? $order_id : $page_order_id );
		}

		// Legacy checkout contexts retain their established payload transport.
		$json_data = wp_json_encode( $store_info );
		$origin    = esc_url( home_url() );

		if ( 'frontend_change' === $context ) {
			?>
<!DOCTYPE html>
<html lang="zh-TW">
<head><meta charset="utf-8"><title>已選擇綠界門市</title></head>
<body>
<script>
try {
	if (window.opener) {
		window.opener.postMessage({
			action: 'ys_ec_store_selected',
			provider: 'ecpay',
			data: <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		}, <?php echo wp_json_encode( $origin ); ?>);
	}
} catch (e) {}
setTimeout(function () { window.close(); }, 600);
</script>
</body>
</html>
			<?php
			exit;
		}

		?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
	<meta charset="utf-8">
	<title>已選擇綠界門市</title>
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<noscript><meta http-equiv="refresh" content="0;url=<?php echo esc_attr( $checkout_url ); ?>"></noscript>
</head>
<body>
<script>
(function () {
	var payload = <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> || {};
	payload._timestamp = Date.now();
	var serialized = JSON.stringify(payload);
	// 記下這次選店要不要代收，結帳頁改付款方式時才知道這間門市還能不能用（ys-cart-ecpay-checkout-store.js）。
	function rememberMode(storage) {
		var modes = JSON.parse(storage.getItem('ys_cart_ecpay_store_modes') || '{}') || {};
		var kept = {};
		Object.keys(modes).forEach(function (token) {
			if (modes[token] && payload._timestamp - Number(modes[token].at) <= 30 * 60 * 1000) { kept[token] = modes[token]; }
		});
		kept[payload.selection_token] = { mode: payload.collection_mode, at: payload._timestamp };
		storage.setItem('ys_cart_ecpay_store_modes', JSON.stringify(kept));
	}
	try {
		localStorage.setItem('ys_ec_selected_store', serialized);
	} catch (e) {
		try { sessionStorage.setItem('ys_ec_selected_store', serialized); } catch (e2) {}
	}
	try { rememberMode(localStorage); } catch (e) {
		try { rememberMode(sessionStorage); } catch (e2) {}
	}
	window.location.replace(<?php echo wp_json_encode( $checkout_url ); ?>);
})();
</script>
</body>
</html>
		<?php
		exit;
	}
}
