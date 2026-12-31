<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Shipping\Ecpay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Api\Admin\YSAdminResponse;
use YangSheep\Ecommerce\Api\Admin\YSOrdersAdminController;
use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Support\CheckMacValue;
use YangSheep\YSCartEcpay\Support\HttpFormClient;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;
use YangSheep\YSCartEcpay\Support\Utf8Text;

/**
 * 上一次建立綠界物流單結果不明（沒有收到結果，或回覆看不出有沒有建），店家在訂單頁按「重新建立物流單」（YS CART 3.0.5 以上是「重新取單」「重選超商」）時，先用上次的訂單編號問綠界：
 *
 * - 已經建好：把那一張記到訂單，不再建。記不到（YS CART 不支援、物流方式沒有啟用）也不放掉，寫出物流編號，請店家到綠界後台核對。
 * - 綠界沒有回應、綠界設定正在儲存，或沒有可以用的金鑰：不放掉，請店家之後再按一次。
 * - 綠界說找不到這個編號，上次送出也滿 10 分鐘了：照 YS CART 原本的放掉上一次、重新建立。
 * - 沒有附上寄件編號、和上次要建的對不上、代收的錢和訂單現在要收的不同，或回覆看不出有沒有物流單：先寫出查到什麼、請店家看綠界後台；看過的那個人 10 分鐘內再按一次，就照店家的意思重新建立。
 *
 * 上次送出還不到 10 分鐘的，綠界說找不到、看不出有沒有、還沒有寄件編號都先不放，寫出幾點之後再按。「重選超商」停下來時門市也沒有變更。
 *
 * 掛在 WordPress 的 rest_dispatch_request：YS CART 端點的權限檢查通過之後、執行之前。回 null 就交給 YS CART 照原本的做。
 */
final class EcpayUnknownShipment {
	/** YS CART 訂單頁會放掉上一次建單的三支端點；後兩支（3.0.5 以上）放掉之後馬上建立新的。 */
	private const RESOLVE      = 'resolve_shipment_attempt';
	private const RECREATE     = 'recreate_shipment';
	private const CHANGE_STORE = 'change_store';

	/** 綠界查不到這個訂單編號時的回覆。官方文件沒有寫；2026-12-26 在綠界測試環境查到的是 HTTP 500、內容這一句、沒有檢查碼。一字不差才算，不看 HTTP 狀態。 */
	private const NOT_FOUND = '0|找不到訂單';

	private const CONFIRM_SECONDS = 600;

	/** 送出後這麼久以內，綠界說找不到也不放：那一筆可能晚一點才查得到。 */
	private const WAIT_SECONDS = 600;

	/** 綠界的成立時間和上次送出時間差這麼多以上，就不是上次那一張（同一個商店代號可能有別的網站在用）。 */
	private const SAME_SECONDS = 600;

	/** 記到訂單時還要再查一次（最多 30 秒），兩次加起來不超過一般主機 60 秒的上限。 */
	private const ASK_SECONDS = 15;

