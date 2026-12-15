<?php
declare(strict_types=1);

/**
 * 後台替訂單重選門市：開地圖 → 綠界回呼 → 核心認領，帶與不帶訂單編號兩種都跑。
 *
 * 四種訂單：一般單（還沒有物流單）、只改門市（待付款，不建物流單）、重建時新單建立失敗後再選一次、重建途中。
 * 前三種帶或不帶都要能改門市；重建途中一定要有訂單編號，沒有就不收，而且憑證不能被用掉。
 *
 * 真的：本外掛的 EcpayStoreSelector（開地圖、回呼、憑證）、Plugin::claim_store_selection()、CoreShippingContract；
 * 核心的 YSOrdersAdminController::verify_admin_store_selection()、YSShippingHandler、YSShippingDispatchAuthority、
 * YSShippingAbandonment、YSShippingAdminStoreContext。
 * 有限替身：資料庫（核心 shipping-rebuild-runtime）、憑證設定、維護鎖、WordPress 函式、建單的供應商。不連線、不開資料庫。
 *
 * Run: YS_CORE_SOURCE_ROOT=<核心 3.0.5> php tests/regression/v101_admin_store_claim_matrix_behavior.php
 */
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static function logistics_credentials_for_method( string $method ): array {
			return [ 'merchant_id' => '2000132', 'hash_key' => '1234567890123456', 'hash_iv' => '6543210987654321', 'test_mode' => true ];
		}
		public static function logistics_endpoint( string $path = '', string $method = '' ): string { return 'https://fixture.invalid' . $path; }
		public static function shipping_method_option( string $method, string $suffix, $default = '' ) { return $default; }
		public static function get( string $key, $default = '' ) { return $default; }
	}
	final class ShippingMethodOperability {
		public static function is_operable( string $method ): bool { return 'ys_ec_ecpay_ship_unimart_c2c' === $method; }
		public static function has_operable_method(): bool { return true; }
		public static function has_operable_store_method( string $subtype = '' ): bool { return true; }
		public static function store_channel( string $subtype ): string { return ''; }
	}
	final class ProviderMaintenanceLock {
		public static function reader_lease(): object { return (object) [ 'token' => 'fixture' ]; }
		public static function reader_fence( string $token ): bool { return 'fixture' === $token; }
	}
}

