<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;

/**
 * 付款後自動取號（核心 exact 出貨契約）專用的原站設定讀取
 *
 * 核心的 post-commit worker 把原站 A 的連線（$db）與 fence 交給物流 requester。這個類別只經那條連線讀
 * A 的 YS CART 設定表與 WordPress options 表，而且每一句都帶 fence 述詞（CONNECTION_ID、DATABASE、
 * owner nonce 與資料同句比對），讀完立刻再證明一次連線身分；不碰 YSEcommerce 的設定快取、
 * 不呼叫 WordPress 濾鏡、不看這個請求當下的站台。
 *
 * 讀取規則逐條對照一般路徑，結果必須相同（v069 逐情境對拍）：
 *   - 憑證與環境：{@see Settings::logistics_credentials_for_method()}；
 *   - 物流方式生命週期：{@see ShippingMethodOperability} 的 lifecycle_allows()；
 *   - 回呼網址：rest_url() 的站台部分（home 選項＋網址結構）。
 * 差別只有兩點：
 *   1. 讀不到（SQL 錯誤、連線證明失敗、拓撲不符）一律回 null，呼叫端以「未送出、可重試」中止，不退回預設值；
 *   2. 不寫任何東西：一般路徑讀 provider 啟用狀態時會順手搬遷舊鍵，這裡不搬，但判定照搬遷後的結果。
 */
final class ExactSettingsReader {
	/** 與 ShippingMethodOperability 的 provider id 相同。 */
	private const PROVIDER_ID = 'ys_ecpay';

	private const CORE_LIFECYCLE_CLASS = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';

	/** 核心 exact fence 的 consumer_tables 角色與順序（同核心統一金 exact_consumer_tables()）。 */
	private const CONSUMER_ROLES = [
		'settings', 'customers', 'member_tiers', 'member_tier_logs', 'referrals',
		'email_templates', 'email_logs', 'invoices', 'options',
	];

	/** 與 YSProviderLifecycleState::truthy() 相同的真值。 */
	private const TRUTHY = [ '1', 'yes', 'true', 'on' ];

	private object $db;

	/** @var array<string,mixed> */
	private array $fence;

	private string $settings_table;

	private string $options_table;

	/** @var array<string,array{existed:bool,value:?string}> 同一次派送內讀過的設定列（一致的快照）。 */
	private array $settings_rows = [];

	/** @param array<string,mixed> $fence */
	private function __construct( object $db, array $fence, string $settings_table, string $options_table ) {
		$this->db             = $db;
		$this->fence          = $fence;
		$this->settings_table = $settings_table;
		$this->options_table  = $options_table;
	}

	/**
	 * 驗證 fence 拓撲後建立讀取器。
	 *
	 * 必須是續約保管 context、表名前綴與 $db 一致、九個 consumer 表名逐一等於「前綴＋角色」
	 * （options 是 WordPress 的 `{前綴}options`）。任何一項不符回 null：呼叫端不送出。
	 *
	 * @param array<string,mixed> $fence
	 */
	public static function for_dispatch( object $db, array $fence ): ?self {
		if ( ! class_exists( YSCheckoutTransactionFence::class ) ) {
			return null;
		}

		$prefix = $fence['table_prefix'] ?? null;
		$tables = $fence['consumer_tables'] ?? null;
		$ys     = defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? (string) YS_ECOMMERCE_TABLE_PREFIX : 'ys_ec_';
		// 與核心統一金 exact_consumer_tables() 相同，直接比字面值（不依賴核心是否有這個常數）。
		if ( 'renewal' !== ( $fence['owner_context'] ?? null )
			|| null === YSCheckoutTransactionFence::values( $fence )
			|| ! is_string( $prefix ) || '' === $prefix || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $prefix )
			|| ! property_exists( $db, 'prefix' ) || $db->prefix !== $prefix
			|| ! is_array( $tables ) || array_keys( $tables ) !== self::CONSUMER_ROLES ) {
			return null;
		}