	/**
	 * @param mixed $result  前面的 filter 已經給的回應；有值就不動。
	 * @param mixed $request WP_REST_Request。
	 * @param mixed $route   WordPress 對到的網址樣式（不用）。
	 * @param mixed $handler WordPress 對到的處理程式；只認 YS CART 會放掉上一次建單的那三支，不比網址。
	 * @return mixed
	 */
	public static function check_before_release( $result, $request, $route, $handler ) {
		unset( $route );
		$pressed_at = microtime( true );
		$action     = null === $result && $request instanceof \WP_REST_Request ? self::release_action( $request, $handler ) : '';
		if ( '' === $action ) {
			return $result;
		}
		$order_id = absint( $request->get_param( 'id' ) );
		$attempt  = $order_id > 0 ? self::unanswered_attempt( $order_id ) : null;
		$spec     = null === $attempt ? null : EcpayShippingCatalog::get( (string) ( $attempt->shipping_method ?? '' ) );
		if ( null === $spec ) {
			return $result;
		}
		if ( self::still_sending( $attempt ) ) {
			if ( self::RESOLVE === $action ) {
				return $result; // YS CART 自己會擋。
			}
			// 另外兩顆，YS CART 會直接放掉。時間讀不懂的寫不出幾點，照樣先查。
			$ready = self::ready_at( (string) ( $attempt->updated_at ?? '' ), YSShippingDispatchAuthority::STALLED_AFTER_SECONDS );
			if ( '' !== $ready ) {
				return self::refuse( $action, sprintf( __( '上一次送出還在等綠界回覆，沒有重新建立。請在 %s 之後再按一次「{button}」。', 'ys-cart-ecpay' ), $ready ) );
			}
		}

		$found = self::ask( $order_id, $attempt, $spec );
		YSLogger::info( 'ecpay', '重新建立物流單前向綠界查詢', [ 'order_id' => $order_id, 'merchant_trade_no' => (string) $attempt->merchant_trade_no ] + $found );
		// 查詢要幾秒，YS CART 接著放掉的是當下那一次；這段時間別人放掉又重新建立過的話，那一次還沒有查過。
		$now     = YSShippingDispatchAuthority::active_attempt( $order_id );
		$now_key = (string) ( $now->operation_key ?? '' );
		if ( null === $now ) {
			return $result;
		}
		if ( $attempt->operation_key !== $now_key ) {
			// YS CART 讀不到建單紀錄時，回的那一筆沒有識別碼。
			return self::refuse( $action, '' === $now_key
				? __( '這次沒有讀到這張訂單的建單紀錄，沒有重新建立。請再按一次「{button}」。', 'ys-cart-ecpay' )
				: __( '這張訂單剛才已經有人重新建立過物流單，這次沒有再建立。請重新整理訂單頁。', 'ys-cart-ecpay' )
			);
		}

		$state = $found['state'];
		if ( 'found' === $state ) {
			// 上次那一張確定在綠界：記得成、記不成都不放掉上一次，不然再建立就有兩張。
			if ( ! ShippingMethodOperability::is_operable( (string) $attempt->shipping_method ) ) {
				$said = __( '綠界已經有這張訂單的物流單（%s），但這個物流方式沒有啟用，沒有記到訂單，也沒有重新建立。請到綠界後台核對這一張，用這一張出貨；要記到訂單，請先啟用這個物流方式，再按一次「{button}」。', 'ys-cart-ecpay' );
			} elseif ( ! self::record( $order_id, $attempt, $spec, $found['number'] ) ) {
				$said = __( '綠界已經有這張訂單的物流單（%s），但這次沒有記到訂單，也沒有重新建立。請到綠界後台核對這一張，用這一張出貨。過幾分鐘再按一次「{button}」，會再記一次；還是沒有記到的話，請更新 YS CART。', 'ys-cart-ecpay' );
			} elseif ( self::CHANGE_STORE === $action ) {
				$said = __( '綠界已經有這張訂單的物流單（%s），已記到訂單，沒有重新建立。要換門市，請先到綠界後台作廢這一張，重新整理訂單頁，再按「{button}」。', 'ys-cart-ecpay' );
			} else {
				$said = __( '綠界已經有這張訂單的物流單（%s），已記到訂單，沒有重新建立。請重新整理訂單頁。', 'ys-cart-ecpay' );
			}
			return self::refuse( $action, sprintf( $said, $found['number'] ) );
		}
		$ready = in_array( $state, [ 'none', 'unclear', 'no_code' ], true ) ? self::ready_at( (string) ( $attempt->created_at ?? '' ), self::WAIT_SECONDS ) : '';
		if ( '' !== $ready ) {
			$seen = match ( $state ) {
				'none'    => __( '綠界找不到這張訂單的物流單', 'ys-cart-ecpay' ),
				'no_code' => sprintf( __( '綠界已經有這張訂單的物流單（%s），還沒有附上寄件編號', 'ys-cart-ecpay' ), $found['number'] ),
				default   => $found['reply'],
			};
			return self::refuse( $action, sprintf( __( '%1$s。上一次送出還不到 10 分鐘，沒有重新建立。請在 %2$s 之後再按一次「{button}」。', 'ys-cart-ecpay' ), $seen, $ready ) );
		}
		if ( 'none' === $state ) {
			return $result;
		}
		if ( 'not_asked' === $state ) {
			return self::refuse( $action, $found['reply'] );
		}

		// 看過說明的那個人再按一次才放：記號分人，而且要在這次按下去之前就有（兩次同時按，第二次還沒看到說明）。
		$confirm = 'ys_ec_ecpay_release_' . md5( implode( '|', [ $attempt->operation_key, $state, $found['number'], get_current_user_id() ] ) );
		$told_at = get_transient( $confirm );
		if ( is_numeric( $told_at ) && (float) $told_at <= $pressed_at ) {
			delete_transient( $confirm );
			return $result;
		}
		set_transient( $confirm, microtime( true ), self::CONFIRM_SECONDS );

		return self::refuse( $action, self::explain( $state, $found, (string) $attempt->merchant_trade_no ) );
	}

