<?php
/**
 * v072 — 核心入站權限類別不存在時，綠界回呼路由一律 fail closed（503）（0.5.14，B-0050）
 *
 * 站內付 2.0 的六條路在 H-4 已改成核心 `YSInboundPermission` 不存在就回 WP_Error（v071 E3）。
 * 本檔對著 production 程式碼驗另外三處同樣的權限入口：
 *
 *   P. EcpayPaymentController：notify／payment-info／return 三條路的權限檢查。
 *   L. EcpayLogisticsController：logistics-notify 的權限檢查。
 *   S. Plugin：store-callback 的權限檢查。
 *
 * 前半段在**沒有**核心權限類別的程序裡跑：每一處都必須回 WP_Error 且 HTTP 503，不得回 true 放行。
 * 後半段再宣告核心權限類別的替身，確認同一批入口照舊交給核心判斷（守門不是一律拒絕）。
 * 期望值全部手寫。
 *
 * Run: php tests/regression/v072_inbound_permission_fail_closed.php
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	function __( $text, $domain = '' ) { return $text; }

	final class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}

	final class WP_REST_Request {
		public function __construct( private array $params = [] ) {}
		public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
		public function get_params(): array { return $this->params; }
	}

	$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	require_once $root . '/src/Support/InboundVerification.php';
	require_once $root . '/src/Shipping/Ecpay/EcpayStoreSelector.php';
	require_once $root . '/src/Api/EcpayPaymentController.php';
	require_once $root . '/src/Api/EcpayLogisticsController.php';
	require_once $root . '/src/Plugin.php';

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "  PASS  {$label}\n"; return; }
		++$fail; echo "  FAIL  {$label}" . ( null === $detail ? '' : ' -- ' . json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	$refused_503 = static function ( mixed $result ): bool {
		return $result instanceof WP_Error
			&& str_starts_with( $result->get_error_code(), 'ys_ecpay_' )
			&& '' !== $result->get_error_message()
			&& is_array( $result->get_error_data() )
			&& 503 === ( $result->get_error_data()['status'] ?? null );
	};
	$entries = [
		'P1 EcpayPaymentController::notify_permission'       => [ \YangSheep\YSCartEcpay\Api\EcpayPaymentController::class, 'notify_permission', 'ecpay_notify' ],
		'P2 EcpayPaymentController::payment_info_permission' => [ \YangSheep\YSCartEcpay\Api\EcpayPaymentController::class, 'payment_info_permission', 'ecpay_payment_info' ],
		'P3 EcpayPaymentController::return_permission'       => [ \YangSheep\YSCartEcpay\Api\EcpayPaymentController::class, 'return_permission', 'ecpay_return' ],
		'L1 EcpayLogisticsController::notify_permission'     => [ \YangSheep\YSCartEcpay\Api\EcpayLogisticsController::class, 'notify_permission', 'ecpay_logistics_notify' ],
		'S1 Plugin::store_callback_permission'               => [ \YangSheep\YSCartEcpay\Plugin::class, 'store_callback_permission', 'ecpay_store_callback' ],
	];

	echo "## v072 inbound permission fail closed (B-0050)\n";

	$assert( ! class_exists( 'YangSheep\\Ecommerce\\Security\\YSInboundPermission', false ), 'precondition: the core inbound permission class is absent in this process' );
	foreach ( $entries as $label => [ $class, $method ] ) {
		$result = $class::$method( new WP_REST_Request() );
		$assert( $refused_503( $result ), $label . ' without the core permission class → WP_Error 503, never true', $result );
	}
}

namespace YangSheep\Ecommerce\Security {
	if ( ! class_exists( YSInboundPermission::class, false ) ) {
		/** 核心權限類別的替身（3.0.2 以後的形狀，有失驗 helper）：記下收到哪個 context，證明入口有交給核心判斷。 */
		final class YSInboundPermission {
			public static array $built = [];
			public static function build( string $context, array $opts ): callable {
				self::$built[] = [ $context, $opts['rate_limit_mode'] ?? null ];
				return static fn ( \WP_REST_Request $request ): bool => true;
			}
			public static function check_failed_verification( string $context, array $rate ): ?\WP_Error {
				unset( $context, $rate );
				return null;
			}
		}
	}
}

namespace {
	foreach ( $entries as $label => [ $class, $method, $context ] ) {
		\YangSheep\Ecommerce\Security\YSInboundPermission::$built = [];
		$result = $class::$method( new WP_REST_Request() );
		$built  = \YangSheep\Ecommerce\Security\YSInboundPermission::$built;
		$assert( true === $result && [ [ $context, 'failed_verification_only' ] ] === $built, $label . ' with the core permission class → delegates to the core decision for ' . $context . ' (failed-verification-only counting)', [ $result, $built ] );
	}

	echo "\nv072: {$pass} PASS / {$fail} FAIL\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
