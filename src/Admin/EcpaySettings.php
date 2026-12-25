<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Payment\EcpayPaymentCatalog;
use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog;
use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
use YangSheep\YSCartEcpay\Support\Settings;

final class EcpaySettings {
	private const NONCE_ACTION = 'ys_cart_ecpay_save_settings';
	private const DEFAULT_TAB = 'api';
	private const PAYMENT_LIST_KEY = 'gateway_enabled_list';
	/** YS CART「供應商管理」頁。綠界關著時設定頁不登記，存檔後回這一頁。 */
	private const PROVIDERS_PAGE = 'ys-ec-providers';
	/** 存檔後帶到供應商管理頁的結果：綠界已停用，或沒有存成的錯誤代碼。 */
	private const DISABLED_ARG = 'ys_ec_ecpay_disabled';
	private const ERROR_ARG = 'ys_ec_ecpay_error';
	private const TABS = [
		'api'         => 'API 設定',
		'payment'     => '金流方式',
		'shipping'    => '物流方式',
		'diagnostics' => '串接資訊',
	];
	/**
	 * alias → method_id。由型錄導出，不維護第二份清單。
	 *
	 * @return array<string,string>
	 */
	private static function payment_gateway_ids(): array {
		return EcpayPaymentCatalog::alias_to_id();
	}

	/**
	 * alias → method_id。由型錄導出，不維護第二份清單。
	 *
	 * @return array<string,string>
	 */
	private static function shipping_method_ids(): array {
		return EcpayShippingCatalog::alias_to_id();
	}