	/** 這個請求會讓 YS CART 放掉上一次建單的話，回是哪一支端點；不會就回空字串。 */
	private static function release_action( \WP_REST_Request $request, $handler ): string {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( $callback[0] ?? null ) instanceof YSOrdersAdminController ) {
			return '';
		}
		$action = (string) ( $callback[1] ?? '' );
		if ( self::RESOLVE === $action ) {
			$resolution = $request->get_param( 'resolution' );
			return is_string( $resolution ) && 'not_created' === sanitize_text_field( $resolution ) ? $action : '';
		}
		// 頁面帶著原物流單資料時，YS CART 才會放掉它再建立；只改門市、一般的重新取單沒有帶。
		$binding = in_array( $action, [ self::RECREATE, self::CHANGE_STORE ], true ) ? $request->get_param( 'rebuild_binding' ) : null;
		return is_array( $binding ) && 'ecpay' === ( $binding['provider'] ?? '' ) ? $action : '';
	}

	/**
	 * 這張訂單正擋著的綠界建單，而且已經送出、結果不明。其他情況回 null，交給 YS CART：
	 * 別家物流、停在還沒送出、已經有有效的物流單（或讀不到）。綠界明確拒絕的那次 YS CART 已經放掉，不會走到這裡。
	 */
	private static function unanswered_attempt( int $order_id ): ?object {
		$authority = YSShippingDispatchAuthority::class;
		$attempt   = $authority::active_attempt( $order_id );
		if ( null === $attempt || 'ecpay' !== ( $attempt->provider ?? '' ) || '' === (string) ( $attempt->operation_key ?? '' ) || '' === (string) ( $attempt->merchant_trade_no ?? '' ) ) {
			return null;
		}
		$state = (string) ( $attempt->state ?? '' );
		if ( $authority::STATE_INDETERMINATE !== $state && $authority::STATE_SUBMITTED !== $state ) {
			return null;
		}
		return is_callable( [ $authority, 'newest_active_label_id' ] ) && 0 === $authority::newest_active_label_id( $order_id ) ? $attempt : null;
	}

	/** 停在「已送出」、還不到 10 分鐘：可能正在等綠界回覆。滿 10 分鐘的，YS CART 3.0.2.1.3 起當成結果不明；更早的版本沒有這支判斷。 */
	private static function still_sending( object $attempt ): bool {
		$authority = YSShippingDispatchAuthority::class;
		return $authority::STATE_SUBMITTED === $attempt->state && ! ( is_callable( [ $authority, 'attempt_stalled' ] ) && $authority::attempt_stalled( $attempt ) );
	}

	/**
	 * 用上次送出的訂單編號查一次（官方文件「查詢物流訂單」，物流編號與訂單編號擇一）。
	 *
	 * state：found 上次那一張／no_code 上次那一張、但沒有寄件編號／mismatch 有一張、對不上／amount 有一張、代收的錢和訂單現在要收的不同／no_amount 同 amount，而且訂單不到 1 元、不能代收／none 綠界說找不到／unclear 有回覆、看不出有沒有／
	 * not_asked 沒有問到。reply 是給店家看的那一句，不放寄件人資料。
	 *
	 * @param array<string,mixed> $spec
	 * @return array{state:string,number:string,reply:string,detail:string}
	 */
	private static function ask( int $order_id, object $attempt, array $spec ): array {
		$answer = static fn( string $state, string $reply, string $number = '', string $detail = '' ): array => [ 'state' => $state, 'number' => $number, 'reply' => $reply, 'detail' => $detail ];
		$saving = __( '綠界設定正在儲存，或上一次儲存沒有完成，沒有重新建立。請到綠界設定頁看過，再按一次「{button}」。', 'ys-cart-ecpay' );
		$method = (string) $attempt->shipping_method;
		$lease  = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return $answer( 'not_asked', $saving );
		}
		if ( ! Settings::has_logistics_credentials_for_method( $method ) ) {
			// 沒有金鑰就查不了，也建不了。先放掉的話，之後填好再按會直接建立，不會再查上一次。
			return $answer( 'not_asked', __( '綠界設定裡沒有這個物流方式可以用的商店代號與金鑰，沒有重新建立。請先到綠界設定頁填好，再按一次「{button}」。', 'ys-cart-ecpay' ) );
		}

		$credentials = Settings::logistics_credentials_for_method( $method );
		$fields      = [
			'MerchantID'      => $credentials['merchant_id'],
			'MerchantTradeNo' => (string) $attempt->merchant_trade_no,
			'TimeStamp'       => (string) time(),
			'PlatformID'      => '',
		];
		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $credentials['hash_key'], $credentials['hash_iv'], 'md5' );
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return $answer( 'not_asked', $saving );
		}
		$result = ( new HttpFormClient() )->post_verified( Settings::logistics_endpoint( EcpayShippingCatalog::query_path(), $method ), $fields, self::ASK_SECONDS );
		if ( 0 === $result['status'] ) {
			return $answer( 'not_asked', __( '綠界沒有回應，沒有重新建立。請過幾分鐘再按一次「{button}」。', 'ys-cart-ecpay' ), '', $result['message'] );
		}
		if ( 403 === $result['status'] ) {
			// 官方文件：呼叫太頻繁時回 403，過 30 分鐘才恢復。
			return $answer( 'not_asked', __( '綠界暫時不收查詢（HTTP 403），沒有重新建立。請過 30 分鐘再按一次「{button}」。', 'ys-cart-ecpay' ) );
		}
		if ( self::NOT_FOUND === $result['body'] ) {
			return $answer( 'none', self::NOT_FOUND );
		}

		// 綠界不成功的回覆也可能是「代碼|訊息」，HTTP 狀態不是 2xx；HttpFormClient 這時不拆內容。
		$params = $result['success'] ? $result['params'] : HttpFormClient::parse_verified_body( $result['body'] );
		$value  = static fn( string $key ): string => 'null' === ( $params[ $key ] ?? '' ) ? '' : (string) ( $params[ $key ] ?? '' );
		$quote  = static fn( string $text ): string => '' === ( $text = Utf8Text::truncate( sanitize_text_field( $text ), 100 ) ) ? '' : sprintf( __( '綠界回覆「%s」', 'ys-cart-ecpay' ), $text );
		if ( ! $result['success'] ) {
			return $answer( 'unclear', $quote( $value( 'RtnMsg' ) ) ?: sprintf( __( '綠界回覆 HTTP %d', 'ys-cart-ecpay' ), $result['status'] ) );
		}
		if ( ! CheckMacValue::verify( $params, $credentials['hash_key'], $credentials['hash_iv'], 'md5' ) ) {
			// 沒有簽章的回覆只有一句話時照原文寫；是整份物流資料時不寫內容，裡面有寄件人資料。
			$said = $quote( $value( 'RtnMsg' ) ?: ( isset( $params['MerchantID'] ) ? '' : $result['body'] ) );
			if ( '' !== $said ) {
				return $answer( 'unclear', $said );
			}
			return $answer( 'unclear', isset( $params['MerchantID'] ) ? __( '綠界的回覆沒有通過檢查碼（CheckMacValue）核對', 'ys-cart-ecpay' ) : __( '綠界的回覆沒有可以讀的內容', 'ys-cart-ecpay' ) );
		}
		$number = $value( 'AllPayLogisticsID' );
		$detail = $value( 'LogisticsType' ) . ' ' . $value( 'LogisticsStatus' ) . ' ' . $value( 'TradeDate' );
		// 沒有物流單時，其他欄也可能是空的，先看這一欄，才不會寫成別張訂單。
		if ( '' === $number ) {
			return $answer( 'unclear', $quote( $value( 'RtnMsg' ) ) ?: __( '綠界的回覆沒有物流編號', 'ys-cart-ecpay' ), '', $detail );
		}
		if ( $fields['MerchantID'] !== $value( 'MerchantID' ) || $fields['MerchantTradeNo'] !== $value( 'MerchantTradeNo' ) ) {
			return $answer( 'unclear', __( '綠界回覆的是別張訂單', 'ys-cart-ecpay' ) );
		}
		if ( $spec['logistics_type'] . '_' . $spec['logistics_subtype'] !== $value( 'LogisticsType' ) || ! self::same_time( $value( 'TradeDate' ), (string) ( $attempt->created_at ?? '' ) ) ) {
			return $answer( 'mismatch', '', $number, $detail );
		}
		[ $other, $amounts ] = self::other_amount( $order_id, $attempt, $spec, $value( 'CollectionAmount' ) );
		if ( '' !== $other ) {
			return $answer( $other, $amounts, $number, $detail );
		}
		foreach ( $spec['required_response_fields'] as $key ) {
			if ( '' === $value( $key ) ) {
				return $answer( 'no_code', '', $number, $detail );
			}
		}
		return $answer( 'found', '', $number, $detail );
	}

	/**
	 * 綠界那一張要代收的錢，和訂單現在要收的不同時，回 state 和給店家看的說明；一樣就回空字串。記進去照著出貨的話，顧客會付錯錢，
	 * 或已經刷卡付清、取貨時再付一次。官方文件：代收金額 0＝不代收。
	 *
	 * 貨到付款：比金額。送單時金額取整數，所以差不到 1 元算一樣。
	 * 其他付款方式：代收金額不是 0 就是不同。7-ELEVEN 不代收也要送這一欄，所以只看送出時訂單還是貨到付款的那一張。
	 *
	 * @param array<string,mixed> $spec
	 * @return array{0:string,1:string}
	 */
	private static function other_amount( int $order_id, object $attempt, array $spec, string $collected ): array {
		// 查詢要幾秒，訂單這段時間可能改過，重讀一次；讀過也不留，YS CART 接著要自己讀當下的。
		YSOrder::forget( $order_id );
		$order = YSOrder::find( $order_id );
		YSOrder::forget( $order_id );
		if ( null === $order || ! is_numeric( $collected ) ) {
			return [ '', '' ];
		}
		if ( EcpayStoreSelector::COD_GATEWAY_ID !== YSGatewayRegistry::resolve_order_gateway_id( $order ) ) {
			return (float) $collected < 1 || ( $spec['requires_collection_amount'] && ! self::sent_as_cod( $attempt, $order ) )
				? [ '', '' ]
				: [ 'amount', sprintf( __( '綠界寫這一張代收 %s 元，訂單現在不是貨到付款', 'ys-cart-ecpay' ), $collected ) ];
		}
		if ( abs( (float) $order->total - (float) $collected ) < 1 ) {
			return [ '', '' ];
		}
		return [ round( (float) $order->total ) < 1 ? 'no_amount' : 'amount', sprintf( __( '這一張代收 %1$s 元，訂單現在要收 %2$s 元', 'ys-cart-ecpay' ), $collected, (string) (float) $order->total ) ];
	}

	/** 上次送出的時候，訂單還是貨到付款、之後才換付款方式。看付款歷程（鍵名同 YSPaymentAttempt::HISTORY_KEY），兩邊都是網站時間。 */
	private static function sent_as_cod( object $attempt, object $order ): bool {
		$detail = json_decode( (string) ( $order->payment_detail ?? '' ), true );
		foreach ( (array) ( is_array( $detail ) ? ( $detail['ys_payment_attempt_history'] ?? [] ) : [] ) as $past ) {
			if ( is_array( $past ) && EcpayStoreSelector::COD_GATEWAY_ID === ( ( (array) ( $past['attempt'] ?? [] ) )['gateway_id'] ?? null )
				&& strcmp( (string) ( $past['retired_at'] ?? '' ), (string) ( $attempt->created_at ?? '' ) ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/** 綠界的成立時間是不是上次送出的那個時候。建單紀錄是網站時間；綠界回的可能是台灣時間，也可能是送出時照網站時間寫的那一個。 */
	private static function same_time( string $trade_date, string $sent_at ): bool {
		$utc  = new \DateTimeZone( 'UTC' );
		$made = \DateTimeImmutable::createFromFormat( '!Y/m/d H:i:s', $trade_date, $utc );
		$sent = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $sent_at, $utc );
		if ( false === $made || false === $sent ) {
			return false;
		}
		$gap    = $made->getTimestamp() - $sent->getTimestamp();
		$taiwan = 8 * 3600 - wp_timezone()->getOffset( $sent );
		return abs( $gap ) < self::SAME_SECONDS || abs( $gap - $taiwan ) < self::SAME_SECONDS;
	}

	/**
	 * 送出還不到 $seconds 秒時，幾點之後可以再按（進位到分鐘）；已經超過就回空字串。
	 * 建單紀錄與 current_time() 都是網站時間，只拿來相減；時間讀不懂或差太多（時區改過）就不擋。
	 */
	private static function ready_at( string $sent_at, int $seconds ): string {
		$utc  = new \DateTimeZone( 'UTC' );
		$sent = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $sent_at, $utc );
		$now  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) current_time( 'mysql' ), $utc );
		if ( false === $sent || false === $now || abs( $now->getTimestamp() - $sent->getTimestamp() ) >= $seconds ) {
			return '';
		}
		return gmdate( 'H:i', 60 * (int) ceil( ( $sent->getTimestamp() + $seconds ) / 60 ) );
	}

	/** 上一次其實建好了：用物流編號再查一次，連寄件編號一起記到訂單。之後列印、查詢、貨態通知都認得這一張。 */
	private static function record( int $order_id, object $attempt, array $spec, string $number ): bool {
		$note = sprintf( __( '重新建立前向綠界查詢，上一次已經建好這張物流單，物流編號 %1$s（%2$s）', 'ys-cart-ecpay' ), $number, (string) ( wp_get_current_user()->user_login ?? '' ) );
		// 停在「已送出」的要先改成結果不明，YS CART 才收「其實已建立」。
		if ( YSShippingDispatchAuthority::STATE_SUBMITTED === $attempt->state ) {
			YSShippingDispatchAuthority::mark_indeterminate( (string) $attempt->operation_key, $note );
		}
		$saved = ( new EcpayShippingRequester( new $spec['class']() ) )->resolve_created_operation( $attempt, $number, $note );
		if ( true !== ( $saved['success'] ?? false ) ) {
			YSLogger::error( 'ecpay', '綠界已經有這張訂單的物流單，但沒有記到訂單', [ 'order_id' => $order_id, 'merchant_trade_no' => (string) $attempt->merchant_trade_no, 'number' => $number, 'outcome' => (string) ( $saved['outcome'] ?? '' ) ] );
			return false;
		}
		YSOrderAdmin::log_order_event( $order_id, 'resolve_shipment_attempt', [ 'message' => $note ] );
		return true;
	}

	/** 停下來時寫什麼：查到什麼、這次做了什麼、下一步。 */
	private static function explain( string $state, array $found, string $trade_no ): string {
		if ( 'unclear' === $state ) {
			return sprintf( __( '%1$s，沒有重新建立。請到綠界後台找訂單編號 %2$s；有物流單就用那一張出貨，沒有的話，10 分鐘內再按一次「{button}」。', 'ys-cart-ecpay' ), $found['reply'], $trade_no );
		}
		if ( 'mismatch' === $state ) {
			return sprintf( __( '綠界有訂單編號 %1$s 的物流單（%2$s），物流方式或成立時間和上次要建的不同，沒有重新建立。請到綠界後台看這一張；10 分鐘內再按一次「{button}」，會另外建一張新的。', 'ys-cart-ecpay' ), $trade_no, $found['number'] );
		}
		if ( 'amount' === $state ) {
			return sprintf( __( '綠界已經有這張訂單的物流單（%1$s），但%2$s，沒有記到訂單，也沒有重新建立。請先到綠界後台作廢這一張；10 分鐘內再按一次「{button}」，會另外建一張新的。', 'ys-cart-ecpay' ), $found['number'], $found['reply'] );
		}
		if ( 'no_amount' === $state ) {
			return sprintf( __( '綠界已經有這張訂單的物流單（%1$s），但%2$s，沒有記到訂單，也沒有重新建立。請先到綠界後台作廢這一張。代收至少要 1 元，訂單現在的金額不能建立新的物流單。', 'ys-cart-ecpay' ), $found['number'], $found['reply'] );
		}
		return sprintf( __( '綠界已經有這張訂單的物流單（%s），但綠界沒有附上寄件編號，沒有記到訂單，也沒有重新建立。要用這一張，請到綠界後台列印出貨；10 分鐘內再按一次「{button}」，會另外建一張新的。', 'ys-cart-ecpay' ), $found['number'] );
	}

	/** 訂單頁收到錯誤狀態就停下來顯示這句，不會接著建立。句子裡的 {button} 換成店家按的那一顆。 */
	private static function refuse( string $action, string $message ): \WP_REST_Response {
		$button  = match ( $action ) {
			self::RECREATE     => __( '重新取單', 'ys-cart-ecpay' ),
			self::CHANGE_STORE => __( '重選超商', 'ys-cart-ecpay' ),
			default            => __( '重新建立物流單', 'ys-cart-ecpay' ),
		};
		$message = ( self::CHANGE_STORE === $action ? __( '門市沒有變更。', 'ys-cart-ecpay' ) : '' ) . str_replace( '{button}', $button, $message );
		return YSAdminResponse::error( 'ecpay_shipment_checked', $message, 409 );
	}
}
