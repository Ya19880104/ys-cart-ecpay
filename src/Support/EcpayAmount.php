<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

/** ECPay amounts are positive, whole TWD. */
final class EcpayAmount {
	/** Signed or encrypted provider evidence must be an integer or canonical integer text. */
	public static function from_wire( mixed $amount ): ?int {
		if ( is_int( $amount ) ) {
			return $amount > 0 ? $amount : null;
		}
		if ( ! is_string( $amount ) || strlen( $amount ) > strlen( (string) PHP_INT_MAX )
			|| 1 !== preg_match( '/^[1-9][0-9]*$/D', $amount ) ) {
			return null;
		}
		// An out-of-range cast saturates to PHP_INT_MAX. The spelling must survive the cast.
		$integer = (int) $amount;
		return (string) $integer === $amount ? $integer : null;
	}

	/**
	 * 格式明確的 0 或負整數（int，或無前導零的整數字串）。
	 * 綠界信用卡關帳紀錄的佔位列與退刷列照父版規則略過；其他拼法不在此列，交由 from_wire() 判為格式不明。
	 */
	public static function is_wire_non_positive( mixed $amount ): bool {
		if ( is_int( $amount ) ) {
			return $amount <= 0;
		}
		return is_string( $amount ) && 1 === preg_match( '/^(?:0|-[1-9][0-9]*)$/D', $amount );
	}

	/** Core supplies exact floats and DB DECIMAL text as well as integer values. */
	public static function from_core( mixed $amount ): ?int {
		if ( is_float( $amount ) ) {
			return is_finite( $amount ) && $amount > 0 && $amount < (float) PHP_INT_MAX && floor( $amount ) === $amount
				? (int) $amount
				: null;
		}
		if ( is_string( $amount ) && 1 === preg_match( '/^([1-9][0-9]*)\.0+$/D', $amount, $parts ) ) {
			return self::from_wire( $parts[1] );
		}

		return self::from_wire( $amount );
	}
}