	public static function register(): void {
		add_action( 'admin_post_ys_cart_ecpay_save_settings', [ __CLASS__, 'handle_save' ] );
		add_filter( 'ys_ec_admin_kh_addon_routes', [ __CLASS__, 'kh_addon_routes' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_providers_page_notice' ], 10, 0 );
	}

	/**
	 * 只宣告本外掛已重做的設定頁，不擴張其他頁或 action。
	 * 核心 2.x 不讀此 filter，既有設定頁與儲存管線照舊。
	 *
	 * @param mixed $routes 其他外掛已宣告的頁面；異常輸入當成空集合。
	 * @return array<string,array<string>>
	 */
	public static function kh_addon_routes( $routes ): array {
		if ( ! is_array( $routes ) ) {
			$routes = [];
		}
		$routes['ys-provider-ecpay'] = [ '' ];
		return $routes;
	}

	/** 重做後台頁的能力判定；不按版本號猜測核心，不讓核心 2.x 呼叫不存在的方法。 */
	public static function is_khamba_request(): bool {
		return method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request();
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-cart-ecpay' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION );

		$tab = self::normalize_tab( sanitize_key( wp_unslash( (string) ( $_POST['ys_ec_ecpay_tab'] ?? self::DEFAULT_TAB ) ) ) );
		$provider_enabled = isset( $_POST['ys_ec_ecpay_enabled'] );
		$settings_error   = '';

		if ( 'api' === $tab ) {
			// 🔴 v0.2.16：api tab（provider 開關／HOME family／reuse 開關／三組
			// 憑證）走**單一原子管線**——先計算 desired state（零寫入）、以 provider
			// 維護鎖（與出網 pre-send 共用）圍住 gate 檢查與 commit、任何失敗
			// {existed,value} 全量回滾。不再有「先寫後驗」的出網窗口，也不再有
			// 「多個獨立 handler 各寫各的、一半成功一半失敗」的混合狀態。
			$settings_error = self::apply_api_tab_atomically( $provider_enabled );
		} elseif ( in_array( $tab, [ 'payment', 'shipping' ], true ) ) {
			$settings_error = self::apply_methods_tab_atomically( $tab, $provider_enabled );
		} else {
			$settings_error = self::apply_provider_enabled_atomically( $provider_enabled );
		}

		// 綠界關著時設定頁不登記，回去會是「沒有存取這個頁面的權限」，改回供應商管理頁說明結果。
		// 沒有存成時重讀開關：設定頁開著的期間，店家可能已經在供應商管理停用綠界。
		$closed = '' === $settings_error ? ! $provider_enabled : ! self::is_provider_enabled( true );
		if ( $closed ) {
			$redirect_args = [ 'page' => self::PROVIDERS_PAGE ]
				+ ( '' === $settings_error ? [ self::DISABLED_ARG => '1' ] : [ self::ERROR_ARG => $settings_error ] );
		} else {
			$redirect_args = [
				'page' => 'ys-provider-ecpay',
				'tab'  => $tab,
			];
			if ( '' === $settings_error ) {
				$redirect_args['updated'] = '1';
			} else {
				$redirect_args['settings_error'] = $settings_error;
			}
		}
		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * 存檔後回到供應商管理頁時，在那一頁說明結果（那一頁自己不印通知）。
	 *
	 * YS CART 有右下浮出通知（YSAdminNoticePartial::feedback）時只用它，顯示後會從網址拿掉參數，重新整理不再跳；
	 * 沒有的版本用一般通知。那一頁的「啟用／停用」會把網址上的參數帶回來，所以剛按過（ys_ec_provider_updated）或綠界已經啟用時不印。
	 */
	public static function render_providers_page_notice(): void {
		$query = static fn ( string $key ): string => isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
		if ( self::PROVIDERS_PAGE !== $query( 'page' ) || '' !== $query( 'ys_ec_provider_updated' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$error = $query( self::ERROR_ARG );
		$tone  = 'danger';
		if ( '1' === $query( self::DISABLED_ARG ) ) {
			$tone = 'success';
			$text = __( '綠界設定已儲存，綠界已停用。', 'ys-cart-ecpay' );
		} elseif ( '' === $error ) {
			return;
		} elseif ( str_ends_with( $error, '_rollback_failed' ) || str_starts_with( $error, 'settings_crash_repair_' ) ) {
			$text = __( '綠界設定沒有存完，綠界目前是停用的。請先在這裡啟用綠界，再到綠界設定頁的「API 設定」重新輸入每一組憑證並儲存。', 'ys-cart-ecpay' );
		} else {
			$text = __( '綠界設定沒有儲存，綠界目前是停用的。請先在這裡啟用綠界，再到綠界設定頁重新儲存。', 'ys-cart-ecpay' );
		}
		if ( self::is_provider_enabled() ) {
			return;
		}

		// 中央通知元件會自己跳脫文字；WordPress 通知照原樣輸出，要先跳脫。
		if ( method_exists( YSAdminNoticePartial::class, 'feedback' ) ) {
			YSAdminNoticePartial::feedback( [ 'tone' => $tone, 'text' => $text, 'query_keys' => [ self::DISABLED_ARG, self::ERROR_ARG ] ] );
		} elseif ( method_exists( YSAdminNoticePartial::class, 'render' ) ) {
			YSAdminNoticePartial::render( [
				'tone'            => $tone,
				'text'            => $text,
				'wp_admin_notice' => true,
				'attrs'           => [ 'role' => 'danger' === $tone ? 'alert' : 'status' ],
			] );
		} elseif ( function_exists( 'wp_admin_notice' ) ) {
			wp_admin_notice( esc_html( $text ), [ 'type' => 'danger' === $tone ? 'error' : 'success' ] );
		}
	}

	/**
	 * 某 channel 的 effective signer 指紋（比較用；不含明文金鑰）。
	 *
	 * @param array<string,string|null>|null $pending 寫入前評估用 overlay（見 Settings）
	 * @return array{mid:string, key_fp:string, iv_fp:string, test:bool}|null null=無簽章能力
	 */
	private static function channel_signer_fingerprint( string $channel, ?array $pending = null ): ?array {
		$c = Settings::logistics_credentials_for_channel( $channel, $pending );
		if ( '' === $c['merchant_id'] || '' === $c['hash_key'] || '' === $c['hash_iv'] ) {
			return null;
		}
		return [
			'mid'    => $c['merchant_id'],
			'key_fp' => substr( hash( 'sha256', $c['hash_key'] ), 0, 12 ),
			'iv_fp'  => substr( hash( 'sha256', $c['hash_iv'] ), 0, 12 ),
			'test'   => (bool) $c['test_mode'],
		];
	}

	/**
	 * 🔴 v0.2.16：payment signer 指紋。付款表單（EcpayPaymentClient）以當下 payment
	 * 憑證簽 CMV、回呼（EcpayPaymentController）以當下憑證驗章——payment key
	 * 旋轉對「已簽出未送回的表單」與「未終局的付款 attempt」的破壞力與物流
	 * signer 完全同級，必須在同一個 authority 快照裡。
	 *
	 * @param array<string,string|null>|null $pending
	 * @return array{mid:string, key_fp:string, iv_fp:string, test:bool}|null
	 */
	private static function payment_signer_fingerprint( ?array $pending = null ): ?array {
		$c = Settings::payment_credentials( $pending );
		if ( '' === $c['merchant_id'] || '' === $c['hash_key'] || '' === $c['hash_iv'] ) {
			return null;
		}
		return [
			'mid'    => $c['merchant_id'],
			'key_fp' => substr( hash( 'sha256', $c['hash_key'] ), 0, 12 ),
			'iv_fp'  => substr( hash( 'sha256', $c['hash_iv'] ), 0, 12 ),
			'test'   => (bool) $c['test_mode'],
		];
	}

	/**
	 * 四 channel signer 快照（🔴 含 payment）。$pending 非 null＝「假設這些
	 * 鍵已寫入」的 effective 評估（value null＝row 不存在）——一個 byte 都不落盤。
	 *
	 * @param array<string,string|null>|null $pending
	 * @return array<string, array|null>
	 */
	private static function signer_snapshot( ?array $pending = null ): array {
		return [
			'payment' => self::payment_signer_fingerprint( $pending ),
			'b2c'     => self::channel_signer_fingerprint( 'b2c', $pending ),
			'home'    => self::channel_signer_fingerprint( 'home', $pending ),
			'c2c'     => self::channel_signer_fingerprint( 'c2c', $pending ),
		];
	}

	/**
	 * Read every credential-selector input directly from the settings table.
	 * Core's get_setting() cache is not an authority snapshot for a writer that
	 * may have waited behind another request.
	 *
	 * @return array{ok:bool,overlay:array<string,string|null>,snapshot:array<string,array|null>}
	 */
	private static function signer_snapshot_from_db(): array {
		$keys = array_values( array_unique( array_merge(
			array_values( Settings::PAYMENT_KEYS ),
			array_values( Settings::LOGISTICS_B2C_HOME_KEYS ),
			array_values( Settings::LOGISTICS_C2C_KEYS ),
			array_values( Settings::LOGISTICS_KEYS ),
			array_values( Settings::LOGISTICS_SOURCE_KEYS ),
			[ 'ys_ec_ecpay_logistics_reuse_payment', Settings::HOME_CREDENTIAL_FAMILY, Settings::PAYMENT_MODE ]
		) ) );
		$overlay = [];
		foreach ( $keys as $key ) {
			$probe = Settings::db_probe( $key );
			if ( ! $probe['ok'] ) {
				return [ 'ok' => false, 'overlay' => [], 'snapshot' => [] ];
			}
			$overlay[ $key ] = $probe['existed'] ? $probe['value'] : null;
		}

		return [ 'ok' => true, 'overlay' => $overlay, 'snapshot' => self::signer_snapshot( $overlay ) ];
	}

	/** A crash repair must explicitly replace or clear every credential tuple. */
	private static function full_api_repair_requested(): bool {
		if ( ! array_key_exists( 'ys_ec_ecpay_home_credential_family', $_POST ) ) {
			return false;
		}
		foreach ( [ 'payment', 'logistics_b2c_home', 'logistics_c2c' ] as $prefix ) {
			if ( isset( $_POST[ 'ys_ec_ecpay_' . $prefix . '_clear' ] ) ) {
				continue;
			}
			$merchant = trim( (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $prefix . '_merchant_id' ] ?? '' ) );
			$key      = trim( (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $prefix . '_hash_key' ] ?? '' ) );
			$iv       = trim( (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $prefix . '_hash_iv' ] ?? '' ) );
			if ( '' === $merchant || '' === $key || '' === $iv ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 🔴 v0.2.16 核心管線：api tab 全部設定（provider 開關／HOME family／
	 * reuse／三組憑證）的原子套用。
	 *
	 * 先前的做法是「先寫入→驗證→回滾」：驗證前的窗口裡，並行建單會讀到暫時的新
	 * 簽章並**送出網**，隨後設定又回滾——provider 端從此有一個本地驗不了的
	 * label。現在改為：
	 *
	 *   Phase A  解析 desired state（純計算，零寫入；secret 只加密一次，
	 *            compute 與 commit 用同一 ciphertext）
	 *   Phase B  以 pending overlay 評估 before/after effective signer（零寫入）
	 *   Phase C  取得 provider 維護鎖——出網 pre-send 讀同一把鎖，鎖持有中
	 *            一律拒送（bracket 檢查），寫入窗口內沒有任何簽章請求出網
	 *   金鑰變更由管理員確認頁面上的影響提示；不要求停用方式或清空歷史單據。
	 *   Phase E  commit：每鍵 {existed,value} 備份（DB 直讀）→ fence → 寫入
	 *            ＋DB readback → effective signer 對 after 驗證
	 *   Phase F  任何失敗：**全量**回滾（不早退；原本不存在的 row 用 delete
	 *            恢復 absent 態，不是寫 ''）→ 對 before 驗證 effective signer
	 *
	 * @return string ''＝成功；否則 settings_error code
	 */
	private static function apply_api_tab_atomically( bool $provider_enabled ): string {
		// ── Phase A：desired state（零寫入）──
		$desired = [ Settings::ENABLED => $provider_enabled ? '1' : '0' ];

		// 交易模式：舊表單沒有此欄位＝不變更。只接受**已實作**的模式；未實作的值
		// 一律拒絕整次儲存，不靜默改寫成 redirect——若默默存成別的值，使用者會以為
		// 已經切到站內付／定期定額，實際上付款仍走導轉，那是最糟的失敗形態。
		if ( array_key_exists( Settings::PAYMENT_MODE, $_POST ) ) {
			$mode = is_string( $_POST[ Settings::PAYMENT_MODE ] )
				? sanitize_key( wp_unslash( (string) $_POST[ Settings::PAYMENT_MODE ] ) )
				: '';
			if ( ! in_array( $mode, Settings::IMPLEMENTED_PAYMENT_MODES, true ) ) {
				return 'unsupported_payment_mode';
			}
			$desired[ Settings::PAYMENT_MODE ] = $mode;
		}

		// HOME family：舊表單沒有此欄位＝不變更，不是切回預設。
		if ( array_key_exists( 'ys_ec_ecpay_home_credential_family', $_POST ) ) {
			$family = Settings::normalize_home_credential_family(
				sanitize_key( wp_unslash( (string) $_POST['ys_ec_ecpay_home_credential_family'] ) )
			);
			if ( '' === $family ) {
				return 'invalid_home_credential_family';
			}
			$desired[ Settings::HOME_CREDENTIAL_FAMILY ] = $family;
		}

		$source_modes = [];
		foreach ( Settings::LOGISTICS_SOURCE_KEYS as $family => $key ) {
			if ( ! array_key_exists( $key, $_POST ) ) {
				continue;
			}
			$mode = is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
			if ( ! in_array( $mode, [ 'disabled', 'payment', 'separate', 'legacy' ], true ) ) {
				return 'invalid_logistics_source';
			}
			$source_modes[ 'logistics_' . $family ] = $mode;
			if ( 'legacy' !== $mode ) {
				$desired[ $key ] = $mode;
			}
		}
		// New forms choose each family separately. Preserve the old switch for
		// families still using legacy resolution; old forms keep their behavior.
		if ( [] === $source_modes || array_key_exists( 'ys_ec_ecpay_logistics_reuse_payment', $_POST ) ) {
			$desired['ys_ec_ecpay_logistics_reuse_payment'] = isset( $_POST['ys_ec_ecpay_logistics_reuse_payment'] ) ? '1' : '0';
		}

		try {
			foreach ( [
				'payment'            => Settings::PAYMENT_KEYS,
				'logistics_b2c_home' => Settings::LOGISTICS_B2C_HOME_KEYS,
				'logistics_c2c'      => Settings::LOGISTICS_C2C_KEYS,
			] as $prefix => $keys ) {
				if ( isset( $source_modes[ $prefix ] ) && 'separate' !== $source_modes[ $prefix ] ) {
					continue; // Hidden group inputs cannot erase or replace saved credentials.
				}
				$desired += self::desired_credentials_group( $prefix, $keys );
			}
		} catch ( \RuntimeException $e ) {
			return 'secret_encrypt_failed'; // 加密能力缺失＝一個 byte 都還沒寫，安全中止。
		}

		$full_repair = self::full_api_repair_requested();

		// ── Phase B：writer lease（readers＝所有簽章/驗章操作；activeReader 存在
		// 時 acquire 讓步——真互斥，不是唯讀檢查）──
		$owner = ProviderMaintenanceLock::acquire();
		if ( null === $owner ) {
			return 'settings_maintenance_lock_unavailable';
		}
		$release_owner = true;
		try {
			$repair_required = ProviderMaintenanceLock::crashed_flag_present();
			if ( $repair_required && ! $full_repair ) {
				return 'settings_crash_repair_requires_full_credentials';
			}
			$lifecycle = self::lifecycle_provider_settings_desired( $provider_enabled );
			if ( ! $lifecycle['ok'] ) {
				return 'settings_state_read_failed';
			}
			$desired     = array_replace( $desired, $lifecycle['desired'] );
			$methods_cas = self::methods_cas_for( $desired, $lifecycle['ops'] );

			// Re-read and filter only after ownership. Another settings request may
			// have committed while this request was parsing/encrypting POST values.
			$before_state = self::signer_snapshot_from_db();
			if ( ! $before_state['ok'] ) {
				return 'settings_state_read_failed';
			}
			$before = $before_state['snapshot'];
			$backup = [];
			foreach ( $desired as $key => $value ) {
				if ( isset( $methods_cas[ $key ] ) ) {
					continue; // 方式狀態交核心條件寫入，不整份比對、不備份。
				}
				$probe = Settings::db_probe( $key );
				if ( ! $probe['ok'] ) {
					return 'settings_state_read_failed';
				}
				if ( ! $repair_required && $probe['existed'] && $probe['value'] === $value ) {
					unset( $desired[ $key ] );
					continue;
				}
				$backup[ $key ] = [ 'existed' => $probe['existed'], 'value' => $probe['value'] ];
			}
			if ( [] === $desired ) {
				return '';
			}
			$after_overlay = $before_state['overlay'];
			foreach ( $desired as $key => $value ) {
				$after_overlay[ $key ] = $value;
			}
			$after = self::signer_snapshot( $after_overlay );

			// ── Phase E：commit（{existed,value} 備份→fence→寫入＋DB readback）──
			// Core L1/L2/L3 lifecycle rows are in $desired as ordinary verified rows,
			// so partial initialization cannot hide behind Core's void setters.
			$commit_failed = false;
			$cas_written   = [];
			foreach ( $desired as $key => $value ) {
				if ( isset( $methods_cas[ $key ] ) ) {
					$written = ProviderMaintenanceLock::fence( $owner ) ? self::commit_methods_state_cas( $methods_cas[ $key ] ) : null;
					if ( null === $written ) {
						$commit_failed = true;
						break;
					}
					$cas_written[ $key ] = $written;
					continue;
				}
				$probe = null;
				if ( ! ProviderMaintenanceLock::fence( $owner )
					|| ! Settings::update( $key, $value )
					|| ! ( $probe = Settings::db_probe( $key ) )['ok']
					|| ! $probe['existed']
					|| $probe['value'] !== $value ) {
					$commit_failed = true;
					break;
				}
			}
			// commit 後的 effective 驗證：DB 已逐鍵 readback，這裡驗 resolver 對
			// committed 狀態的讀取＝pending 計算（防 resolver/overlay 語意漂移）。
			if ( ! $commit_failed ) {
				$committed = self::signer_snapshot_from_db();
				if ( ! $committed['ok'] || $committed['snapshot'] !== $after ) {
					$commit_failed = true;
				}
			}

			if ( ! $commit_failed ) {
				if ( ProviderMaintenanceLock::fence( $owner )
					&& ( ! $repair_required || ProviderMaintenanceLock::clear_crashed_flag( $owner ) )
					&& ProviderMaintenanceLock::fence( $owner ) ) {
					return '';
				}
				$commit_failed = true;
			}

			// ── Phase F：全量回滾（掃完全部鍵，不因單鍵失敗早退；方式狀態是條件回滾）──
			$rollback_failed = ! self::rollback_methods_cas_writes( $cas_written, $methods_cas, $owner );
			foreach ( $backup as $key => $orig ) {
				if ( ! ProviderMaintenanceLock::fence( $owner ) ) {
					$rollback_failed = true;
					continue; // ownership 已丟：不得回寫覆蓋新 writer。
				} elseif ( $orig['existed'] ) {
					$restored = Settings::update( $key, $orig['value'] );
					$probe    = Settings::db_probe( $key );
					$restored = $restored && $probe['ok'] && $probe['existed'] && $probe['value'] === $orig['value'];
				} else {
					$restored = Settings::delete( $key );
					$probe    = Settings::db_probe( $key );
					$restored = $restored && $probe['ok'] && ! $probe['existed'];
				}
				if ( ! $restored ) {
					$rollback_failed = true; // 記下，繼續掃剩餘鍵——不留 NEWKEY|OLDIV 混合 tuple。
				}
			}
			// 回滾後 effective 驗證：core 2.56.12 無 cache 失效 API，get() 在本
			// request 內可能仍回 commit 時的快取值——一律以「backup overlay」評估
			// （overlay 只蓋被本次寫過的鍵，其餘鍵 cache 與 DB 一致）。
			$restored_state = self::signer_snapshot_from_db();
			if ( $rollback_failed || ! $restored_state['ok'] || $restored_state['snapshot'] !== $before ) {
				if ( ! ProviderMaintenanceLock::mark_crashed( $owner ) ) {
					$release_owner = false; // keep the writer row as the last fail-closed sentinel.
				}
				return 'signer_gate_rollback_failed';
			}
			if ( $repair_required && ! ProviderMaintenanceLock::mark_crashed( $owner ) ) {
				$release_owner = false;
			}

			return 'settings_commit_failed_rolled_back';
		} finally {
			if ( $release_owner ) {
				ProviderMaintenanceLock::release( $owner );
			}
		}
	}

	/**
	 * 一組憑證的 desired 值（純計算，零寫入）。
	 *
	 * 「清除此組憑證」勾選＝整組四鍵清空、忽略同組其他輸入（secret 空白＝保留的
	 * 慣例讓已填過的站永遠清不空）。secret 有輸入才加密（一次），空白＝保留現值
	 * （key 不出現在 desired）。
	 *
	 * @param array<string,string> $keys
	 * @return array<string,string>
	 * @throws \RuntimeException 加密能力缺失
	 */
	private static function desired_credentials_group( string $prefix, array $keys ): array {
		if ( isset( $_POST[ 'ys_ec_ecpay_' . $prefix . '_clear' ] ) ) {
			$cleared = [
				$keys['test_mode']   => '',
				$keys['merchant_id'] => '',
				$keys['hash_key']    => '',
				$keys['hash_iv']     => '',
			];
			if ( isset( $keys['credit_check_code'] ) ) {
				// v0.3.0：清空 payment 憑證時一併清查詢檢查碼——留下孤兒檢查碼
				// 會讓下一組憑證誤用上一個商店的 CheckCode 打查詢端點。
				$cleared[ $keys['credit_check_code'] ] = '';
			}
			return $cleared;
		}

		// 執行環境：重做頁是並排兩個選項，選「正式環境」會送出 '0'，所以看送來的值、不看有沒有送：
		// 只有剛好是字串 '1' 存測試；'0'、沒送（舊頁的勾選框沒勾就不會送）、陣列或其他字都存正式。存值格式 '1'／'0' 不變。
		// 直接比對、不先 trim 也不先 sanitize_text_field：那兩者會去掉頭尾空白，' 1'、'1 ' 會被當成 '1' 存成測試。
		$test_mode = $_POST[ 'ys_ec_ecpay_' . $prefix . '_test_mode' ] ?? null;
		$out       = [
			$keys['test_mode']   => is_string( $test_mode ) && '1' === wp_unslash( $test_mode ) ? '1' : '0',
			$keys['merchant_id'] => sanitize_text_field( wp_unslash( (string) ( $_POST[ 'ys_ec_ecpay_' . $prefix . '_merchant_id' ] ?? '' ) ) ),
		];
		foreach ( [ 'hash_key', 'hash_iv', 'credit_check_code' ] as $secret_key ) {
			if ( ! isset( $keys[ $secret_key ] ) ) {
				continue; // logistics 群組無 credit_check_code
			}
			$raw = trim( (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $prefix . '_' . $secret_key ] ?? '' ) );
			if ( '' !== $raw ) {
				$out[ $keys[ $secret_key ] ] = Settings::encrypt_secret( $raw );
			}
		}

		return $out;
	}

	/**
	 * @param array<int,string>      $aliases
	 * @param array<int,string>|null $allowed 實際獲准啟用的 alias；null 表示照勾選存。
	 */
	private static function save_method_switches( array $aliases, ?array $allowed = null ): void {
		foreach ( $aliases as $alias ) {
			$setting_key = Settings::method_key( $alias );
			if ( '' === $setting_key ) {
				continue;
			}

			$checked = isset( $_POST[ 'ys_ec_ecpay_' . $alias . '_enabled' ] );
			$enabled = null === $allowed ? $checked : in_array( $alias, $allowed, true );

			Settings::update( $setting_key, $enabled ? '1' : '0' );
		}
	}

	/**
	 * 存每個物流方式的專屬設定。
	 *
	 * 🔴 C2C 的退貨門市**每個方式一把 key**。舊版全部共用一個隱藏設定，而且後台
	 * 根本沒有輸入欄位——業主無從填起，送單必然失敗；就算手動塞進資料庫，全家的
	 * 退貨門市也會被 7-ELEVEN 拿去用。
	 */
	private static function save_shipping_method_options(): void {
		foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
			$alias = (string) $descriptor['alias'];

			if ( true === $descriptor['supports_return_store'] ) {
				$option = (string) $descriptor['return_store_option'];
				if ( '' !== $option ) {
					Settings::update(
						$option,
						sanitize_text_field( wp_unslash( (string) ( $_POST[ 'ys_ec_ecpay_' . $alias . '_return_store_id' ] ?? '' ) ) )
					);
				}
			}

			if ( true === $descriptor['requires_goods_weight'] ) {
				$raw    = (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $alias . '_goods_weight' ] ?? '' );
				$weight = (float) $raw;

				// 🔴 超過上限**不 clamp**。悄悄把 25 公斤存成 20 公斤，業主看到的是
				// 一個他沒填的數字，而送出去的是一張運費算錯、到門市才被退的單。
				// 超出範圍就當沒填（該方式因此無法啟用，錯誤是看得見的）。
				$valid = $weight > 0.0 && $weight <= 20.0;

				Settings::update(
					'shipping_' . $method_id . '_goods_weight',
					$valid ? number_format( $weight, 3, '.', '' ) : ''
				);
			}
		}
	}

	/**
	 * 勾選了、而且**設定完整**因此真的可以啟用的 alias。
	 *
	 * 沒填重量的郵局擋下來：讓它「開著但送不出」是最糟的狀態——後台看起來是好的，
	 * 顧客選得到，錯誤要到出貨那天才出現。
	 *
	 * 🔴 退貨門市**不在這裡**。官方規格是選填（未設定時退回原寄件門市），把它當
	 * 必填會讓一個完全合法的設定被判定成「未設定完成」而無法啟用。
	 *
	 * @param array<int,string> $aliases
	 * @return array<int,string>
	 */
	private static function selectable_aliases( array $aliases ): array {
		$out = [];
		foreach ( $aliases as $alias ) {
			if ( ! isset( $_POST[ 'ys_ec_ecpay_' . $alias . '_enabled' ] ) ) {
				continue;
			}

			$descriptor = EcpayShippingCatalog::get_by_alias( $alias );
			if ( null === $descriptor ) {
				continue;
			}

			if ( true === $descriptor['requires_goods_weight']
				&& (float) Settings::get( 'shipping_' . (string) $descriptor['method_id'] . '_goods_weight', '0' ) <= 0.0 ) {
				continue;
			}

			$out[] = $alias;
		}

		return $out;
	}

	private static function save_sender_fields(): void {
		foreach ( Settings::SENDER_KEYS as $alias => $setting_key ) {
			$value = sanitize_text_field( wp_unslash( (string) ( $_POST[ 'ys_ec_ecpay_sender_' . $alias ] ?? '' ) ) );
			Settings::update( $setting_key, $value );
		}
	}

	/**
	 * @param array<int,string>    $aliases
	 * @param array<string,string> $ids
	 * @return array<int,string>
	 */
	private static function selected_ids_from_post( array $aliases, array $ids ): array {
		$selected = [];
		foreach ( $aliases as $alias ) {
			$id = $ids[ $alias ] ?? '';
			if ( '' !== $id && isset( $_POST[ 'ys_ec_ecpay_' . $alias . '_enabled' ] ) ) {
				$selected[] = $id;
			}
		}

		return $selected;
	}

	/**
	 * Keep YS CART's legacy gateway visibility list in sync when it exists.
	 *
	 * @deprecated Use apply_methods_tab_atomically() for settings saves.
	 * @param array<int,string> $selected_ids
	 */
	private static function sync_gateway_enabled_list( array $selected_ids ): void {
		self::sync_enabled_list( 'gateway_enabled_list', array_values( self::payment_gateway_ids() ), $selected_ids );
	}

	/**
	 * Keep YS CART's legacy shipping visibility list in sync when it exists.
	 *
	 * @deprecated Use apply_methods_tab_atomically() for settings saves.
	 * @param array<int,string> $selected_ids
	 */
	private static function sync_shipping_enabled_list( array $selected_ids ): void {
		self::sync_enabled_list( 'ys_ec_shipping_enabled_list', array_values( self::shipping_method_ids() ), $selected_ids );
	}

	/**
	 * @deprecated Use apply_methods_tab_atomically() for settings saves.
	 * @param array<int,string> $owned_ids
	 * @param array<int,string> $selected_ids
	 */
	private static function sync_enabled_list( string $setting_key, array $owned_ids, array $selected_ids ): void {
		$list = self::enabled_list_setting_desired( $setting_key, $owned_ids, $selected_ids );
		if ( isset( $list['desired'][ $setting_key ] ) ) {
			Settings::update( $setting_key, $list['desired'][ $setting_key ] );
		}
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-cart-ecpay' ), 403 );
		}

		$settings     = self::settings_for_render();
		$nonce_action = self::NONCE_ACTION;
		wp_enqueue_script( 'ys-cart-ecpay-admin-settings', YS_CART_ECPAY_URL . 'assets/js/admin-settings.js', [], YS_CART_ECPAY_VERSION, true );
		$kh = self::is_khamba_request();
		if ( $kh && 'api' === $settings['tab'] ) {
			wp_enqueue_script( 'ys-cart-ecpay-admin-settings-kh', YS_CART_ECPAY_URL . 'assets/js/ys-ecpay-admin-settings-kh.js', [], YS_CART_ECPAY_VERSION, true );
		}

		if ( class_exists( YSAdminApp::class ) ) {
			YSAdminApp::open( '綠界 ECPay 設定', '金物流 / 綠界', [
				[
					'label'   => __( '儲存設定', 'ys-cart-ecpay' ),
					'variant' => 'primary',
					'element' => 'button',
					'type'    => 'submit',
					'form'    => 'ys-cart-ecpay-settings-form',
					'size'    => 'sm',
				],
			] );
		}

		if ( ! is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			$text = __( '編號統一需要核心 3.0.6，目前沿用舊格式。', 'ys-cart-ecpay' );
			if ( is_callable( [ YSAdminTextPartial::class, 'render' ] ) ) {
				YSAdminTextPartial::render( [ 'text' => $text, 'tag' => 'p', 'tone' => 'muted' ] );
			} else {
				echo '<p class="description">' . esc_html( $text ) . '</p>';
			}
		}

		$template = YS_CART_ECPAY_DIR . ( $kh ? 'templates/admin/ecpay-settings-kh.php' : 'templates/admin/ecpay-settings.php' );
		if ( is_readable( $template ) ) {
			include $template;
		} elseif ( $kh ) {
			\YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial::render( [ 'text' => __( '找不到綠界設定頁的檔案，設定內容沒有顯示。請重新安裝綠界外掛（YS CART - ECPay）。', 'ys-cart-ecpay' ), 'tone' => 'danger', 'attrs' => [ 'role' => 'alert' ] ] );
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( '找不到綠界設定頁的檔案，設定內容沒有顯示。請重新安裝綠界外掛（YS CART - ECPay）。', 'ys-cart-ecpay' ) . '</p></div>';
		}

		if ( class_exists( YSAdminApp::class ) ) {
			YSAdminApp::close();
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function settings_for_render(): array {
		$tab = self::normalize_tab( sanitize_key( wp_unslash( (string) ( $_GET['tab'] ?? self::DEFAULT_TAB ) ) ) );
		$out = [
			'enabled'               => self::is_provider_enabled(),
			'tab'                   => $tab,
			'tabs'                  => self::TABS,
			'page_url'              => admin_url( 'admin.php?page=ys-provider-ecpay' ),
			'shipping_settings_url' => admin_url( 'admin.php?page=ys-ec-shipping' ),
			'callback_urls'         => [
				'payment_notify'   => rest_url( 'ys-ecommerce/v1/ecpay/notify' ),
				'payment_info'     => rest_url( 'ys-ecommerce/v1/ecpay/payment-info' ),
				'payment_return'   => rest_url( 'ys-ecommerce/v1/ecpay/return' ),
				'store_callback'   => rest_url( 'ys-ecommerce/v1/ecpay/store-callback' ),
				'logistics_notify' => rest_url( 'ys-ecommerce/v1/ecpay/logistics-notify' ),
				'store_map'        => rest_url( 'ys-ecommerce-headless/v1/stores/ecpay/map-url' ),
			],
			// 金流方式清單、標籤、ChoosePayment、開通說明與最低金額——全部由型錄導出。
			'payment_methods'       => EcpayPaymentCatalog::admin_rows(),
			// 物流方式清單、通路、溫層、是否需要退貨門市——全部由型錄導出。
			'shipping_methods'      => EcpayShippingCatalog::admin_rows(),
		];

		// 每個方式的專屬設定目前值（後台必須讀得回來，否則存了等於沒存）。
		foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
			$alias = (string) $descriptor['alias'];

			if ( true === $descriptor['supports_return_store'] ) {
				$out['shipping_methods'][ $alias ]['return_store_id'] =
					(string) Settings::get( (string) $descriptor['return_store_option'], '' );
			}

			if ( true === $descriptor['requires_goods_weight'] ) {
				$out['shipping_methods'][ $alias ]['goods_weight'] =
					(string) Settings::get( 'shipping_' . $method_id . '_goods_weight', '' );
			}
		}

		foreach ( [
			'payment'            => Settings::PAYMENT_KEYS,
			'logistics_b2c_home' => Settings::LOGISTICS_B2C_HOME_KEYS,
			'logistics_c2c'      => Settings::LOGISTICS_C2C_KEYS,
		] as $prefix => $keys ) {
			$out[ $prefix . '_test_mode' ]       = '1' === (string) Settings::get( $keys['test_mode'], '1' );
			$out[ $prefix . '_merchant_id' ]     = (string) Settings::get( $keys['merchant_id'], '' );
			$out[ $prefix . '_hash_key_is_set' ] = '' !== (string) Settings::get( $keys['hash_key'], '' );
			$out[ $prefix . '_hash_iv_is_set' ]  = '' !== (string) Settings::get( $keys['hash_iv'], '' );
			if ( isset( $keys['credit_check_code'] ) ) {
				// v0.3.0：商家檢查碼 CreditCheckCode（僅 payment 群組有；綠界官方名稱，選填）
				$out[ $prefix . '_credit_check_code_is_set' ] = '' !== (string) Settings::get( $keys['credit_check_code'], '' );
			}
		}
		$out['logistics_reuse_payment'] = Settings::payment_reuse_enabled();
		$out['legacy_logistics_credentials_present'] = '' !== (string) Settings::get( Settings::LOGISTICS_KEYS['merchant_id'], '' )
			|| '' !== (string) Settings::get( Settings::LOGISTICS_KEYS['hash_key'], '' )
			|| '' !== (string) Settings::get( Settings::LOGISTICS_KEYS['hash_iv'], '' );
		$out['home_credential_family'] = Settings::home_credential_family();
		$out['payment_mode']          = Settings::payment_mode();
		$out['payment_modes_implemented'] = Settings::IMPLEMENTED_PAYMENT_MODES;
		// 分期期數（後台必須讀得回來，否則存了等於沒存）。
		$out['credit_installment_periods']         = Settings::credit_installment_periods();
		$out['credit_installment_periods_allowed'] = Settings::ALLOWED_CREDIT_INSTALLMENTS;
		foreach ( Settings::LOGISTICS_SOURCE_KEYS as $family => $key ) {
			$out[ 'logistics_' . $family . '_source_mode' ] = self::logistics_source_for_render( $family, $out );
		}

		$payment_list = self::payment_enabled_list_state();
		$out['payment_list_error'] = $payment_list['error'];
		$gateway_enabled_list  = array_filter( array_map( 'sanitize_key', $payment_list['list'] ?? [] ) );
		$shipping_enabled_list = self::read_enabled_list( 'ys_ec_shipping_enabled_list' );
		$shipping_ids          = self::shipping_method_ids();
		$payment_ids           = self::payment_gateway_ids();
		$payment_state         = json_decode( (string) Settings::get( 'ys_methods_payment_state', '' ), true );
		foreach ( Settings::method_keys() as $alias => $setting_key ) {
			$enabled = '1' === (string) Settings::get( $setting_key, '0' );
			if ( isset( $payment_ids[ $alias ] ) && [] !== $gateway_enabled_list ) {
				$enabled = $enabled && in_array( $payment_ids[ $alias ], $gateway_enabled_list, true );
			}
			if ( isset( $payment_ids[ $alias ] ) ) {
				// 關掉的方式留著自己的開關（見 apply_methods_tab_atomically()），所以也要看 YS CART 的方式開關；付款方式全關時清單是空的，只看清單分不出來。
				$row     = is_array( $payment_state ) ? ( $payment_state[ $payment_ids[ $alias ] ] ?? null ) : null;
				$enabled = $enabled && ( ! is_array( $row ) || ! array_key_exists( 'enabled', $row ) || filter_var( $row['enabled'], FILTER_VALIDATE_BOOLEAN ) );
			}
			if ( isset( $shipping_ids[ $alias ] ) && null !== $shipping_enabled_list ) {
				$enabled = $enabled && in_array( $shipping_ids[ $alias ], $shipping_enabled_list, true );
			}
			$out[ $alias . '_enabled' ] = $enabled;
		}

		foreach ( Settings::SENDER_KEYS as $alias => $setting_key ) {
			$out[ 'sender_' . $alias ] = (string) Settings::get( $setting_key, '' );
		}

		return $out;
	}

	/** Show an equivalent choice without silently activating an old ambiguous tuple. */
	private static function logistics_source_for_render( string $family, array $settings ): string {
		$mode = Settings::logistics_source_mode( $family );
		if ( null !== $mode ) {
			return '' === $mode ? 'legacy' : $mode;
		}
		$prefix = 'logistics_' . $family;
		$started = '' !== $settings[ $prefix . '_merchant_id' ]
			|| $settings[ $prefix . '_hash_key_is_set' ] || $settings[ $prefix . '_hash_iv_is_set' ];
		if ( $started ) {
			$effective = Settings::logistics_credentials_for_channel( 'c2c' === $family ? 'c2c' : 'b2c' );
			return '' !== $effective['merchant_id'] && '' !== $effective['hash_key'] && '' !== $effective['hash_iv']
				? 'separate' : 'legacy';
		}
		if ( $settings['legacy_logistics_credentials_present'] ) {
			return 'legacy';
		}
		$other = 'logistics_' . ( 'c2c' === $family ? 'b2c_home' : 'c2c' );
		$other_started = '' !== $settings[ $other . '_merchant_id' ]
			|| $settings[ $other . '_hash_key_is_set' ] || $settings[ $other . '_hash_iv_is_set' ];
		return $settings['logistics_reuse_payment'] && ! $other_started ? 'payment' : 'disabled';
	}

	private static function normalize_tab( string $tab ): string {
		return array_key_exists( $tab, self::TABS ) ? $tab : self::DEFAULT_TAB;
	}

	private static function is_provider_enabled( bool $fresh = false ): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled( 'ys_ecpay', Plugin::manifest(), $fresh );
		}

		return '1' === (string) Settings::get( Settings::ENABLED, '0' );
	}

