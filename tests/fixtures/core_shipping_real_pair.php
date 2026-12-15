<?php
declare(strict_types=1);

/**
 * 給既有測具用的核心物流契約前置：在測具自己的 namespace stub 之後、require 產品檔之前呼叫。
 *
 * - YS_CORE_ROOT 指到有「放掉舊物流單」契約的核心：載入那幾個真核心類別，外掛走配對流程。回傳 true。
 * - YS_CORE_ROOT 沒設，或指到較舊的核心：只載入外掛的 CoreShippingContract，外掛走原本的流程。回傳 false。
 *
 * 這裡不提供任何能力宣告、版本、資料庫或 SQL 回應的替身；測具已宣告同名類別時直接停下來。
 */
function ys_ecpay_fixture_require_real_shipping_pair( string $addon_root ): bool {
	if ( ! defined( 'ABSPATH' ) ) {
		throw new RuntimeException( 'HARNESS real-pair loader requires the entry WordPress boundary first' );
	}

	$configured = getenv( 'YS_CORE_ROOT' );
	$core_root  = is_string( $configured ) && '' !== $configured ? realpath( $configured ) : false;
	$core       = [
		'YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingDispatchAuthority' => '/src/Services/Shipping/YSShippingDispatchAuthority.php',
		'YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingAbandonment'       => '/src/Services/Shipping/YSShippingAbandonment.php',
		'YangSheep\\Ecommerce\\Services\\Shipping\\YSShippingAdminStoreContext' => '/src/Services/Shipping/YSShippingAdminStoreContext.php',
	];
	$paired = false !== $core_root && is_file( $core_root . '/src/Services/Shipping/YSShippingAbandonment.php' );

	if ( $paired ) {
		foreach ( $core as $class => $relative ) {
			$expected = realpath( $core_root . $relative );
			if ( false === $expected || ! is_file( $expected ) ) {
				throw new RuntimeException( 'HARNESS Core lacks a real shipping dependency: ' . $class );
			}
			if ( class_exists( $class, false ) ) {
				$declared = ( new ReflectionClass( $class ) )->getFileName();
				if ( ! is_string( $declared ) || realpath( $declared ) !== $expected ) {
					throw new RuntimeException( 'HARNESS real shipping class collides with an entry stub: ' . $class );
				}
			}
		}
		foreach ( $core as $relative ) {
			require_once $core_root . $relative;
		}
	}

	// 拿較早的外掛版本來跑同一支測具時沒有這個檔，照那一版原本的樣子跑。
	$contract_path = $addon_root . '/src/Support/CoreShippingContract.php';
	if ( is_file( $contract_path ) ) {
		require_once $contract_path;
	}

	return $paired;
}