namespace {
	$core = getenv( 'YS_CORE_SOURCE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php' ) ) {
		fwrite( STDERR, "HARNESS YS_CORE_SOURCE_ROOT must name a Core 3.0.5 source tree\n" );
		exit( 2 );
	}
	require_once $core . '/tests/regression/fixtures/shipping-rebuild-runtime.php';
	foreach ( [ 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ] as $name => $value ) {
		defined( $name ) || define( $name, $value );
	}
	$addon = dirname( __DIR__, 2 );
	spl_autoload_register( static function ( string $class ) use ( $addon ): void {
		$prefix = 'YangSheep\\YSCartEcpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $addon . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );

	/** 回呼頁要開始輸出時丟出來：到這一刻憑證已經存好。 */
	final class V101CallbackDone extends RuntimeException {}

	$GLOBALS['v101_transients'] = [];
	$GLOBALS['v101_deletes']    = 0;
	if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id(): int { return 7; } }
	if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in(): bool { return true; } }
	if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( string $cap ): bool { return 'manage_options' === $cap; } }
	if ( ! function_exists( 'wp_generate_password' ) ) {
		function wp_generate_password( int $n = 12, bool $special = true, bool $extra = false ): string {
			static $counter = 0;
			return substr( hash( 'sha256', 'v101-' . ++$counter ), 0, $n );
		}
	}
	if ( ! function_exists( 'set_transient' ) ) { function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { $GLOBALS['v101_transients'][ $key ] = $value; return true; } }
	if ( ! function_exists( 'get_transient' ) ) { function get_transient( string $key ): mixed { return $GLOBALS['v101_transients'][ $key ] ?? false; } }
	if ( ! function_exists( 'delete_transient' ) ) {
		function delete_transient( string $key ): bool {
			if ( ! array_key_exists( $key, $GLOBALS['v101_transients'] ) ) {
				return false;
			}
			unset( $GLOBALS['v101_transients'][ $key ] );
			++$GLOBALS['v101_deletes'];
			return true;
		}
	}
	if ( ! function_exists( 'absint' ) ) { function absint( mixed $value ): int { return abs( (int) $value ); } }
	if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( string $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); } }
	if ( ! function_exists( 'wp_is_mobile' ) ) { function wp_is_mobile(): bool { return false; } }
	if ( ! function_exists( 'rest_url' ) ) { function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . $path; } }
	if ( ! function_exists( 'home_url' ) ) { function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; } }
	if ( ! function_exists( 'admin_url' ) ) { function admin_url( string $path = '' ): string { return 'https://fixture.invalid/wp-admin/' . $path; } }
	if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( string $url ): string { return $url; } }
	if ( ! function_exists( 'wp_validate_redirect' ) ) { function wp_validate_redirect( string $url, string $default = '' ): string { return $url; } }
	if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); } }
	if ( ! function_exists( 'wp_unslash' ) ) { function wp_unslash( mixed $value ): mixed { return $value; } }
	if ( ! function_exists( 'add_query_arg' ) ) { function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); } }
	if ( ! function_exists( 'wp_next_scheduled' ) ) { function wp_next_scheduled( string $hook, array $args = [] ): int { return 1; } }
	if ( ! function_exists( 'wp_die' ) ) { function wp_die( mixed $message = '', mixed $title = '', mixed $args = [] ): never { throw new RuntimeException( 'wp_die: ' . $message ); } }
	if ( ! function_exists( 'status_header' ) ) { function status_header( int $code ): void { throw new V101CallbackDone(); } }
	if ( ! class_exists( 'WP_REST_Request', false ) ) {
		class WP_REST_Request {
			public function __construct( private array $params = [] ) {}
			public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
			public function get_params(): array { return $this->params; }
			public function get_json_params(): array { return $this->params; }
			public function get_body_params(): array { return $this->params; }
		}
	}
	if ( ! class_exists( 'WP_REST_Response', false ) ) {
		class WP_REST_Response {
			public function __construct( private mixed $data = null, private int $status = 200 ) {}
			public function get_data(): mixed { return $this->data; }
			public function get_status(): int { return $this->status; }
		}
	}
	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Shipping/YSShippingInterface.php', 'Utils/YSUtf8.php', 'Services/Shipping/YSFulfillmentSnapshotService.php',
		'Services/Shipping/YSShippingAdminStoreContext.php', 'Services/Shipping/YSOrderDestinationRevision.php',
		'Services/Shipping/YSOrderDestination.php', 'Services/Shipping/YSOrderFulfillmentSnapshotCodec.php',
		'Api/Admin/YSAdminResponse.php', 'Api/Admin/YSOrdersAdminController.php' ] as $relative ) {
		require_once $core . '/src/' . $relative;
	}

	use YangSheep\Ecommerce\Api\Admin\YSOrdersAdminController as Controller;
	use YangSheep\Ecommerce\Handlers\YSShippingHandler as Handler;
	use YangSheep\Ecommerce\Models\YSOrder as Order;
	use YangSheep\Ecommerce\Services\Shipping\YSFulfillmentSnapshotService as Snapshot;
	use YangSheep\Ecommerce\Services\Shipping\YSOrderDestinationRevision as Revision;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingAbandonment as Local;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
	use YangSheep\YSCartEcpay\Plugin;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingUnimartC2C as Method;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayStoreSelector as Selector;

	if ( ! Local::provider_supported( 'ecpay' ) ) {
		echo "FEATURE_ABSENT this add-on does not declare the local-abandonment contract\n";
		exit( 2 );
	}

	const V101_METHOD = 'ys_ec_ecpay_ship_unimart_c2c';
	$passed = 0;
	$failed = 0;
	$check  = static function ( string $label, bool $ok, mixed $detail = null ) use ( &$passed, &$failed ): void {
		$ok ? ++$passed : ++$failed;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || null === $detail ? '' : ' ' . json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	/** 一張有快照的超商單；還沒有任何物流單。 */
	$seed = static function ( string $status = 'processing' ): FakeRequester {
		$GLOBALS['v101_transients'] = [];
		$GLOBALS['v101_deletes']    = 0;
		$requester = v30502_rebuild_reset( new Method() );
		$row = &$GLOBALS['wpdb']->rows['wp_ys_ec_orders'][0];
		$row['status']            = $status;
		$row['shipping_provider'] = 'ecpay';
		$row['shipping_name']     = $row['billing_name'];
		$row['shipping_phone']    = $row['billing_phone'];
		$row['cvs_store_name']    = '原門市';
		$row['cvs_store_addr']    = '原門市地址';
		$value = Snapshot::normalize( [
			'contract_version' => 1, 'provider_id' => 'ecpay', 'method_id' => V101_METHOD,
			'destination' => [ 'type' => 'cvs', 'recipient_name' => $row['shipping_name'], 'recipient_phone' => $row['shipping_phone'], 'country' => 'TW',
				'store_id' => $row['cvs_store_id'], 'store_name' => $row['cvs_store_name'], 'store_address' => $row['cvs_store_addr'] ],
			'service' => [ 'shipping_type' => 'cvs', 'temperature_class' => 'room', 'payment_method_id' => 'ys_ec_cod', 'collection_mode' => 'collect' ],
			'parcel' => [ 'weight_kg' => null, 'weight_source' => 'not_required' ],
			'items' => [ [ 'line_key' => 'line-1', 'product_id' => 288, 'variant_id' => 327, 'quantity' => 1, 'unit_weight_kg' => null, 'total_weight_kg' => null ] ],
		] );
		if ( null === $value ) {
			fwrite( STDERR, "HARNESS canonical snapshot fixture rejected\n" );
			exit( 2 );
		}
		$row['fulfillment_snapshot'] = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
		$GLOBALS['wpdb']->sync_model_source();
		Order::forget( 42 );
		$GLOBALS['ys_filter_overrides']['ys_ec_claim_store_selection'] = static fn( $error, $data, $shipping, $payment, $order ): mixed
			=> Plugin::instance()->claim_store_selection( $error, $data, $shipping, $payment, $order );
		return $requester;
	};

	/** 目前可以放掉的舊物流單（核心重建時要核對的那一組）。 */
	$current = static function (): ?array {
		$scope = Local::capture_scope( $GLOBALS['wpdb'] );
		return null === $scope ? null : Local::expected_for_order( $GLOBALS['wpdb'], $scope, 42 );
	};

	/** 開地圖並收綠界的選店回呼，回選店憑證。$order_id 為 0 就是核心按鈕沒有帶訂單編號。 */
	$select_store = static function ( int $order_id, string $context = 'admin' ): string {
		$form = Selector::build_map_form_data( V101_METHOD, $context, $order_id, 'default', '', 'ys_ec_cod' );
		if ( ! is_array( $form ) ) {
			fwrite( STDERR, "HARNESS the map form was refused\n" );
			exit( 2 );
		}
		$level = ob_get_level();
		ob_start();
		try {
			Selector::handle_store_callback( new WP_REST_Request( [
				'MerchantID' => $form['fields']['MerchantID'], 'MerchantTradeNo' => $form['fields']['MerchantTradeNo'],
				'LogisticsSubType' => $form['fields']['LogisticsSubType'], 'ExtraData' => $form['temp_id'],
				'CVSStoreID' => '991122', 'CVSStoreName' => '新門市', 'CVSAddress' => '新門市地址', 'CVSTelephone' => '',
				'CVSOutSide' => '0',
			] ) );
		} catch ( V101CallbackDone $done ) {
			unset( $done );
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		foreach ( array_keys( $GLOBALS['v101_transients'] ) as $key ) {
			if ( str_starts_with( $key, 'ys_ec_ecpay_sel_' ) ) {
				$GLOBALS['v101_deletes'] = 0;
				return substr( $key, strlen( 'ys_ec_ecpay_sel_' ) );
			}
		}
		fwrite( STDERR, "HARNESS the store callback issued no selection\n" );
		exit( 2 );
	};

	/** 核心認領憑證的那一步（兩種流程共用同一支）。 */
	$verify = static fn( object $row, string $token ): mixed => ( new ReflectionMethod( Controller::class, 'verify_admin_store_selection' ) )->invoke(
		null,
		$row,
		$token,
		[ 'cvs_store_id' => '991122', 'cvs_store_name' => '新門市', 'cvs_store_addr' => '新門市地址' ]
	);

	/** 一般「重選超商」：核心先確認沒有有效的物流單，再在訂單鎖裡認領憑證。 */
	$change_store = static function ( string $token ) use ( $verify ): array {
		$allowed = Handler::assert_can_replace_label( 42, V101_METHOD );
		$guarded = Authority::with_order_guard( 42, static fn(): mixed => $verify( (object) $GLOBALS['wpdb']->rows['wp_ys_ec_orders'][0], $token ) );
		return [ 'allowed' => $allowed['allowed'] ?? null, 'guard' => $guarded['guard'] ?? null, 'claim' => $guarded['result'] ?? null ];
	};

	/** 放掉舊單重建：憑證在放掉舊單的同一筆交易裡認領，再把新門市寫進訂單。 */
	$rebuild = static function ( array $expected, string $token ) use ( $verify ): array {
		$claim  = null;
		$result = Handler::rebuild_shipping_label( 42, $expected, static function ( object $row ) use ( $verify, $token, &$claim ): array {
			$claim = $verify( $row, $token );
			if ( ! is_array( $claim ) ) {
				return [ 'ok' => false ];
			}
			$plan = Revision::plan( $row, [ 'store_id' => $claim['cvs_store_id'], 'store_name' => $claim['cvs_store_name'], 'store_address' => $claim['cvs_store_addr'] ] );
			if ( true !== ( $plan['ok'] ?? false ) ) {
				return [ 'ok' => false ];
			}
			$fields = $plan['row_fields'];
			$fields['fulfillment_snapshot'] = json_encode( $plan['snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
			return 1 === $GLOBALS['wpdb']->update( 'wp_ys_ec_orders', $fields, [ 'id' => (int) $row->id, 'fulfillment_snapshot' => $plan['stored'] ] )
				? [ 'ok' => true, 'store' => $claim ] : [ 'ok' => false ];
		} );
		return [ 'result' => $result, 'claim' => $claim ];
	};
	$create_first_label = static function () use ( $current ): array {
		$first = Handler::create_shipping_label( 42 );
		$tuple = $current();
		if ( true !== ( $first['success'] ?? false ) || ! is_array( $tuple ) ) {
			fwrite( STDERR, 'HARNESS could not create the first label: ' . json_encode( $first ) . "\n" );
			exit( 2 );
		}
		return $tuple;
	};
	$new_store = [ 'cvs_store_id' => '991122', 'cvs_store_name' => '新門市', 'cvs_store_addr' => '新門市地址' ];

	foreach ( [ 'with order_id' => 42, 'without order_id' => 0 ] as $leg => $order_id ) {
		// 一般單：還沒有物流單。
		$seed();
		$token  = $select_store( $order_id );
		$record = $GLOBALS['v101_transients'][ 'ys_ec_ecpay_sel_' . $token ];
		$check( "{$leg}: the stored selection keeps exactly the order the map was opened for",
			$order_id > 0 ? 42 === ( $record['order_id'] ?? null ) : ! array_key_exists( 'order_id', $record ), $record );
		$claimed = $change_store( $token );
		$check( "{$leg}: an order without any label takes the new store and uses the selection once",
			true === $claimed['allowed'] && true === $claimed['guard'] && $new_store === $claimed['claim'] && 1 === $GLOBALS['v101_deletes'], $claimed );
		$again = $change_store( $token );
		$check( "{$leg}: the same selection cannot be used a second time", is_string( $again['claim'] ) && '' !== $again['claim'], $again );

		// 只改門市：待付款，不建物流單。
		$requester = $seed( 'pending' );
		$claimed   = $change_store( $select_store( $order_id ) );
		$check( "{$leg}: an unpaid order can change the store only, without creating a label",
			true === $claimed['allowed'] && $new_store === $claimed['claim'] && 1 === $GLOBALS['v101_deletes'] && 0 === $requester->calls, $claimed );

		// 重建時舊單已放掉、新單建立失敗，再回頭選一次門市。
		$requester = $seed();
		$expected  = $create_first_label();
		$requester->result = [ 'success' => false, 'outcome' => 'provider_failed', 'message' => '收件人姓名太長' ];
		$failed_rebuild = Handler::rebuild_shipping_label( 42, $expected );
		$states = array_column( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_label_attempts'], 'state' );
		$claimed = $change_store( $select_store( $order_id ) );
		$check( "{$leg}: after the rebuilt label failed, choosing a store again still works",
			false === ( $failed_rebuild['success'] ?? true ) && 2 === count( $states ) && 'abandoned' === $states[0]
			&& null === $current() && true === $claimed['allowed'] && $new_store === $claimed['claim'] && 1 === $GLOBALS['v101_deletes'],
			[ $states, $claimed ] );

		// 重建途中：舊單在放掉的那筆交易裡。
		$requester = $seed();
		$expected  = $create_first_label();
		$requester->result['provider_trade_no'] = '900000002';
		$token  = $select_store( $order_id );
		$before = $GLOBALS['wpdb']->rows;
		$run    = $rebuild( $expected, $token );
		if ( $order_id > 0 ) {
			$check( "{$leg}: rebuilding takes the store chosen for this order and sends it to the new label",
				true === ( $run['result']['success'] ?? false ) && $new_store === $run['claim'] && 1 === $GLOBALS['v101_deletes']
				&& 2 === $requester->calls && '991122' === ( $requester->seen_order_data['receiver_store_id'] ?? null ), $run );
			continue;
		}
		$check( "{$leg}: rebuilding refuses the selection, keeps the old label and leaves the selection unused",
			false === ( $run['result']['success'] ?? true ) && is_string( $run['claim'] ) && $before === $GLOBALS['wpdb']->rows
			&& isset( $GLOBALS['v101_transients'][ 'ys_ec_ecpay_sel_' . $token ] ) && 0 === $GLOBALS['v101_deletes'] && 1 === $requester->calls, $run );
		$check( "{$leg}: the refusal says what is wrong and what to press next",
			'這次選的門市不是替這張訂單選的。請回這張訂單的後台頁，重新按「重選超商」選門市。' === $run['claim'], $run['claim'] );
	}

	// 替別張訂單選的門市不能寫進這張；沒有物流單時也一樣。
	$seed();
	$token   = $select_store( 99 );
	$claimed = $change_store( $token );
	$check( 'a store chosen for another order is refused and stays unused',
		is_string( $claimed['claim'] ) && isset( $GLOBALS['v101_transients'][ 'ys_ec_ecpay_sel_' . $token ] ) && 0 === $GLOBALS['v101_deletes'], $claimed );

	// 顧客在結帳頁選的門市不能拿來改後台訂單。
	$seed();
	$token   = $select_store( 0, 'checkout' );
	$claimed = $change_store( $token );
	$check( 'a checkout selection cannot change an order from the admin page',
		is_string( $claimed['claim'] ) && isset( $GLOBALS['v101_transients'][ 'ys_ec_ecpay_sel_' . $token ] ) && 0 === $GLOBALS['v101_deletes'], $claimed );

	echo "RESULT {$passed} PASS / {$failed} FAIL\n";
	exit( $failed > 0 || ! empty( $GLOBALS['v30502_harness'] ) ? 1 : 0 );
}