	/**
	 * ops：方式狀態鍵 → 這次對它的變更（domain 與 methods_state_after() 的步驟）。核心 3.0.4 起改用這份變更在條件寫入裡
	 * 套到最新值上（見 methods_cas_for()）；desired 裡的整份值只給舊核心照舊寫。
	 *
	 * @return array{ok:bool,desired:array<string,string>,ops:array<string,array{domain:string,ops:list<array>}>}
	 */
	private static function lifecycle_provider_settings_desired( bool $enabled ): array {
		if ( ! class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return [ 'ok' => true, 'desired' => [], 'ops' => [] ];
		}
		try {
			$manifest = Plugin::manifest();
		} catch ( \Throwable $e ) {
			return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
		}
		if ( ! is_array( $manifest ) ) {
			return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
		}

		$desired = [ 'ys_provider_ys_ecpay_enabled' => $enabled ? '1' : '0' ];
		if ( ! $enabled ) {
			return [ 'ok' => true, 'desired' => $desired, 'ops' => [] ];
		}

		$domains = $manifest['domains'] ?? [];
		if ( ! is_array( $domains ) ) {
			return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
		}
		$ops = [];
		foreach ( $domains as $domain ) {
			$domain = sanitize_key( (string) $domain );
			if ( '' === $domain ) {
				continue;
			}
			$capability_key = 'ys_capability_ys_ecpay_' . $domain . '_enabled';
			$capability = Settings::db_probe( $capability_key );
			if ( ! $capability['ok'] ) {
				return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
			}
			if ( ! $capability['existed'] ) {
				$desired[ $capability_key ] = '1';
			}

			$items = $manifest['capabilities'][ $domain ]['methods'] ?? [];
			if ( ! is_array( $items ) || [] === $items ) {
				continue;
			}
			$method_ids = [];
			foreach ( $items as $item ) {
				$id = is_array( $item ) ? sanitize_key( (string) ( $item['id'] ?? '' ) ) : '';
				if ( '' !== $id ) {
					$method_ids[] = $id;
				}
			}
			if ( [] === $method_ids ) {
				continue;
			}

			$methods_key = 'ys_methods_' . $domain . '_state';
			$init        = [ 'init', array_values( array_unique( $method_ids ) ) ];
			$ops[ $methods_key ] = [ 'domain' => $domain, 'ops' => [ $init ] ];
			$probe       = Settings::db_probe( $methods_key );
			if ( ! $probe['ok'] ) {
				return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
			}
			$state = $probe['existed'] ? json_decode( $probe['value'], true ) : [];
			$state = is_array( $state ) ? $state : [];
			$next  = self::methods_state_after( $state, [ $init ] );
			if ( $next !== $state ) {
				$encoded = wp_json_encode( $next );
				if ( ! is_string( $encoded ) ) {
					return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
				}
				$desired[ $methods_key ] = $encoded;
			}
		}

		return [ 'ok' => true, 'desired' => $desired, 'ops' => $ops ];
	}

