<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Support;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;

/**
 * 付款後自動取號（核心 exact 出貨契約）專用的設定維護鎖讀取者
 *
 * 與 {@see ProviderMaintenanceLock} 的 reader 協定相同（同一個 options 列名、同一種值格式，
 * 設定儲存端的 writer 看得到、也收割得了），差別是每一句都只在 worker 交來的原站連線上、
 * 帶 fence 述詞執行：
 *
 *   1. writer 列與 crashed 旗標都不在才開始（讀不到也不開始）；
 *   2. 在原站 options 表登記自己的讀取者列，登記後再看一次 writer 與旗標（bracket）；
 *   3. 送出前以條件式更新（舊值完全相同才更新）續約自己的列；被 writer 收割過就失敗、不送；
 *   4. 結束時刪掉自己的列。
 *
 * 不做的事：逾期 writer 不在這裡收割、也不立 crashed 旗標（那會寫別人的列）；
 * 只拒絕，留給一般路徑的讀取者或下一個 writer 處理。拒絕的結果是「未送出、可重試」。
 */
final class ExactMaintenanceLease {
	private const TOKEN_PATTERN = '/^[a-f0-9]{12}$/D';

	/**
	 * 開始一次「讀憑證、簽章、送出」的操作。
	 *
	 * @return string|null 讀取者 token；null＝現在不可以（writer 進行中、前次設定變更 crash 未修復、
	 *                     讀不到，或原站連線不是閒置的原連線）
	 */
	public static function begin( ExactSettingsReader $site ): ?string {
		if ( ! $site->custody_idle() || ! self::writer_clear( $site ) ) {
			return null;
		}

		$token = bin2hex( random_bytes( 6 ) );
		try {
			$inserted = YSCheckoutTransactionFence::insert(
				$site->db(),
				$site->options_table(),
				[
					'option_name'  => ProviderMaintenanceLock::READER_PREFIX . $token,
					'option_value' => self::value( $token ),
					'autoload'     => 'no',
				],
				$site->fence()
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			$inserted = false;
		}
		if ( false === $inserted || ! $site->custody_intact() ) {
			self::end( $site, $token );
			return null;
		}

		// 登記之後再看一次：writer 在登記的瞬間出現時，恰有一方讓步。
		if ( ! self::writer_clear( $site ) ) {
			self::end( $site, $token );
			return null;
		}

		return $token;
	}

	/**
	 * 送出前的自有列 fence：自己的列還在、值仍以 `token|` 開頭，才以「舊值完全相同」為條件續約；
	 * 恰好更新一列、而且連線身分仍相符才回 true。
	 */
	public static function fence( ExactSettingsReader $site, string $token ): bool {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			return false;
		}

		$name = ProviderMaintenanceLock::READER_PREFIX . $token;
		$row  = $site->option_row( $name );
		if ( null === $row || ! $row['existed'] || ! is_string( $row['value'] ) || ! str_starts_with( $row['value'], $token . '|' ) ) {
			return false;
		}

		try {
			$updated = YSCheckoutTransactionFence::update(
				$site->db(),
				$site->options_table(),
				[ 'option_value' => self::value( $token ) ],
				[ 'option_name' => $name, 'option_value' => $row['value'] ],
				$site->fence()
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		return 1 === $updated && $site->custody_intact();
	}

	/** 刪掉自己的讀取者列（刪不掉時留給 writer 依逾期收割）。 */
	public static function end( ExactSettingsReader $site, string $token ): void {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			return;
		}

		try {
			YSCheckoutTransactionFence::delete(
				$site->db(),
				$site->options_table(),
				[ 'option_name' => ProviderMaintenanceLock::READER_PREFIX . $token ],
				$site->fence()
			);
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/** writer 列與 crashed 旗標都不存在才回 true；任一讀不到也回 false。 */
	private static function writer_clear( ExactSettingsReader $site ): bool {
		$writer  = $site->option_row( ProviderMaintenanceLock::OPTION );
		$crashed = $site->option_row( ProviderMaintenanceLock::CRASHED_FLAG );

		return null !== $writer && null !== $crashed && ! $writer['existed'] && ! $crashed['existed'];
	}

	/** 與 ProviderMaintenanceLock 相同的值格式：token|時間|亂數（writer 依中間的時間判斷逾期）。 */
	private static function value( string $token ): string {
		return $token . '|' . time() . '|' . bin2hex( random_bytes( 4 ) );
	}
}
