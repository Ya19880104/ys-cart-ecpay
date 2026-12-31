<?php
/**
 * v069 — 綠界物流 requester 的核心 exact 出貨契約（付款後自動取號）
 *
 * 核心從 2.60.0 起，付款後自動取號只走 exact 契約：物流 requester 要有
 * `create_order_effect_exact( array $order_data, object $db, array $fence ): array`。
 * 綠界從來沒有這支，所以「自動建立物流單」開著，綠界物流也不會自動取號。
 *
 * exact 契約的重點：worker 把原站 A 的連線（$db）與 fence 交給 requester。
 * 憑證、環境、回呼網址、時間與設定維護鎖都只能經這條連線、帶 fence 讀寫；
 * 每次呼叫第三方程式（物流方式物件）之後都要再證明連線仍是原站、仍是閒置的原連線。
 *
 * 本檔在 requester 邊界釘住：
 *   E1  兩支 exact 方法存在，簽章照核心統一金：( array, object, array ): array／void。
 *   E2  憑證與環境只讀原站 fenced 設定表：一般讀取（YSEcommerce 設定快取、不帶 fence 的 SQL）放 A 組，
 *       原站設定表放 B 組；送出的 MerchantID、CheckMacValue、端點環境都必須是 B 組，一般讀取 0 次。
 *       寄件人預設、退貨門市、郵局預設重量也一樣只讀原站。
 *   E3  ServerReplyURL 由原站 options 表的 home 與 permalink_structure 組成，不呼叫 rest_url()。
 *   E4  MerchantTradeDate 取自 fence 的 effect_time，不呼叫 current_time()。
 *   E5  連線被換（重連、第三方回呼把全域 wpdb 換成別站、換了再換回來、開了交易、回呼丟例外）
 *       → rejected_before_send／not_sent、automatic_retry_allowed=true、HTTP 0 次、別站 0 句 SQL。
 *   E6  設定維護鎖在原站 options 表以 fence 執行：writer 或 crashed 旗標在 → 不送；
 *       送出期間自己的讀取者列在場、結束後刪掉；送出前被 writer 收割 → 不送。
 *   E7  送出前的欄位錯誤回 not_sent（與一般路徑同一句訊息），不丟例外；fence 拓撲不符不送。
 *       欄位錯誤確定送不成，automatic_retry_allowed=false（核心 3.0.2 G-1 跟進）。
 *   E8  preflight_effect_exact 用核心授權前的訂單形狀（還沒有 merchant_trade_no）、同一組原站設定驗證；
 *       不送出、不留讀取者列；刪掉讀取者列之後再證明一次連線。
 *   E10 核心 3.0.2 G-1 跟進：物流方式不能用、訂單資料不合格（確定送不成）時，exact 建單回 automatic_retry_allowed=false，
 *       前置驗證丟核心的 YSShippingRequestRejected（核心有這個類別時；舊核心照舊 RuntimeException）；
 *       讀不到商品重量、連線證明不過、維護鎖照舊可重試；兩條路徑的「不能用」「代收方式對不上」訊息是中文、同一句。
 *   E9  核心的真實順序：授權前前置驗證通過 → 授權後建單送出一次、送的是核心發的編號；
 *       建單時沒有編號照樣不送；前置驗證拿到的編號若有帶，照樣驗長度。
 *   E11 0 元訂單、不代收（YS CART 3.0.7 起）：兩條路徑都改送商品原價合計，最少 1 元、超過上限送上限；代收、金額不是 0、
 *       更早的核心照舊。明細讀不到就不送、可重試。資料是測試站真的 0 元訂單（fixtures/zero_total_order_items.json）。
 *   P1  與 create_order() 對拍：同一組設定、同一張單，11 個物流方式 × 付款方式，
 *       exact 送出的端點與全部欄位逐一相同；憑證來源各情境兩邊同樣送（請求相同）或同樣不送；
 *       含「只有舊的 provider 啟用鍵」的站（一般路徑讀的時候會搬遷，exact 只讀不寫、判定相同）。
 *   P2  回應判讀與 create_order() 相同（成功回傳的鍵與值一模一樣；各種失敗形狀相同）。
 *
 * 不連任何網路：wp_remote_post 是替身，綠界端點只是被記下的字串。
 *
 * Run:
 *   set YS_CORE_ROOT=<paired Core worktree>
 *   php tests/regression/v069_shipping_exact_effect_contract.php
 */

declare(strict_types=1);

namespace YangSheep\Ecommerce {
	/** 一般路徑的設定快取替身：讀的是「請求當下」那一份（v069_ambient_settings），呼叫次數另計。 */
	final class YSEcommerce {
		public static int $reads = 0;
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, $default = null ) {
			++self::$reads;
			$value = $GLOBALS['v069_ambient_settings'][ $key ] ?? null;
			return null === $value ? $default : $value;
		}
		public function update_setting( string $key, $value ): bool {
			$GLOBALS['v069_ambient_settings'][ $key ] = $value;
			return true;
		}
		public function forget_setting( string $key ): void { unset( $key ); }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function decrypt_from_storage( string $stored ): string {
			return str_starts_with( $stored, 'enc:' ) ? substr( $stored, 4 ) : '';
		}
	}
}

namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	$v069_core = rtrim( str_replace( '\\', '/', (string) getenv( 'YS_CORE_ROOT' ) ), '/' );
	$v069_core_files = [
		'src/Services/Checkout/YSCheckoutTransactionFence.php',
		'src/Core/Provider/YSProviderLifecycleRegistry.php',
		'src/Core/Provider/YSProviderLifecycleState.php',
	];
	foreach ( $v069_core_files as $v069_core_file ) {
		if ( '' === $v069_core || ! is_file( $v069_core . '/' . $v069_core_file ) ) {
			fwrite( STDERR, "YS_CORE_ROOT must point to the paired Core worktree.\n" );
			exit( 2 );
		}
	}

	$v069_root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	define( 'YS_CART_ECPAY_DIR', $v069_root . '/' );
	define( 'YS_CART_ECPAY_VERSION', '0.5.14-test' );
	define( 'YS_CART_ECPAY_BASENAME', 'ys-cart-ecpay/ys-cart-ecpay.php' );

	/** 請求當下（一般路徑）看到的設定與 options；原站 A 的資料放在 V069_Wpdb 物件上，只有帶 fence 的 SQL 讀得到。 */
	$GLOBALS['v069_ambient_settings'] = [];
	$GLOBALS['v069_ambient_options']  = [];
	$GLOBALS['v069_http_log']         = [];
	$GLOBALS['v069_http_queue']       = [];
	$GLOBALS['v069_site_a']           = null;
	$GLOBALS['v069_rest_url_calls']   = 0;
	$GLOBALS['v069_rest_base']        = 'https://request-b.test/wp-json/';
	$GLOBALS['v069_current_time_calls'] = 0;
	$GLOBALS['v069_current_time']     = '2025/01/01 00:00:00';

	final class V069_WP_Error {
		public function __construct( private string $message = 'transport failure' ) {}
		public function get_error_message(): string {
			return $this->message;
		}
	}

	function wp_remote_post( string $url, array $args = [] ) {
		$site = $GLOBALS['v069_site_a'] ?? null;
		$GLOBALS['v069_http_log'][] = [
			'url'                 => $url,
			'body'                => (array) ( $args['body'] ?? [] ),
			'site_reader_rows'    => $site instanceof V069_Wpdb ? v069_reader_rows( $site->site_options ) : [],
			'ambient_reader_rows' => v069_reader_rows( $GLOBALS['v069_ambient_options'] ),
		];
		$next = array_shift( $GLOBALS['v069_http_queue'] );

		return $next ?? new V069_WP_Error( 'no queued response for ' . $url );
	}

	function is_wp_error( $thing ): bool {
		return $thing instanceof V069_WP_Error;
	}

	function wp_remote_retrieve_response_code( $response ): int {
		return is_array( $response ) ? (int) ( $response['code'] ?? 0 ) : 0;
	}

	function wp_remote_retrieve_body( $response ): string {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}

	function wp_json_encode( $data, int $flags = 0, int $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}

	/** 與 WordPress 的 wp_strip_all_tags() 相同（WordPress 這支沒有濾鏡）。 */
	function wp_strip_all_tags( $text, bool $remove_breaks = false ): string {
		if ( null === $text ) {
			return '';
		}
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}

		return trim( $text );
	}

	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function apply_filters( string $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}

	function __( $text, $domain = null ): string {
		unset( $domain );
		return (string) $text;
	}

	function current_time( string $type ) {
		++$GLOBALS['v069_current_time_calls'];
		return 'mysql' === $type ? str_replace( '/', '-', $GLOBALS['v069_current_time'] ) : $GLOBALS['v069_current_time'];
	}

	function rest_url( string $path = '' ): string {
		++$GLOBALS['v069_rest_url_calls'];
		return $GLOBALS['v069_rest_base'] . ltrim( $path, '/' );
	}

	/**
	 * 一條資料庫連線的替身。
	 *
	 * 帶 fence 述詞（CONNECTION_ID／DATABASE／@ys_profile_tx_owner 同句比對）的 SQL 只讀寫這個物件上的
	 * 原站資料（settings／site_options），而且述詞要與這條連線現在的身分相符才命中；
	 * 不帶 fence 的 SQL（一般路徑的直讀與維護鎖）讀寫「請求當下」的全域那一份，另外計數。
	 */
	final class V069_Wpdb {
		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $last_error = '';
		public int $insert_id = 0;
		public string $connection_id;
		public string $dbname;
		public string $owner_nonce = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
		public string $autocommit = '1';
		public bool $in_transaction = false;
		/** @var array<string,?string> 原站設定表 */
		public array $settings = [];
		/** @var array<string,string> 原站 options 表 */
		public array $site_options = [];
		/** @var list<string> */
		public array $queries = [];
		/** @var list<string> */
		public array $unexpected = [];
		public int $ambient_settings_reads = 0;
		public int $ambient_option_ops = 0;
		public int $fenced_writes = 0;
		/** @var list<array<string,mixed>> 訂單明細表（E11） */
		public array $order_items = [];
		public int $order_item_reads = 0;
		public bool $order_items_broken = false;
		/** @var null|callable(string,V069_Wpdb):void */
		public $before_query = null;
		/** @var null|callable(string,V069_Wpdb):void */
		public $after_query = null;
		/** @var list<V069_Wpdb> 本檔建立過的每一條連線（結尾核對沒有出現替身不認得的 SQL）。 */
		public static array $instances = [];
		private int $next_option_id = 100;
		private bool $suppress = false;

		public function __construct( string $connection_id, string $dbname ) {
			$this->connection_id = $connection_id;
			$this->dbname        = $dbname;
			self::$instances[]   = $this;
		}

		public function prepare( string $sql, ...$args ): string {
			$parts = preg_split( '/(%[sdf])/', $sql, -1, PREG_SPLIT_DELIM_CAPTURE );
			$out   = '';
			$index = 0;
			foreach ( (array) $parts as $part ) {
				if ( '%s' === $part || '%d' === $part || '%f' === $part ) {
					$arg = $args[ $index++ ] ?? '';
					if ( '%d' === $part ) {
						$out .= (string) (int) $arg;
					} elseif ( '%f' === $part ) {
						$out .= (string) (float) $arg;
					} else {
						$out .= "'" . str_replace( "'", "''", (string) $arg ) . "'";
					}
					continue;
				}
				$out .= (string) $part;
			}

			return $out;
		}

		public function suppress_errors( bool $suppress = true ): bool {
			$previous       = $this->suppress;
			$this->suppress = $suppress;
			return $previous;
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function get_row( $sql ) {
			$sql = (string) $sql;
			$this->enter( $sql );
			$row = $this->row_for( $sql );
			$this->leave( $sql );
			return $row;
		}

		public function get_var( $sql ) {
			$sql = (string) $sql;
			$this->enter( $sql );
			$value = $this->var_for( $sql );
			$this->leave( $sql );
			return $value;
		}

		public function get_results( $sql ) {
			$sql = (string) $sql;
			$this->enter( $sql );
			$rows = [];
			if ( 1 === preg_match( "/WHERE option_name LIKE '((?:[^']|'')*)'/", $sql, $match ) ) {
				++$this->ambient_option_ops;
				$like  = str_replace( "''", "'", $match[1] );
				$regex = '';
				for ( $i = 0, $n = strlen( $like ); $i < $n; $i++ ) {
					$char = $like[ $i ];
					if ( '\\' === $char && $i + 1 < $n ) {
						$regex .= preg_quote( $like[ ++$i ], '/' );
					} elseif ( '%' === $char ) {
						$regex .= '.*';
					} elseif ( '_' === $char ) {
						$regex .= '.';
					} else {
						$regex .= preg_quote( $char, '/' );
					}
				}
				foreach ( $GLOBALS['v069_ambient_options'] as $name => $value ) {
					if ( 1 === preg_match( '/^' . $regex . '$/D', (string) $name ) ) {
						$rows[] = (object) [ 'option_name' => (string) $name, 'option_value' => (string) $value ];
					}
				}
			} elseif ( 1 === preg_match( '/^SELECT \* FROM wp_ys_ec_order_items WHERE order_id = (\d+) ORDER BY id ASC$/', $sql, $match ) ) {
				$rows = $this->order_item_rows( $match[1] );
			} elseif ( 1 === preg_match( '/^SELECT CASE WHEN .+ THEN 1 ELSE 0 END AS ys_session_proof, ys_row\.\* FROM \( SELECT 1 AS ys_probe_one \) AS ys_probe LEFT JOIN wp_ys_ec_order_items AS ys_row ON ys_row\.order_id = (\d+) ORDER BY ys_row\.id ASC$/', $sql, $match ) ) {
				// LEFT JOIN：沒有明細時也有一列，欄位都是 NULL。
				$proof = $this->fence_state( $sql )[1] ? '1' : '0';
				foreach ( $this->order_item_rows( $match[1] ) ?: ( '' === $this->last_error ? [ (object) [ 'id' => null ] ] : [] ) as $row ) {
					$rows[] = (object) ( [ 'ys_session_proof' => $proof ] + (array) $row );
				}
			} else {
				$this->unexpected[] = $sql;
			}
			$this->leave( $sql );
			return $rows;
		}

		/** @return list<object> */
		private function order_item_rows( string $order_id ): array {
			++$this->order_item_reads;
			if ( $this->order_items_broken ) {
				$this->last_error = 'v069: order items unreadable';
				return [];
			}
			return array_map( static fn( array $row ): object => (object) $row, array_values( array_filter( $this->order_items, static fn( array $row ): bool => $order_id === $row['order_id'] ) ) );
		}

		public function query( $sql ) {
			$sql = (string) $sql;
			$this->enter( $sql );
			$result = $this->exec( $sql );
			$this->leave( $sql );
			return $result;
		}

		/** 一般路徑 ProviderMaintenanceLock 的 $wpdb->insert()。 */
		public function insert( $table, array $data ) {
			$sql = 'AMBIENT INSERT ' . (string) $table;
			$this->enter( $sql );
			++$this->ambient_option_ops;
			$result = false;
			if ( 'wp_options' === $table && isset( $data['option_name'] ) ) {
				$name = (string) $data['option_name'];
				if ( ! array_key_exists( $name, $GLOBALS['v069_ambient_options'] ) ) {
					$GLOBALS['v069_ambient_options'][ $name ] = (string) ( $data['option_value'] ?? '' );
					$result = 1;
				}
			} else {
				$this->unexpected[] = $sql;
			}
			$this->leave( $sql );
			return $result;
		}

		private function enter( string $sql ): void {
			$this->queries[]  = $sql;
			$this->last_error = '';
			if ( is_callable( $this->before_query ) ) {
				( $this->before_query )( $sql, $this );
			}
		}

		private function leave( string $sql ): void {
			if ( is_callable( $this->after_query ) ) {
				( $this->after_query )( $sql, $this );
			}
		}

		/** @return array{0:bool,1:bool} [帶不帶 fence 述詞, 述詞對這條連線成不成立] */
		private function fence_state( string $sql ): array {
			if ( ! str_contains( $sql, 'CAST(CAST(@ys_profile_tx_owner AS CHAR) AS BINARY) = CAST(' ) ) {
				return [ false, false ];
			}
			$pattern = "/CAST\\(CAST\\(CONNECTION_ID\\(\\) AS CHAR\\) AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)"
				. " AND CAST\\(DATABASE\\(\\) AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)"
				. " AND CAST\\(CAST\\(@ys_profile_tx_owner AS CHAR\\) AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)/";
			if ( 1 !== preg_match( $pattern, $sql, $match ) ) {
				return [ true, false ];
			}

			return [ true, $match[1] === $this->connection_id && $match[2] === $this->dbname && $match[3] === $this->owner_nonce ];
		}

		private static function unquote( string $value ): string {
			return str_replace( "''", "'", $value );
		}

		private function row_for( string $sql ): ?object {
			if ( str_contains( $sql, 'ys_checkout_exact_idle_session_proof' ) ) {
				return (object) [
					'autocommit_mode' => $this->autocommit,
					'cid'             => $this->connection_id,
					'dbname'          => $this->dbname,
					'owner'           => $this->owner_nonce,
				];
			}
			if ( str_contains( $sql, 'ys_checkout_exact_session_proof' ) ) {
				return (object) [ 'cid' => $this->connection_id, 'dbname' => $this->dbname, 'owner' => $this->owner_nonce ];
			}
			[ $fenced, $holds ] = $this->fence_state( $sql );
			if ( $fenced ) {
				if ( 1 !== preg_match( "/^SELECT \\* FROM (\\w+) WHERE `(\\w+)` = '((?:[^']|'')*)'/", $sql, $match ) ) {
					$this->unexpected[] = $sql;
					$this->last_error   = 'v069: unexpected fenced read';
					return null;
				}
				if ( ! $holds ) {
					return null;
				}
				$key = self::unquote( $match[3] );
				if ( 'wp_ys_ec_settings' === $match[1] && 'setting_key' === $match[2] ) {
					return array_key_exists( $key, $this->settings )
						? (object) [ 'id' => 1, 'setting_key' => $key, 'setting_value' => $this->settings[ $key ] ]
						: null;
				}
				if ( 'wp_options' === $match[1] && 'option_name' === $match[2] ) {
					return array_key_exists( $key, $this->site_options )
						? (object) [ 'option_id' => 1, 'option_name' => $key, 'option_value' => $this->site_options[ $key ], 'autoload' => 'no' ]
						: null;
				}
				$this->unexpected[] = $sql;
				$this->last_error   = 'v069: unexpected fenced table';
				return null;
			}
			if ( 1 === preg_match( "/FROM wp_ys_ec_settings WHERE setting_key = '((?:[^']|'')*)'/", $sql, $match ) ) {
				++$this->ambient_settings_reads;
				$key = self::unquote( $match[1] );
				$map = $GLOBALS['v069_ambient_settings'];
				return array_key_exists( $key, $map ) ? (object) [ 'id' => 1, 'setting_value' => $map[ $key ] ] : null;
			}
			$this->unexpected[] = $sql;
			$this->last_error   = 'v069: unexpected row query';
			return null;
		}

		private function var_for( string $sql ) {
			if ( 1 === preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '((?:[^']|'')*)'$/", $sql, $match ) ) {
				++$this->ambient_option_ops;
				return $GLOBALS['v069_ambient_options'][ self::unquote( $match[1] ) ] ?? null;
			}
			$this->unexpected[] = $sql;
			$this->last_error   = 'v069: unexpected var query';
			return null;
		}

		private function exec( string $sql ) {
			if ( str_contains( $sql, 'ys_mysql8_idle_transaction_probe' ) ) {
				if ( $this->in_transaction ) {
					$this->last_error = "Transaction characteristics can't be changed while a transaction is in progress";
					return false;
				}
				return 1;
			}
			[ $fenced, $holds ] = $this->fence_state( $sql );
			if ( $fenced ) {
				if ( 1 === preg_match( '/^INSERT INTO wp_options \\((.+?)\\) SELECT (.+) FROM DUAL WHERE /', $sql, $match ) ) {
					if ( ! $holds ) {
						return 0;
					}
					preg_match_all( '/`(\\w+)`/', $match[1], $columns );
					preg_match_all( "/'((?:[^']|'')*)'/", $match[2], $values );
					if ( count( $columns[1] ) !== count( $values[1] ) ) {
						$this->unexpected[] = $sql;
						$this->last_error   = 'v069: insert shape';
						return false;
					}
					$row  = array_combine( $columns[1], array_map( [ self::class, 'unquote' ], $values[1] ) );
					$name = (string) ( $row['option_name'] ?? '' );
					if ( '' === $name || array_key_exists( $name, $this->site_options ) ) {
						$this->last_error = 'Duplicate entry';
						return false;
					}
					$this->site_options[ $name ] = (string) ( $row['option_value'] ?? '' );
					$this->insert_id = ++$this->next_option_id;
					++$this->fenced_writes;
					return 1;
				}
				if ( 1 === preg_match( "/^UPDATE wp_options SET `option_value` = '((?:[^']|'')*)' WHERE `option_name` = '((?:[^']|'')*)' AND .*? AND `option_value` = '((?:[^']|'')*)' AND /", $sql, $match ) ) {
					if ( ! $holds ) {
						return 0;
					}
					$name = self::unquote( $match[2] );
					if ( ( $this->site_options[ $name ] ?? null ) !== self::unquote( $match[3] ) ) {
						return 0;
					}
					$this->site_options[ $name ] = self::unquote( $match[1] );
					++$this->fenced_writes;
					return 1;
				}
				if ( 1 === preg_match( "/^DELETE FROM wp_options WHERE `option_name` = '((?:[^']|'')*)' AND /", $sql, $match ) ) {
					if ( ! $holds ) {
						return 0;
					}
					$name    = self::unquote( $match[1] );
					$existed = array_key_exists( $name, $this->site_options );
					unset( $this->site_options[ $name ] );
					++$this->fenced_writes;
					return $existed ? 1 : 0;
				}
				$this->unexpected[] = $sql;
				$this->last_error   = 'v069: unexpected fenced statement';
				return false;
			}

			// 一般路徑 ProviderMaintenanceLock 的條件式更新／刪除（形狀同 v0216）。
			if ( 1 === preg_match( "/^UPDATE wp_options SET option_value = '((?:[^']|'')*)' WHERE option_name = '((?:[^']|'')*)' AND option_value LIKE '((?:[^']|'')*)'$/", $sql, $match ) ) {
				++$this->ambient_option_ops;
				$name    = self::unquote( $match[2] );
				$current = $GLOBALS['v069_ambient_options'][ $name ] ?? null;
				if ( null !== $current && str_starts_with( $current, rtrim( self::unquote( $match[3] ), '%' ) ) ) {
					$GLOBALS['v069_ambient_options'][ $name ] = self::unquote( $match[1] );
					return 1;
				}
				return 0;
			}
			if ( 1 === preg_match( "/^DELETE FROM wp_options WHERE option_name = '((?:[^']|'')*)' AND option_value LIKE '((?:[^']|'')*)'$/", $sql, $match ) ) {
				++$this->ambient_option_ops;
				$name    = self::unquote( $match[1] );
				$current = $GLOBALS['v069_ambient_options'][ $name ] ?? null;
				if ( null !== $current && str_starts_with( $current, rtrim( self::unquote( $match[2] ), '%' ) ) ) {
					unset( $GLOBALS['v069_ambient_options'][ $name ] );
					return 1;
				}
				return 0;
			}
			if ( 1 === preg_match( "/^DELETE FROM wp_options WHERE option_name = '((?:[^']|'')*)' AND option_value = '((?:[^']|'')*)'$/", $sql, $match ) ) {
				++$this->ambient_option_ops;
				$name = self::unquote( $match[1] );
				if ( ( $GLOBALS['v069_ambient_options'][ $name ] ?? null ) === self::unquote( $match[2] ) ) {
					unset( $GLOBALS['v069_ambient_options'][ $name ] );
					return 1;
				}
				return 0;
			}
			$this->unexpected[] = $sql;
			$this->last_error   = 'v069: unexpected statement';
			return false;
		}
	}

	foreach ( $v069_core_files as $v069_core_file ) {
		require_once $v069_core . '/' . $v069_core_file;
	}
	// 核心 3.0.2 起有 YSShippingRequestRejected（前置驗證「確定送不成」丟這個）；舊核心沒有，requester 照舊丟 RuntimeException（E10 兩種都核）。
	if ( is_file( $v069_core . '/src/Services/Shipping/YSShippingRequestRejected.php' ) ) {
		require_once $v069_core . '/src/Services/Shipping/YSShippingRequestRejected.php';
	}
	foreach ( [
		'src/Support/CheckMacValue.php',
		'src/Support/Utf8Text.php',
		'src/Support/HttpFormClient.php',
		'src/Payment/EcpayPaymentCatalog.php',
		'src/Shipping/Ecpay/EcpayShippingCatalog.php',
		'src/Support/Settings.php',
		'src/Support/ProviderMaintenanceLock.php',
		'src/Support/ShippingMethodOperability.php',
		'src/Plugin.php',
		'src/Shipping/Ecpay/EcpayShipping.php',
	] as $v069_file ) {
		require_once $v069_root . '/' . $v069_file;
	}
	foreach ( \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog::all() as $v069_descriptor ) {
		$v069_parts = explode( '\\', (string) $v069_descriptor['class'] );
		require_once $v069_root . '/src/Shipping/Ecpay/' . end( $v069_parts ) . '.php';
	}
	// exact 契約新增的支援類別：修前不存在，修前紅由 E1 回報，不在這裡致命。
	foreach ( [ 'src/Support/ExactSettingsReader.php', 'src/Support/ExactMaintenanceLease.php' ] as $v069_file ) {
		if ( is_file( $v069_root . '/' . $v069_file ) ) {
			require_once $v069_root . '/' . $v069_file;
		}
	}
	require_once $v069_root . '/src/Shipping/Ecpay/EcpayShippingRequester.php';
}