	/** @return array{ok:bool,desired:array<string,string>,ops:array<string,array{domain:string,ops:list<array>}>} */
	private static function lifecycle_methods_setting_desired(
		string $domain,
		array $owned_ids_by_alias,
		array $selected_ids,
		array $pending
	): array {
		if ( ! class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return [ 'ok' => true, 'desired' => [], 'ops' => [] ];
		}
		$domain      = sanitize_key( $domain );
		$methods_key = 'ys_methods_' . $domain . '_state';
		if ( array_key_exists( $methods_key, $pending ) ) {
			$raw = (string) $pending[ $methods_key ];
		} else {
			$probe = Settings::db_probe( $methods_key );
			if ( ! $probe['ok'] ) {
				return [ 'ok' => false, 'desired' => [], 'ops' => [] ];
			}
			$raw = $probe['existed'] ? $probe['value'] : '';
		}
		$state        = json_decode( $raw, true );
		$state        = is_array( $state ) ? $state : [];
		$owned_ids    = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_values( $owned_ids_by_alias ) ) ) ) );
		$selected_ids = array_values( array_unique( array_filter( array_map( 'sanitize_key', $selected_ids ) ) ) );
		$own          = [ 'own', $owned_ids, $selected_ids ];
		$encoded      = wp_json_encode( self::methods_state_after( $state, [ $own ] ) );
		return is_string( $encoded )
			? [ 'ok' => true, 'desired' => [ $methods_key => $encoded ], 'ops' => [ $methods_key => [ 'domain' => $domain, 'ops' => [ $own ] ] ] ]
			: [ 'ok' => false, 'desired' => [], 'ops' => [] ];
	}

	/**
	 * 方式狀態的變更（純計算，只看傳入的 state）。舊核心拿它算整份要寫的值；3.0.4 核心在條件寫入裡套到最新值上，
	 * 被並行提交搶先時在勝方的值上再算一次。
	 *
	 * - init（開啟綠界）：manifest 宣告、還沒有列的方式補成「開、接在既有最大順序後」；有列沒有 provider_id 才補。
	 * - own（方式頁）：這次負責的方式沒有列就接在最大順序後；enabled 照勾選，provider_id 寫綠界。其他列與欄位不碰。
	 *
	 * @param array<string,mixed> $state
	 * @param list<array>         $ops [ 'init', ids ]｜[ 'own', owned_ids, selected_ids ]
	 * @return array<string,mixed>
	 */
	private static function methods_state_after( array $state, array $ops ): array {
		foreach ( $ops as $op ) {
			$order = 0;
			foreach ( $state as $row ) {
				if ( is_array( $row ) && isset( $row['order'] ) ) {
					$order = max( $order, (int) $row['order'] + 1 );
				}
			}
			if ( 'init' === $op[0] ) {
				foreach ( $op[1] as $method_id ) {
					if ( ! isset( $state[ $method_id ] ) || ! is_array( $state[ $method_id ] ) ) {
						$state[ $method_id ] = [ 'enabled' => true, 'order' => $order++, 'provider_id' => 'ys_ecpay' ];
					} elseif ( ! isset( $state[ $method_id ]['provider_id'] ) ) {
						$state[ $method_id ]['provider_id'] = 'ys_ecpay';
					}
				}
				continue;
			}
			foreach ( $op[1] as $method_id ) {
				if ( ! isset( $state[ $method_id ] ) || ! is_array( $state[ $method_id ] ) ) {
					$state[ $method_id ] = [ 'order' => $order++ ];
				}
				$state[ $method_id ]['enabled']     = in_array( $method_id, $op[2], true );
				$state[ $method_id ]['provider_id'] = 'ys_ecpay';
			}
		}
		return $state;
	}

	/**
	 * @param array<string,array{domain:string,ops:list<array>}> $into
	 * @param array<string,array{domain:string,ops:list<array>}> $more
	 * @return array<string,array{domain:string,ops:list<array>}>
	 */
	private static function merge_methods_ops( array $into, array $more ): array {
		foreach ( $more as $key => $spec ) {
			if ( isset( $into[ $key ] ) ) {
				$into[ $key ]['ops'] = array_merge( $into[ $key ]['ops'], $spec['ops'] );
			} else {
				$into[ $key ] = $spec;
			}
		}
		return $into;
	}

	/**
	 * 方式狀態是各供應商與核心付款設定頁共用的一列。綠界以前拿讀到的
	 * 快照整份寫回、回滾也整份寫回，會蓋掉同時間別的請求的變更。核心有 mutate_methods_state()（3.0.4 起）時，這次要寫的方式狀態鍵
	 * 改交它條件寫入：只套本次的變更（methods_state_after()），回傳 false＝存檔失敗。舊核心沒有這個 API，回空陣列＝照舊整份寫。
	 *
	 * @param array<string,string>                               $desired
	 * @param array<string,array{domain:string,ops:list<array>}> $ops
	 * @return array<string,array{domain:string,ops:list<array>}>
	 */
	private static function methods_cas_for( array $desired, array $ops ): array {
		if ( ! method_exists( 'YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState', 'mutate_methods_state' ) ) {
			return [];
		}
		return array_intersect_key( $ops, $desired );
	}

	/**
	 * 交核心條件寫入一份方式狀態。成功回這次實際改到的列（改前、改後；沒有變更＝空陣列），給條件回滾用；失敗回 null。
	 *
	 * @param array{domain:string,ops:list<array>} $spec
	 * @return array<string,array{existed:bool,before:mixed,after:array<string,mixed>}>|null
	 */
	private static function commit_methods_state_cas( array $spec ): ?array {
		$changes = [];
		$ok      = \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::mutate_methods_state(
			(string) $spec['domain'],
			static function ( array $state ) use ( $spec, &$changes ): array {
				// 核心被搶先時會在勝方的值上再呼叫一次：每次都從傳入的 state 重算。
				$next    = self::methods_state_after( $state, $spec['ops'] );
				$changes = [];
				foreach ( $next as $id => $row ) {
					if ( is_array( $row ) && ( $state[ $id ] ?? null ) !== $row ) {
						$changes[ $id ] = [ 'existed' => array_key_exists( $id, $state ), 'before' => $state[ $id ] ?? null, 'after' => $row ];
					}
				}
				return $next;
			}
		);
		return true === $ok ? $changes : null;
	}

	/**
	 * 條件回滾：只撤回這次寫上去、之後沒被別人改過的欄位（這次補上的列，之後沒人碰過才刪）。別人後來的變更照留。
	 * 回滾本身也走核心條件寫入；回 false＝回滾失敗。呼叫前要先確認仍持有維護鎖。
	 *
	 * @param array<string,array{existed:bool,before:mixed,after:array<string,mixed>}> $changes
	 */
	private static function rollback_methods_state_cas( string $domain, array $changes ): bool {
		if ( [] === $changes ) {
			return true;
		}
		return true === \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::mutate_methods_state(
			$domain,
			static function ( array $state ) use ( $changes ): array {
				foreach ( $changes as $id => $change ) {
					$current = $state[ $id ] ?? null;
					if ( ! is_array( $change['before'] ) ) {
						if ( $current === $change['after'] ) {
							if ( $change['existed'] ) {
								$state[ $id ] = $change['before'];
							} else {
								unset( $state[ $id ] );
							}
						}
						continue;
					}
					if ( ! is_array( $current ) ) {
						continue;
					}
					foreach ( $change['after'] as $field => $value ) {
						$had = array_key_exists( $field, $change['before'] );
						if ( ( $had && $change['before'][ $field ] === $value )
							|| ! array_key_exists( $field, $current ) || $current[ $field ] !== $value ) {
							continue;
						}
						if ( $had ) {
							$current[ $field ] = $change['before'][ $field ];
						} else {
							unset( $current[ $field ] );
						}
					}
					$state[ $id ] = $current;
				}
				return $state;
			}
		);
	}

	/**
	 * 撤回這次經核心條件寫入的方式狀態。每一鍵先確認仍持有維護鎖，沒有就不寫。回 false＝有一鍵沒撤回。
	 *
	 * @param array<string,array>                                $written     鍵 → commit_methods_state_cas() 的回傳
	 * @param array<string,array{domain:string,ops:list<array>}> $methods_cas
	 */
	private static function rollback_methods_cas_writes( array $written, array $methods_cas, string $owner ): bool {
		$ok = true;
		foreach ( $written as $key => $changes ) {
			if ( ! ProviderMaintenanceLock::fence( $owner ) ) {
				$ok = false;
				continue;
			}
			$ok = self::rollback_methods_state_cas( (string) $methods_cas[ $key ]['domain'], $changes ) && $ok;
		}
		return $ok;
	}

	/** @return array{ok:bool,desired:array<string,string>} */
	private static function enabled_list_setting_desired( string $key, array $owned_ids, array $selected_ids ): array {
		$probe = Settings::db_probe( $key );
		if ( ! $probe['ok'] ) {
			return [ 'ok' => false, 'desired' => [] ];
		}
		if ( ! $probe['existed'] || '' === $probe['value'] ) {
			return [ 'ok' => true, 'desired' => [] ];
		}
		$current = json_decode( $probe['value'], true );
		if ( ! is_array( $current ) ) {
			return [ 'ok' => true, 'desired' => [] ];
		}
		return self::merge_enabled_list_setting_desired( $key, $current, $owned_ids, $selected_ids );
	}

	/** @return array{ok:bool,desired:array<string,string>} */
	private static function merge_enabled_list_setting_desired( string $key, ?array $current, array $owned_ids, array $selected_ids ): array {
		if ( null === $current ) {
			return [ 'ok' => true, 'desired' => [] ];
		}
		$owned_ids    = array_values( array_unique( array_filter( array_map( 'sanitize_key', $owned_ids ) ) ) );
		$selected_ids = array_values( array_unique( array_filter( array_map( 'sanitize_key', $selected_ids ) ) ) );
		$next = [];
		foreach ( $current as $id ) {
			$id = sanitize_key( (string) $id );
			if ( '' !== $id && ! in_array( $id, $owned_ids, true ) ) {
				$next[] = $id;
			}
		}
		foreach ( $selected_ids as $id ) {
			if ( ! in_array( $id, $next, true ) ) {
				$next[] = $id;
			}
		}
		$encoded = wp_json_encode( $next );
		return is_string( $encoded )
			? [ 'ok' => true, 'desired' => [ $key => $encoded ] ]
			: [ 'ok' => false, 'desired' => [] ];
	}

	/**
	 * @param array<string,array{domain:string,ops:list<array>}> $methods_cas methods_cas_for() 的結果：這些鍵交核心條件寫入，
	 *        在原本的寫入位置寫、不做整份比對與備份，回滾改成條件回滾（rollback_methods_cas_writes()）。
	 * @return array{error:string,release:bool}
	 */
	private static function commit_settings_map_under_owner( array $desired, string $owner, string $error_prefix, array $methods_cas = [] ): array {
		$backup = [];
		foreach ( $desired as $key => $value ) {
			if ( isset( $methods_cas[ $key ] ) ) {
				continue;
			}
			$probe = Settings::db_probe( (string) $key );
			if ( ! $probe['ok'] ) {
				return [ 'error' => 'settings_state_read_failed', 'release' => true ];
			}
			if ( $probe['existed'] && $probe['value'] === (string) $value ) {
				unset( $desired[ $key ] );
				continue;
			}
			$backup[ $key ] = [ 'existed' => $probe['existed'], 'value' => $probe['value'] ];
		}
		$commit_ok   = true;
		$cas_written = [];
		foreach ( $desired as $key => $value ) {
			if ( isset( $methods_cas[ $key ] ) ) {
				$written   = ProviderMaintenanceLock::fence( $owner ) ? self::commit_methods_state_cas( $methods_cas[ $key ] ) : null;
				$commit_ok = null !== $written;
				if ( ! $commit_ok ) {
					break;
				}
				$cas_written[ $key ] = $written;
				continue;
			}
			$commit_ok = ProviderMaintenanceLock::fence( $owner )
				&& Settings::update( (string) $key, (string) $value );
			$readback = Settings::db_probe( (string) $key );
			$commit_ok = $commit_ok && $readback['ok'] && $readback['existed'] && (string) $value === $readback['value'];
			if ( ! $commit_ok ) {
				break;
			}
		}
		if ( $commit_ok && ProviderMaintenanceLock::fence( $owner ) ) {
			return [ 'error' => '', 'release' => true ];
		}

		$rollback_failed = ! self::rollback_methods_cas_writes( $cas_written, $methods_cas, $owner );
		foreach ( $backup as $key => $orig ) {
			if ( ! ProviderMaintenanceLock::fence( $owner ) ) {
				$rollback_failed = true;
				continue;
			}
			if ( $orig['existed'] ) {
				$restored = Settings::update( (string) $key, $orig['value'] );
				$readback = Settings::db_probe( (string) $key );
				$restored = $restored && $readback['ok'] && $readback['existed'] && $orig['value'] === $readback['value'];
			} else {
				$restored = Settings::delete( (string) $key );
				$readback = Settings::db_probe( (string) $key );
				$restored = $restored && $readback['ok'] && ! $readback['existed'];
			}
			$rollback_failed = $rollback_failed || ! $restored;
		}
		if ( $rollback_failed ) {
			$marked = ProviderMaintenanceLock::mark_crashed( $owner );
			return [ 'error' => $error_prefix . '_rollback_failed', 'release' => $marked ];
		}

		return [ 'error' => $error_prefix . '_commit_failed_rolled_back', 'release' => true ];
	}

	/** Payment/shipping tab: legacy rows, enabled list, and Core L1/L2/L3 are one transaction. */
	private static function apply_methods_tab_atomically( string $tab, bool $provider_enabled ): string {
		if ( ! in_array( $tab, [ 'payment', 'shipping' ], true ) ) {
			return 'settings_state_read_failed';
		}
		$owner = ProviderMaintenanceLock::acquire();
		if ( null === $owner ) {
			return 'settings_maintenance_lock_unavailable';
		}
		$release_owner = true;
		try {
			if ( ProviderMaintenanceLock::crashed_flag_present() ) {
				return 'settings_crash_repair_requires_api_tab';
			}
			$desired = [ Settings::ENABLED => $provider_enabled ? '1' : '0' ];
			$lifecycle = self::lifecycle_provider_settings_desired( $provider_enabled );
			if ( ! $lifecycle['ok'] ) {
				return 'settings_state_read_failed';
			}
			$desired     = array_replace( $desired, $lifecycle['desired'] );
			$methods_ops = $lifecycle['ops'];

			if ( 'payment' === $tab ) {
				$payment_list = self::payment_enabled_list_state();
				if ( '' !== $payment_list['error'] ) {
					return $payment_list['error'];
				}
				$gateway_ids  = self::payment_gateway_ids();
				$method_keys  = Settings::payment_method_keys();
				$aliases      = array_keys( $gateway_ids );
				$selected_ids = self::selected_ids_from_post( $aliases, $gateway_ids );
				// 沒勾的方式由 YS CART 的方式開關與結帳清單關掉；開過的方式，外掛自己的開關留著，「金流設置」那一列才會在、店家才按得回來
				// （見 Plugin::register_gateways()）。沒存過「金流設置」時沒有結帳清單，YS CART 3.0.5.1 以前的那一頁只看清單與外掛的開關、
				// 不看方式開關，會把關掉的方式畫成開，所以連外掛的開關一起關；3.0.6 起會看方式開關，不用一起關。
				$draws_methods = defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.6', '>=' );
				$keep_opened   = ( null !== $payment_list['list'] || $draws_methods ) && class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' );
				foreach ( $aliases as $alias ) {
					$on = isset( $_POST[ 'ys_ec_ecpay_' . $alias . '_enabled' ] );
					if ( ! $on && $keep_opened ) {
						$flag = Settings::db_probe( $method_keys[ $alias ] );
						if ( ! $flag['ok'] ) {
							return 'settings_state_read_failed';
						}
						$on = '1' === $flag['value'];
					}
					$desired[ $method_keys[ $alias ] ] = $on ? '1' : '0';
				}
				$list = self::merge_enabled_list_setting_desired(
					self::PAYMENT_LIST_KEY,
					$payment_list['list'],
					array_values( $gateway_ids ),
					$selected_ids
				);
				$methods = self::lifecycle_methods_setting_desired( 'payment', $gateway_ids, $selected_ids, $desired );
				if ( ! $list['ok'] || ! $methods['ok'] ) {
					return 'settings_state_read_failed';
				}
				$desired     = array_replace( $desired, $list['desired'], $methods['desired'] );
				$methods_ops = self::merge_methods_ops( $methods_ops, $methods['ops'] );

				// 分期期數：正規化後只留綠界載明的合法值。
				//
				// 🔴 送出的欄位有值、但值不合法，綠界會退回整筆交易——症狀出現在
				// 消費者按下結帳之後。這裡把不合法的期數丟掉（而不是原樣存起來），
				// 全部不合法時存成空字串，`EcpayCreditInstallmentGateway::is_enabled()`
				// 據此讓分期不出現在結帳頁。
				if ( array_key_exists( Settings::CREDIT_INSTALLMENT_PERIODS, $_POST ) ) {
					$raw = is_string( $_POST[ Settings::CREDIT_INSTALLMENT_PERIODS ] )
						? sanitize_text_field( wp_unslash( (string) $_POST[ Settings::CREDIT_INSTALLMENT_PERIODS ] ) )
						: '';
					$desired[ Settings::CREDIT_INSTALLMENT_PERIODS ] = Settings::normalize_credit_installments( $raw );
				}
			} else {
				$ids     = self::shipping_method_ids();
				$aliases = array_keys( $ids );
				foreach ( EcpayShippingCatalog::all() as $method_id => $descriptor ) {
					$alias = (string) ( $descriptor['alias'] ?? '' );
					if ( true === ( $descriptor['supports_return_store'] ?? false ) ) {
						$key = (string) ( $descriptor['return_store_option'] ?? '' );
						if ( '' !== $key ) {
							$desired[ $key ] = sanitize_text_field( wp_unslash( (string) ( $_POST[ 'ys_ec_ecpay_' . $alias . '_return_store_id' ] ?? '' ) ) );
						}
					}
					if ( true === ( $descriptor['requires_goods_weight'] ?? false ) ) {
						$raw    = (string) wp_unslash( $_POST[ 'ys_ec_ecpay_' . $alias . '_goods_weight' ] ?? '' );
						$weight = (float) $raw;
						$key    = 'shipping_' . (string) $method_id . '_goods_weight';
						$desired[ $key ] = $weight > 0.0 && $weight <= 20.0 ? number_format( $weight, 3, '.', '' ) : '';
					}
				}

				$selected_aliases = [];
				foreach ( $aliases as $alias ) {
					if ( ! isset( $_POST[ 'ys_ec_ecpay_' . $alias . '_enabled' ] ) ) {
						continue;
					}
					$descriptor = EcpayShippingCatalog::get_by_alias( $alias );
					if ( null === $descriptor ) {
						continue;
					}
					if ( true === ( $descriptor['requires_goods_weight'] ?? false ) ) {
						$key = 'shipping_' . (string) $descriptor['method_id'] . '_goods_weight';
						if ( (float) ( $desired[ $key ] ?? 0 ) <= 0.0 ) {
							continue;
						}
					}
					$selected_aliases[] = $alias;
				}
				$selected_ids = [];
				foreach ( $aliases as $alias ) {
					$key = Settings::method_key( $alias );
					if ( '' !== $key ) {
						$desired[ $key ] = in_array( $alias, $selected_aliases, true ) ? '1' : '0';
					}
				}
				foreach ( $selected_aliases as $alias ) {
					$selected_ids[] = $ids[ $alias ];
				}
				$list = self::enabled_list_setting_desired( 'ys_ec_shipping_enabled_list', array_values( $ids ), $selected_ids );
				$methods = self::lifecycle_methods_setting_desired( 'shipping', $ids, $selected_ids, $desired );
				if ( ! $list['ok'] || ! $methods['ok'] ) {
					return 'settings_state_read_failed';
				}
				$desired     = array_replace( $desired, $list['desired'], $methods['desired'] );
				$methods_ops = self::merge_methods_ops( $methods_ops, $methods['ops'] );
				foreach ( Settings::SENDER_KEYS as $alias => $setting_key ) {
					$desired[ $setting_key ] = sanitize_text_field( wp_unslash( (string) ( $_POST[ 'ys_ec_ecpay_sender_' . $alias ] ?? '' ) ) );
				}
			}

			$result        = self::commit_settings_map_under_owner( $desired, $owner, 'method_lifecycle', self::methods_cas_for( $desired, $methods_ops ) );
			$release_owner = $result['release'];
			return $result['error'];
		} finally {
			if ( $release_owner ) {
				ProviderMaintenanceLock::release( $owner );
			}
		}
	}

	/**
	 * Payment/shipping tabs also carry the provider checkbox. Keep the legacy
	 * setting row and Core lifecycle mirror as one verified writer operation.
	 */
	private static function apply_provider_enabled_atomically( bool $enabled ): string {
		$owner = ProviderMaintenanceLock::acquire();
		if ( null === $owner ) {
			return 'settings_maintenance_lock_unavailable';
		}
		$release_owner = true;
		try {
			// A narrow payment/shipping-tab save cannot prove or repair a credential
			// transaction that crashed. Only a full API tuple re-entry may clear it.
			if ( ProviderMaintenanceLock::crashed_flag_present() ) {
				return 'settings_crash_repair_requires_api_tab';
			}

			$lifecycle = self::lifecycle_provider_settings_desired( $enabled );
			if ( ! $lifecycle['ok'] ) {
				return 'settings_state_read_failed';
			}
			$desired       = array_replace( [ Settings::ENABLED => $enabled ? '1' : '0' ], $lifecycle['desired'] );
			$result        = self::commit_settings_map_under_owner( $desired, $owner, 'provider_lifecycle', self::methods_cas_for( $desired, $lifecycle['ops'] ) );
			$release_owner = $result['release'];
			return $result['error'];
		} finally {
			if ( $release_owner ) {
				ProviderMaintenanceLock::release( $owner );
			}
		}
	}

	/**
	 * 直接讀付款清單，避免快取的預設值把已壞或讀取失敗的清單當成未設定。
	 * 舊版核心也使用相同的 JSON 字串列表格式。
	 *
	 * @return array{error:string,list:list<string>|null}
	 */
	private static function payment_enabled_list_state(): array {
		global $wpdb;
		// wpdb 查詢未開始時，get_row() 可能仍讀到上一句的結果。
		if ( isset( $wpdb->ready ) && ! $wpdb->ready ) {
			return [ 'error' => 'payment_list_read_failed', 'list' => null ];
		}

		$probe = Settings::db_probe( self::PAYMENT_LIST_KEY );
		if ( ! $probe['ok'] ) {
			return [ 'error' => 'payment_list_read_failed', 'list' => null ];
		}
		// SQL NULL 照 db_probe 契約與父版讀法視為未設定：不提示、不擋存檔，也不代寫清單。
		if ( ! $probe['existed'] || '' === $probe['value'] ) {
			return [ 'error' => '', 'list' => null ];
		}

		$list = json_decode( $probe['value'] );
		if ( ! is_array( $list ) ) {
			return [ 'error' => 'payment_list_malformed', 'list' => null ];
		}
		foreach ( $list as $id ) {
			if ( ! is_string( $id ) || '' === trim( $id ) ) {
				return [ 'error' => 'payment_list_malformed', 'list' => null ];
			}
		}
		return [ 'error' => '', 'list' => $list ];
	}

	/**
	 * @return array<int,string>|null
	 */
	private static function read_enabled_list( string $setting_key ): ?array {
		$raw = (string) Settings::get( $setting_key, '' );
		if ( '' === $raw ) {
			return null;
		}

		$list = json_decode( $raw, true );
		if ( ! is_array( $list ) ) {
			return null;
		}

		$normalized = array_values( array_unique( array_filter( array_map( static fn( $id ): string => sanitize_key( (string) $id ), $list ) ) ) );
		return [] === $normalized ? null : $normalized;
	}
}