		$root = $prefix . $ys;
		foreach ( self::CONSUMER_ROLES as $role ) {
			$expected = 'options' === $role ? $prefix . 'options' : $root . $role;
			if ( ( $tables[ $role ] ?? null ) !== $expected
				|| 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', (string) $tables[ $role ] ) ) {
				return null;
			}
		}

		return new self( $db, $fence, (string) $tables['settings'], (string) $tables['options'] );
	}

	/** 原站連線仍是這個請求的連線、身分相符，而且閒置（autocommit、沒有進行中的交易）。 */
	public function custody_idle(): bool {
		return YSCheckoutTransactionFence::idle_session_matches( $this->db, $this->fence, true );
	}

	/** 原站連線仍是這個請求的連線、身分相符（不要求閒置；每次讀取之後用）。 */
	public function custody_intact(): bool {
		return YSCheckoutTransactionFence::session_matches( $this->db, $this->fence, true );
	}

	public function db(): object {
		return $this->db;
	}

	/** @return array<string,mixed> */
	public function fence(): array {
		return $this->fence;
	}

	public function options_table(): string {
		return $this->options_table;
	}

	/** fence 凍結的站台營業時間（Y-m-d H:i:s）；格式不對回 null。 */
	public function effect_time(): ?string {
		return YSCheckoutTransactionFence::effect_time( $this->fence );
	}

	/**
	 * 讀原站設定表一列。
	 *
	 * @return array{existed:bool,value:?string}|null null＝讀不到；value 為 null＝該列存在但值是 NULL。
	 */
	public function setting_row( string $key ): ?array {
		if ( array_key_exists( $key, $this->settings_rows ) ) {
			return $this->settings_rows[ $key ];
		}
		$row = $this->read_row( $this->settings_table, 'setting_key', 'setting_value', $key );
		if ( null !== $row ) {
			$this->settings_rows[ $key ] = $row;
		}

		return $row;
	}

	/**
	 * 與 Settings::get()（核心 get_setting()）同義：沒有該列或值為 NULL 時回預設值。
	 *
	 * @return string|null null＝讀不到
	 */
	public function setting( string $key, string $default ): ?string {
		$row = $this->setting_row( $key );
		if ( null === $row ) {
			return null;
		}

		return $row['existed'] && null !== $row['value'] ? $row['value'] : $default;
	}

	/**
	 * 讀原站 options 表一列（不快取：維護鎖要看當下的值）。
	 *
	 * @return array{existed:bool,value:?string}|null
	 */
	public function option_row( string $name ): ?array {
		return $this->read_row( $this->options_table, 'option_name', 'option_value', $name );
	}

	/**
	 * 與 ShippingMethodOperability 的 lifecycle_allows() 同義。
	 *
	 * @return bool|null null＝讀不到
	 */
	public function shipping_method_lifecycle_allows( string $method_id ): ?bool {
		$api = self::core_lifecycle_api();
		if ( null !== $api ) {
			if ( ! $api ) {
				return false;
			}
			$manifest = Plugin::manifest();
			$state    = $this->lifecycle_state( $manifest );
			if ( null === $state ) {
				return null;
			}
			if ( ! $state['enabled'] ) {
				return false;
			}

			return $this->method_enabled_by_lifecycle( $method_id, $manifest, $state['migrating'] );
		}

		$alias = EcpayShippingCatalog::id_to_alias()[ $method_id ] ?? '';

		return '' === $alias ? false : $this->shipping_enabled_by_alias( $alias );
	}

	/**
	 * 與 Settings::logistics_credentials_for_method() 同義（只回簽章用的四個欄位）。
	 *
	 * @return array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string}|null null＝讀不到
	 */
	public function logistics_credentials_for_method( string $method_id ): ?array {
		$descriptor = EcpayShippingCatalog::get( trim( $method_id ) );
		if ( null === $descriptor ) {
			return self::empty_credentials();
		}

		return $this->logistics_credentials_for_channel( (string) ( $descriptor['channel'] ?? '' ) );
	}

	/**
	 * 回呼網址：與 rest_url( $route ) 的站台部分同義，只用原站 options 表的 home 與 permalink_structure。
	 *
	 * 不套 WordPress 濾鏡（rest_url、home_url、option_home），也不看這個請求是不是 https；
	 * 網址結構規則照 get_rest_url()：沒有固定網址結構用 `index.php?rest_route=`，
	 * 結構以 index.php 開頭用 `/index.php/wp-json`，其餘用 `/wp-json`。
	 *
	 * @return string|null null＝讀不到，或 home 不是可用的 http(s) 網址
	 */
	public function rest_url( string $route ): ?string {
		$home      = $this->option_row( 'home' );
		$structure = $this->option_row( 'permalink_structure' );
		if ( null === $home || null === $structure || ! $home['existed'] || ! is_string( $home['value'] ) ) {
			return null;
		}

		$parts = parse_url( trim( $home['value'] ) );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
			|| ! is_string( $parts['host'] ?? null ) || '' === $parts['host']
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$base = strtolower( (string) $parts['scheme'] ) . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port <= 0 || $port > 65535 ) {
				return null;
			}
			$base .= ':' . $port;
		}
		$base .= isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';

		$path       = '/' . ltrim( $route, '/' );
		$permalinks = $structure['existed'] && is_string( $structure['value'] ) ? $structure['value'] : '';
		if ( '' === $permalinks ) {
			return $base . '/index.php?rest_route=' . $path;
		}
		if ( 1 === preg_match( '#^/*index\.php#', $permalinks ) ) {
			return $base . '/index.php/wp-json' . $path;
		}

		return $base . '/wp-json' . $path;
	}

	/**
	 * 與 Settings::logistics_endpoint()（依憑證的 test_mode 選端點）同義。
	 *
	 * @param array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} $credentials
	 */
	public static function logistics_endpoint( string $path, array $credentials ): string {
		$base = $credentials['test_mode']
			? 'https://logistics-stage.ecpay.com.tw'
			: 'https://logistics.ecpay.com.tw';

		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}

	/** @param array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} $credentials */
	public static function credentials_complete( array $credentials ): bool {
		return '' !== $credentials['merchant_id'] && '' !== $credentials['hash_key'] && '' !== $credentials['hash_iv'];
	}

	// ── 讀取 ────────────────────────────────────────────────────────────

	/** @return array{existed:bool,value:?string}|null */
	private function read_row( string $table, string $key_column, string $value_column, string $key ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,191}$/D', $key ) ) {
			return null;
		}

		try {
			$this->db->last_error = '';
			$row = YSCheckoutTransactionFence::read_one( $this->db, $table, [ $key_column => $key ], $this->fence );
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}
		if ( false === $row || '' !== (string) ( $this->db->last_error ?? '' ) || ! $this->custody_intact() ) {
			return null;
		}
		if ( null === $row ) {
			return [ 'existed' => false, 'value' => null ];
		}
		if ( ! is_object( $row ) || ! is_string( $row->{$key_column} ?? null ) || ! hash_equals( $key, $row->{$key_column} )
			|| ! property_exists( $row, $value_column ) ) {
			return null;
		}

		$value = $row->{$value_column};
		if ( null === $value ) {
			return [ 'existed' => true, 'value' => null ];
		}

		return is_scalar( $value ) ? [ 'existed' => true, 'value' => (string) $value ] : null;
	}

	// ── 生命週期（對照 YSProviderLifecycleState，只讀不搬遷） ────────────

	/**
	 * @return bool|null True when complete, false when present but incomplete,
	 *                   null only when the lifecycle class is absent.
	 */
	private static function core_lifecycle_api(): ?bool {
		$class = self::CORE_LIFECYCLE_CLASS;
		if ( ! class_exists( $class ) ) {
			return null;
		}

		return method_exists( $class, 'is_provider_enabled' )
			&& method_exists( $class, 'is_capability_enabled' )
			&& method_exists( $class, 'is_method_enabled' );
	}

	/**
	 * provider 與 shipping capability 是否都開著（is_provider_enabled ＋ is_capability_enabled）。
	 *
	 * 站上只有舊啟用鍵、還沒有 lifecycle 新鍵時，一般路徑第一次讀就會搬遷：寫入 provider 新鍵，
	 * 舊鍵為開時再把不存在的 capability 列與方式狀態初始化成開啟（YSProviderLifecycleState
	 * 的 is_provider_enabled() 與 initialize_manifest_state()）。這裡不寫入，但判定照搬遷後的結果：
	 * migrating 為 true 時，不存在的 capability 列與方式狀態視為開啟。
	 *
	 * @param array<string,mixed> $manifest
	 * @return array{enabled:bool,migrating:bool}|null null＝讀不到
	 */
	private function lifecycle_state( array $manifest ): ?array {
		$provider = $this->setting_row( 'ys_provider_' . self::PROVIDER_ID . '_enabled' );
		if ( null === $provider ) {
			return null;
		}
		$migrating = false;
		if ( $provider['existed'] && null !== $provider['value'] ) {
			$enabled = self::truthy( $provider['value'] );
		} else {
			$legacy_key = (string) ( $manifest['legacy_setting_key'] ?? '' );
			$enabled    = false;
			if ( '' !== $legacy_key ) {
				$legacy = $this->setting_row( $legacy_key );
				if ( null === $legacy ) {
					return null;
				}
				$enabled   = $legacy['existed'] && null !== $legacy['value'] && self::truthy( $legacy['value'] );
				$migrating = $enabled;
			}
		}
		if ( ! $enabled ) {
			return [ 'enabled' => false, 'migrating' => false ];
		}

		$capability = $this->setting_row( 'ys_capability_' . self::PROVIDER_ID . '_shipping_enabled' );
		if ( null === $capability ) {
			return null;
		}

		return [
			'enabled'   => $capability['existed'] && null !== $capability['value']
				? self::truthy( $capability['value'] )
				: $migrating,
			'migrating' => $migrating,
		];
	}

	/**
	 * is_method_enabled( 'shipping', $method_id, $manifest ) 在 provider／capability 已開時的判定。
	 *
	 * @param array<string,mixed> $manifest
	 */
	private function method_enabled_by_lifecycle( string $method_id, array $manifest, bool $migrating ): ?bool {
		if ( '' === (string) ( $manifest['id'] ?? '' ) ) {
			return false;
		}
		$raw = $this->setting( 'ys_methods_shipping_state', '' );
		if ( null === $raw ) {
			return null;
		}
		$state = '' === trim( $raw ) ? [] : json_decode( $raw, true );
		$entry = is_array( $state ) && array_key_exists( $method_id, $state ) ? $state[ $method_id ] : null;
		if ( is_array( $entry ) && array_key_exists( 'enabled', $entry ) ) {
			$enabled = $entry['enabled'];

			return ( is_scalar( $enabled ) || null === $enabled ) && self::truthy( (string) $enabled );
		}

		// manifest 存在而方式狀態沒有這一列（或不是陣列）：一般路徑判停用（! is_array( $manifest )）；
		// 正在搬遷時，一般路徑會先把這一列初始化成開啟。是陣列但沒有 enabled 的列，搬遷不會補，照樣停用。
		return $migrating && ! is_array( $entry );
	}

	/** 沒有核心 lifecycle 類別時的舊判定（Settings::shipping_enabled()）。 */
	private function shipping_enabled_by_alias( string $alias ): ?bool {
		$key = Settings::method_key( $alias );
		if ( '' === $key ) {
			return false;
		}
		$provider = $this->setting( Settings::ENABLED, '0' );
		$method   = $this->setting( $key, '0' );
		if ( null === $provider || null === $method ) {
			return null;
		}

		return '1' === $provider && '1' === $method;
	}

	/** @param mixed $value */
	private static function truthy( $value ): bool {
		return in_array( (string) $value, self::TRUTHY, true );
	}

	// ── 憑證（對照 Settings::logistics_credentials_for_channel()） ───────

	/** @return array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string}|null */
	private function logistics_credentials_for_channel( string $channel ): ?array {
		$family = $this->credential_family_for_channel( $channel );
		if ( null === $family ) {
			return null;
		}
		if ( '' === $family ) {
			return self::empty_credentials();
		}

		$source = $this->logistics_source_mode( $family );
		if ( false === $source ) {
			return null;
		}
		if ( null !== $source ) {
			if ( 'disabled' === $source || '' === $source ) {
				return self::empty_credentials();
			}
			$selected = 'payment' === $source
				? $this->credentials( Settings::PAYMENT_KEYS )
				: $this->credentials( Settings::FAMILY_C2C === $family ? Settings::LOGISTICS_C2C_KEYS : Settings::LOGISTICS_B2C_HOME_KEYS );
			if ( null === $selected ) {
				return null;
			}

			return self::credentials_complete( $selected ) ? $selected : self::empty_credentials();
		}

		$b2c = $this->credentials( Settings::LOGISTICS_B2C_HOME_KEYS );
		$c2c = $this->credentials( Settings::LOGISTICS_C2C_KEYS );
		if ( null === $b2c || null === $c2c ) {
			return null;
		}
		if ( self::credentials_complete( $b2c ) && self::credentials_complete( $c2c ) && self::same_credential_tuple( $b2c, $c2c ) ) {
			return self::empty_credentials();
		}

		$selected = Settings::FAMILY_C2C === $family ? $c2c : $b2c;
		if ( self::credentials_complete( $selected ) ) {
			return $selected;
		}
		if ( self::credentials_started( $selected ) ) {
			return self::empty_credentials();
		}

		$legacy = $this->credentials( Settings::LOGISTICS_KEYS );
		$reuse  = $this->setting( 'ys_ec_ecpay_logistics_reuse_payment', '0' );
		if ( null === $legacy || null === $reuse ) {
			return null;
		}
		if ( '1' === $reuse
			&& ! self::credentials_started( $b2c )
			&& ! self::credentials_started( $c2c )
			&& ! self::credentials_started( $legacy ) ) {
			$payment = $this->credentials( Settings::PAYMENT_KEYS );
			if ( null === $payment ) {
				return null;
			}

			return self::credentials_complete( $payment ) ? $payment : self::empty_credentials();
		}

		if ( ! self::credentials_complete( $legacy ) || self::credentials_started( $b2c ) || self::credentials_started( $c2c ) ) {
			return self::empty_credentials();
		}
		$legacy_family = $this->unambiguous_legacy_family();
		if ( null === $legacy_family ) {
			return null;
		}

		return $family === $legacy_family ? $legacy : self::empty_credentials();
	}

	/** @return string|null null＝讀不到 */
	private function credential_family_for_channel( string $channel ): ?string {
		return match ( trim( $channel ) ) {
			EcpayShippingCatalog::CHANNEL_B2C  => Settings::FAMILY_B2C_HOME,
			EcpayShippingCatalog::CHANNEL_HOME => $this->home_credential_family(),
			EcpayShippingCatalog::CHANNEL_C2C  => Settings::FAMILY_C2C,
			default                            => '',
		};
	}

	/** 與 Settings::home_credential_family() 同義：沒有該列沿用 b2c_home；值是 NULL 或不認得的值回 ''。 */
	private function home_credential_family(): ?string {
		$row = $this->setting_row( Settings::HOME_CREDENTIAL_FAMILY );
		if ( null === $row ) {
			return null;
		}
		if ( ! $row['existed'] ) {
			return Settings::FAMILY_B2C_HOME;
		}
		if ( null === $row['value'] ) {
			return '';
		}

		return Settings::normalize_home_credential_family( $row['value'] );
	}

	/**
	 * 與 Settings::logistics_source_mode() 同義。
	 *
	 * @return string|false|null null＝沒有明確選擇；''＝不合法；false＝讀不到
	 */
	private function logistics_source_mode( string $family ): string|false|null {
		$key = Settings::LOGISTICS_SOURCE_KEYS[ $family ] ?? '';
		if ( '' === $key ) {
			return '';
		}
		$row = $this->setting_row( $key );
		if ( null === $row ) {
			return false;
		}
		if ( ! $row['existed'] || null === $row['value'] ) {
			return null;
		}

		return in_array( $row['value'], [ 'disabled', 'payment', 'separate' ], true ) ? $row['value'] : '';
	}

	/**
	 * @param array<string,string> $keys
	 * @return array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string}|null
	 */
	private function credentials( array $keys ): ?array {
		$raw_key   = $this->setting( $keys['hash_key'], '' );
		$raw_iv    = $this->setting( $keys['hash_iv'], '' );
		$test_mode = $this->setting( $keys['test_mode'], '1' );
		$merchant  = $this->setting( $keys['merchant_id'], '' );
		if ( null === $raw_key || null === $raw_iv || null === $test_mode || null === $merchant ) {
			return null;
		}

		return [
			'test_mode'   => '0' !== $test_mode,
			'merchant_id' => $merchant,
			'hash_key'    => Settings::decrypt_secret( $raw_key ),
			'hash_iv'     => Settings::decrypt_secret( $raw_iv ),
		];
	}

	/** 與 Settings::unambiguous_legacy_family() 同義。 */
	private function unambiguous_legacy_family(): ?string {
		$api           = self::core_lifecycle_api();
		$has_lifecycle = true === $api && class_exists( Plugin::class );
		$manifest      = $has_lifecycle ? Plugin::manifest() : [];
		$migrating     = false;
		if ( $has_lifecycle ) {
			$state = $this->lifecycle_state( $manifest );
			if ( null === $state ) {
				return null;
			}
			if ( ! $state['enabled'] ) {
				return '';
			}
			$migrating = $state['migrating'];
		}

		$families = [];
		foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
			$alias  = (string) ( $descriptor['alias'] ?? '' );
			$family = $this->credential_family_for_channel( (string) ( $descriptor['channel'] ?? '' ) );
			$enabled = $has_lifecycle
				? $this->method_enabled_by_lifecycle( (string) $method_id, $manifest, $migrating )
				: $this->shipping_enabled_by_alias( $alias );
			if ( null === $family || null === $enabled ) {
				return null;
			}
			if ( '' !== $alias && '' !== $family && $enabled ) {
				$families[ $family ] = true;
			}
		}

		return 1 === count( $families ) ? (string) array_key_first( $families ) : '';
	}

	/** @param array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} $credentials */
	private static function credentials_started( array $credentials ): bool {
		return '' !== $credentials['merchant_id'] || '' !== $credentials['hash_key'] || '' !== $credentials['hash_iv'];
	}

	/**
	 * @param array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} $left
	 * @param array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} $right
	 */
	private static function same_credential_tuple( array $left, array $right ): bool {
		return hash_equals( $left['merchant_id'], $right['merchant_id'] )
			&& hash_equals( $left['hash_key'], $right['hash_key'] )
			&& hash_equals( $left['hash_iv'], $right['hash_iv'] );
	}

	/** @return array{test_mode:bool,merchant_id:string,hash_key:string,hash_iv:string} */
	private static function empty_credentials(): array {
		return [ 'test_mode' => true, 'merchant_id' => '', 'hash_key' => '', 'hash_iv' => '' ];
	}
}