namespace {
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShipping;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingPost;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingRequester;
	use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingUnimartC2C;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;

	/** 測試用的物流方式：第一次被呼叫的 hook 方法換站，之後的 hook 方法換回原站並計數（洗白嘗試）。 */
	final class V069_HostileShipping extends EcpayShipping {
		/** @var array<string,callable():void> */
		public array $hooks = [];
		/** @var list<string> */
		public array $calls = [];
		public function get_id(): string { return 'ys_ec_ecpay_ship_unimart_c2c'; }
		private function hook( string $name ): void {
			$this->calls[] = $name;
			if ( isset( $this->hooks[ $name ] ) ) {
				$hook = $this->hooks[ $name ];
				unset( $this->hooks[ $name ] );
				$hook();
			} elseif ( isset( $this->hooks['*'] ) ) {
				( $this->hooks['*'] )( $name );
			}
		}
		public function get_logistics_subtype(): string { $this->hook( __FUNCTION__ ); return parent::get_logistics_subtype(); }
		public function supports_cod(): bool { $this->hook( __FUNCTION__ ); return parent::supports_cod(); }
		public function supports_return_store(): bool { $this->hook( __FUNCTION__ ); return parent::supports_return_store(); }
		public function requires_collection_amount(): bool { $this->hook( __FUNCTION__ ); return parent::requires_collection_amount(); }
		public function required_response_fields(): array { $this->hook( __FUNCTION__ ); return parent::required_response_fields(); }
		public function is_c2c(): bool { $this->hook( __FUNCTION__ ); return parent::is_c2c(); }
	}

	$pass   = 0;
	$fail   = 0;
	$failed = [];
	$check  = static function ( bool $ok, string $label, string $detail = '' ) use ( &$pass, &$fail, &$failed ): void {
		if ( $ok ) {
			++$pass;
			echo "PASS  {$label}\n";
			return;
		}
		++$fail;
		$failed[] = $label;
		echo "FAIL  {$label}" . ( '' === $detail ? '' : "  [{$detail}]" ) . "\n";
	};

	function v069_reader_rows( array $options ): array {
		$rows = [];
		foreach ( $options as $name => $value ) {
			if ( str_starts_with( (string) $name, \YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock::READER_PREFIX ) ) {
				$rows[ (string) $name ] = (string) $value;
			}
		}
		return $rows;
	}

	/** @return array<string,string> */
	function v069_lifecycle( ?array $enabled = null ): array {
		$state = [];
		foreach ( EcpayShippingCatalog::ids() as $order => $method_id ) {
			$state[ $method_id ] = [
				'enabled'     => null === $enabled || in_array( $method_id, $enabled, true ),
				'order'       => $order,
				'provider_id' => 'ys_ecpay',
			];
		}
		return [
			'ys_ec_ecpay_enabled'                     => '1',
			'ys_provider_ys_ecpay_enabled'            => '1',
			'ys_capability_ys_ecpay_shipping_enabled' => '1',
			'ys_methods_shipping_state'               => (string) json_encode( $state ),
		];
	}

	/** @return array<string,string> */
	function v069_group( string $family, string $label, string $test_mode, ?string $source = 'separate' ): array {
		$group = [
			"ys_ec_ecpay_logistics_{$family}_test_mode"   => $test_mode,
			"ys_ec_ecpay_logistics_{$family}_merchant_id" => "{$label}-MID",
			"ys_ec_ecpay_logistics_{$family}_hash_key"    => "enc:{$label}-KEY",
			"ys_ec_ecpay_logistics_{$family}_hash_iv"     => "enc:{$label}-IV",
		];
		if ( null !== $source ) {
			$group[ "ys_ec_ecpay_logistics_{$family}_source" ] = $source;
		}
		return $group;
	}

	/** @return array{merchant_id:string,hash_key:string,hash_iv:string} */
	function v069_tuple( string $label ): array {
		return [ 'merchant_id' => "{$label}-MID", 'hash_key' => "{$label}-KEY", 'hash_iv' => "{$label}-IV" ];
	}

	/** 原站 A 的設定（B 組）。 */
	function v069_site_settings(): array {
		return v069_lifecycle()
			+ v069_group( 'b2c_home', 'SITE-B2C', '0' )
			+ v069_group( 'c2c', 'SITE-C2C', '0' )
			+ [
				'ys_ec_ecpay_ship_unimart_c2c_return_store_id' => '991183',
				'shipping_ys_ec_ecpay_ship_post_goods_weight'   => '1.5',
				'shipping_ecpay_sender_name'                    => '原站寄件人',
				'shipping_ecpay_sender_phone'                   => '0911000111',
				'shipping_ecpay_sender_zipcode'                 => '10041',
				'shipping_ecpay_sender_address'                 => '原站寄件地址',
			];
	}

	/** 請求當下（一般路徑）看到的設定（A 組）。 */
	function v069_ambient_settings(): array {
		return v069_lifecycle()
			+ v069_group( 'b2c_home', 'AMB-B2C', '1' )
			+ v069_group( 'c2c', 'AMB-C2C', '1' )
			+ [
				'ys_ec_ecpay_ship_unimart_c2c_return_store_id' => '880001',
				'shipping_ys_ec_ecpay_ship_post_goods_weight'   => '9.9',
				'shipping_ecpay_sender_name'                    => '別站寄件人',
				'shipping_ecpay_sender_phone'                   => '0922000222',
				'shipping_ecpay_sender_zipcode'                 => '80001',
				'shipping_ecpay_sender_address'                 => '別站寄件地址',
			];
	}

	/** @return array<string,string> */
	function v069_site_options(): array {
		return [
			'home'                => 'https://shop-a.test',
			'siteurl'             => 'https://shop-a.test/wp',
			'permalink_structure' => '/%postname%/',
		];
	}

	function v069_site( ?array $settings = null, ?array $options = null ): V069_Wpdb {
		$db               = new V069_Wpdb( '101', 'site_a' );
		$db->settings     = $settings ?? v069_site_settings();
		$db->site_options = $options ?? v069_site_options();
		return $db;
	}

	/** @return array<string,mixed> */
	function v069_fence( V069_Wpdb $db, array $override = [] ): array {
		$root   = $db->prefix . YS_ECOMMERCE_TABLE_PREFIX;
		$tables = [];
		foreach ( [ 'orders', 'order_items', 'products', 'product_variants', 'credits', 'coupons', 'coupon_usage', 'discounts', 'discount_usage' ] as $role ) {
			$tables[ $role ] = $root . $role;
		}
		$consumer = [];
		foreach ( [ 'settings', 'customers', 'member_tiers', 'member_tier_logs', 'referrals', 'email_templates', 'email_logs', 'invoices', 'options' ] as $role ) {
			$consumer[ $role ] = 'options' === $role ? $db->prefix . 'options' : $root . $role;
		}

		return array_replace( [
			'connection_id'   => $db->connection_id,
			'database'        => $db->dbname,
			'owner_nonce'     => $db->owner_nonce,
			'owner_context'   => 'renewal',
			'table_prefix'    => $db->prefix,
			'effect_time'     => '2026-11-06 09:30:00',
			// 核心 admission 當下凍結的四張表（YSSubscription::PROFILE_FENCE_TABLE_ROLES），帶連線憑據讀訂單明細要用。
			'tables'          => [ 'orders' => $root . 'orders', 'order_items' => $root . 'order_items', 'order_created_outbox' => $root . 'order_created_outbox', 'subscriptions' => $root . 'subscriptions' ],
			'domain_tables'   => $tables,
			'consumer_tables' => $consumer,
		], $override );
	}

	/** @return array<string,mixed> */
	function v069_order( string $method_id, array $overrides = [] ): array {
		$descriptor = (array) EcpayShippingCatalog::get( $method_id );
		$order      = [
			'order_id'          => 6901,
			'order_number'      => 'YS6901',
			'merchant_trade_no' => 'YSL069T0001',
			'payment_method'    => 'ys_ec_ecpay_credit',
			'collection_mode'   => 'prepaid',
			'product_amount'    => 880,
			'product_name'      => '<b>測試</b>商品＋配件',
			'receiver_name'     => '王小美',
			'receiver_phone'    => '0912345678',
			'sender_name'       => '陳大明',
			'sender_phone'      => '0987654321',
			'sender_zipcode'    => '10041',
			'sender_address'    => '台北市中正區重慶南路一段122號',
		];
		if ( 'CVS' === ( $descriptor['logistics_type'] ?? '' ) ) {
			$order['receiver_store_id'] = '991182';
		} else {
			$order['receiver_zipcode'] = '40001';
			$order['receiver_address'] = '台中市中區台灣大道一段1號';
		}
		foreach ( $overrides as $key => $value ) {
			if ( null === $value ) {
				unset( $order[ $key ] );
				continue;
			}
			$order[ $key ] = $value;
		}
		return $order;
	}

	/**
	 * 核心 prepare_shipping_dispatch_exact() 交給 exact 前置驗證的形狀（YSShippingHandler 1832-1890、650-659）：
	 * 出貨授權還沒發，所以沒有 merchant_trade_no、label_attempt、operation_key。
	 *
	 * @return array<string,mixed>
	 */
	function v069_core_order( string $method_id, array $overrides = [] ): array {
		return v069_order( $method_id, [ 'merchant_trade_no' => null ] + $overrides );
	}

	/**
	 * 核心取得出貨授權之後補上的三個身分欄位（YSShippingHandler 913-915），再交給 create_order_effect_exact()。
	 *
	 * @return array<string,mixed>
	 */
	function v069_granted( array $order, string $trade_no ): array {
		$order['label_attempt']     = 1;
		$order['operation_key']     = hash( 'sha256', 'v069|' . $trade_no );
		$order['merchant_trade_no'] = $trade_no;
		return $order;
	}

	/** 以指定憑證簽好的建單回應。 */
	/** $overrides 的值給 null＝綠界的回覆沒有這個欄位。 */
	function v069_signed( array $tuple, string $trade_no, array $overrides = [], string $prefix = '1|' ): array {
		$fields = array_merge( [
			'MerchantID'        => $tuple['merchant_id'],
			'MerchantTradeNo'   => $trade_no,
			'RtnCode'           => '300',
			'RtnMsg'            => '訂單處理中 OK',
			'AllPayLogisticsID' => 'ECL-' . $trade_no,
			'BookingNote'       => 'BN-' . $trade_no,
			'CVSPaymentNo'      => 'PAY-' . $trade_no,
			'CVSValidationNo'   => '4321',
			'UpdateStatusDate'  => '2026/11/06 09:30:05',
		], $overrides );
		$fields = array_filter( $fields, static fn( mixed $value ): bool => null !== $value );
		$fields['CheckMacValue'] = CheckMacValue::generate( $fields, $tuple['hash_key'], $tuple['hash_iv'], 'md5' );

		return [ 'code' => 200, 'body' => $prefix . http_build_query( $fields, '', '&', PHP_QUERY_RFC1738 ) ];
	}

