<?php

declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Security\YSRateLimiter;
use YangSheep\Ecommerce\Security\YSWebhookGuard;
use YangSheep\Ecommerce\Utils\YSLogger;

final class InboundVerification {
	public const INVALID = 'invalid';

	private const DEFAULT_BODY_MAX_BYTES = 262144;
	private const DEFAULT_ALLOWED_TYPES  = [ 'application/json', 'application/x-www-form-urlencoded' ];
	private const DEFAULT_RATE_LIMIT     = [ 100, 60 ];

	/** @var \WeakMap<\WP_REST_Request,array{error:?\WP_Error}>|null */
	private static ?\WeakMap $legacy_checks = null;

	public static function callback_options( array $opts ): array {
		$opts['rate_limit_mode'] = 'failed_verification_only';
		if ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			$opts['rate_limit_failed_verification_only'] = true;
		}
		return $opts;
	}

	/**
	 * 七條供應商回呼共用的 permission：只對驗章失敗計次。
	 *
	 * 3.0.0／3.0.1 的核心（有 YSInboundPermission，但沒有任何失驗 helper）的 build() 一律在驗章前計次，
	 * 桶滿時連驗章會過的通知也回 429，所以這種核心不用它，改由外掛做同樣的大小、內容類型與 IP 檢查
	 * （回應碼與錯誤碼相同），不計次；驗章失敗時才由 invalid() 扣同一個桶。
	 *
	 * @return true|\WP_Error
	 */
	public static function callback_permission( \WP_REST_Request $request, string $context, array $opts ): bool|\WP_Error {
		// 核心入站權限類別不存在時 fail closed（2.51.8 起就有，最低核心 2.67.11 一定有；外掛在核心缺席時也不註冊路由）。
		if ( ! class_exists( YSInboundPermission::class ) ) {
			return new \WP_Error( 'ys_ecpay_inbound_unavailable', __( '綠界服務暫時無法受理這個請求。', 'ys-cart-ecpay' ), [ 'status' => 503 ] );
		}
		if ( self::is_legacy_core() ) {
			return self::legacy_permission( $request, $context, $opts );
		}

		$callback = YSInboundPermission::build( $context, self::callback_options( $opts ) );
		return $callback( $request );
	}

	/** @param array{0:int,1:int} $rate */
	public static function invalid( \WP_REST_Request $request, string $context, array $rate ): ?\WP_Error {
		if ( method_exists( YSInboundPermission::class, 'record_verification_outcome' ) ) {
			return YSInboundPermission::record_verification_outcome( $request, self::INVALID, $context, $rate );
		}
		if ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			return self::check_once( $request, static fn (): ?\WP_Error => YSInboundPermission::check_failed_verification( $context, $rate ) );
		}
		if ( ! self::is_legacy_core() ) {
			// 沒有入站守門的更早核心：permission 也不限流，這裡維持不計。
			return null;
		}

		// 3.0.0／3.0.1：permission 已由 callback_permission() 改成不計次，失驗才扣同一個 wh_in_<context> 桶。
		return self::check_once( $request, static fn (): ?\WP_Error => self::legacy_limit( $context, $rate ) );
	}

	public static function unknown( string $context, string $stage ): void {
		if ( class_exists( YSLogger::class ) ) {
			YSLogger::warning( 'ecpay_inbound', 'Unable to verify the ECPay callback.', [
				'context' => $context,
				'stage'   => $stage,
			] );
		}
	}

	/** @param array{0:int,1:int} $rate */
	public static function rejection( \WP_REST_Request $request, string $context, array $rate, ?string $failure ): ?\WP_Error {
		if ( self::INVALID === $failure ) {
			return self::invalid( $request, $context, $rate );
		}
		if ( null !== $failure ) {
			self::unknown( $context, $failure );
		}
		return null;
	}

	public static function error_status( \WP_Error $error ): int {
		return (int) ( $error->get_error_data()['status'] ?? 429 );
	}

	/** 有 YSInboundPermission，但新舊兩個失驗 helper 都沒有（3.0.0／3.0.1）。 */
	private static function is_legacy_core(): bool {
		return class_exists( YSInboundPermission::class )
			&& ! method_exists( YSInboundPermission::class, 'record_verification_outcome' )
			&& ! method_exists( YSInboundPermission::class, 'check_failed_verification' );
	}

	/** 同一個請求只扣一次；計數中重入時回 503，不重複扣。 */
	private static function check_once( \WP_REST_Request $request, callable $check ): ?\WP_Error {
		self::$legacy_checks ??= new \WeakMap();
		if ( isset( self::$legacy_checks[ $request ] ) ) {
			return self::$legacy_checks[ $request ]['error'];
		}
		self::$legacy_checks[ $request ] = [ 'error' => new \WP_Error(
			'ys_ecpay_inbound_check_pending', '同一份通知的來源檢查還沒有做完，這次沒有處理。', [ 'status' => 503 ]
		) ];
		$error = $check();
		self::$legacy_checks[ $request ] = [ 'error' => $error ];
		return $error;
	}

	/**
	 * 與 3.0.0／3.0.1 核心 build() 相同的大小、內容類型與 IP 檢查，只是不計次。
	 *
	 * @return true|\WP_Error
	 */
	private static function legacy_permission( \WP_REST_Request $request, string $context, array $opts ): bool|\WP_Error {
		$size = strlen( (string) $request->get_body() );
		$max  = max( 1, (int) ( $opts['body_max_bytes'] ?? self::DEFAULT_BODY_MAX_BYTES ) );
		if ( $size > $max ) {
			self::log( "{$context}: body too large", [ 'size' => $size, 'max' => $max ] );
			return new \WP_Error( 'ys_ec_body_too_large', 'Request body is too large.', [ 'status' => 413 ] );
		}

		$allowed_types = array_values( array_filter( array_map( 'strtolower', (array) ( $opts['allowed_types'] ?? self::DEFAULT_ALLOWED_TYPES ) ) ) );
		if ( [] !== $allowed_types ) {
			$content_type = self::content_type( $request );
			if ( '' === $content_type || ! in_array( $content_type, $allowed_types, true ) ) {
				self::log( "{$context}: unsupported content type", [ 'content_type' => $content_type ] );
				return new \WP_Error( 'ys_ec_unsupported_media_type', 'Unsupported media type.', [ 'status' => 415 ] );
			}
		}

		if ( ! empty( $opts['verify_ip'] ?? true ) && ! YSWebhookGuard::verify_ip( $context ) ) {
			return new \WP_Error( 'ys_ec_ip_blocked', 'IP not allowed.', [ 'status' => 403 ] );
		}

		return true;
	}

	/** @param array{0:int,1:int} $rate 與路由相同的額度；桶名與核心相同（wh_in_<context>）。 */
	private static function legacy_limit( string $context, array $rate ): ?\WP_Error {
		if ( ! class_exists( YSRateLimiter::class ) ) {
			return null;
		}
		$limit  = max( 1, (int) ( $rate[0] ?? self::DEFAULT_RATE_LIMIT[0] ) );
		$window = max( 1, (int) ( $rate[1] ?? self::DEFAULT_RATE_LIMIT[1] ) );
		if ( YSRateLimiter::check( 'wh_in_' . sanitize_key( $context ), $limit, $window ) ) {
			return null;
		}

		self::log( "{$context}: rate limited", [ 'limit' => $limit, 'window' => $window ] );
		return new \WP_Error( 'ys_ec_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
	}

	private static function content_type( \WP_REST_Request $request ): string {
		$parsed = $request->get_content_type();
		$value  = strtolower( trim( (string) ( is_array( $parsed ) ? ( $parsed['value'] ?? '' ) : '' ) ) );
		if ( '' !== $value ) {
			return $value;
		}

		$raw = strtolower( trim( (string) $request->get_header( 'content-type' ) ) );
		return '' === $raw ? '' : trim( explode( ';', $raw, 2 )[0] );
	}

	/** @param array<string,mixed> $data */
	private static function log( string $message, array $data ): void {
		if ( class_exists( YSLogger::class ) ) {
			YSLogger::warning( 'inbound_permission', $message, $data );
		}
	}
}
