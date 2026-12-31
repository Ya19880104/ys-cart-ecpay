<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Api\Storefront\YSRequestParser;
use YangSheep\Ecommerce\Api\Storefront\YSRestAuth;
use YangSheep\Ecommerce\Api\Storefront\YSRestResponder;
use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Models\YSSubscription;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\YSCartEcpay\Support\InboundVerification;
use YangSheep\Ecommerce\Security\YSRateLimiter;
use YangSheep\Ecommerce\Services\Storefront\YSSubscriptionFulfillmentOptionsService;
use YangSheep\Ecommerce\Shipping\YSShippingRegistry;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\YSCartEcpay\Admin\EcpaySettings;
use YangSheep\YSCartEcpay\Api\EcpayLogisticsController;
use YangSheep\YSCartEcpay\Api\EcpayPaymentController;
use YangSheep\YSCartEcpay\Api\EcpgPaymentController;
use YangSheep\YSCartEcpay\Ecpg\EcpgOrderContext;
use YangSheep\YSCartEcpay\Api\EcpayPrintController;
use YangSheep\YSCartEcpay\Payment\EcpayGatewayBase;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentAttempt;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentReconciler;
use YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler;
use YangSheep\YSCartEcpay\Services\Shipping\Adapters\EcpayShippingAdapter;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShipping;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpaySavedStoreReauthorizer;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreSelector;
use YangSheep\YSCartEcpay\Support\CartScope;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;
use YangSheep\YSCartEcpay\Support\ShippingMethodOperability;

final class Plugin {
	private static ?self $instance = null;

	/**
	 * 送了非 canonical `cart_scope` 時的固定訊息。
	 *
	 * 刻意在三條 public boundary 共用同一句，讓呼叫端拿到一致、可對照文件的錯誤，
	 * 同時不因「錯在哪一種形狀」而多洩漏一個判別位元。
	 */
	private const CART_SCOPE_ERROR = '購物階段（cart_scope）格式不正確；必須符合 [a-z0-9_]{1,32}，或整個省略。';
	private const ECPG_REQUIRES_CORE = '2.67.11';

	/**
	 * 一次性提領碼的**鑄造格式**——與 `EcpayStoreSelector::generate_result_code()`
	 * 產出的形狀完全一致（32 個 `[A-Za-z0-9]`）。`D` 修飾詞讓 `$` 不吃尾端換行：
	 * 沒有它，`…AbCdEf01\n` 也會通過，而鑄造端從不產生帶換行的碼。
	 */
	private const RESULT_CODE_PATTERN = '/^[A-Za-z0-9]{32}$/D';

	/**
	 * 核心是否具備本外掛需要的版本與能力
	 *
	 * 三件事都要成立才放行：
	 *   1. 核心版本 >= YS_CART_ECPAY_RUNTIME_MIN_CORE
	 *   2. 物流落盤契約與建單授權的類別存在（能力）
	 *   3. 物流 schema 真的就位（欄位、索引、建單嘗試表的唯一鍵）
	 *
	 * 🔴 第 3 點是實查資料庫，成本不低，因此以核心版本為 key 做快取——核心一升版
	 * key 就換，不會拿著舊答案放行。
	 *
	 * 本外掛要求搭配的核心是 YS_CART_ECPAY_REQUIRES_CORE；裝在比它舊、但能安全收款與建物流單的核心時
	 * 不停用，只少了放掉舊物流單直接重建的功能，綠界設定頁會寫出要更新到哪一版
	 * （{@see \YangSheep\YSCartEcpay\Support\CoreShippingContract::upgrade_notice()}）。
	 *
	 * @return array{met:bool,reason:string,message:string}
	 */
	public static function core_requirements(): array {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) {
			return [
				'met'     => false,
				'reason'  => 'core_missing',
				'message' => '找不到 YS CART，綠界的金流和物流沒有載入。請先安裝並啟用 YS CART。',
			];
		}

		$required = defined( 'YS_CART_ECPAY_REQUIRES_CORE' ) ? YS_CART_ECPAY_REQUIRES_CORE : '2.56.12';
		$minimum  = defined( 'YS_CART_ECPAY_RUNTIME_MIN_CORE' ) ? YS_CART_ECPAY_RUNTIME_MIN_CORE : $required;
		if ( version_compare( (string) YS_ECOMMERCE_VERSION, $minimum, '<' ) ) {
			return [
				'met'     => false,
				'reason'  => 'core_too_old',
				'message' => sprintf(
					'需要 YS CART %s 以上（目前 %s），綠界的金流和物流沒有載入。請先更新 YS CART。',
					$required,
					(string) YS_ECOMMERCE_VERSION
				),
			];
		}

		if ( ! class_exists( YSCrypto::class )
			|| ! method_exists( YSCrypto::class, 'encrypt_for_storage' )
			|| ! method_exists( YSCrypto::class, 'decrypt_from_storage' ) ) {
			return [
				'met'     => false,
				'reason'  => 'core_crypto_missing',
				'message' => 'YS CART 缺少加密儲存金鑰要用的功能，綠界的金流和物流沒有載入，也不會以明文儲存金鑰。請重新安裝或更新 YS CART。',
			];
		}