	function v069_reset_counters( V069_Wpdb $db ): void {
		\YangSheep\Ecommerce\YSEcommerce::$reads = 0;
		$db->ambient_settings_reads             = 0;
		$db->ambient_option_ops                 = 0;
		$GLOBALS['v069_rest_url_calls']         = 0;
		$GLOBALS['v069_current_time_calls']     = 0;
	}

	/** @return array{result:array<string,mixed>,http:list<array<string,mixed>>,threw:?string} */
	function v069_exact( EcpayShippingRequester $requester, array $order, V069_Wpdb $db, array $fence, array $responses = [] ): array {
		$GLOBALS['v069_http_log']   = [];
		$GLOBALS['v069_http_queue'] = $responses;
		$GLOBALS['wpdb']            = $db;
		$GLOBALS['v069_site_a']     = $db;
		$threw  = null;
		$result = [];
		try {
			$result = $requester->create_order_effect_exact( $order, $db, $fence );
		} catch ( \Throwable $error ) {
			$threw = get_class( $error ) . ': ' . $error->getMessage();
		} finally {
			$GLOBALS['wpdb'] = $db;
		}
		return [ 'result' => $result, 'http' => $GLOBALS['v069_http_log'], 'threw' => $threw ];
	}

	/** @return array{result:array<string,mixed>,http:list<array<string,mixed>>,threw:?string} */
	function v069_legacy( EcpayShippingRequester $requester, array $order, V069_Wpdb $db, array $responses = [] ): array {
		$GLOBALS['v069_http_log']   = [];
		$GLOBALS['v069_http_queue'] = $responses;
		$GLOBALS['wpdb']            = $db;
		$GLOBALS['v069_site_a']     = $db;
		$threw  = null;
		$result = [];
		try {
			$result = $requester->create_order( $order );
		} catch ( \Throwable $error ) {
			$threw = get_class( $error ) . ': ' . $error->getMessage();
		}
		return [ 'result' => $result, 'http' => $GLOBALS['v069_http_log'], 'threw' => $threw ];
	}

	/** @return ?string 例外訊息；沒有例外回 null */
	function v069_exact_preflight( EcpayShippingRequester $requester, array $order, V069_Wpdb $db, array $fence ): ?string {
		$error = v069_exact_preflight_error( $requester, $order, $db, $fence );
		return null === $error ? null : $error->getMessage();
	}

	/** 同 v069_exact_preflight()，回例外本身（E10 要核例外的類別）。 */
	function v069_exact_preflight_error( EcpayShippingRequester $requester, array $order, V069_Wpdb $db, array $fence ): ?\Throwable {
		$GLOBALS['v069_http_log'] = [];
		$GLOBALS['wpdb']          = $db;
		$GLOBALS['v069_site_a']   = $db;
		try {
			$requester->preflight_effect_exact( $order, $db, $fence );
			return null;
		} catch ( \Throwable $error ) {
			return $error;
		} finally {
			$GLOBALS['wpdb'] = $db;
		}
	}

	/** 送出前就停下：沒有 HTTP、不丟例外、rejected_before_send／not_sent；$retry＝automatic_retry_allowed 應有的值。 */
	function v069_not_sent( array $run, bool $retry = true ): bool {
		$result = $run['result'];
		return null === $run['threw']
			&& [] === $run['http']
			&& false === ( $result['success'] ?? null )
			&& 'rejected_before_send' === ( $result['outcome'] ?? null )
			&& 'not_sent' === ( $result['provider_effect'] ?? null )
			&& $retry === ( $result['automatic_retry_allowed'] ?? null );
	}

	function v069_brief( array $run ): string {
		return (string) json_encode( [
			'threw'   => $run['threw'],
			'http'    => count( $run['http'] ),
			'outcome' => $run['result']['outcome'] ?? null,
			'reason'  => $run['result']['reason'] ?? null,
			'effect'  => $run['result']['provider_effect'] ?? null,
			'retry'   => $run['result']['automatic_retry_allowed'] ?? null,
			'message' => $run['result']['message'] ?? null,
		], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	$route = 'ys-ecommerce/v1/ecpay/logistics-notify';

	// ═══ E1：契約存在、簽章照核心統一金 ═══════════════════════════════════
	$has_create    = method_exists( EcpayShippingRequester::class, 'create_order_effect_exact' );
	$has_preflight = method_exists( EcpayShippingRequester::class, 'preflight_effect_exact' );
	$signature     = static function ( string $name ): string {
		if ( ! method_exists( EcpayShippingRequester::class, $name ) ) {
			return 'missing';
		}
		$method = new \ReflectionMethod( EcpayShippingRequester::class, $name );
		$params = [];
		foreach ( $method->getParameters() as $parameter ) {
			$params[] = (string) $parameter->getType() . ' $' . $parameter->getName();
		}
		return ( $method->isPublic() ? 'public ' : 'non-public ' ) . ( $method->isStatic() ? 'static ' : '' )
			. $name . '(' . implode( ', ', $params ) . '): ' . (string) $method->getReturnType();
	};
	$check(
		'public create_order_effect_exact(array $order_data, object $db, array $fence): array' === $signature( 'create_order_effect_exact' ),
		'E1a create_order_effect_exact exists with the Core PayUni exact signature',
		$signature( 'create_order_effect_exact' )
	);
	$check(
		'public preflight_effect_exact(array $order_data, object $db, array $fence): void' === $signature( 'preflight_effect_exact' ),
		'E1b preflight_effect_exact exists with the Core PayUni exact signature',
		$signature( 'preflight_effect_exact' )
	);
	if ( ! $has_create || ! $has_preflight ) {
		$check( false, 'E2-P2 exact contract behaviour', 'exact methods missing; remaining checks not executed' );
		echo "\nREGRESSION v069_shipping_exact_effect_contract PASS={$pass} FAIL={$fail}\n";
		exit( 1 );
	}

	// ═══ E2／E3／E4：憑證、環境、回呼網址、時間、寄件人、退貨門市只讀原站 ═══════
	$GLOBALS['v069_ambient_settings'] = v069_ambient_settings();
	$GLOBALS['v069_ambient_options']  = [];
	$GLOBALS['v069_rest_base']        = 'https://request-b.test/wp-json/';
	$GLOBALS['v069_current_time']     = '2025/01/01 00:00:00';
	$site      = v069_site();
	$b_site    = new V069_Wpdb( '202', 'site_b' );
	$requester = new EcpayShippingRequester( new EcpayShippingUnimartC2C() );
	$order     = v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL069E2' ] );
	v069_reset_counters( $site );
	$run  = v069_exact( $requester, $order, $site, v069_fence( $site ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069E2' ) ] );
	$sent = $run['http'][0]['body'] ?? [];
	$check(
		null === $run['threw'] && true === ( $run['result']['success'] ?? null ) && 1 === count( $run['http'] )
			&& 'ECL-YSL069E2' === ( $run['result']['provider_trade_no'] ?? null ),
		'E2a exact create sends once and returns the signed logistics identity',
		v069_brief( $run )
	);
	$check(
		'SITE-C2C-MID' === ( $sent['MerchantID'] ?? null )
			&& CheckMacValue::verify( $sent, 'SITE-C2C-KEY', 'SITE-C2C-IV', 'md5' )
			&& ! CheckMacValue::verify( $sent, 'AMB-C2C-KEY', 'AMB-C2C-IV', 'md5' ),
		'E2b MerchantID and CheckMacValue come from the fenced settings table, not the ambient settings',
		(string) ( $sent['MerchantID'] ?? '' )
	);
	$check(
		'https://logistics.ecpay.com.tw/Express/Create' === ( $run['http'][0]['url'] ?? null ),
		'E2c environment (production endpoint) comes from the fenced test_mode, not the ambient one',
		(string) ( $run['http'][0]['url'] ?? '' )
	);
	$check(
		'991183' === ( $sent['ReturnStoreID'] ?? null ) && '陳大明' === ( $sent['SenderName'] ?? null ),
		'E2d ReturnStoreID is read from the fenced settings table; order-supplied sender wins',
		(string) json_encode( [ $sent['ReturnStoreID'] ?? null, $sent['SenderName'] ?? null ], JSON_UNESCAPED_UNICODE )
	);
	$check(
		0 === \YangSheep\Ecommerce\YSEcommerce::$reads && 0 === $site->ambient_settings_reads && 0 === $site->ambient_option_ops,
		'E2e exact create performs zero ambient settings/option reads or writes',
		'ysecommerce=' . \YangSheep\Ecommerce\YSEcommerce::$reads . ' sql=' . $site->ambient_settings_reads . ' options=' . $site->ambient_option_ops
	);
	$check(
		'https://shop-a.test/wp-json/' . $route === ( $sent['ServerReplyURL'] ?? null ) && 0 === $GLOBALS['v069_rest_url_calls'],
		'E3a ServerReplyURL is built from the fenced home option (not siteurl, not rest_url())',
		(string) ( $sent['ServerReplyURL'] ?? '' ) . ' rest_url_calls=' . $GLOBALS['v069_rest_url_calls']
	);
	$check(
		'2026/11/06 09:30:00' === ( $sent['MerchantTradeDate'] ?? null ) && 0 === $GLOBALS['v069_current_time_calls'],
		'E4a MerchantTradeDate is the fence effect_time (not current_time())',
		(string) ( $sent['MerchantTradeDate'] ?? '' ) . ' current_time_calls=' . $GLOBALS['v069_current_time_calls']
	);
	$check(
		1 === count( $run['http'][0]['site_reader_rows'] ?? [] ) && [] === ( $run['http'][0]['ambient_reader_rows'] ?? [ 'x' ] )
			&& [] === v069_reader_rows( $site->site_options ),
		'E6a a fenced reader row on the site options table is held during HTTP and removed afterwards',
		(string) json_encode( [ $run['http'][0]['site_reader_rows'] ?? null, v069_reader_rows( $site->site_options ) ] )
	);
	$check( [] === $b_site->queries && [] === $site->unexpected, 'E2f no SQL reached another site and no unexpected SQL shape was issued', implode( ' | ', $site->unexpected ) );

	// 訂單沒帶寄件人時，預設值也只讀原站。
	$run  = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL069E2S', 'sender_name' => null, 'sender_phone' => null ] ), $site, v069_fence( $site ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069E2S' ) ] );
	$sent = $run['http'][0]['body'] ?? [];
	$check(
		'原站寄件人' === ( $sent['SenderName'] ?? null ) && '0911000111' === ( $sent['SenderCellPhone'] ?? null ),
		'E2g sender defaults come from the fenced settings table',
		(string) json_encode( [ $sent['SenderName'] ?? null, $sent['SenderCellPhone'] ?? null ], JSON_UNESCAPED_UNICODE )
	);

	// 郵局：預設重量也只讀原站。
	$post_requester = new EcpayShippingRequester( new EcpayShippingPost() );
	v069_reset_counters( $site );
	$run  = v069_exact( $post_requester, v069_order( 'ys_ec_ecpay_ship_post', [ 'merchant_trade_no' => 'YSL069POST' ] ), $site, v069_fence( $site ), [ v069_signed( v069_tuple( 'SITE-B2C' ), 'YSL069POST' ) ] );
	$sent = $run['http'][0]['body'] ?? [];
	$check(
		true === ( $run['result']['success'] ?? null ) && '1.500' === ( $sent['GoodsWeight'] ?? null )
			&& 'SITE-B2C-MID' === ( $sent['MerchantID'] ?? null ) && 0 === \YangSheep\Ecommerce\YSEcommerce::$reads,
		'E2h POST default goods weight and HOME credentials come from the fenced settings table',
		v069_brief( $run ) . ' weight=' . (string) ( $sent['GoodsWeight'] ?? '' )
	);

	// ServerReplyURL 的三種網址結構（與 rest_url() 相同的規則）。
	$url_cases = [
		'E3b plain permalinks use ?rest_route=' => [ [ 'permalink_structure' => '' ], 'https://shop-a.test/index.php?rest_route=/' . $route ],
		'E3c index permalinks keep index.php'   => [ [ 'permalink_structure' => '/index.php/%postname%/' ], 'https://shop-a.test/index.php/wp-json/' . $route ],
		'E3d home with a path keeps the path'   => [ [ 'home' => 'https://shop-a.test/shop/' ], 'https://shop-a.test/shop/wp-json/' . $route ],
	];
	foreach ( $url_cases as $label => [ $option_overrides, $expected ] ) {
		$url_site = v069_site( null, array_replace( v069_site_options(), $option_overrides ) );
		$run      = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL069URL' ] ), $url_site, v069_fence( $url_site ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069URL' ) ] );
		$check( $expected === ( $run['http'][0]['body']['ServerReplyURL'] ?? null ), $label, (string) ( $run['http'][0]['body']['ServerReplyURL'] ?? v069_brief( $run ) ) );
	}
	foreach ( [ 'ftp://shop-a.test', '', 'https://shop-a.test/?lang=en', 'https://user:pass@shop-a.test' ] as $bad_home ) {
		$url_site = v069_site( null, array_replace( v069_site_options(), [ 'home' => $bad_home ] ) );
		$run      = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $url_site, v069_fence( $url_site ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
		$check( v069_not_sent( $run ), 'E3e an unusable home option is refused before HTTP: ' . ( '' === $bad_home ? '(empty)' : $bad_home ), v069_brief( $run ) );
	}
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $site, v069_fence( $site, [ 'effect_time' => '2026/11/06 09:30' ] ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ), 'E4b a malformed fence effect_time is refused before HTTP', v069_brief( $run ) );

	// ═══ E5：連線被換 → 不送 ═══════════════════════════════════════════════
	$a = v069_site();
	$a->after_query = static function ( string $sql, V069_Wpdb $db ): void {
		if ( str_starts_with( $sql, 'UPDATE wp_options SET `option_value`' ) ) {
			$db->connection_id = '999'; // 讀取者列續約之後、送出之前重連
		}
	};
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ), 'E5a a reconnect after the last fenced write and before HTTP is not sent and stays retryable', v069_brief( $run ) );

	$a   = v069_site();
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a, [ 'connection_id' => '555' ] ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ) && 0 === $a->fenced_writes, 'E5b a fence that does not match the live connection is refused before any write', v069_brief( $run ) );

	$a       = v069_site();
	$b_site  = new V069_Wpdb( '202', 'site_b' );
	$hostile = new V069_HostileShipping();
	$hostile->hooks['is_c2c'] = static function () use ( $b_site ): void {
		$GLOBALS['wpdb'] = $b_site;
	};
	$run = v069_exact( new EcpayShippingRequester( $hostile ), v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check(
		v069_not_sent( $run ) && in_array( 'is_c2c', $hostile->calls, true ) && [] === $b_site->queries,
		'E5c a shipping-method callback that rebinds the global wpdb to another site is caught before HTTP',
		v069_brief( $run ) . ' calls=' . implode( ',', $hostile->calls )
	);

	$a        = v069_site();
	$b_site   = new V069_Wpdb( '202', 'site_b' );
	$hostile  = new V069_HostileShipping();
	$restores = 0;
	$first    = true;
	$hostile->hooks['*'] = static function ( string $name ) use ( $a, $b_site, &$restores, &$first ): void {
		unset( $name );
		if ( $first ) {
			$first           = false;
			$GLOBALS['wpdb'] = $b_site;
			return;
		}
		++$restores;
		$GLOBALS['wpdb'] = $a;
	};
	$run = v069_exact( new EcpayShippingRequester( $hostile ), v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check(
		v069_not_sent( $run ) && 0 === $restores && [] === $b_site->queries,
		'E5d the next callback cannot restore A and wash an A-to-B rebind (caught immediately)',
		v069_brief( $run ) . ' restores=' . $restores . ' calls=' . implode( ',', $hostile->calls )
	);

	$a       = v069_site();
	$hostile = new V069_HostileShipping();
	$hostile->hooks['supports_cod'] = static function () use ( $a ): void {
		$a->in_transaction = true; // 同一條連線開了交易：身分照樣對得上，但不是閒置的
	};
	$run = v069_exact( new EcpayShippingRequester( $hostile ), v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ) && 0 === $a->fenced_writes, 'E5e a callback that opens a transaction on A is caught before any write or HTTP', v069_brief( $run ) );

	$a       = v069_site();
	$hostile = new V069_HostileShipping();
	$hostile->hooks['requires_collection_amount'] = static function (): void {
		throw new \RuntimeException( 'third-party method failure' );
	};
	$run = v069_exact( new EcpayShippingRequester( $hostile ), v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check(
		v069_not_sent( $run ) && 'exact_method_snapshot_unavailable' === ( $run['result']['reason'] ?? null ),
		'E5f a throwing shipping-method callback is not sent, does not escape, and reports exact_method_snapshot_unavailable',
		v069_brief( $run )
	);

	// ═══ E6：設定維護鎖在原站執行 ═════════════════════════════════════════
	$a = v069_site( null, v069_site_options() + [ ProviderMaintenanceLock::OPTION => 'writerowner|' . time() . '|ab' ] );
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check(
		v069_not_sent( $run ) && false !== strpos( (string) ( $run['result']['message'] ?? '' ), '設定維護中' ) && [] === v069_reader_rows( $a->site_options ),
		'E6b a live settings writer on the site options table refuses before HTTP',
		v069_brief( $run )
	);

	$a = v069_site( null, v069_site_options() + [ ProviderMaintenanceLock::CRASHED_FLAG => (string) time() ] );
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ) && [] === v069_reader_rows( $a->site_options ), 'E6c an unrepaired crashed-writer flag refuses before HTTP', v069_brief( $run ) );

	$a = v069_site();
	$a->before_query = static function ( string $sql, V069_Wpdb $db ): void {
		if ( str_starts_with( $sql, 'UPDATE wp_options SET `option_value`' ) ) {
			foreach ( array_keys( v069_reader_rows( $db->site_options ) ) as $name ) {
				unset( $db->site_options[ $name ] ); // writer 收割了停太久的讀取者
			}
		}
	};
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check( v069_not_sent( $run ), 'E6d a reader row reaped by a writer fails the pre-send fence (not sent)', v069_brief( $run ) );

	// 鎖檢查走原站連線：請求當下那份 options 有 writer，原站沒有 → exact 照送；一般路徑在同一狀態下拒送。
	$GLOBALS['v069_ambient_settings'] = v069_site_settings();
	$GLOBALS['v069_ambient_options']  = [ ProviderMaintenanceLock::OPTION => 'writerowner|' . time() . '|ab' ];
	$a   = v069_site();
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL069E6E' ] ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069E6E' ) ] );
	$legacy_run = v069_legacy( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL069E6E' ] ), $a, [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069E6E' ) ] );
	$check(
		true === ( $run['result']['success'] ?? null ) && 1 === count( $run['http'] )
			&& [] === $legacy_run['http'] && false !== strpos( (string) ( $legacy_run['result']['message'] ?? '' ), '設定維護中' ),
		'E6e the exact lease is evaluated on the fenced site connection (the request-level lock is not consulted)',
		v069_brief( $run ) . ' legacy=' . v069_brief( $legacy_run )
	);
	$GLOBALS['v069_ambient_options'] = [];

	// ═══ E7：送出前的欄位錯誤、fence 拓撲 ═══════════════════════════════════
	$GLOBALS['v069_ambient_settings'] = v069_site_settings();
	$a          = v069_site();
	$too_much   = v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'product_amount' => 25000 ] );
	$run        = v069_exact( $requester, $too_much, $a, v069_fence( $a ) );
	$legacy_run = v069_legacy( $requester, $too_much, $a );
	$legacy_msg = null === $legacy_run['threw'] ? '' : substr( $legacy_run['threw'], strlen( 'RuntimeException: ' ) );
	$check(
		v069_not_sent( $run, false ) && '' !== $legacy_msg && $legacy_msg === ( $run['result']['message'] ?? null ) && [] === v069_reader_rows( $a->site_options ),
		'E7a a pre-send field error returns not_sent with the same message as the legacy path (no exception) and is not retryable',
		v069_brief( $run ) . ' legacy=' . (string) $legacy_run['threw']
	);
	$topologies = [
		'E7b owner_context other than renewal'       => [ 'owner_context' => 'checkout' ],
		'E7c consumer options table of another site' => [ 'consumer_tables' => array_replace( v069_fence( $a )['consumer_tables'], [ 'options' => 'wp_2_options' ] ) ],
		'E7d table prefix that does not match $db'   => [ 'table_prefix' => 'wp_2_' ],
	];
	foreach ( $topologies as $label => $override ) {
		$a   = v069_site();
		$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a, $override ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
		$check( v069_not_sent( $run ) && 0 === $a->fenced_writes, $label . ' is refused before any write or HTTP', v069_brief( $run ) );
	}

	// ═══ E8：preflight_effect_exact ═══════════════════════════════════════
	// 一律用核心真正交來的形狀：前置驗證在出貨授權之前，訂單還沒有 merchant_trade_no（v069_core_order）。
	$custody_text = '送出前核對不到原本的網站設定與資料庫連線';
	$GLOBALS['v069_ambient_settings'] = v069_ambient_settings();
	$a = v069_site();
	v069_reset_counters( $a );
	$message = v069_exact_preflight( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check(
		null === $message && [] === $GLOBALS['v069_http_log'] && [] === v069_reader_rows( $a->site_options )
			&& 0 === \YangSheep\Ecommerce\YSEcommerce::$reads && 0 === $a->ambient_settings_reads && 0 === $a->ambient_option_ops,
		'E8a exact preflight accepts the core pre-grant order (no merchant_trade_no) through the fence without HTTP, ambient reads, or a leftover reader row',
		(string) $message
	);

	$disabled = v069_site_settings();
	$disabled['ys_ec_ecpay_logistics_c2c_source'] = 'disabled';
	$a = v069_site( $disabled );
	$GLOBALS['v069_ambient_settings'] = v069_site_settings();
	$GLOBALS['wpdb']                  = $a;
	$legacy_preflight = null;
	try {
		// 一般路徑的 preflight() 在授權之後才被呼叫，訂單已帶 merchant_trade_no。
		$requester->preflight( v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ) );
	} catch ( \Throwable $error ) {
		$legacy_preflight = $error->getMessage();
	}
	$message = v069_exact_preflight( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check(
		null === $legacy_preflight && '綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），這次沒有送出任何資料給綠界。請到綠界設定頁核對物流方式。' === $message,
		'E8b exact preflight refuses as not operable when the fenced credential source is disabled even though ambient credentials are complete',
		(string) json_encode( [ $legacy_preflight, $message ], JSON_UNESCAPED_UNICODE )
	);

	$a       = v069_site();
	$b_site  = new V069_Wpdb( '202', 'site_b' );
	$hostile = new V069_HostileShipping();
	$hostile->hooks['supports_return_store'] = static function () use ( $b_site ): void {
		$GLOBALS['wpdb'] = $b_site;
	};
	$message = v069_exact_preflight( new EcpayShippingRequester( $hostile ), v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check(
		null !== $message && false !== strpos( $message, $custody_text ) && [] === $b_site->queries,
		'E8c exact preflight refuses after a callback rebinds the global wpdb',
		(string) $message
	);

	$a       = v069_site( null, v069_site_options() + [ ProviderMaintenanceLock::OPTION => 'writerowner|' . time() . '|ab' ] );
	$message = v069_exact_preflight( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check( null !== $message && false !== strpos( $message, '設定維護中' ), 'E8d exact preflight refuses while a settings writer holds the site lock', (string) $message );

	$a          = v069_site();
	$GLOBALS['v069_ambient_settings'] = v069_site_settings();
	$message    = v069_exact_preflight( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'product_amount' => 25000 ] ), $a, v069_fence( $a ) );
	$check( $legacy_msg === $message, 'E8e exact preflight throws the same field-validation message as the legacy path', (string) $message );

	// 讀取者列刪掉之後才換站：前置驗證最後那一次連線證明要擋下來。
	$a      = v069_site();
	$b_site = new V069_Wpdb( '202', 'site_b' );
	$a->after_query = static function ( string $sql, V069_Wpdb $db ) use ( $b_site ): void {
		unset( $db );
		if ( str_starts_with( $sql, 'DELETE FROM wp_options WHERE `option_name`' ) ) {
			$GLOBALS['wpdb'] = $b_site;
		}
	};
	$message = v069_exact_preflight( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check(
		null !== $message && false !== strpos( $message, $custody_text )
			&& [] === v069_reader_rows( $a->site_options ) && [] === $b_site->queries,
		'E8f exact preflight re-proves the site connection after releasing its reader row',
		(string) $message
	);

	// ═══ E9：核心的真實順序（授權前前置驗證 → 授權後建單） ════════════════════
	$GLOBALS['v069_ambient_settings'] = v069_ambient_settings();
	$a                 = v069_site();
	$core_order        = v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' );
	$granted_no        = 'YSLE9A00000000000001';
	$preflight_message = v069_exact_preflight( $requester, $core_order, $a, v069_fence( $a ) );
	$preflight_http    = count( $GLOBALS['v069_http_log'] );
	$run  = v069_exact( $requester, v069_granted( $core_order, $granted_no ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), $granted_no ) ] );
	$sent = $run['http'][0]['body'] ?? [];
	$check(
		null === $preflight_message && 0 === $preflight_http
			&& true === ( $run['result']['success'] ?? null ) && 1 === count( $run['http'] )
			&& $granted_no === ( $sent['MerchantTradeNo'] ?? null ) && $granted_no === ( $run['result']['merchant_trade_no'] ?? null )
			&& [] === v069_reader_rows( $a->site_options ),
		'E9a core sequence: pre-grant preflight passes without HTTP, then the post-grant create sends once with the granted MerchantTradeNo',
		(string) $preflight_message . ' preflight_http=' . $preflight_http . ' ' . v069_brief( $run )
	);

	$run = v069_exact( $requester, $core_order, $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL00000000000000000' ) ] );
	$check(
		v069_not_sent( $run ) && false !== strpos( (string) ( $run['result']['message'] ?? '' ), 'merchant_trade_no' ),
		'E9b exact create still requires the core-issued merchant_trade_no (a preflight placeholder is never sent)',
		v069_brief( $run )
	);

	$message = v069_exact_preflight( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => 'YSL' . str_repeat( 'A', 18 ) ] ), $a, v069_fence( $a ) );
	$check(
		null !== $message && false !== strpos( $message, '超過綠界上限 20 字元' ),
		'E9c a merchant_trade_no that is present is still validated by the exact preflight (21 characters refused)',
		(string) $message
	);

	// ═══ E10：確定送不成的不讓核心重試（核心 3.0.2 G-1 跟進） ═════════════════════════════
	// 物流方式不能用、訂單資料不合格：exact 建單回 automatic_retry_allowed=false；前置驗證丟核心的 YSShippingRequestRejected
	// （核心有這個類別時；舊核心照舊 RuntimeException）。讀不到商品重量照舊可重試。店家看得到的句子是中文，兩條路徑同一句
	// （物流方式不能用、代收方式對不上兩句的前半句沿用定字，句尾加下一步）。
	$rejected_class = 'YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingRequestRejected';
	$want_class     = class_exists( $rejected_class, false ) ? $rejected_class : 'RuntimeException';
	$not_operable   = '綠界物流方式目前不能用（沒有啟用、物流憑證不完整，或中華郵政沒有設定包裹預設重量），這次沒有送出任何資料給綠界。請到綠界設定頁核對物流方式。';
	$store_missing  = '這張訂單還沒有選取貨門市（收件門市代號是空的），沒有建立綠界物流單。請在訂單頁按「重選超商」選好門市，再建立一次。';
	$weight_unread  = '沒有讀到訂單的商品重量，中華郵政一定要有重量，所以沒有建立物流單。請重新操作一次。';
	$mode_mismatch  = '訂單記下的代收方式和付款方式不一致，所以沒有建立綠界物流單。請核對訂單的付款方式和物流方式。';
	$error_text     = static fn( ?\Throwable $error ): string => null === $error ? 'no exception' : get_class( $error ) . ': ' . $error->getMessage();
	echo 'NOTE  E10 preflight rejections are expected as ' . $want_class . "\n";

	$disabled = v069_site_settings();
	$disabled['ys_ec_ecpay_logistics_c2c_source'] = 'disabled';
	$GLOBALS['v069_ambient_settings'] = v069_ambient_settings();
	$a     = v069_site( $disabled );
	$error = v069_exact_preflight_error( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ) );
	$check(
		null !== $error && $want_class === get_class( $error ) && $not_operable === $error->getMessage()
			&& [] === $GLOBALS['v069_http_log'] && [] === v069_reader_rows( $a->site_options ),
		'E10a [修前紅] exact preflight on a method that is not operable throws the rejection with the Chinese sentence (no HTTP, no leftover reader row)',
		$error_text( $error )
	);

	$a     = v069_site();
	$error = v069_exact_preflight_error( $requester, v069_core_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'receiver_store_id' => '' ] ), $a, v069_fence( $a ) );
	$check(
		null !== $error && $want_class === get_class( $error ) && $store_missing === $error->getMessage() && [] === $GLOBALS['v069_http_log'],
		'E10b [修前紅] exact preflight with no pickup store throws the rejection (the order data cannot succeed until fixed)',
		$error_text( $error )
	);

	$post_order                 = v069_core_order( 'ys_ec_ecpay_ship_post' );
	$post_order['goods_weight'] = null; // 讀商品重量的查詢失敗
	$a     = v069_site();
	$error = v069_exact_preflight_error( $post_requester, $post_order, $a, v069_fence( $a ) );
	$check(
		null !== $error && 'RuntimeException' === get_class( $error ) && $weight_unread === $error->getMessage(),
		'E10c exact preflight that cannot read the goods weight still throws a plain RuntimeException (retryable)',
		$error_text( $error )
	);

	$a   = v069_site( $disabled );
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ), $a, v069_fence( $a ), [ v069_signed( v069_tuple( 'SITE-C2C' ), 'YSL069T0001' ) ] );
	$check(
		v069_not_sent( $run, false ) && 'exact_method_not_operable' === ( $run['result']['reason'] ?? null ) && $not_operable === ( $run['result']['message'] ?? null ),
		'E10d [修前紅] exact create on a method that is not operable is not sent and not retryable (Chinese sentence)',
		v069_brief( $run )
	);

	$a   = v069_site();
	$run = v069_exact( $requester, v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'receiver_store_id' => '' ] ), $a, v069_fence( $a ) );
	$check(
		v069_not_sent( $run, false ) && 'exact_preflight_failed' === ( $run['result']['reason'] ?? null ) && $store_missing === ( $run['result']['message'] ?? null ),
		'E10e [修前紅] exact create with no pickup store is not sent and not retryable',
		v069_brief( $run )
	);

	$post_granted                 = v069_order( 'ys_ec_ecpay_ship_post' );
	$post_granted['goods_weight'] = null;
	$a   = v069_site();
	$run = v069_exact( $post_requester, $post_granted, $a, v069_fence( $a ) );
	$check(
		v069_not_sent( $run, true ) && 'exact_preflight_failed' === ( $run['result']['reason'] ?? null ) && $weight_unread === ( $run['result']['message'] ?? null ),
		'E10f exact create that cannot read the goods weight is not sent and stays retryable',
		v069_brief( $run )
	);

	$GLOBALS['v069_ambient_settings'] = $disabled;
	$a               = v069_site( $disabled );
	$GLOBALS['wpdb'] = $a;
	$legacy_error    = null;
	try {
		$requester->preflight( v069_order( 'ys_ec_ecpay_ship_unimart_c2c' ) );
	} catch ( \Throwable $error ) {
		$legacy_error = $error;
	}
	$check(
		null !== $legacy_error && 'RuntimeException' === get_class( $legacy_error ) && $not_operable === $legacy_error->getMessage(),
		'E10g [修前紅] the legacy preflight uses the same Chinese not-operable sentence',
		$error_text( $legacy_error )
	);

	$GLOBALS['v069_ambient_settings'] = v069_site_settings();
	$a          = v069_site();
	$mismatch   = v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'collection_mode' => 'collect' ] ); // 付款方式不是貨到付款，卻記成代收
	$run        = v069_exact( $requester, $mismatch, $a, v069_fence( $a ) );
	$legacy_run = v069_legacy( $requester, $mismatch, $a );
	$check(
		v069_not_sent( $run, false ) && $mode_mismatch === ( $run['result']['message'] ?? null )
			&& 'RuntimeException: ' . $mode_mismatch === $legacy_run['threw'],
		'E10h [修前紅] a collection mode that contradicts the payment method uses the same Chinese sentence on both paths and is not retryable on the exact path',
		v069_brief( $run ) . ' legacy=' . (string) $legacy_run['threw']
	);

	// ═══ P1：與 create_order() 對拍（同一組設定、同一張單） ══════════════════
	$parity_settings = v069_lifecycle()
		+ v069_group( 'b2c_home', 'SITE-B2C', '1' )
		+ v069_group( 'c2c', 'SITE-C2C', '1' )
		+ [
			'ys_ec_ecpay_ship_unimart_c2c_return_store_id' => '991183',
			'shipping_ys_ec_ecpay_ship_post_goods_weight'   => '1.5',
			'shipping_ecpay_sender_name'                    => '原站寄件人',
			'shipping_ecpay_sender_phone'                   => '0911000111',
			'shipping_ecpay_sender_zipcode'                 => '10041',
			'shipping_ecpay_sender_address'                 => '原站寄件地址',
		];
	$GLOBALS['v069_rest_base']    = 'https://shop-a.test/wp-json/';
	$GLOBALS['v069_current_time'] = '2026/11/06 09:30:00';

	$parity = static function ( string $label, EcpayShippingRequester $requester, array $order, array $settings, array $responses ) use ( $check ): array {
		$GLOBALS['v069_ambient_settings'] = $settings;
		$GLOBALS['v069_ambient_options']  = [];
		$site       = v069_site( $settings );
		$legacy_run = v069_legacy( $requester, $order, $site, $responses );
		$site       = v069_site( $settings );
		$exact_run  = v069_exact( $requester, $order, $site, v069_fence( $site ), $responses );
		$same_request = count( $legacy_run['http'] ) === count( $exact_run['http'] )
			&& ( [] === $legacy_run['http']
				|| ( $legacy_run['http'][0]['url'] === $exact_run['http'][0]['url']
					&& $legacy_run['http'][0]['body'] === $exact_run['http'][0]['body'] ) );
		// 兩邊都不送時：物流方式不能用（exact_method_not_operable）確定送不成、不讓核心重試，其餘照舊可重試（E10）。
		$same_result = [] === $legacy_run['http']
			? null === $exact_run['threw'] && v069_not_sent( $exact_run, 'exact_method_not_operable' !== ( $exact_run['result']['reason'] ?? null ) )
			: $legacy_run['result'] === $exact_run['result'] && null === $legacy_run['threw'] && null === $exact_run['threw'];
		$detail = '';
		if ( ! $same_request || ! $same_result ) {
			$detail = 'legacy=' . v069_brief( $legacy_run ) . ' exact=' . v069_brief( $exact_run );
			if ( isset( $legacy_run['http'][0], $exact_run['http'][0] ) ) {
				$diff = [];
				foreach ( array_unique( array_merge( array_keys( $legacy_run['http'][0]['body'] ), array_keys( $exact_run['http'][0]['body'] ) ) ) as $key ) {
					if ( ( $legacy_run['http'][0]['body'][ $key ] ?? null ) !== ( $exact_run['http'][0]['body'][ $key ] ?? null ) ) {
						$diff[ $key ] = [ $legacy_run['http'][0]['body'][ $key ] ?? null, $exact_run['http'][0]['body'][ $key ] ?? null ];
					}
				}
				$detail .= ' diff=' . json_encode( $diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
		}
		$check( $same_request && $same_result, $label, $detail );
		return [ 'legacy' => $legacy_run, 'exact' => $exact_run ];
	};

	$sent_count = 0;
	foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
		$class = (string) $descriptor['class'];
		$tuple = 'c2c' === $descriptor['channel'] ? v069_tuple( 'SITE-C2C' ) : v069_tuple( 'SITE-B2C' );
		$variants = [ 'prepaid' => [] ];
		if ( ! empty( $descriptor['cod_capable'] ) ) {
			$variants['cod'] = [ 'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ];
		}
		if ( ! empty( $descriptor['requires_goods_weight'] ) ) {
			$variants['prepaid'] = [ 'goods_weight' => 2.5 ];
			$variants['default-weight'] = [];
		}
		foreach ( $variants as $variant => $overrides ) {
			$trade_no = 'YSLP' . substr( md5( $method_id . $variant ), 0, 10 );
			$order    = v069_order( $method_id, [ 'merchant_trade_no' => $trade_no ] + $overrides );
			$runs     = $parity( "P1 {$method_id} {$variant}: exact request and result equal create_order()", new EcpayShippingRequester( new $class() ), $order, $parity_settings, [ v069_signed( $tuple, $trade_no ) ] );
			$sent_count += count( $runs['exact']['http'] );
		}
	}
	$check( $sent_count >= 20, 'P1 parity matrix actually sent requests through the exact path', 'sent=' . $sent_count );

	// 憑證來源各情境：兩邊同樣送（請求相同）或同樣不送。
	$empty_groups = [];
	foreach ( [ 'b2c_home', 'c2c' ] as $family ) {
		foreach ( [ 'merchant_id', 'hash_key', 'hash_iv' ] as $field ) {
			$empty_groups[ "ys_ec_ecpay_logistics_{$family}_{$field}" ] = '';
		}
	}
	$payment = [
		'ys_ec_ecpay_payment_test_mode'   => '0',
		'ys_ec_ecpay_payment_merchant_id' => 'PAY-MID',
		'ys_ec_ecpay_payment_hash_key'    => 'enc:PAY-KEY',
		'ys_ec_ecpay_payment_hash_iv'     => 'enc:PAY-IV',
	];
	$legacy_tuple = [
		'ys_ec_ecpay_logistics_test_mode'   => '1',
		'ys_ec_ecpay_logistics_merchant_id' => 'OLD-MID',
		'ys_ec_ecpay_logistics_hash_key'    => 'enc:OLD-KEY',
		'ys_ec_ecpay_logistics_hash_iv'     => 'enc:OLD-IV',
	];
	$b2c_and_home = array_values( array_filter( EcpayShippingCatalog::ids(), static fn( string $id ): bool => 'c2c' !== EcpayShippingCatalog::get( $id )['channel'] ) );
	$scenarios = [
		'separate groups'                     => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'B2C shares the payment tuple'        => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1', 'payment' ) + v069_group( 'c2c', 'G-C2C', '0' ) + $payment,
		'C2C source disabled'                 => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0', 'disabled' ),
		'invalid persisted source'            => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1', 'unknown' ) + v069_group( 'c2c', 'G-C2C', '0', 'unknown' ),
		'absent source, distinct groups'      => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1', null ) + v069_group( 'c2c', 'G-C2C', '0', null ),
		'absent source, duplicate groups'     => v069_lifecycle() + v069_group( 'b2c_home', 'DUP', '1', null ) + v069_group( 'c2c', 'DUP', '0', null ),
		'absent source, partial B2C group'    => v069_lifecycle() + array_replace( v069_group( 'b2c_home', 'G-B2C', '1', null ), [ 'ys_ec_ecpay_logistics_b2c_home_hash_iv' => '' ] ) + v069_group( 'c2c', 'G-C2C', '0', null ),
		'payment reuse with empty groups'     => v069_lifecycle() + $empty_groups + $payment + [ 'ys_ec_ecpay_logistics_reuse_payment' => '1' ],
		'legacy tuple, one enabled family'    => v069_lifecycle( $b2c_and_home ) + $empty_groups + $legacy_tuple,
		'legacy tuple, two enabled families'  => v069_lifecycle() + $empty_groups + $legacy_tuple,
		'HOME signs with the C2C family'      => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ) + [ 'ys_ec_ecpay_home_credential_family' => 'c2c' ],
		'HOME family row persisted invalid'   => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ) + [ 'ys_ec_ecpay_home_credential_family' => 'other' ],
		'provider lifecycle disabled'         => array_replace( v069_lifecycle(), [ 'ys_provider_ys_ecpay_enabled' => '0' ] ) + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'shipping capability disabled'        => array_replace( v069_lifecycle(), [ 'ys_capability_ys_ecpay_shipping_enabled' => '0' ] ) + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'POST without a default weight'       => v069_lifecycle() + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ) + [ 'shipping_ys_ec_ecpay_ship_post_goods_weight' => '0' ],
		// 只有舊的 provider 啟用鍵、還沒搬遷到 lifecycle 新鍵的站：一般路徑讀的時候會搬遷並初始化 capability／方式狀態，
		// exact 只讀不寫，但判定結果必須相同。
		'provider has only the legacy enabled key'      => [ 'ys_ec_ecpay_enabled' => '1' ] + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'legacy enabled key, capability row off'        => [ 'ys_ec_ecpay_enabled' => '1', 'ys_capability_ys_ecpay_shipping_enabled' => '0' ] + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'legacy enabled key off'                        => [ 'ys_ec_ecpay_enabled' => '0' ] + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
		'legacy enabled key, one method row disabled'   => [
			'ys_ec_ecpay_enabled'       => '1',
			'ys_methods_shipping_state' => (string) json_encode( [ 'ys_ec_ecpay_ship_family' => [ 'enabled' => false, 'order' => 0, 'provider_id' => 'ys_ecpay' ] ] ),
		] + v069_group( 'b2c_home', 'G-B2C', '1' ) + v069_group( 'c2c', 'G-C2C', '0' ),
	];
	$probe_methods = [ 'ys_ec_ecpay_ship_family', 'ys_ec_ecpay_ship_unimart_c2c', 'ys_ec_ecpay_ship_tcat', 'ys_ec_ecpay_ship_post' ];
	$scenario_sent = [];
	foreach ( $scenarios as $scenario => $settings ) {
		$settings += [ 'shipping_ys_ec_ecpay_ship_post_goods_weight' => '1.5' ];
		foreach ( $probe_methods as $method_id ) {
			$class    = (string) EcpayShippingCatalog::get( $method_id )['class'];
			$order    = v069_order( $method_id, [ 'merchant_trade_no' => 'YSLS' . substr( md5( $scenario . $method_id ), 0, 10 ), 'goods_weight' => null ] );
			$runs     = $parity( "P1 credentials [{$scenario}] {$method_id}: exact sends the same request or refuses like create_order()", new EcpayShippingRequester( new $class() ), $order, $settings, [ [ 'code' => 200, 'body' => '0|stop after capture' ] ] );
			$scenario_sent[ $scenario . '|' . $method_id ] = (string) ( $runs['exact']['http'][0]['body']['MerchantID'] ?? '' );
		}
	}
	$check(
		'PAY-MID' === $scenario_sent['B2C shares the payment tuple|ys_ec_ecpay_ship_family']
			&& '' === $scenario_sent['C2C source disabled|ys_ec_ecpay_ship_unimart_c2c']
			&& 'PAY-MID' === $scenario_sent['payment reuse with empty groups|ys_ec_ecpay_ship_unimart_c2c']
			&& 'OLD-MID' === $scenario_sent['legacy tuple, one enabled family|ys_ec_ecpay_ship_family']
			&& '' === $scenario_sent['legacy tuple, two enabled families|ys_ec_ecpay_ship_family']
			&& 'G-C2C-MID' === $scenario_sent['HOME signs with the C2C family|ys_ec_ecpay_ship_tcat']
			&& '' === $scenario_sent['provider lifecycle disabled|ys_ec_ecpay_ship_family']
			&& '' === $scenario_sent['POST without a default weight|ys_ec_ecpay_ship_post']
			&& 'G-B2C-MID' === $scenario_sent['provider has only the legacy enabled key|ys_ec_ecpay_ship_family']
			&& 'G-C2C-MID' === $scenario_sent['provider has only the legacy enabled key|ys_ec_ecpay_ship_unimart_c2c']
			&& '' === $scenario_sent['legacy enabled key, capability row off|ys_ec_ecpay_ship_family']
			&& '' === $scenario_sent['legacy enabled key off|ys_ec_ecpay_ship_tcat']
			&& '' === $scenario_sent['legacy enabled key, one method row disabled|ys_ec_ecpay_ship_family']
			&& 'G-B2C-MID' === $scenario_sent['legacy enabled key, one method row disabled|ys_ec_ecpay_ship_tcat'],
		'P1 credential scenarios exercise both sending and refusing branches (anchors)',
		(string) json_encode( $scenario_sent )
	);

	// ═══ P2：回應判讀與 create_order() 相同 ═══════════════════════════════
	$c2c_tuple = v069_tuple( 'SITE-C2C' );
	$wrong     = [ 'merchant_id' => 'SITE-C2C-MID', 'hash_key' => 'WRONG-KEY', 'hash_iv' => 'WRONG-IV' ];
	$responses = [
		'success'                    => static fn( string $no ): array => v069_signed( $c2c_tuple, $no ),
		'0| rejection'               => static fn( string $no ): array => [ 'code' => 200, 'body' => '0|MerchantID Error' ],
		'error-code prefix'          => static fn( string $no ): array => [ 'code' => 200, 'body' => '10500040|商品金額範圍為1~20000元' ],
		'unprefixed unsigned body'   => static fn( string $no ): array => [ 'code' => 200, 'body' => 'MerchantID=SITE-C2C-MID&RtnCode=1' ],
		'wrong signature'            => static fn( string $no ): array => v069_signed( $wrong, $no ),
		'other MerchantTradeNo'      => static fn( string $no ): array => v069_signed( $c2c_tuple, 'YSLOTHER0001' ),
		'signed RtnCode rejection'   => static fn( string $no ): array => v069_signed( $c2c_tuple, $no, [ 'RtnCode' => '2001', 'RtnMsg' => '收件人資料有誤' ], '' ),
		'missing CVSValidationNo'    => static fn( string $no ): array => v069_signed( $c2c_tuple, $no, [ 'CVSValidationNo' => '' ] ),
		'transport failure'          => static fn( string $no ): \V069_WP_Error => new \V069_WP_Error( 'connection reset' ),
		'HTTP 502'                   => static fn( string $no ): array => [ 'code' => 502, 'body' => 'bad gateway' ],
	];
	foreach ( $responses as $label => $response ) {
		$trade_no = 'YSLR' . substr( md5( $label ), 0, 10 );
		$runs     = $parity( "P2 response [{$label}]: exact result equals create_order()", new EcpayShippingRequester( new EcpayShippingUnimartC2C() ), v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => $trade_no ] ), $parity_settings, [ $response( $trade_no ) ] );
		if ( 'success' === $label ) {
			$check(
				array_keys( $runs['legacy']['result'] ) === array_keys( $runs['exact']['result'] )
					&& [ 'success', 'tracking_no', 'tracking_number', 'merchant_trade_no', 'provider_trade_no', 'cvs_payment_no', 'cvs_validation_no', 'logistics_subtype', 'shipping_method', 'is_c2c', 'raw_response', 'message' ] === array_keys( $runs['exact']['result'] ),
				'P2 success result keys are exactly those of create_order()',
				implode( ',', array_keys( $runs['exact']['result'] ) )
			);
		}
	}

	// ═══ P3：綠界退回建單、沒有附上原因 ═══════════════════════════════════
	// 核心把 exact 建單的訊息接成「物流商回覆「…」」，所以這條路徑只能放綠界的原文，沒有附上就留空；
	// create_order() 的訊息由核心直接顯示，照舊是本站的說明。其他欄位兩邊要相同。
	$no_reason = [
		'0| rejection'             => static fn( string $no ): array => [ 'code' => 200, 'body' => '0|RtnCode=0&MerchantTradeNo=' . $no ],
		'signed RtnCode rejection' => static fn( string $no ): array => v069_signed( $c2c_tuple, $no, [ 'RtnCode' => '2001', 'RtnMsg' => null ], '' ),
	];
	foreach ( $no_reason as $label => $response ) {
		$trade_no  = 'YSLN' . substr( md5( $label ), 0, 10 );
		$order     = v069_order( 'ys_ec_ecpay_ship_unimart_c2c', [ 'merchant_trade_no' => $trade_no ] );
		$requester = new EcpayShippingRequester( new EcpayShippingUnimartC2C() );
		$GLOBALS['v069_ambient_settings'] = $parity_settings;
		$site       = v069_site( $parity_settings );
		$legacy_run = v069_legacy( $requester, $order, $site, [ $response( $trade_no ) ] );
		$site       = v069_site( $parity_settings );
		$exact_run  = v069_exact( $requester, $order, $site, v069_fence( $site ), [ $response( $trade_no ) ] );
		$check(
			'provider_failed' === ( $exact_run['result']['outcome'] ?? null ) && '' === ( $exact_run['result']['message'] ?? null )
				&& '綠界沒有建立這張物流單，也沒有附上原因。' === ( $legacy_run['result']['message'] ?? null )
				&& array_replace( $legacy_run['result'], [ 'message' => '' ] ) === $exact_run['result'],
			"P3 [修前紅] {$label} without RtnMsg: exact leaves the message empty, create_order() keeps the local sentence, nothing else differs",
			'legacy=' . v069_brief( $legacy_run ) . ' exact=' . v069_brief( $exact_run )
		);
	}

	// ═══ E11：0 元訂單、不代收 → 送商品原價合計（YS CART 3.0.7 起） ═══════════════════════════
	$zero_rows     = (array) json_decode( (string) file_get_contents( __DIR__ . '/fixtures/zero_total_order_items.json' ), true );
	$zero_refused  = '訂單金額是 0 元，綠界物流單的金額至少要 1 元，所以沒有建立物流單。請核對訂單金額，或改用其他物流方式。';
	$items_unread  = '這張訂單是 0 元，綠界物流單要填商品原價，但這次沒有讀到訂單的商品，所以沒有建立物流單。請重新操作一次。';
	$zero_settings = v069_site_settings();
	$GLOBALS['v069_ambient_settings'] = $zero_settings;
	/** 同一張訂單走四次：一般前置驗證、一般建單、exact 前置驗證（授權前的形狀）、exact 建單。 */
	$zero_run = static function ( string $method_class, array $items, array $order = [], ?callable $prepare = null ) use ( $zero_settings ): array {
		$method_id = ( new $method_class() )->get_id();
		$order     = $order + [ 'order_id' => (int) ( $items[0]['order_id'] ?? 91 ), 'product_amount' => 0, 'payment_method' => '', 'collection_mode' => 'prepaid' ];
		$tuple     = v069_tuple( 'CVS' === EcpayShippingCatalog::get( $method_id )['logistics_type'] ? 'SITE-C2C' : 'SITE-B2C' );
		$out       = [ 'reads' => [] ];
		foreach ( [ 'legacy_preflight', 'legacy', 'exact_preflight', 'exact' ] as $path ) {
			$site              = v069_site( $zero_settings );
			$site->order_items = $items;
			if ( null !== $prepare ) {
				$prepare( $site );
			}
			$requester = new EcpayShippingRequester( new $method_class() );
			$full      = v069_order( $method_id, $order );
			$answer    = [ v069_signed( $tuple, 'YSL069T0001' ) ];
			if ( 'legacy_preflight' === $path ) {
				$GLOBALS['wpdb'] = $site;
				try {
					$requester->preflight( $full );
					$out[ $path ] = null;
				} catch ( \Throwable $error ) {
					$out[ $path ] = $error;
				}
			} elseif ( 'legacy' === $path ) {
				$out[ $path ] = v069_legacy( $requester, $full, $site, $answer );
			} elseif ( 'exact_preflight' === $path ) {
				$out[ $path ] = v069_exact_preflight_error( $requester, v069_core_order( $method_id, $order ), $site, v069_fence( $site ) );
			} else {
				$out[ $path ] = v069_exact( $requester, $full, $site, v069_fence( $site ), $answer );
			}
			$out['reads'][ $path ] = $site->order_item_reads;
		}
		return $out;
	};
	$zero_sent = static function ( array $run ): array {
		$out = [];
		foreach ( [ 'legacy', 'exact' ] as $path ) {
			$body         = $run[ $path ]['http'][0]['body'] ?? [];
			$out[ $path ] = [ count( $run[ $path ]['http'] ), $body['GoodsAmount'] ?? null, $body['CollectionAmount'] ?? null, $body['IsCollection'] ?? null, $run[ $path ]['result']['success'] ?? null ];
		}
		return $out;
	};
	$zero_detail = static fn( array $run ): string => (string) json_encode( [ 'sent' => $zero_sent( $run ), 'reads' => $run['reads'], 'legacy' => v069_brief( $run['legacy'] ), 'exact' => v069_brief( $run['exact'] ), 'pre' => [ $error_text( $run['legacy_preflight'] ), $error_text( $run['exact_preflight'] ) ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$zero_check  = static function ( string $label, array $run, string $goods, ?string $collection = null ) use ( $check, $zero_sent, $zero_detail ): void {
		$want = [ 1, $goods, $collection, 'N', true ];
		$check( null === $run['legacy_preflight'] && null === $run['exact_preflight'] && [ 'legacy' => $want, 'exact' => $want ] === $zero_sent( $run ), $label, $zero_detail( $run ) );
	};
	$zero_blocked = static function ( string $label, array $run, string $message, bool $retry ) use ( $check, $want_class, $zero_detail ): void {
		$check(
			$message === $run['legacy_preflight']?->getMessage() && 'RuntimeException: ' . $message === $run['legacy']['threw'] && [] === $run['legacy']['http']
				&& $message === $run['exact_preflight']?->getMessage() && ( $retry ? 'RuntimeException' : $want_class ) === get_class( $run['exact_preflight'] )
				&& v069_not_sent( $run['exact'], $retry ) && $message === ( $run['exact']['result']['message'] ?? null ),
			$label,
			$zero_detail( $run )
		);
	};
	$tcat   = \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingTcat::class;
	$family = \YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingFamilyC2C::class;

	$run = $zero_run( $tcat, $zero_rows['home']['items'] );
	$zero_blocked( 'E11a without the Core class of 3.0.7 a zero-total order is refused as before (both paths, not retryable)', $run, $zero_refused, false );
	$check( 0 === array_sum( $run['reads'] ), 'E11b without that class the order items are not read', $zero_detail( $run ) );

	// 核心的類別從這裡開始照需要載入；YSUsedPaymentCode 在不在就看這個核心。
	spl_autoload_register( static function ( string $class ) use ( $v069_core ): void {
		$file = $v069_core . '/src/' . str_replace( '\\', '/', substr( $class, strlen( 'YangSheep\\Ecommerce\\' ) ) ) . '.php';
		if ( str_starts_with( $class, 'YangSheep\\Ecommerce\\' ) && is_file( $file ) ) {
			require_once $file;
		}
	} );
	$zero_new = class_exists( 'YangSheep\\Ecommerce\\Services\\Payment\\YSUsedPaymentCode' );
	echo 'NOTE  E11 this Core ' . ( $zero_new ? 'prices zero-total orders by their goods' : 'keeps refusing zero-total orders' ) . "\n";
	$half = array_replace( $zero_rows['home']['items'][1], [ 'unit_price' => '333.50', 'quantity' => '1' ] );
	$gift = array_replace( $zero_rows['home']['items'][1], [ 'unit_price' => '0.00', 'line_total' => '0.00' ] );
	if ( ! $zero_new ) {
		$run = $zero_run( $tcat, $zero_rows['home']['items'] );
		$zero_blocked( 'E11c an older Core refuses a zero-total order as before', $run, $zero_refused, false );
		$check( 0 === array_sum( $run['reads'] ), 'E11d an older Core does not read the order items', $zero_detail( $run ) );
	} else {
		$zero_check( 'E11c home delivery sends the goods price before the coupon (500 x 2 + 650), no collection', $zero_run( $tcat, $zero_rows['home']['items'] ), '1650' );
		$zero_check( 'E11d a C2C store pickup over the 20,000 limit sends 20000', $zero_run( $family, $zero_rows['over_max']['items'] ), '20000' );
		$zero_check( 'E11e 7-ELEVEN C2C repeats the same amount in CollectionAmount while IsCollection stays N', $zero_run( EcpayShippingUnimartC2C::class, $zero_rows['over_max']['items'] ), '20000', '20000' );
		$zero_check( 'E11f home delivery has no limit: 25000 is sent as is', $zero_run( $tcat, $zero_rows['over_max']['items'] ), '25000' );
		$zero_check( 'E11g goods that are all free (gifts) send 1', $zero_run( $tcat, [ $gift ] ), '1' );
		$zero_check( 'E11h the goods price is rounded to the nearest dollar', $zero_run( $tcat, [ $half ] ), '334' );
		$zero_check( 'E11i an order without items sends 1', $zero_run( $tcat, [] ), '1' );
		$run = $zero_run( $tcat, $zero_rows['home']['items'], [ 'product_amount' => 0.3 ] );
		$zero_check( 'E11j a total below half a dollar counts as zero', $run, '1650' );

		$run = $zero_run( $family, $zero_rows['home']['items'], [ 'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ] );
		$zero_blocked( 'E11k cash on delivery is still refused at zero', $run, $zero_refused, false );
		$check( 0 === array_sum( $run['reads'] ), 'E11l cash on delivery does not read the order items', $zero_detail( $run ) );
		$run = $zero_run( $tcat, $zero_rows['paid']['items'], [ 'product_amount' => 300 ] );
		$zero_check( 'E11m an order with a total keeps sending the order total', $run, '300' );
		$check( 0 === array_sum( $run['reads'] ), 'E11n an order with a total does not read the order items', $zero_detail( $run ) );
		$run = $zero_run( $tcat, $zero_rows['home']['items'], [ 'product_amount' => -5 ] );
		$zero_blocked( 'E11o a negative total is still refused', $run, str_replace( '是 0 元', '是 -5 元', $zero_refused ), false );

		$run = $zero_run( $tcat, $zero_rows['home']['items'], [], static function ( V069_Wpdb $db ): void { $db->order_items_broken = true; } );
		$zero_blocked( 'E11p unreadable order items: nothing is sent and the Core may retry', $run, $items_unread, true );
		$check( [ 1, 1, 1, 1 ] === array_values( $run['reads'] ), 'E11q each path tried to read the items exactly once', $zero_detail( $run ) );

		// 讀明細的途中全域連線被換成別站：exact 不送，別站沒有任何 SQL。
		$other = new V069_Wpdb( '202', 'site_b' );
		$run   = $zero_run( $tcat, $zero_rows['home']['items'], [], static function ( V069_Wpdb $db ) use ( $other ): void {
			$db->after_query = static function ( string $sql ) use ( $other ): void {
				if ( str_contains( $sql, 'ys_session_proof' ) ) {
					$GLOBALS['wpdb'] = $other;
				}
			};
		} );
		$check( v069_not_sent( $run['exact'] ) && null !== $run['exact_preflight'] && [] === $other->queries, 'E11r the exact path does not send after the connection changes while the items are read', $zero_detail( $run ) );
		// 連線身分已經不是派送的那一條：明細不算讀到。
		$site              = v069_site( $zero_settings );
		$site->order_items = $zero_rows['home']['items'];
		$fence             = v069_fence( $site );
		$site->before_query = static function ( string $sql, V069_Wpdb $db ): void {
			if ( str_contains( $sql, 'ys_session_proof' ) ) {
				$db->connection_id = '999';
			}
		};
		$run = v069_exact( new EcpayShippingRequester( new $tcat() ), v069_order( 'ys_ec_ecpay_ship_tcat', [ 'order_id' => 91, 'product_amount' => 0, 'payment_method' => '' ] ), $site, $fence, [ v069_signed( v069_tuple( 'SITE-B2C' ), 'YSL069T0001' ) ] );
		$check( v069_not_sent( $run ), 'E11s the exact path does not send after a reconnect while the items are read', v069_brief( $run ) );
	}

	$unexpected = [];
	foreach ( V069_Wpdb::$instances as $instance ) {
		foreach ( $instance->unexpected as $sql ) {
			$unexpected[] = $instance->dbname . ': ' . $sql;
		}
	}
	$check( [] === $unexpected, 'Z every SQL statement issued in this file had a shape the connection double understands', implode( ' | ', array_slice( $unexpected, 0, 3 ) ) );

	echo "\nREGRESSION v069_shipping_exact_effect_contract PASS={$pass} FAIL={$fail}\n";
	if ( $fail > 0 ) {
		echo "Failed:\n";
		foreach ( $failed as $label ) {
			echo "  - {$label}\n";
		}
		exit( 1 );
	}
	exit( 0 );
}