		if ( ! class_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority', 'with_order_serialization' )
			|| ! class_exists( '\YangSheep\Ecommerce\Database\YSMigration' )
			|| ! method_exists( '\YangSheep\Ecommerce\Database\YSMigration', 'shipping_label_dispatch_schema_ready' )
			|| ! method_exists( '\YangSheep\Ecommerce\Database\YSMigration', 'address_shipping_provider_schema_ready' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority', 'active_attempt' )
			|| ! class_exists( '\YangSheep\Ecommerce\Handlers\YSShippingHandler' )
			|| ! method_exists( '\YangSheep\Ecommerce\Handlers\YSShippingHandler', 'query_shipping_status_for_order' )
			|| ! class_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService', 'advance_from_carrier_status' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService', 'publish_advance_hook' )
			|| ( new \ReflectionMethod( '\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService', 'advance_from_carrier_status' ) )->getNumberOfParameters() < 5
			|| ! class_exists( '\YangSheep\Ecommerce\Security\YSWebhookGuard' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSWebhookGuard', 'reserve' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSWebhookGuard', 'commit_replay' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSWebhookGuard', 'release_replay' )
			|| ! class_exists( '\YangSheep\Ecommerce\Security\YSReplayReservation' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSReplayReservation', 'get_token' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSReplayReservation', 'is_acquired' )
			|| ! method_exists( '\YangSheep\Ecommerce\Security\YSReplayReservation', 'can_acknowledge' )
			|| ! interface_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface' )
			|| ! method_exists( '\YangSheep\Ecommerce\Shipping\YSShippingRegistry', 'is_method_allowed_for_cart' ) ) {
			return [
				'met'     => false,
				'reason'  => 'core_capability_missing',
				'message' => 'YS CART 缺少綠界物流要用的功能（建單、貨態通知），綠界的金流和物流沒有載入。請重新安裝或更新 YS CART。',
			];
		}

		// 🔴 v0.3.0 配對能力：payment_detail 共用 CAS（YSPaymentDetailStore）與付款
		// dispatch 的穩定 operation key。缺任一＝退款憑據與建單識別無法安全落盤——
		// 「一個註冊了卻無法安全落盤的 provider，比一個明顯缺席的 provider 危險得多
		// （前者會收到錢）」，因此與物流能力同級：直接不放行。
		if ( ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore', 'mutate' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore', 'read' )
			|| ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDetailResult' )
			|| ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch', 'current_operation_key' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch', 'current_token' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch', 'operation_key' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch', 'state' )
			|| ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt', 'current' )
			|| ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService', 'mark_paid' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService', 'mark_failed' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService', 'mark_pending_offline' ) ) {
			return [
				'met'     => false,
				'reason'  => 'core_capability_missing',
				'message' => 'YS CART 缺少綠界金流要用的功能（付款紀錄、付款狀態），綠界的金流和物流沒有載入。請重新安裝或更新 YS CART。',
			];
		}

		$cache_key = 'ys_ec_ecpay_core_gate_' . md5(
			(string) YS_ECOMMERCE_VERSION . '|' . ( defined( 'YS_CART_ECPAY_VERSION' ) ? (string) YS_CART_ECPAY_VERSION : 'dev' ) . '|v3'
		);
		$cached    = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;
		if ( 'ok' === $cached ) {
			return [ 'met' => true, 'reason' => 'ok', 'message' => '' ];
		}

		if ( ! \YangSheep\Ecommerce\Database\YSMigration::shipping_label_dispatch_schema_ready()
			|| ! \YangSheep\Ecommerce\Database\YSMigration::address_shipping_provider_schema_ready() ) {
			return [
				'met'     => false,
				'reason'  => 'core_schema_not_ready',
				'message' => 'YS CART 的資料表還沒有完成升級（物流單、地址），綠界的金流和物流沒有載入。YS CART 會自動繼續升級，請到 YS CART 後台查看升級提示，並照提示處理。',
			];
		}

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, 'ok', HOUR_IN_SECONDS );
		}

		return [ 'met' => true, 'reason' => 'ok', 'message' => '' ];
	}

	/**
	 * 站內付訂閱綁卡與 attempt-safe hosted flow require Core 2.67.11.
	 *
	 * 全域 gate 已套同一 floor；保留 method gate 作精確 capability 診斷。
	 *
	 * @return array{met:bool,reason:string,message:string}
	 */
	public static function ecpg_core_requirements(): array {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' )
			|| version_compare( (string) YS_ECOMMERCE_VERSION, self::ECPG_REQUIRES_CORE, '<' ) ) {
			return [
				'met'     => false,
				'reason'  => 'ecpg_core_too_old',
				'message' => sprintf( '綠界站內付需要 YS CART %s 以上，目前沒有載入。請先更新 YS CART。', self::ECPG_REQUIRES_CORE ),
			];
		}

		if ( ! class_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects', 'enroll' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects', 'run' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects', 'receipt_id' )
			|| ! method_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects', 'receipt' )
			|| ! class_exists( YSSubscription::class )
			|| ! method_exists( YSSubscription::class, 'bind_initial_order_card' ) ) {
			return [
				'met'     => false,
				'reason'  => 'ecpg_core_capability_missing',
				'message' => 'YS CART 缺少綠界站內付要用的功能（付款收據、訂閱卡片綁定），綠界站內付沒有載入。請重新安裝或更新 YS CART。',
			];
		}

		return [ 'met' => true, 'reason' => 'ok', 'message' => '' ];
	}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init(): void {
		EcpaySettings::register();
		\YangSheep\YSCartEcpay\Admin\EcpayRenewalAdmin::register();

		// v0.3.0：退款 attempt CLI 與核心核定同步。bootstrap 已以 core_requirements()
		// 守門——版本／能力不符時整個 init() 不會被呼叫，CLI 也就不會註冊。
		\YangSheep\YSCartEcpay\Cli\EcpayRefundAttemptCommand::register();
		// 核心 finalization 人工核定 → 同步核定本外掛退款 attempt（解除雙
		// ledger 死結）。與 WP_CLI 無關，一律註冊（核心核定未來也可能由後台觸發）。
		\YangSheep\YSCartEcpay\Cli\EcpayRefundAttemptCommand::register_core_sync();

		add_action( 'init', [ $this, 'sync_print_route' ], 20 );
		// 核心 3.0.6 在 init 20 整理訂單來源的回跳網域，這裡（plugins_loaded）先掛上；類別等核心真的套用時才載入。
		add_filter( 'ys_ec_order_source_return_hosts', [ Support\OrderSourceReturnHosts::class, 'declare_hosts' ] );

		// 感謝頁與會員訂單明細的超商條碼：在 YS CART 顯示的三段文字下補上掃得到的條碼；短代碼真的輸出時才載入類別。
		add_filter( 'do_shortcode_tag', [ Payment\EcpayBarcodeDisplay::class, 'append_to_shortcode' ], 10, 2 );

		add_filter( 'ys_ec_provider_manifests', [ $this, 'register_manifest' ], 10, 1 );
		add_filter( 'ys_ec_repay_attempt_history_keys', [ EcpayPaymentAttempt::class, 'contribute_history_keys' ], 10, 4 );
		add_filter( 'ys_ec_redirect_late_success_recorded', static fn ( $declared, $provider ) => 'ecpay' === $provider ? true : $declared, 10, 2 );
		// 站內付在本站頁面刷卡：付款確認沒有送到綠界，顧客可以馬上重新付款；送出過、還沒有結果，核心先確認結果才開放（YS CART 3.0.6）。
		add_filter( 'ys_ec_page_payment_unsent', [ EcpayPaymentAttempt::class, 'hosted_card_unsent' ], 10, 4 );
		add_filter( 'ys_ec_payment_charge_sent', [ EcpayPaymentAttempt::class, 'hosted_card_charge_sent' ], 10, 4 );
		add_action( 'ys_ec_register_gateways', [ $this, 'register_gateways' ] );
		add_action( 'ys_ec_register_shipping_methods', [ $this, 'register_shipping_methods' ] );
		// 🔴 門市目錄的 production caller（v0.2.13）：沒有這一行，refresh() 只有
		// 測試會呼叫，安裝後快取永遠不會建立、store_verified 恆為 0。
		Shipping\Ecpay\EcpayStoreDirectory::register_cron();
		add_action( 'ys_ec_register_admin_rest_routes', [ $this, 'register_admin_routes' ] );
		add_action( 'ys_ec_register_storefront_routes', [ $this, 'register_storefront_routes' ] );
		add_action( 'ys_ec_register_payment_reconcilers', [ $this, 'register_payment_reconcilers' ] );
		add_action( 'rest_api_init', [ $this, 'register_public_routes' ] );
		add_filter( 'ys_ec_shipping_requester', [ $this, 'register_shipping_requester' ], 10, 2 );
		add_filter( 'ys_ec_shipping_carrier_adapter', [ $this, 'register_carrier_adapter' ], 10, 2 );
		add_filter( 'ys_ec_shipping_provider_labels', [ $this, 'register_shipping_provider_label' ] );
		// 訂單頁「重新建立物流單」「重新取單」「重選超商」：上一次結果不明時，先向綠界查過再決定要不要重新建立。
		add_filter( 'rest_dispatch_request', [ Shipping\Ecpay\EcpayUnknownShipment::class, 'check_before_release' ], 10, 4 );
		add_filter( 'ys_ec_validate_store_selection', [ $this, 'validate_store_selection' ], 10, 4 );
		add_filter( 'ys_ec_claim_store_selection', [ $this, 'claim_store_selection' ], 10, 5 );
		add_filter( 'ys_ec_resolve_fulfillment_selection_v1', [ $this, 'resolve_fulfillment_selection' ], 10, 3 );
		add_filter( 'ys_ec_claim_fulfillment_selection_v1', [ $this, 'claim_fulfillment_selection' ], 10, 4 );
		add_action( 'wp_enqueue_scripts', [ $this, 'register_account_fulfillment_assets' ], 5 );
		add_action( 'ys_ec_enqueue_account_assets', [ $this, 'enqueue_account_fulfillment_assets' ] );
		add_filter( 'ys_ec_account_ui_assets', [ $this, 'append_account_fulfillment_assets' ] );
		// 頁尾的腳本在 20 印出；結帳短代碼在頁面內容裡才載入核心的選店腳本，所以在頁尾才判斷。
		add_action( 'wp_footer', [ $this, 'enqueue_checkout_store_assets' ], 5 );
	}

	/** 結帳頁：付款方式在貨到付款與其他方式之間改變時，當場把綠界門市卡改回未選並說明原因。 */
	public function enqueue_checkout_store_assets(): void {
		if ( ! wp_script_is( 'ys-ec-store-selector', 'enqueued' ) || ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		wp_enqueue_script(
			'ys-cart-ecpay-checkout-store',
			YS_CART_ECPAY_URL . 'assets/js/ys-cart-ecpay-checkout-store.js',
			[ 'ys-ec-store-selector' ],
			YS_CART_ECPAY_VERSION,
			true
		);
		wp_localize_script(
			'ys-cart-ecpay-checkout-store',
			'ysCartEcpayCheckoutStore',
			[
				'codMethod'    => EcpayStoreSelector::COD_GATEWAY_ID,
				'toCollection' => EcpayStoreSelector::RESELECT_FOR_COLLECTION,
				'toPrepaid'    => EcpayStoreSelector::RESELECT_FOR_PREPAID,
			]
		);
	}

	/** Register the provider adapter without deciding whether the current page needs it. */
	public function register_account_fulfillment_assets(): void {
		if ( ! function_exists( 'wp_register_script' ) ) {
			return;
		}

		wp_register_script(
			'ys-cart-ecpay-account-fulfillment',
			YS_CART_ECPAY_URL . 'assets/js/ys-cart-ecpay-account-fulfillment.js',
			[ 'ys-ec-account-handlers' ],
			YS_CART_ECPAY_VERSION,
			true
		);
	}

	/** Native account page seam fired by Core after its root-scoped handler is enqueued. */
	public function enqueue_account_fulfillment_assets(): void {
		if ( ! $this->has_enabled_shipping_methods() || ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}

		wp_enqueue_script( 'ys-cart-ecpay-account-fulfillment' );
	}

	/**
	 * Append the provider adapter to the SDK account asset envelope.
	 *
	 * Associative insertion order is part of this boundary: the Core handler must
	 * execute first so the provider can register against its public registry.
	 *
	 * @param mixed $assets
	 * @return mixed
	 */
	public function append_account_fulfillment_assets( $assets ) {
		if ( ! $this->has_enabled_shipping_methods()
			|| ! is_array( $assets )
			|| ! is_array( $assets['scripts'] ?? null )
			|| ! array_key_exists( 'account_handlers', $assets['scripts'] ) ) {
			return $assets;
		}

		$assets['scripts']['ecpay_subscription_fulfillment'] = YS_CART_ECPAY_URL
			. 'assets/js/ys-cart-ecpay-account-fulfillment.js?ver=' . rawurlencode( YS_CART_ECPAY_VERSION );

		return $assets;
	}

	/**
	 * Resolve the ECPay destination before Core writes the order row.
	 *
	 * @param array<string,mixed> $result
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function resolve_fulfillment_selection( $result, $data, $context = [] ): array {
		if ( is_array( $result ) && true === ( $result['handled'] ?? false ) ) {
			return $result;
		}

		$data       = is_array( $data ) ? $data : [];
		$context    = is_array( $context ) ? $context : [];
		$request    = $this->canonical_fulfillment_request( $data, $context );
		if ( null === $request ) {
			return $this->fulfillment_rejection( 'invalid_fulfillment_context', '物流方式或付款方式的資料不完整，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' );
		}
		$data       = $request['data'];
		$method_id  = $request['method_id'];
		$descriptor = EcpayShippingCatalog::get( $method_id );
		if ( null === $descriptor ) {
			return is_array( $result ) ? $result : [ 'handled' => false ];
		}

		if ( ! ShippingMethodOperability::is_operable( $method_id ) ) {
			return $this->fulfillment_rejection( 'method_unavailable', '這個綠界物流方式目前不能用，這次沒有採用。請改選其他物流方式。' );
		}

		$payment_method = $request['payment_method'];
		$is_collection = 'ys_ec_cod' === $payment_method;
		if ( $is_collection && true !== ( $descriptor['cod_capable'] ?? false ) ) {
			return $this->fulfillment_rejection( 'collection_not_supported', '這個物流方式不支援貨到付款，這次沒有採用。請改選其他物流方式，或改用其他付款方式。' );
		}
		if ( $request['zero_payment_order']
			&& $is_collection ) {
			return $this->fulfillment_rejection(
				'zero_total_collection_mismatch',
				'訂單金額是 0 元，不能用貨到付款，這次沒有採用。請改用其他付款方式，再重新選擇物流方式。'
			);
		}
		$recipient_name = trim( sanitize_text_field( (string) ( $data['billing_name'] ?? '' ) ) );
		$recipient_phone = trim( sanitize_text_field( (string) ( $data['billing_phone'] ?? '' ) ) );
		$country = strtoupper( trim( sanitize_text_field( (string) ( $data['billing_country'] ?? 'TW' ) ) ) );

		if ( 'CVS' === (string) $descriptor['logistics_type'] ) {
			$inspection = EcpayStoreSelector::inspect_selection_authoritative( $data, $method_id, $payment_method );
			if ( null !== $inspection['error'] ) {
				return $this->fulfillment_rejection( 'store_selection_invalid', (string) $inspection['error'] );
			}
			$store = $inspection['store'];
			$destination = [
				'type'            => 'cvs',
				'recipient_name'  => $recipient_name,
				'recipient_phone' => $recipient_phone,
				'country'         => $country,
				'store_id'        => $store['store_id'],
				'store_name'      => $store['store_name'],
				'store_address'   => $store['store_address'],
			];
			$claim_type = 'store_selection';
			$token      = trim( (string) ( $data['ecpay_store_token'] ?? '' ) );
		} else {
			$destination = [
				'type'            => 'home',
				'recipient_name'  => $recipient_name,
				'recipient_phone' => $recipient_phone,
				'country'         => $country,
				'postcode'        => trim( sanitize_text_field( (string) ( $data['billing_postcode'] ?? '' ) ) ),
				'state'           => trim( sanitize_text_field( (string) ( $data['billing_state'] ?? '' ) ) ),
				'city'            => trim( sanitize_text_field( (string) ( $data['billing_city'] ?? '' ) ) ),
				'district'        => trim( sanitize_text_field( (string) ( $data['billing_district'] ?? '' ) ) ),
				'address'         => trim( sanitize_text_field( (string) ( $data['billing_address'] ?? '' ) ) ),
				'address2'        => trim( sanitize_text_field( (string) ( $data['billing_address2'] ?? '' ) ) ),
			];
			$claim_type = 'home_selection';
			$token      = '';
		}

		$temperature = match ( (string) ( $descriptor['temperature'] ?? '' ) ) {
			EcpayShippingCatalog::TEMP_ROOM    => 'room',
			EcpayShippingCatalog::TEMP_CHILLED => 'chilled',
			EcpayShippingCatalog::TEMP_FROZEN  => 'frozen',
			default                            => '',
		};
		if ( '' === $temperature ) {
			return $this->fulfillment_rejection( 'invalid_method_contract', '這個物流方式沒有設定溫層，這次沒有採用。請改選其他物流方式。' );
		}

		$selection = [
			'provider_id' => 'ecpay',
			'method_id'   => $method_id,
			'destination' => $destination,
			'service'     => [
				'shipping_type'    => 'CVS' === (string) $descriptor['logistics_type'] ? 'cvs' : 'home',
				'temperature_class' => $temperature,
				'payment_method_id' => $payment_method,
				'collection_mode'   => $is_collection ? 'collect' : 'prepaid',
			],
		];
		$digest = self::fulfillment_selection_digest( $selection );
		if ( '' === $digest ) {
			return $this->fulfillment_rejection( 'selection_digest_failed', '物流收件資料沒有處理完成，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' );
		}

		$weight_required = true === ( $descriptor['requires_goods_weight'] ?? false );
		$default_weight = null;
		if ( $weight_required ) {
			$raw_default = trim( (string) Settings::shipping_method_option( $method_id, 'goods_weight', '' ) );
			if ( preg_match( '/^(?:0|[1-9]\d*)(?:\.\d{1,3})?$/D', $raw_default )
				&& (float) $raw_default > 0.0
				&& (float) $raw_default <= 20.0 ) {
				$default_weight = number_format( (float) $raw_default, 3, '.', '' );
			}
		}

		$claim = [
			'provider_id'      => 'ecpay',
			'method_id'        => $method_id,
			'type'             => $claim_type,
			'token'            => $token,
			'selection_digest' => $digest,
		];
		$claim['seal'] = self::fulfillment_claim_seal( $claim );
		if ( '' === $claim['seal'] ) {
			return $this->fulfillment_rejection( 'claim_seal_failed', '物流收件資料沒有處理完成，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' );
		}

		return [
			'handled'   => true,
			'ok'        => true,
			'code'      => '',
			'message'   => '',
			'selection' => $selection,
			'weight_policy' => [
				'required'          => $weight_required,
				'default_weight_kg' => $default_weight,
				'max_weight_kg'     => $weight_required ? '20.000' : null,
			],
			'claim' => $claim,
		];
	}

	/** Atomically consume the typed claim and bind it to the exact resolved digest. */
	public function claim_fulfillment_selection( $result, $claim, $data, $context = [] ): array {
		if ( is_array( $result ) && true === ( $result['handled'] ?? false ) ) {
			return $result;
		}
		if ( ! is_array( $claim ) || 'ecpay' !== (string) ( $claim['provider_id'] ?? '' ) ) {
			return is_array( $result ) ? $result : [ 'handled' => false ];
		}
		$claim_keys = array_keys( $claim );
		sort( $claim_keys );
		$expected_claim_keys = [ 'method_id', 'provider_id', 'seal', 'selection_digest', 'token', 'type' ];
		sort( $expected_claim_keys );
		$received_seal = is_string( $claim['seal'] ?? null ) ? $claim['seal'] : '';
		$expected_seal = self::fulfillment_claim_seal( $claim );
		if ( $claim_keys !== $expected_claim_keys
			|| '' === $received_seal
			|| '' === $expected_seal
			|| ! hash_equals( $expected_seal, $received_seal ) ) {
			return [ 'handled' => true, 'ok' => false, 'code' => 'invalid_provider_claim', 'message' => '送出的物流收件資料不完整或內容有變動，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。', 'digest' => '' ];
		}

		$data    = is_array( $data ) ? $data : [];
		$context = is_array( $context ) ? $context : [];
		$request = $this->canonical_fulfillment_request( $data, $context );
		if ( null === $request ) {
			return [ 'handled' => true, 'ok' => false, 'code' => 'invalid_fulfillment_context', 'message' => '物流方式或付款方式的資料不完整，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。', 'digest' => '' ];
		}
		$data = $request['data'];
		$claim_type = (string) ( $claim['type'] ?? '' );
		if ( 'store_selection' === $claim_type ) {
			$claim_token = is_string( $claim['token'] ?? null ) ? trim( $claim['token'] ) : '';
			if ( '' === $claim_token ) {
				return [ 'handled' => true, 'ok' => false, 'code' => 'invalid_provider_claim', 'message' => '送出的門市資料不完整，這次沒有採用。請重新整理頁面，重新選擇門市後再送出一次。', 'digest' => '' ];
			}
			// The opaque token captured during resolution is authoritative. Never
			// consume a browser-swapped token from the later POST.
			$data['ecpay_store_token'] = $claim_token;
		}
		$digest  = (string) ( $context['selection_digest'] ?? '' );
		$resolved = $this->resolve_fulfillment_selection( [ 'handled' => false ], $data, $context );
		if ( true !== ( $resolved['ok'] ?? false ) ) {
			return [
				'handled' => true,
				'ok'      => false,
				'code'    => (string) ( $resolved['code'] ?? 'claim_rejected' ),
				'message' => (string) ( $resolved['message'] ?? '物流收件資料沒有處理完成，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。' ),
				'digest'  => '',
			];
		}

		$recomputed = is_array( $resolved['selection'] ?? null )
			? self::fulfillment_selection_digest( $resolved['selection'] )
			: '';
		$resolved_claim = is_array( $resolved['claim'] ?? null ) ? $resolved['claim'] : [];
		if ( '' === $digest
			|| ! hash_equals( $digest, (string) ( $claim['selection_digest'] ?? '' ) )
			|| ! hash_equals( $digest, $recomputed )
			|| $claim !== $resolved_claim ) {
			return [ 'handled' => true, 'ok' => false, 'code' => 'claim_digest_mismatch', 'message' => '送出的物流收件資料和訂單內容不同，這次沒有採用。請重新整理頁面，重新選擇物流方式後再送出一次。', 'digest' => '' ];
		}

		if ( 'store_selection' === $claim_type ) {
			// 訂閱保留 scope 的 durable 認領需要 Core 的交易圍籬（訂閱 id＋CAS 目標
			// 世代）。只透傳 Core 型別正確的值；selector 端對圍籬缺席一律 fail closed。
			$fence_context = [];
			if ( EcpayStoreSelector::subscription_id_from_scope( $request['cart_scope'] ) > 0 ) {
				$fence_context = [
					'subscription_id'       => is_int( $context['subscription_id'] ?? null ) ? $context['subscription_id'] : 0,
					'profile_generation'    => is_int( $context['profile_generation'] ?? null ) ? $context['profile_generation'] : 0,
					// Core 交易起始時凍結的連線物件：selector/store 據此擋 handle drift。
					'transaction_db'        => is_object( $context['transaction_db'] ?? null ) ? $context['transaction_db'] : null,
					// Core 凍結的實體 session 原始值：物件不是 session 證明，
					// consume UPDATE 以這三個 exact 值做同 statement fence。
					'session_connection_id' => is_string( $context['session_connection_id'] ?? null ) ? $context['session_connection_id'] : '',
					'session_database'      => is_string( $context['session_database'] ?? null ) ? $context['session_database'] : '',
					'session_owner_nonce'   => is_string( $context['session_owner_nonce'] ?? null ) ? $context['session_owner_nonce'] : '',
				];
			}
			$claimed = EcpayStoreSelector::claim_selection_authoritative(
				$data,
				$request['method_id'],
				$request['payment_method'],
				$fence_context
			);
			if ( null !== $claimed['error'] ) {
				return [ 'handled' => true, 'ok' => false, 'code' => 'claim_rejected', 'message' => (string) $claimed['error'], 'digest' => '' ];
			}
		}

		return [ 'handled' => true, 'ok' => true, 'code' => '', 'message' => '', 'digest' => $digest ];
	}

	/** Seal the opaque claim so token/type substitutions cannot preserve its selection digest. */
	private static function fulfillment_claim_seal( array $claim ): string {
		$provider_id = $claim['provider_id'] ?? null;
		$method_id = $claim['method_id'] ?? null;
		$type = $claim['type'] ?? null;
		$token = $claim['token'] ?? null;
		$selection_digest = $claim['selection_digest'] ?? null;
		if ( ! is_string( $provider_id ) || ! is_string( $method_id ) || ! is_string( $type ) || ! is_string( $token )
			|| ! is_string( $selection_digest ) || '' === $provider_id || '' === $method_id || '' === $type
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/D', $selection_digest ) ) {
			return '';
		}
		$lease = ProviderMaintenanceLock::reader_lease();
		if ( null === $lease ) {
			return '';
		}

		$credentials = Settings::logistics_credentials_for_method( $method_id );
		$hash_key = (string) ( $credentials['hash_key'] ?? '' );
		$hash_iv  = (string) ( $credentials['hash_iv'] ?? '' );
		if ( '' === $hash_key || '' === $hash_iv ) {
			return '';
		}

		$payload = wp_json_encode( [
			'provider_id'      => $provider_id,
			'method_id'        => $method_id,
			'type'             => $type,
			'token'            => $token,
			'selection_digest' => $selection_digest,
		], JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) {
			return '';
		}

		$key = hash( 'sha256', $hash_key . "\0" . $hash_iv, true );
		if ( ! ProviderMaintenanceLock::reader_fence( $lease->token ) ) {
			return '';
		}
		return hash_hmac( 'sha256', $payload, $key );
	}

	/**
	 * 結帳送出時驗證門市選擇（伺服器端，**只驗不消耗**）
	 *
	 * 🔴 只驗**我們自己的**物流方式。其他供應商的方式一個字都不碰。
	 *
	 * @param array<int,string>   $errors
	 * @param array<string,mixed> $data
	 * @return array<int,string>
	 */
	public function validate_store_selection( $errors, $data, string $shipping_method, string $payment_method ) {
		if ( ! is_array( $errors ) ) {
			$errors = [];
		}

		if ( ! $this->is_cvs_method( $shipping_method ) ) {
			return $errors;
		}

		$rejection = EcpayStoreSelector::verify_selection(
			is_array( $data ) ? $data : [],
			$shipping_method,
			$payment_method
		);

		if ( null !== $rejection ) {
			$errors[] = $rejection;
		}

		return $errors;
	}

	/**
	 * 訂單成立那一刻認領（消耗）門市選擇
	 *
	 * 🔴 與驗證分開的理由：驗證會因為**其他欄位**失敗，那時候把憑證用掉，
	 * 顧客補好欄位再送出就會被告知「請重新選擇門市」——而他沒動過門市。
	 * 一次性與原子性由 `claim_selection()` 保證，兩個併發的結帳仍只有一個過得去。
	 *
	 * @param string|null         $error
	 * @param array<string,mixed> $data
	 * @return string|null
	 */
	public function claim_store_selection( $error, $data, string $shipping_method, string $payment_method, $order_id = 0 ) {
		// 前面已經有人擋下來了就不要覆蓋。
		if ( is_string( $error ) && '' !== $error ) {
			return $error;
		}

		if ( ! $this->is_cvs_method( $shipping_method ) ) {
			return $error;
		}

		$claim = EcpayStoreSelector::claim_selection_authoritative(
			is_array( $data ) ? $data : [],
			$shipping_method,
			$payment_method,
			[
				'admin_store_context' => is_array( $data ) ? ( $data['_ys_admin_store_context'] ?? null ) : null,
				'order_id'            => (int) $order_id,
			]
		);

		if ( null !== $claim['error'] ) {
			return $claim['error'];
		}

		return null;
	}

	private static function fulfillment_selection_digest( array $selection ): string {
		$encoded = wp_json_encode( $selection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) ? hash( 'sha256', $encoded ) : '';
	}

	/**
	 * Replace browser-carried identity fields with the context Core read and
	 * validated for this exact cart. Empty context remains a legacy-compatible
	 * fallback for pre-contract callers.
	 *
	 * @return array{data:array<string,mixed>,method_id:string,payment_method:string,cart_scope:string,zero_payment_order:bool}|null
	 */
	private function canonical_fulfillment_request( array $data, array $context ): ?array {
		$has_typed_context = array_key_exists( 'method_id', $context )
			|| array_key_exists( 'payment_method', $context )
			|| array_key_exists( 'cart_scope', $context )
			|| array_key_exists( 'zero_payment_order', $context );

		if ( $has_typed_context
			&& ( ! is_string( $context['method_id'] ?? null )
				|| ! is_string( $context['payment_method'] ?? null )
				|| ! is_string( $context['cart_scope'] ?? null )
				|| ! is_bool( $context['zero_payment_order'] ?? null ) ) ) {
			return null;
		}

		$method_id = trim( $has_typed_context ? $context['method_id'] : (string) ( $data['shipping_method'] ?? '' ) );
		$payment_method = trim( $has_typed_context ? $context['payment_method'] : (string) ( $data['payment_method'] ?? '' ) );
		$cart_scope = sanitize_key( $has_typed_context ? $context['cart_scope'] : (string) ( $data['cart_scope'] ?? 'default' ) );
		if ( '' === $cart_scope || ! preg_match( '/^[a-z0-9_]{1,32}$/D', $cart_scope ) ) {
			$cart_scope = 'default';
		}
		// An empty method is a valid virtual checkout: the catalog ownership
		// check leaves it unhandled, while sealed claims still require ok=true.

		$data['shipping_method'] = $method_id;
		$data['payment_method']  = $payment_method;
		$data['cart_scope']      = $cart_scope;

		// Core keeps provider tokens generic. Adapt that field only after Core's
		// typed subscription id and reserved scope agree exactly; the selector
		// still verifies the server-minted marker/id/context record below.
		$scope_subscription_id = EcpayStoreSelector::subscription_id_from_scope( $cart_scope );
		$context_subscription_id = is_int( $context['subscription_id'] ?? null )
			? $context['subscription_id'] : 0;
		if ( $has_typed_context
			&& $scope_subscription_id > 0
			&& $context_subscription_id === $scope_subscription_id
			&& $cart_scope === 'sub_' . $context_subscription_id
			&& is_string( $data['selection_token'] ?? null ) ) {
			$data['ecpay_store_token'] = trim( $data['selection_token'] );
		}

		return [
			'data'               => $data,
			'method_id'          => $method_id,
			'payment_method'     => $payment_method,
			'cart_scope'         => $cart_scope,
			'zero_payment_order' => $has_typed_context ? $context['zero_payment_order'] : false,
		];
	}

	private function fulfillment_rejection( string $code, string $message ): array {
		return [ 'handled' => true, 'ok' => false, 'code' => $code, 'message' => $message ];
	}

	private function is_cvs_method( string $shipping_method ): bool {
		$descriptor = EcpayShippingCatalog::get( $shipping_method );

		return null !== $descriptor && 'CVS' === $descriptor['logistics_type'];
	}

	public function sync_print_route(): void {
		if ( $this->has_enabled_shipping_methods() ) {
			EcpayPrintController::register();
			return;
		}

		EcpayPrintController::unregister();
	}

	/**
	 * @param array<int,array<string,mixed>> $manifests
	 * @return array<int,array<string,mixed>>
	 */
	public function register_manifest( array $manifests ): array {
		$manifests[] = self::manifest();

		return $manifests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$manifest = require YS_CART_ECPAY_DIR . 'manifest.php';
		}

		return $manifest;
	}

	public function register_gateways(): void {
		if ( ! class_exists( YSGatewayRegistry::class ) ) {
			return;
		}
		$payment_enabled = $this->is_payment_enabled();
		$setup_screen    = $payment_enabled && self::is_payment_setup_screen() && Settings::has_payment_credentials();

		// 逐一由型錄註冊。加一個方式＝在型錄加一列，這裡不需要動——
		// 「型錄加了、註冊忘了」在語法上不可能發生（與物流同一個理由）。
		// 關掉的方式不給新訂單用（核心結帳與重新付款只列啟用中的方式），但關掉以前收的款還要能退：
		// 付款憑證還在、又能從本站線上退款的照樣註冊。站內付會自動續扣，關掉後不註冊。
		// 「金流設置」那一頁另外註冊店家開過、後來關掉的方式（含站內付）：那一列要留著，店家才按得回來。只在那一頁，續扣用不到。
		foreach ( EcpayPaymentCatalog::all() as $method_id => $descriptor ) {
			$enabled = $payment_enabled && ( $this->is_method_enabled( 'payment', (string) $method_id )
				|| ( $setup_screen && Settings::gateway_enabled( (string) $descriptor['alias'] ) ) );
			if ( ! $enabled && ! Settings::has_payment_credentials() ) {
				continue;
			}
			if ( EcpgOrderContext::GATEWAY_ID === (string) $method_id
				&& ( ! $enabled || ! self::ecpg_core_requirements()['met'] ) ) {
				continue;
			}

			$class = (string) $descriptor['class'];
			if ( ! class_exists( $class ) ) {
				continue;
			}

			$gateway = new $class();
			if ( $gateway instanceof EcpayGatewayBase && ( $enabled || $gateway->supports_gateway_refund() ) ) {
				YSGatewayRegistry::register( $gateway );
			}
		}
	}

	public function register_shipping_methods(): void {
		if ( ! class_exists( YSShippingRegistry::class ) ) {
			return;
		}

		// 逐一由型錄註冊。加一個方式＝在型錄加一列，這裡不需要動——
		// 「型錄加了、註冊忘了」在語法上不可能發生。
		foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
			if ( ! ShippingMethodOperability::is_operable( $method_id ) ) {
				continue;
			}

			$class = (string) $descriptor['class'];
			if ( ! class_exists( $class ) ) {
				continue;
			}

			$method = new $class();
			if ( $method instanceof EcpayShipping ) {
				YSShippingRegistry::register( $method );
			}
		}
	}

	public function register_admin_routes( $registrar = null ): void {
		unset( $registrar );
	}

	public function register_storefront_routes( string $namespace ): void {
		if ( ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		register_rest_route(
			$namespace,
			'/stores/ecpay/map-url',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'ecpay_map_url' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_customer_or_guest_write' ],
			]
		);

		register_rest_route(
			$namespace,
			'/stores/ecpay/reauthorize',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'ecpay_reauthorize_saved_store' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_logged_in_write' ],
			]
		);

		// 🔴 這條路由**不得**替 `code` / `cart_scope` 宣告 `args` 的 `sanitize_callback`。
		//
		// WP 在 dispatch 前會把 sanitize 後的值寫回 `$request->params[...]`，而
		// `sanitize_text_field()` 對陣列輸入回空字串——於是 `?cart_scope[]=x` 會以
		// 純量 `''` 抵達 handler，`ecpay_store_result()` 的形狀閘門永遠不會觸發，
		// 請求靜默降成 default 並提領。看起來是「加強驗證」的改動會直接把
		// v029 釘住的那個缺陷放回來，而測試的 request stub 沒有 args pipeline，
		// 不會變紅。
		register_rest_route(
			$namespace,
			'/ecpay/store-result',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'ecpay_store_result' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_customer_or_guest' ],
			]
		);
	}

	public function register_public_routes(): void {
		// ECPay 通知路由解綁：付款通知（/ecpay/notify、/ecpay/payment-info、/ecpay/return）與站內付
		// 回呼（/ecpay/ecpg/return、/ecpay/ecpg/result）只看外掛有在跑、付款憑證已設，不看 provider、付款能力或方式開關：
		// 店家關掉方式之後，之前用那個方式下的單仍會收到綠界的通知，要能入帳。原本綁「至少一個方式開著」（站內付回呼綁
		// 站內付方式），方式全關時路由不存在，綠界通知打到 404。安全照舊：簽章（CheckMacValue／AES 加查單）、訂單狀態 CAS
		// 與核心入站權限都在 handler 與權限檢查裡，不靠路由存不存在；不加任何時間條件。憑證沒設就不註冊（驗不了簽章）。
		if ( Settings::has_payment_credentials() ) {
			EcpayPaymentController::register_routes();
			if ( self::ecpg_core_requirements()['met'] ) {
				EcpgPaymentController::register_callback_routes();
			}
		}
		// 站內付付款頁與建立付款的四條路照舊只在該方式開著時存在：方式關閉後不准建新單（閘道也不註冊，見 register_gateways）。
		if ( $this->is_method_enabled( 'payment', EcpgOrderContext::GATEWAY_ID )
			&& self::ecpg_core_requirements()['met'] ) {
			EcpgPaymentController::register_checkout_routes();
		}

		// 已存物流單的貨態通知不受結帳方式開關影響：方式全停用時路由仍在，驗章後交核心先留紀錄。
		// 路由不在時綠界只收到 404，停用超過重送期，該段貨態就永久遺失。
		// 比照上面付款的路由：任一物流憑證都沒設時不註冊——沒有憑證就驗不了章，路由只會回 400；
		// 憑證全刪之後的舊單通知本來就驗不了，不註冊不會多丟資料。
		if ( Settings::has_any_logistics_credentials() ) {
			EcpayLogisticsController::register_routes();
		}

		if ( ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		register_rest_route(
			'ys-ecommerce/v1',
			'/ecpay/store-callback',
			[
				'methods'             => 'POST',
				'callback'            => [ EcpayStoreSelector::class, 'handle_store_callback' ],
				'permission_callback' => [ self::class, 'store_callback_permission' ],
			]
		);
	}

	public static function store_callback_permission( \WP_REST_Request $request ) {
		return InboundVerification::callback_permission( $request, EcpayStoreSelector::CALLBACK_CONTEXT, [
			'body_max_bytes' => 65536,
			'rate_limit'     => EcpayStoreSelector::CALLBACK_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
			'verify_ip'      => false,
		] );
	}

	public function ecpay_map_url( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->has_enabled_shipping_methods() ) {
			return YSRestResponder::error( 'provider_disabled', '綠界物流方式目前沒有啟用，選店頁沒有開啟。請改選其他物流方式。' );
		}

		$params = YSRequestParser::params( $request );

		// 🔴 形狀要在任何 string cast 與身分解析之前驗完。
		//
		// `YSRequestParser::params()` 完全不過濾型別，而下面每一行都直接 `(string)`／
		// `sanitize_*`：送 `{"cart_scope":["headless_1"]}` 會發 array-to-string warning、
		// 變成字串 `Array`，再被正規化成一個**合法但錯誤**的 scope，然後據此解析
		// principal 並簽發 map session 與 signed form。
		foreach ( [ 'shipping_id', 'context', 'subscription_id', 'order_id', 'return_url', 'payment_method' ] as $field ) {
			if ( array_key_exists( $field, $params ) && ! is_scalar( $params[ $field ] ) ) {
				return YSRestResponder::error( 'invalid_map_request', '送出的選店資料格式不對，選店頁沒有開啟。請重新整理頁面後再選擇門市。', 400 );
			}
		}

		$shipping_id      = sanitize_text_field( $params['shipping_id'] ?? '' );
		$context          = sanitize_key( $params['context'] ?? 'checkout' );
		$order_id         = absint( $params['order_id'] ?? 0 );
		$return_url  = esc_url_raw( (string) ( $params['return_url'] ?? '' ) );
		$is_subscription_context = false;
		$subscription_id = 0;

		if ( 'subscription' === $context ) {
			$subscription_context = $this->subscription_fulfillment_context( $params, $shipping_id );
			if ( true !== ( $subscription_context['ok'] ?? false ) ) {
				return $subscription_context['response'];
			}
			$shipping_id            = (string) $subscription_context['shipping_id'];
			$cart_scope             = (string) $subscription_context['cart_scope'];
			$payment_method         = (string) $subscription_context['payment_method'];
			$subscription_id        = (int) $subscription_context['subscription_id'];
			$is_subscription_context = true;
		} else {
			// `cart_scope` 走 canonical ABI：有提供就必須**已經是** canonical，
			// 只有完全未提供才用 default。詳見 CartScope。
			$cart_scope = CartScope::resolve( $params );
			if ( null === $cart_scope ) {
				return YSRestResponder::error( 'invalid_cart_scope', self::CART_SCOPE_ERROR, 400 );
			}
			if ( EcpayStoreSelector::subscription_id_from_scope( $cart_scope ) > 0 ) {
				return YSRestResponder::error( 'reserved_subscription_scope', '訂閱購物階段必須由訂閱流程授權。', 400 );
			}
			$payment_method = '';
		}

		$principal = EcpayStoreSelector::current_principal( $cart_scope );
		if ( '' === $principal ) {
			return YSRestResponder::error( 'identity_unavailable', '沒有讀到這次購物的資料，選店頁沒有開啟。請重新整理頁面後再選擇門市。', 401 );
		}
		if ( class_exists( YSRateLimiter::class ) ) {
			$actor_allowed = YSRateLimiter::check( 'ecpay_map_actor_' . substr( hash( 'sha256', $principal ), 0, 24 ), 12, 60 );
			$ip_allowed    = YSRateLimiter::check( 'ecpay_map_ip', 60, 60 );
			if ( ! $actor_allowed || ! $ip_allowed ) {
				return YSRestResponder::error( 'rate_limited', '開啟選店頁的次數已達上限，這次沒有開啟；1 分鐘後可以再選擇門市。', 429 );
			}
		}

		if ( '' === $shipping_id ) {
			return YSRestResponder::error( 'missing_shipping_id', '送出的資料沒有物流方式，選店頁沒有開啟。請先選擇物流方式，再選擇門市。' );
		}

		// 🔴 付款方式決定電子地圖要用「代收」還是「不代收」去篩門市，而綠界對兩者
		// 給的門市清單不同。缺這個欄位不是「預設不代收」，是**無法證明**——
		// 猜錯的代價是顧客選得到門市、結完帳、送單當下才被綠界拒絕。
		if ( 'subscription' !== $context && ! isset( $params['payment_method'] ) ) {
			return YSRestResponder::error(
				'missing_payment_method',
				'送出的資料沒有付款方式，選店頁沒有開啟。請先選擇付款方式，再選擇門市。'
			);
		}

		if ( 'subscription' !== $context ) {
			$payment_method = sanitize_text_field( (string) $params['payment_method'] );
		}

		// 🔴 「有帶這個欄位」不等於「帶了一個有效的付款方式」。
		//
		// 只檢查 key 存在的話，這三種都會過，而且全部被靜默當成不代收：
		//   payment_method=""            → IsCollection=N
		//   payment_method="不存在的金流" → IsCollection=N
		//   payment_method=ys_ec_cod + 不支援代收的方式 → IsCollection=N
		//
		// 最後那一種最傷：顧客選了貨到付款，地圖卻用「不代收」去篩門市，他選得到
		// 一個不支援代收的門市，結完帳，然後送單那一天綠界才拒絕。缺值與錯值都是
		// **無法證明**，不是「預設不代收」。
		$payment_rejection = $this->reject_invalid_payment_method( $payment_method, $shipping_id );
		if ( null !== $payment_rejection ) {
			return $payment_rejection;
		}

		if ( ! ShippingMethodOperability::is_operable( $shipping_id ) ) {
			return YSRestResponder::error( 'shipping_method_disabled', '這個綠界物流方式目前不能用，選店頁沒有開啟。請改選其他物流方式。' );
		}

		// 訂單編號只有後台替訂單重選門市時可以帶，而且要核對管理員權限、訂單存在與訂單的物流方式。
		// 其他情境一律拒收：order_id 直接取自請求，收下不驗的話，呼叫端可以自行偽造來繞過下方的商品物流限制。
		$admin_order = 0 !== $order_id && 'admin' === $context;
		if ( 0 !== $order_id && ! $admin_order ) {
			return YSRestResponder::error( 'order_id_not_supported', '本端點不接受訂單 ID。' );
		}
		if ( $admin_order ) {
			$order_rejection = $this->reject_admin_map_order( $order_id, $shipping_id );
			if ( null !== $order_rejection ) {
				return $order_rejection;
			}
		}

		// 與核心結帳共用同一份守門：只驗 provider／全域啟用狀態是不夠的，未驗購物車
		// 商品的「允許的物流方式」交集時，可對商品禁用的 sub-type 簽發**已簽章**的
		// 電子地圖表單——使用者選完門市、callback 也寫進 session 與 localStorage，
		// 直到送單才被擋。fail-closed：購物車讀取失敗亦視為不允許。
		//
		// 後台替訂單重選門市時，要選的是訂單既有的物流方式（上面已核對），管理員自己的購物車與這張訂單無關。
		$shipping_allowed = $admin_order || ( $is_subscription_context
			? $this->is_shipping_available_for_subscription(
				is_object( $subscription_context['subscription'] ?? null ) ? $subscription_context['subscription'] : null,
				$shipping_id
			)
			: $this->is_shipping_allowed_for_cart( $shipping_id, $cart_scope ) );
		if ( ! $shipping_allowed ) {
			return YSRestResponder::error( 'shipping_method_not_allowed', '購物車裡的商品不能用這個物流方式，或沒有讀到購物車，選店頁沒有開啟。請重新整理頁面，或改選其他物流方式。' );
		}

		$page_order_id = 'admin' === $context && 0 === $order_id ? self::order_page_order_id( $request ) : 0;

		$result = EcpayStoreSelector::build_map_form_data( $shipping_id, $context, $order_id, $cart_scope, $return_url, $payment_method, $subscription_id, $page_order_id );
		if ( $result ) {
			return YSRestResponder::success( 'map_url_ready', '', $result );
		}

		return YSRestResponder::error( 'map_url_failed', '這次沒有產生綠界選店的資料，選店頁沒有開啟。請重新整理頁面後再選擇門市，或改選其他物流方式。' );
	}

	/**
	 * 後台沒有帶訂單編號時，從按下去的那一頁的網址取。取不到時是 0。
	 *
	 * 這個編號只跟著門市交回訂單頁，讓它核對還是不是同一張訂單；不拿來讀寫訂單，也不寫進選店憑證。
	 */
	private static function order_page_order_id( \WP_REST_Request $request ): int {
		parse_str( (string) wp_parse_url( (string) $request->get_header( 'referer' ), PHP_URL_QUERY ), $page );
		return 'ys-ec-orders' === ( $page['page'] ?? '' ) && is_string( $page['id'] ?? null ) ? absint( $page['id'] ) : 0;
	}

	/** 後台替訂單重選門市：核對管理員權限、訂單與訂單的物流方式。回 null＝可以開地圖。 */
	private function reject_admin_map_order( int $order_id, string $shipping_id ): ?\WP_REST_Response {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return YSRestResponder::error( 'admin_order_forbidden', '目前的帳號沒有替訂單重選門市的權限，沒有開啟門市地圖。請改用有權限的管理員帳號登入。', 403 );
		}

		try {
			$order = class_exists( YSOrder::class ) ? YSOrder::find( $order_id ) : null;
		} catch ( \Throwable $error ) {
			return YSRestResponder::error( 'admin_order_unavailable', '讀不到這張訂單的資料，沒有開啟門市地圖。請重新整理訂單頁後再按一次。', 503 );
		}
		if ( ! is_object( $order ) || $order_id !== (int) ( $order->id ?? 0 ) ) {
			return YSRestResponder::error( 'admin_order_not_found', '找不到這張訂單，沒有開啟門市地圖。請回訂單列表重新開啟訂單。', 404 );
		}
		if ( $shipping_id !== (string) ( $order->shipping_method_id ?? '' ) ) {
			return YSRestResponder::error( 'admin_order_method_mismatch', '這張訂單的物流方式和要開的門市地圖不同。請重新整理訂單頁後再按一次。', 409 );
		}

		return null;
	}

	/**
	 * Resolve one subscription-owned fulfillment tuple from Core authority.
	 *
	 * The browser may identify a subscription, but it never chooses the scope,
	 * payment gateway or product identity used by the provider.  Those values are
	 * read from the current Core row and caller-supplied copies are accepted only
	 * when they match exactly.
	 *
	 * @param array<string,mixed> $params
	 * @return array{ok:true,subscription_id:int,owner_user_id:int,shipping_id:string,cart_scope:string,payment_method:string,item:array{product_id:int,variant_id:int}}|array{ok:false,response:\WP_REST_Response}
	 */
	private function subscription_fulfillment_context( array $params, string $shipping_id ): array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! is_user_logged_in() ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'authentication_required', '請先登入再變更訂閱取貨門市。', 401 ),
			];
		}

		foreach ( [ 'subscription_id', 'cart_scope', 'payment_method' ] as $field ) {
			if ( array_key_exists( $field, $params ) && ! is_scalar( $params[ $field ] ) ) {
				return [
					'ok'       => false,
					'response' => YSRestResponder::error( 'invalid_subscription_context', '送出的訂閱資料不完整或格式不對，取貨門市沒有變更。請重新整理頁面後再選一次。', 400 ),
				];
			}
		}

		if ( ! array_key_exists( 'subscription_id', $params ) || absint( $params['subscription_id'] ) <= 0 ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'missing_subscription_id', '送出的訂閱資料不完整或格式不對，取貨門市沒有變更。請重新整理頁面後再選一次。', 400 ),
			];
		}
		$subscription_id = absint( $params['subscription_id'] );

		if ( ! class_exists( YSSubscription::class ) || ! method_exists( YSSubscription::class, 'find' ) ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'subscription_context_unavailable', '這次沒有讀到訂閱資料，取貨門市沒有變更。請重新整理頁面後再選一次。', 503 ),
			];
		}

		try {
			$subscription = YSSubscription::find( $subscription_id );
		} catch ( \Throwable $error ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'subscription_context_unavailable', '這次沒有讀到訂閱資料，取貨門市沒有變更。請重新整理頁面後再選一次。', 503 ),
			];
		}
		if ( ! is_object( $subscription ) || $subscription_id !== (int) ( $subscription->id ?? 0 ) ) {
			return self::hidden_subscription_context();
		}

		$owner_id = (int) ( $subscription->user_id ?? 0 );
		$is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
		if ( $owner_id <= 0 || ( ! $is_admin && $user_id !== $owner_id ) ) {
			return self::hidden_subscription_context();
		}

		$status = trim( (string) ( $subscription->status ?? '' ) );
		if ( ! in_array( $status, [ 'pending', 'active', 'on-hold', 'suspended' ], true ) ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'subscription_stale', '這筆訂閱目前的狀態不能變更取貨門市，取貨門市沒有變更。請到訂閱頁查看訂閱狀態。', 409 ),
			];
		}

		$product_id     = (int) ( $subscription->product_id ?? 0 );
		$variant_id     = max( 0, (int) ( $subscription->variant_id ?? 0 ) );
		$payment_method = trim( (string) ( $subscription->gateway_id ?? '' ) );
		if ( $product_id <= 0 || '' === $payment_method ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'subscription_stale', '這筆訂閱沒有商品或付款方式的資料，取貨門市沒有變更。請到訂閱頁查看這筆訂閱。', 409 ),
			];
		}

		$cart_scope = 'sub_' . $subscription_id;
		if ( array_key_exists( 'cart_scope', $params ) ) {
			$provided_scope = CartScope::resolve( $params );
			if ( null === $provided_scope ) {
				return [
					'ok'       => false,
					'response' => YSRestResponder::error( 'invalid_cart_scope', self::CART_SCOPE_ERROR, 400 ),
				];
			}
			if ( $cart_scope !== $provided_scope ) {
				return [
					'ok'       => false,
					'response' => YSRestResponder::error( 'subscription_scope_mismatch', '送出的購物資料和這筆訂閱不同，取貨門市沒有變更。請重新整理頁面後再選一次。', 409 ),
				];
			}
		}

		if ( array_key_exists( 'payment_method', $params )
			&& $payment_method !== sanitize_text_field( wp_unslash( (string) $params['payment_method'] ) ) ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'subscription_payment_mismatch', '送出的付款方式和這筆訂閱不同，取貨門市沒有變更。請重新整理頁面後再選一次。', 409 ),
			];
		}

		if ( '' === $shipping_id ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'missing_shipping_id', '送出的資料沒有物流方式，取貨門市沒有變更。請先選擇物流方式，再選擇門市。', 400 ),
			];
		}

		$item = [
			'product_id' => $product_id,
			'variant_id' => $variant_id,
		];
		if ( ! $this->is_shipping_allowed_for_subscription( $shipping_id, $item ) ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'shipping_method_not_allowed', '這筆訂閱不能用這個物流方式，取貨門市沒有變更。請改選其他物流方式。', 400 ),
			];
		}
		if ( ! $this->is_shipping_available_for_subscription( $subscription, $shipping_id ) ) {
			return [
				'ok'       => false,
				'response' => YSRestResponder::error( 'shipping_method_not_allowed', '這筆訂閱不能用這個物流方式，取貨門市沒有變更。請改選其他物流方式。', 400 ),
			];
		}

		return [
			'ok'             => true,
			'subscription_id' => $subscription_id,
			'owner_user_id'  => $owner_id,
			'shipping_id'    => $shipping_id,
			'cart_scope'     => $cart_scope,
			'payment_method' => $payment_method,
			'item'           => $item,
			'subscription'   => $subscription,
		];
	}

	/**
	 * Missing and unauthorized subscriptions deliberately share one response.
	 *
	 * Status and row data are evaluated only after this ownership gate, so a
	 * logged-in caller cannot enumerate another customer's active/terminal rows.
	 *
	 * @return array{ok:false,response:\WP_REST_Response}
	 */
	private static function hidden_subscription_context(): array {
		return [
			'ok'       => false,
			'response' => YSRestResponder::error( 'subscription_not_found', '找不到這筆訂閱，取貨門市沒有變更。請回訂閱列表重新開啟。', 404 ),
		];
	}

	public function ecpay_store_result( \WP_REST_Request $request ): \WP_REST_Response {
		// This is a GET endpoint. Core's shared storefront parser intentionally reads
		// JSON/form bodies only, so using it here silently discarded both `code` and
		// `cart_scope` from the documented query string and made every claim fail.
		$query = $request->get_query_params();

		// 🔴 形狀要在**身分之前**驗完，而且是直接驗 raw query bag。
		//
		// 「把非純量丟掉、然後照常解析 principal 並提領」不是 fail-closed：
		//
		//     code=<有效的一次性提領碼>&cart_scope[]=…
		//
		// 丟掉畸形的 scope 之後，它會靜默降成 `default`，於是我們拿
		// `principal:default` 去碰一張**有效**的提領碼——只要那張碼本來就是在
		// default scope 下發的，這個畸形請求就會把它消耗掉，而顧客那一邊得重選門市。
		//
		// 非純量不是「奇怪的值」，是**另一種型別**：呼叫端送錯形狀，就不該由我們
		// 猜一個 scope 替它把提領碼用掉。
		//
		// 🔴 code 驗的是**鑄造格式**（exact `^[A-Za-z0-9]{32}$`，精確全字串），不是
		// 「非空」。鑄造端是 `generate_result_code()`：恆為 32 個英數字。任何不符的
		// 值——缺席、null、陣列、空白、`'0'`、`'zzz'`、31/33 字元、帶標點——**永遠不
		// 可能**是一張真的提領碼；只驗非空的話，這類垃圾請求仍會解析身分、花掉共享
		// 限流配額、再進提領層做一次必然失敗的 transient 讀取。直接對 raw string 驗，
		// 不先 sanitize（sanitize 會把 `…%0A` trim 成合法長度，而鑄造端從不產生那種值）。
		// `?? null` 同時涵蓋缺席與明給 null——兩者都不是字串，一律拒絕。
		$code = $query['code'] ?? null;
		if ( ! is_string( $code ) || 1 !== preg_match( self::RESULT_CODE_PATTERN, $code ) ) {
			return self::store_result_rejected();
		}

		// `cart_scope` 走 canonical ABI（見 CartScope）：非純量、非 canonical、`null`
		// 一律拒絕；只有完全未提供才用 default。**不得**正規化後改綁到另一個 scope。
		$scope = CartScope::resolve( $query );
		if ( null === $scope ) {
			return self::store_result_rejected();
		}

		// 🔴 順序是契約：形狀 → 身分 → 計量 → 提領（v029／v031 釘住）。
		//
		// 身分解析在計量**之前**：辨識不出 principal 的請求（匿名且無 guest token）
		// 沒有 actor bucket 可言，而 Core 的 `get_client_ip()` 在 CDN／反向代理後全站
		// 共用一個 IP bucket——替這種請求計量，等於讓匿名垃圾流量把正常顧客的共享
		// 配額燒光、阻塞合法 claim。拒絕沿用同一句 generic 400，不多洩漏任何判別位元。
		$principal = EcpayStoreSelector::current_principal( $scope );
		if ( '' === $principal ) {
			return self::store_result_rejected();
		}

		// 🔴 計量在身分之後、提領之前：actor（由 principal 導出）＋共享 IP 兩個 bucket
		// 都要過。429 之後**不得**提領——限流是 claim 的前置條件，不是事後記帳。
		//
		// 限流器缺席時 fail-safe 為**放行**：這是顧客結帳路徑上的一次性提領，
		// 沒有限流器就整條擋掉會讓 headless 站完全選不了門市；而本端點本身已由
		// 32 字元不可猜的提領碼與 principal 綁定守著。ECPay 宣告的最低核心是
		// 2.58.0，該版本一定有 YSRateLimiter；缺席只可能出現在不受支援的組合。
		// 契約由 v031 的子程序案例釘住（在完全沒有 YSRateLimiter 的執行環境重跑）。
		if ( ! self::store_result_within_rate_limit( $principal ) ) {
			$limited = YSRestResponder::error( 'rate_limited', '讀取選店結果的次數已達上限，這次沒有讀取；1 分鐘後可以再操作。', 429 );
			$limited->header( 'Cache-Control', 'no-store, private' );

			return $limited;
		}

		$claimed = EcpayStoreSelector::claim_result_code( $code, $principal );

		if ( null !== $claimed['error'] ) {
			$response = YSRestResponder::error( 'store_result_invalid', (string) $claimed['error'], 400 );
		} else {
			$response = YSRestResponder::success( 'store_result_ready', '', $claimed['store'] );
		}
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * 形狀不合格的提領請求：400，且**沒有**解析過身分、沒有碰過提領碼。
	 *
	 * 🔴 訊息刻意重用 `claim_result_code()` 既有的那一句，不另外寫新字串。
	 * 這個端點在 permission 之前就會回應，新增一種只有「形狀錯」才看得到的訊息
	 * 等於免費送給呼叫端一個新的判別位元；沿用同一句話，前置拒絕與提領層拒絕
	 * 在外部看起來完全一樣。
	 *
	 * 仍然帶 `no-store, private`——被拒絕的回應同樣不該被任何中介快取。
	 */
	private static function store_result_rejected(): \WP_REST_Response {
		$response = YSRestResponder::error( 'store_result_invalid', '這次選店的結果資料不完整，沒有帶入門市。請重新整理頁面，再重新選擇門市。', 400 );
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * 公開提領端點的節流閘門——只在 principal 已解析成功後呼叫。
	 *
	 * 複用 Core 既有的 `YSRateLimiter`（與 `ecpay_map_url()` 同一個 API 與同一套
	 * bucket 派生法），**不另建**任何平行的共用儲存。限流器不可用時 fail-safe 為
	 * 放行——理由見呼叫端註解。
	 */
	private static function store_result_within_rate_limit( string $principal ): bool {
		if ( ! class_exists( YSRateLimiter::class ) || ! method_exists( YSRateLimiter::class, 'check' ) ) {
			return true;
		}

		// 🔴 actor ＋ IP 兩個 bucket，與姊妹端點 `ecpay_map_url()` 同構：
		//
		//   - actor bucket 的 key 由 principal 的 SHA-256 導出（同 map-url 的
		//     `ecpay_map_actor_*` 派生法，12/60）——它**只可能在 principal 之後**存在，
		//     bucket key 因此不受攻擊者控制。
		//   - 共享 IP bucket（60/60，同 `ecpay_map_ip`）必須保留：Core 的
		//     `get_client_ip()` 預設只回 `REMOTE_ADDR`（除非站方註冊
		//     `ys_ec_trusted_proxies`），CDN／反向代理後全站共用一個 bucket——只靠
		//     guest actor bucket 的話，攻擊者換一個 token 就換一個 bucket，IP 層就沒有
		//     任何上限了。
		//
		// 兩個 check 都先執行再合併判定（不 short-circuit），讓兩個 bucket 的計量
		// 一致——與 map-url 現行行為相同。
		$actor_allowed = (bool) YSRateLimiter::check( 'ecpay_store_result_actor_' . substr( hash( 'sha256', $principal ), 0, 24 ), 12, 60 );
		$ip_allowed    = (bool) YSRateLimiter::check( 'ecpay_store_result_ip', 60, 60 );

		return $actor_allowed && $ip_allowed;
	}

	public function ecpay_reauthorize_saved_store( \WP_REST_Request $request ): \WP_REST_Response {
		$params        = YSRequestParser::params( $request );
		$owner_user_id = null;
		$subscription_id = 0;

		if ( array_key_exists( 'context', $params ) && ! is_scalar( $params['context'] ) ) {
			$response = YSRestResponder::error( 'invalid_saved_store_request', '已儲存門市的資料不完整或格式不對，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。', 400 );
			$response->header( 'Cache-Control', 'no-store, private' );
			return $response;
		}

		$context = sanitize_key( $params['context'] ?? 'checkout' );
		if ( 'subscription' === $context ) {
			foreach ( [ 'subscription_id', 'address_id', 'shipping_id', 'cart_scope', 'payment_method' ] as $field ) {
				if ( array_key_exists( $field, $params ) && ! is_scalar( $params[ $field ] ) ) {
					$response = YSRestResponder::error( 'invalid_saved_store_request', '已儲存門市的資料不完整或格式不對，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。', 400 );
					$response->header( 'Cache-Control', 'no-store, private' );
					return $response;
				}
			}

			$shipping_id = sanitize_text_field( wp_unslash( (string) ( $params['shipping_id'] ?? '' ) ) );
			$authority   = $this->subscription_fulfillment_context( $params, $shipping_id );
			if ( true !== ( $authority['ok'] ?? false ) ) {
				$response = $authority['response'];
				$response->header( 'Cache-Control', 'no-store, private' );
				return $response;
			}

			$owner_user_id           = (int) $authority['owner_user_id'];
			$subscription_id         = (int) $authority['subscription_id'];
			$params['shipping_id']    = (string) $authority['shipping_id'];
			$params['cart_scope']     = (string) $authority['cart_scope'];
			$params['payment_method'] = (string) $authority['payment_method'];
			if ( ! $this->is_shipping_available_for_subscription(
				is_object( $authority['subscription'] ?? null ) ? $authority['subscription'] : null,
				(string) $authority['shipping_id']
			) ) {
				$response = YSRestResponder::error( 'shipping_method_not_allowed', '這筆訂閱不能用這個物流方式，取貨門市沒有變更。請改選其他物流方式。', 400 );
				$response->header( 'Cache-Control', 'no-store, private' );
				return $response;
			}
		} else {
			$legacy_scope = CartScope::resolve( $params );
			if ( is_string( $legacy_scope ) && EcpayStoreSelector::subscription_id_from_scope( $legacy_scope ) > 0 ) {
				$response = YSRestResponder::error( 'reserved_subscription_scope', '訂閱購物階段必須由訂閱流程授權。', 400 );
				$response->header( 'Cache-Control', 'no-store, private' );
				return $response;
			}
		}

		try {
			$result = EcpaySavedStoreReauthorizer::reauthorize( $params, $owner_user_id, $subscription_id );
		} catch ( \Throwable $e ) {
			$result = [
				'success' => false,
				'code'    => 'saved_store_reauthorization_failed',
				'message' => '帶入已儲存的門市時發生錯誤，這次沒有帶入。請重新整理頁面後再選一次，或重新選擇門市。',
				'status'  => 503,
				'data'    => [],
			];
		}

		if ( true === ( $result['success'] ?? false ) ) {
			$response = YSRestResponder::success(
				(string) ( $result['code'] ?? 'saved_store_reauthorized' ),
				(string) ( $result['message'] ?? '' ),
				is_array( $result['data'] ?? null ) ? $result['data'] : []
			);
		} else {
			$response = YSRestResponder::error(
				(string) ( $result['code'] ?? 'saved_store_reauthorization_failed' ),
				(string) ( $result['message'] ?? '' ),
				(int) ( $result['status'] ?? 400 ),
				is_array( $result['data'] ?? null ) ? $result['data'] : []
			);
		}

		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * 電子地圖的付款方式守門
	 *
	 * 回 `null` 代表通過；回 response 代表拒絕。
	 *
	 * 三道：
	 *   1. 不得為空字串（空值不是「不代收」，是無法證明）。
	 *   2. 必須是**已註冊**的金流；認不出來的字串不得被靜默當成非代收。
	 *   3. 貨到付款 × 不支援代收的物流方式 → 直接拒絕，不要開一張以「不代收」
	 *      篩出來的地圖給顧客選。
	 */
	private function reject_invalid_payment_method( string $payment_method, string $shipping_id ): ?\WP_REST_Response {
		if ( '' === $payment_method ) {
			return YSRestResponder::error(
				'missing_payment_method',
				'送出的資料沒有付款方式，選店頁沒有開啟。請先選擇付款方式，再選擇門市。'
			);
		}

		// 核心不在（或版本太舊）時 fail-closed。守門靜默消失比擋錯一次糟得多。
		if ( ! class_exists( YSGatewayRegistry::class )
			|| ! method_exists( YSGatewayRegistry::class, 'get' ) ) {
			return YSRestResponder::error(
				'gateway_registry_unavailable',
				'這次沒有讀到付款方式，選店頁沒有開啟。請重新整理頁面後再選擇門市。'
			);
		}

		if ( null === YSGatewayRegistry::get( $payment_method ) ) {
			return YSRestResponder::error(
				'unknown_payment_method',
				'本站沒有這個付款方式，選店頁沒有開啟。請重新選擇付款方式，再選擇門市。'
			);
		}

		if ( EcpayStoreSelector::COD_GATEWAY_ID !== $payment_method ) {
			return null;
		}

		$descriptor = EcpayShippingCatalog::get( $shipping_id );
		if ( null === $descriptor || empty( $descriptor['cod_capable'] ) ) {
			return YSRestResponder::error(
				'cod_not_supported_by_method',
				'此物流方式不支援貨到付款，請更換付款方式或運送方式。'
			);
		}

		return null;
	}

	/**
	 * 購物車商品是否允許此物流方式
	 *
	 * 與核心結帳共用 `YSShippingRegistry::is_method_allowed_for_cart()` 這一份守門，
	 * 避免 provider 端自建平行邏輯而與核心漂移。
	 *
	 * 🔴 核心述詞不存在時一律拒絕。回 true 以「相容舊核心」等於整道守門在舊核心上
	 * 不存在——而發版順序（先發核心再發本外掛）是流程約定，不能取代 runtime gate：
	 * 任何降版、部分部署或安裝順序錯誤都會讓守門靜默消失。
	 *
	 * @param string $shipping_id 物流方式 ID
	 * @param string $cart_scope  已消毒的購物車 scope
	 */
	private function is_shipping_allowed_for_cart( string $shipping_id, string $cart_scope ): bool {
		if ( ! class_exists( YSShippingRegistry::class )
			|| ! method_exists( YSShippingRegistry::class, 'is_method_allowed_for_cart' ) ) {
			return false;
		}

		$items = self::read_cart_items( $cart_scope );
		if ( null === $items ) {
			// 讀不到購物車 ≠ 空購物車。核心把空車視為「不限物流」，若把讀取失敗
			// 一併轉成空陣列，失敗反而會簽發地圖表單。此處分流並 fail-closed。
			return false;
		}

		return YSShippingRegistry::is_method_allowed_for_cart( $shipping_id, $items );
	}

	/**
	 * Apply Core's existing product shipping restriction to the subscription line.
	 *
	 * @param array{product_id:int,variant_id:int} $item
	 */
	private function is_shipping_allowed_for_subscription( string $shipping_id, array $item ): bool {
		if ( ! class_exists( YSShippingRegistry::class )
			|| ! method_exists( YSShippingRegistry::class, 'is_method_allowed_for_cart' ) ) {
			return false;
		}

		return YSShippingRegistry::is_method_allowed_for_cart( $shipping_id, [ $item ] );
	}

	/**
	 * Ask Core for the same server-owned availability projection rendered by the
	 * subscription account GET endpoint. Missing capability or malformed output
	 * is not evidence of availability and therefore fails closed.
	 */
	private function is_shipping_available_for_subscription( ?object $subscription, string $shipping_id ): bool {
		if ( null === $subscription
			|| ! class_exists( YSSubscriptionFulfillmentOptionsService::class )
			|| ! method_exists( YSSubscriptionFulfillmentOptionsService::class, 'get_options' ) ) {
			return false;
		}

		try {
			$options = YSSubscriptionFulfillmentOptionsService::get_options( $subscription );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
		if ( true !== ( $options['success'] ?? false ) || ! is_array( $options['data']['methods'] ?? null ) ) {
			return false;
		}

		foreach ( $options['data']['methods'] as $method ) {
			if ( is_array( $method )
				&& $shipping_id === (string) ( $method['id'] ?? '' )
				&& 'ecpay' === (string) ( $method['provider'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 純讀取指定 scope 的購物車品項
	 *
	 * 以 `ys_ec_cart_key_scope` filter 綁定 scope，取核心的 error-aware
	 * `try_get_items_raw()`（單一 SELECT，不計算總額、不觸發 cart 事件、不寫入）。
	 * 訪客若尚無 session cookie 代表購物車必為空，直接短路以避免
	 * `get_or_create_session()` 的 `setcookie()` 副作用。
	 *
	 * 回傳陣列＝讀取成功（空陣列＝確定為空購物車）；回傳 null＝讀取失敗，呼叫端
	 * 必須 fail-closed。兩者不可混為一談：核心把空購物車視為「不限物流」。
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function read_cart_items( string $cart_scope ): ?array {
		$handler = '\\YangSheep\\Ecommerce\\Handlers\\YSCartHandler';

		// 必須有 error-aware 的 typed API。舊核心的 get_items_raw() 在 load_from_db()
		// 內就把「SQL 錯誤」「items 壞 JSON」「查無 row」全部抹平成 []，而空車在核心
		// 語意等於「無商品設限」——用它做守門，讀取失敗必然 fail-open。API 不存在即拒絕。
		if ( ! class_exists( $handler ) || ! method_exists( $handler, 'try_get_items_raw' ) ) {
			return null;
		}

		if ( ! is_user_logged_in() ) {
			// 只檢查**本 scope** 的 cookie。額外接受 default cookie 會讓非 default scope
			// 在該 scope 尚無購物車時仍進入讀取路徑，觸發 get_or_create_session() 產生
			// 新 session cookie（純讀請求不該有此副作用），且讀到的是另一個 scope 的車。
			$cookie = 'default' === $cart_scope ? 'ys_ec_session' : 'ys_ec_session_' . $cart_scope;

			// headless 前端在另一個 origin 時沒有我方 cookie，訪客身分來自
			// `X-YS-Guest-Token`（核心的購物車自 2.56.6 起也認它）。少了這一條，
			// header-only 的訪客會被當成空車，於是所有物流方式都「不受商品限制」。
			$has_guest_token = method_exists( $handler, 'guest_token_for_cart' )
				&& '' !== $handler::guest_token_for_cart();

			if ( empty( $_COOKIE[ $cookie ] ) && ! $has_guest_token ) {
				return [];
			}
		}

		$scoper = static function ( $current ) use ( $cart_scope ) {
			return 'default' === $current ? $cart_scope : $current;
		};
		add_filter( 'ys_ec_cart_key_scope', $scoper, 1 );
		try {
			$items = $handler::get_instance()->try_get_items_raw();
			return is_array( $items ) ? $items : null;
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			remove_filter( 'ys_ec_cart_key_scope', $scoper, 1 );
		}
	}

	public function register_shipping_requester( $requester, $method ) {
		if ( null !== $requester ) {
			return $requester;
		}

		if ( ! $this->has_enabled_shipping_methods() ) {
			return $requester;
		}

		if ( $method instanceof EcpayShipping && ShippingMethodOperability::is_operable( $method->get_id() ) ) {
			return new EcpayShippingRequester( $method );
		}

		return $requester;
	}

	public function register_carrier_adapter( $adapter, string $provider_key ) {
		if ( null !== $adapter ) {
			return $adapter;
		}

		// 已存物流單的貨態轉譯不受新結帳方式開關影響。
		if ( 'ecpay' === $provider_key ) {
			return new EcpayShippingAdapter();
		}

		return $adapter;
	}

	/**
	 * @param array<string,string> $labels
	 * @return array<string,string>
	 */
	public function register_shipping_provider_label( array $labels ): array {
		if ( ! $this->has_enabled_shipping_methods() ) {
			return $labels;
		}

		$labels['ecpay'] = 'ECPay';

		return $labels;
	}

	private function is_provider_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled( 'ys_ecpay', self::manifest() );
		}

		return Settings::enabled();
	}

	/**
	 * 現在是不是 YS CART 後台「金流設置」那一頁；看頁面與按儲存是同一個網址。
	 *
	 * 只看網址不夠：網站開了 ALTERNATE_WP_CRON 時，WordPress 在打開那一頁的同一個請求裡、wp_loaded 當中跑排程（續扣也是），
	 * 而且沒登入也會跑。所以要等 wp_loaded 過了才算。不能等到 admin_init：YS CART 畫後台選單時就會先登記付款方式。
	 */
	public static function is_payment_setup_screen(): bool {
		return function_exists( 'is_admin' ) && is_admin()
			&& 'admin.php' === ( $GLOBALS['pagenow'] ?? '' )
			&& 'ys-ec-payment-setup' === ( $_GET['page'] ?? '' )
			&& did_action( 'wp_loaded' ) && ! doing_action( 'wp_loaded' );
	}

	private function is_payment_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_capability_enabled( 'ys_ecpay', 'payment', self::manifest() );
		}

		return $this->is_provider_enabled();
	}

	public function register_payment_reconcilers( $registry ): void {
		// 對帳器只看憑證，不看方式開關——方式全關之後，舊單仍要能由核心的收尾排程向綠界查單對帳。
		if ( ! Settings::has_payment_credentials()
			|| ! is_object( $registry )
			|| ! method_exists( $registry, 'register' )
			|| ! interface_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface' ) ) {
			return;
		}

		$registry->register( new EcpgPaymentReconciler() );
		$registry->register( new EcpayPaymentReconciler() );
	}

	private function has_enabled_shipping_methods(): bool {
		return ShippingMethodOperability::has_operable_method();
	}

	private function is_method_enabled( string $domain, string $method_id ): bool {
		if ( 'shipping' === $domain ) {
			return ShippingMethodOperability::is_operable( $method_id );
		}

		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( $domain, $method_id, self::manifest() );
		}

		if ( 'payment' === $domain ) {
			// method_id → alias 同樣由型錄導出（舊核心沒有 lifecycle state 時的路徑）。
			$legacy_map = EcpayPaymentCatalog::id_to_alias();
			return isset( $legacy_map[ $method_id ] ) && Settings::gateway_enabled( $legacy_map[ $method_id ] );
		}

		return false;
	}
}
