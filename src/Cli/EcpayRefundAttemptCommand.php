<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Cli;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\Utf8Text;

/**
 * 退款 attempt 人工核定 CLI（v0.3.0）
 *
 * 這個命令**只讀不寫**。
 *
 *   wp ys-ecpay refund-attempts list    --order=<id>
 *   wp ys-ecpay refund-attempts resolve --order=<id> --request=<id> --mark=done|failed
 *
 * `resolve` 是導引，不是權威：它顯示 attempt 現況後，把操作者導向核心 CLI。
 * 人工復原只有一個入口——核心核定會 fire `ys_ec_refund_finalization_sync`，
 * 本外掛的 listener 在同一個 CAS 內完成 gateway／金額／指紋三道核對後同步
 * attempt。兩套 ledger 一次解除，核對不會被跳過，指紋也不會被人工改寫。
 */
final class EcpayRefundAttemptCommand {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'ys-ecpay refund-attempts', self::class );
	}

	/**
	 * 列出訂單的退款 attempt 歷程。
	 *
	 * @subcommand list
	 * @synopsis --order=<id>
	 */
	public function list_attempts( array $args, array $assoc ): void {
		$order_id = (int) ( $assoc['order'] ?? 0 );
		$order    = $order_id > 0 ? YSOrder::find( $order_id ) : null;
		if ( ! $order ) {
			\WP_CLI::error( "訂單 {$order_id} 不存在。" );
		}

		$raw = (string) ( $order->payment_detail ?? '{}' );
		$detail = '' === $raw ? [] : json_decode( $raw, true );

		// 🔴 JSON 損壞不得被當成「沒有紀錄」。人工核定時最需要看到資料的
		// 場合，正是資料出問題的時候。
		if ( ! is_array( $detail ) ) {
			\WP_CLI::error( sprintf(
				'訂單 %d 的 payment_detail 無法解析為 JSON（%s）——請先人工檢查該欄位。',
				$order_id,
				json_last_error_msg()
			) );
		}

		$history = is_array( $detail['_ys_ecpay_refunds'] ?? null ) ? $detail['_ys_ecpay_refunds'] : [];
		$core_ledger_ids = is_array( $detail['_ys_refund_finalization'] ?? null )
			? array_keys( $detail['_ys_refund_finalization'] )
			: [];
		$orphan_ids = is_array( $detail['_ys_ecpay_orphan_facts'] ?? null )
			? array_keys( $detail['_ys_ecpay_orphan_facts'] )
			: [];

		// 🔴 以三個來源的**聯集**列出：只迭代 provider history 會讓 core-only
		// （我們從未 reserve 成功）與 orphan-only（失去授權後才寫下的事實）
		// 的請求完全看不見——而那兩種正是最需要人工處理的。
		$request_ids = array_values( array_unique( array_merge(
			array_map( 'strval', array_keys( $history ) ),
			array_map( 'strval', $core_ledger_ids ),
			array_map( 'strval', $orphan_ids )
		) ) );

		if ( empty( $request_ids ) ) {
			\WP_CLI::log( '（無退款 attempt 紀錄）' );
			return;
		}

		// 🔴 v0.3.0：人工核定要判斷的是「綠界那邊到底發生了什麼」。
		//
		// 舊版只印 status／amount／executed／time——最關鍵的鑑識資料全都看不到：
		// 送出前的 operation token、正在送哪一步、送出時間、綠界回的 RtnCode／
		// RtnMsg、綠界確認的交易編號、以及這筆 attempt 綁定的商店與環境。
		// 沒有它們，操作者只能猜。
		$core_ledger = is_array( $detail['_ys_refund_finalization'] ?? null )
			? $detail['_ys_refund_finalization']
			: [];
		$orphans     = is_array( $detail['_ys_ecpay_orphan_facts'] ?? null )
			? $detail['_ys_ecpay_orphan_facts']
			: [];

		foreach ( $request_ids as $request_id ) {
			$entry = is_array( $history[ $request_id ] ?? null ) ? $history[ $request_id ] : [];
			$core  = is_array( $core_ledger[ (string) $request_id ] ?? null ) ? $core_ledger[ (string) $request_id ] : [];

			if ( [] === $entry ) {
				\WP_CLI::log( sprintf( '── attempt %s  ⚠ 本外掛沒有 provider 紀錄（core-only／orphan-only）', (string) $request_id ) );
			}

			\WP_CLI::log( sprintf( '── attempt %s', (string) $request_id ) );
			\WP_CLI::log( sprintf(
				'   狀態      status=%s  core=%s／%s  amount=%s',
				(string) ( $entry['status'] ?? '?' ),
				(string) ( $core['gateway_id'] ?? '-' ),
				(string) ( $core['status'] ?? '-' ),
				(string) ( $entry['amount'] ?? '?' )
			) );
			\WP_CLI::log( sprintf(
				'   指紋      trade_no=%s  merchant_trade_no=%s  gwsr=%s  merchant=%s  env=%s',
				(string) ( $entry['trade_no'] ?? '-' ),
				(string) ( $entry['merchant_trade_no'] ?? '-' ),
				(string) ( $entry['gwsr'] ?? '-' ),
				(string) ( $entry['merchant_id'] ?? '-' ),
				(string) ( $entry['environment'] ?? '-' )
			) );
			\WP_CLI::log( sprintf(
				'   動作      plan=%s  executed=%s  pending_step=%s  attempted=%s  failed=%s',
				(string) ( $entry['plan'] ?? '-' ),
				(string) ( $entry['executed'] ?? '-' ),
				(string) ( $entry['pending_step'] ?? '-' ),
				(string) ( $entry['attempted_step'] ?? '-' ),
				(string) ( $entry['failed_step'] ?? '-' )
			) );
			\WP_CLI::log( sprintf(
				'   送出      operation_token=%s  sent_at=%s',
				(string) ( $entry['operation_token'] ?? '-' ),
				(string) ( $entry['sent_at'] ?? '-' )
			) );
			\WP_CLI::log( sprintf(
				'   回應      response_trade_no=%s  RtnCode=%s  RtnMsg=%s',
				(string) ( $entry['response_trade_no'] ?? '-' ),
				(string) ( $entry['rtn_code'] ?? '-' ),
				(string) ( $entry['rtn_msg'] ?? '-' )
			) );
			\WP_CLI::log( sprintf(
				'   時間      requested=%s  resolved_by=%s  resolved_at=%s',
				(string) ( $entry['time'] ?? '-' ),
				(string) ( $entry['resolved_by'] ?? '-' ),
				(string) ( $entry['resolved_at'] ?? '-' )
			) );

			if ( ! empty( $entry['note'] ) ) {
				\WP_CLI::log( sprintf( '   註記      %s', (string) $entry['note'] ) );
			}

			// 🔴 v0.3.0：**每一筆 operation 事實都要看得到，一個欄位都不省。**
			//
			// 人工核定要回答的問題是「綠界那邊到底發生了什麼」。少印一個 RtnMsg 或
			// transport 分類，核定的人就得回頭翻 log——而 log 可能已經輪替掉了。
			// 因此已知欄位固定順序印出，未知欄位（未來版本新增的）也一律附在後面，
			// 不做白名單過濾。
			$operations = is_array( $entry['operations'] ?? null ) ? $entry['operations'] : [];
			foreach ( $operations as $index => $op ) {
				if ( ! is_array( $op ) ) {
					continue;
				}

				$known = [ 'step', 'token', 'result', 'transport', 'attempted', 'executed', 'sent_at', 'rtn_code', 'rtn_msg', 'response_trade_no', 'digest', 'recorded_at' ];
				$parts = [];
				foreach ( $known as $field ) {
					if ( array_key_exists( $field, $op ) ) {
						$parts[] = $field . '=' . self::scalarize( $op[ $field ] );
					}
				}
				foreach ( $op as $field => $value ) {
					if ( ! in_array( (string) $field, $known, true ) ) {
						$parts[] = $field . '=' . self::scalarize( $value );
					}
				}

				\WP_CLI::log( sprintf( '   步驟 #%d   %s', (int) $index + 1, implode( '  ', $parts ) ) );
			}

			// 失去授權時保存下來的 provider 事實：多步流程／crash 後的唯一線索。
			// 同樣全欄印出——這些紀錄存在的唯一理由就是「ledger 寫不進去」，
			// 這時候再挑欄位顯示等於把僅存的線索又砍掉一半。
			$facts = is_array( $orphans[ (string) $request_id ] ?? null ) ? $orphans[ (string) $request_id ] : [];
			foreach ( $facts as $index => $fact ) {
				if ( ! is_array( $fact ) ) {
					continue;
				}

				$parts = [];
				foreach ( $fact as $field => $value ) {
					$parts[] = $field . '=' . self::scalarize( $value );
				}

				\WP_CLI::log( sprintf( '   孤兒事實 #%d  %s', (int) $index + 1, implode( '  ', $parts ) ) );
			}
		}
	}

	/**
	 * 把任意值印成一行可讀的字串（CLI 用，v0.3.0）
	 *
	 * 巢狀結構不省略——JSON 一行印出來，總比印 `Array` 好；長字串截斷但**標示**
	 * 截斷過，不讓人誤以為那就是完整內容。
	 */
	private static function scalarize( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return '-';
		}
		if ( is_scalar( $value ) ) {
			$text = (string) $value;
		} else {
			$text = (string) wp_json_encode( $value );
		}

		if ( Utf8Text::length( $text ) > 300 ) {
			return Utf8Text::truncate( $text, 300 ) . '…(truncated)';
		}

		return '' === $text ? '-' : $text;
	}

	/**
	 * 把人工核定導向**唯一的**復原入口：核心 CLI（v0.3.0）
	 *
	 * 🔴 這個子命令不再自行改動退款帳本。
	 *
	 * 先前它是第二套權威：直接把 attempt 從 pending 改成 done／failed，還接受
	 * `--trade-no` 覆寫——那個欄位是**交易指紋**的一部分，改掉它等於讓之後所有
	 * fingerprint 比對失去意義。更根本的問題是「兩套帳本、兩個入口」：核心的
	 * `_ys_refund_finalization` 與本外掛的 `_ys_ecpay_refunds` 各自凍結，只解其一
	 * 另一邊仍擋著；運維得記住要跑兩個命令、還要記得順序。
	 *
	 * 現在只有一條路：核心 CLI 核定 → fire `ys_ec_refund_finalization_sync` →
	 * 本外掛的 listener（`on_core_resolved`）在同一個 CAS 內完成 gateway／金額／
	 * 指紋三道核對後同步 attempt。一個命令解除兩套 ledger，而且核對不會被跳過。
	 *
	 * @subcommand resolve
	 * @synopsis --order=<id> --request=<request_id> --mark=<done|failed>
	 */
	public function resolve( array $args, array $assoc ): void {
		$order_id   = (int) ( $assoc['order'] ?? 0 );
		$request_id = (string) ( $assoc['request'] ?? '' );
		$mark       = (string) ( $assoc['mark'] ?? '' );

		if ( ! in_array( $mark, [ 'done', 'failed' ], true ) ) {
			\WP_CLI::error( '--mark 僅接受 done 或 failed。' );
		}
		if ( '' === $request_id ) {
			\WP_CLI::error( '--request 不得為空。' );
		}
		if ( $order_id <= 0 ) {
			\WP_CLI::error( '--order 必須為正整數。' );
		}

		if ( array_key_exists( 'trade-no', $assoc ) ) {
			\WP_CLI::error(
				'--trade-no 已移除：交易編號是退款指紋的一部分，人工覆寫會讓之後所有指紋比對失去意義。'
					. '綠界端的實際交易編號請以綠界後台查詢結果為準。'
			);
		}

		// 唯讀確認：讓操作者在轉向核心命令之前先看到這筆 attempt 的現況。
		$detail = OrderPaymentDetail::read( $order_id );
		if ( null === $detail ) {
			\WP_CLI::error( "無法讀取訂單 {$order_id} 的付款紀錄（訂單不存在或欄位損壞）。" );
		}

		$entry = is_array( $detail['_ys_ecpay_refunds'][ $request_id ] ?? null )
			? $detail['_ys_ecpay_refunds'][ $request_id ]
			: null;

		if ( null === $entry ) {
			\WP_CLI::error( "attempt {$request_id} 不存在。" );
		}

		$status = (string) ( $entry['status'] ?? '?' );
		if ( 'pending' !== $status ) {
			\WP_CLI::error( sprintf(
				'attempt %s 目前狀態為 %s（非 pending）——可能已被核心核定同步過，請重新 list 確認。',
				$request_id,
				$status
			) );
		}

		\WP_CLI::log( sprintf(
			'attempt %s：金額 %s、執行 %s、指紋 trade_no=%s／gwsr=%s',
			$request_id,
			(string) ( $entry['amount'] ?? '?' ),
			(string) ( $entry['executed'] ?? $entry['plan'] ?? '-' ),
			(string) ( $entry['trade_no'] ?? '-' ),
			(string) ( $entry['gwsr'] ?? '-' )
		) );

		// 請求編號可能是操作者打的，也可能是後台帶進來、寫進紀錄的：格式不對就不組指令。
		$command = \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::resolve_command( $order_id, $request_id, 'done' === $mark ? 'paid' : 'aborted' );
		\WP_CLI::error(
			( null === $command
				? '本命令不再自行核定 —— 人工復原只有一個入口：wp ys-cart refund-finalization resolve。' . \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::BAD_REQUEST_ID . PHP_EOL . PHP_EOL
				: '本命令不再自行核定 —— 人工復原只有一個入口，請執行：' . PHP_EOL . PHP_EOL . '  ' . $command . PHP_EOL . PHP_EOL )
				. '它會續作核心帳務，並在同一次操作內同步解除本外掛的退款凍結'
				. '（gateway／金額／交易指紋三道核對會在同一個 CAS 內重跑）。'
		);
	}

	/**
	 * 監聽核心 finalization 人工核定，同步核定本外掛的退款 attempt
	 *
	 * 雙 ledger 死結：核心 `_ys_refund_finalization` 與本外掛 `_ys_ecpay_refunds` 各自
	 * 凍結——只解其一，另一邊仍擋住所有新退款（核心 submitting 擋在 gateway 呼叫前；
	 * 本外掛 pending 走全單凍結）。核心 CLI 核定後 fire
	 * `ys_ec_refund_finalization_resolved`，這裡把同 request_id 的 pending attempt 一併
	 * 標為 done（paid）／failed（aborted），達成「一個命令解除兩套 ledger」。
	 */
	public static function register_core_sync(): void {
		// 改用 **filter** 回報 typed 結果——CAS 失敗時 core 必須能把「本外掛
		// ledger 尚未解除」透傳給操作者；舊版單向 action 只在本地記 CRITICAL，CLI 仍
		// 顯示成功，運維會誤以為兩套 ledger 都已解除。
		add_filter( 'ys_ec_refund_finalization_sync', [ self::class, 'on_core_resolved' ], 10, 5 );

		// 向 core 宣告「ECPay 信用卡退款有 provider ledger、核定必須同步」——
		// 若本外掛未載入（listener 缺席），core 依此宣告把「零回報」判為同步失敗，
		// 不得被當成功（否則本外掛的全單凍結會被遺忘）。
		add_filter( 'ys_ec_refund_finalization_requires_sync', [ self::class, 'declare_requires_sync' ], 10, 2 );

		// 宣告同時寫入 core 的 durable 登記表（option、本外掛停用後仍在）——
		// legacy core entry（缺 pre-send 判定值）據此 fail-closed，runtime filter 缺席
		// 不再被誤判成「無需同步」。register_sync_provider 冪等（已登記即 return）。
		if ( class_exists( '\YangSheep\Ecommerce\Handlers\YSRefundHandler' )
			&& method_exists( '\YangSheep\Ecommerce\Handlers\YSRefundHandler', 'register_sync_provider' ) ) {
			\YangSheep\Ecommerce\Handlers\YSRefundHandler::register_sync_provider( self::GATEWAY_ID );
		}
	}

	/**
	 * @param bool   $requires   其他 filter 已宣告的結果
	 * @param string $gateway_id core ledger entry 記錄的 gateway
	 */
	public static function declare_requires_sync( bool $requires, string $gateway_id ): bool {
		return $requires || 'ys_ec_ecpay_credit' === $gateway_id;
	}

	/**
	 * @param array<int, array> $results    其他 provider 已回報的同步結果
	 * @param int               $order_id
	 * @param string            $request_id
	 * @param string            $mark       'paid'｜'aborted'
	 * @param array             $core_entry 核心 ledger entry（僅供除錯）
	 * @return array<int, array> 附加本外掛的 typed result（provider／success／message）
	 */
	/** 本外掛的 gateway id（core sync 結果匹配 owner 用）。 */
	private const GATEWAY_ID = 'ys_ec_ecpay_credit';

	public static function on_core_resolved( array $results, int $order_id, string $request_id, string $mark, array $core_entry = [] ): array {
		if ( $order_id <= 0 || '' === $request_id || ! in_array( $mark, [ 'paid', 'aborted' ], true ) ) {
			return $results;
		}

		$target = ( 'paid' === $mark ) ? 'done' : 'failed';

		// 🔴 v0.3.0：所有驗證與寫入都在**同一個 CAS closure** 內完成。
		//
		// 舊版是「先用一份快照跑完 gateway／金額／fingerprint 三道核對，再於稍後
		// 寫入」。那三道核對讀的是舊值：期間若有人改動 attempt 或訂單的授權資訊，
		// 我們仍會以通過核對的姿態寫下終態——核對因此只是形式。
		// 現在 CAS 落敗重讀後，整段核對會用最新值重跑一次。
		// 🔴 v0.3.0：`$core_entry` 是 core 在**呼叫我們之前**讀到的快照。
		//
		// 舊版拿它去比對 gateway 與金額——那是 CAS 之外的值，重試時不會更新。
		// 現在只用它做初步分流，真正的判定一律用 closure 內**這一次讀到的**
		// `_ys_refund_finalization[$request_id]`。
		$snapshot_gateway = (string) ( $core_entry['gateway_id'] ?? '' );

		$sync = OrderPaymentDetail::mutate(
			$order_id,
			static function ( array $fresh, int $attempt, &$decision ) use ( $request_id, $target, $mark, $snapshot_gateway ): ?array {
				$ledger  = is_array( $fresh['_ys_ecpay_refunds'] ?? null ) ? $fresh['_ys_ecpay_refunds'] : [];
				$current = is_array( $ledger[ $request_id ] ?? null ) ? $ledger[ $request_id ] : null;

				if ( null === $current ) {
					$decision = self::without_attempt( $fresh, $request_id, $mark, $snapshot_gateway );
					return null; // 沒有可以同步的紀錄，只回報事實
				}

				// (1) 🔴 core entry 以**這一次 CAS 讀到的**值重驗。
				//
				// 快照是 core 在呼叫我們之前讀的；CAS 重試之間 core 可能已經把請求
				// 改派、改金額、或設起旗標。用快照判定等於用過期的授權。
				$core_ledger  = is_array( $fresh['_ys_refund_finalization'] ?? null )
					? $fresh['_ys_refund_finalization']
					: [];
				$core_current = is_array( $core_ledger[ $request_id ] ?? null ) ? $core_ledger[ $request_id ] : null;

				if ( null === $core_current ) {
					$decision = [ 'action' => 'core_entry_gone' ];
					return null;
				}

				$core_gateway_now = (string) ( $core_current['gateway_id'] ?? '' );
				if ( self::GATEWAY_ID !== $core_gateway_now || self::GATEWAY_ID !== $snapshot_gateway ) {
					$decision = [ 'action' => 'gateway_mismatch', 'gateway' => $core_gateway_now ];
					return null;
				}

				// (1b) core 的終態必須與這次要寫的方向一致。core 說 aborted、我們卻
				// 要把 provider ledger 標成 done，兩邊會永久互相矛盾。
				// 🔴 接受 Core **實際**會寫出來的狀態。
				//
				// Core 在呼叫我們之前就已經把 paid 的 entry 標成 `provider_done`、
				// 把 aborted 的標成 `aborted_provider_rejected`。舊版只認
				// paid/aborted/submitting，於是每一次人工核定的同步都必然被拒——
				// provider ledger 永遠留在 pending，凍結永遠解不開。
				// 🔴 v0.3.0：**只接受 Core 實際寫得出來的那一個 terminal tuple。**
				//
				// 較早的修正接受了一整排狀態（paid／submitting／provider_done…）。那太寬：
				// `submitting` 代表「核定還沒完成」，把 provider ledger 標成終態等於
				// 在核心還沒下結論之前就解除凍結；`paid`／`failed`／`aborted` 這些
				// 名稱核心根本不會寫進 `status`。
				//
				// 核心的兩個終態是成對的（`YSRefundHandler::resolve_finalization()`）：
				//   paid    → status = 'provider_done'            ＋ provider_done === true
				//   aborted → status = 'aborted_provider_rejected' ＋ finalized === true
				//
				// 兩者都要**逐項 exact** 才算數：狀態字串對了而旗標沒設起來，代表寫入
				// 只完成一半，那時候同步 provider ledger 會讓兩邊永久互相矛盾。
				$core_status = (string) ( $core_current['status'] ?? '' );

				if ( 'paid' === $mark ) {
					if ( 'provider_done' !== $core_status ) {
						$decision = [ 'action' => 'core_status_inconsistent', 'status' => $core_status ];
						return null;
					}
					if ( true !== ( $core_current['provider_done'] ?? null ) ) {
						$decision = [ 'action' => 'core_flag_inconsistent', 'flag' => 'provider_done' ];
						return null;
					}
				} else {
					if ( 'aborted_provider_rejected' !== $core_status ) {
						$decision = [ 'action' => 'core_status_inconsistent', 'status' => $core_status ];
						return null;
					}
					if ( true !== ( $core_current['finalized'] ?? null ) ) {
						$decision = [ 'action' => 'core_flag_inconsistent', 'flag' => 'finalized' ];
						return null;
					}
					// aborted 代表「provider 沒退成」——provider_done 若為 true，兩個
					// 事實互相矛盾，不得同步。
					if ( true === ( $core_current['provider_done'] ?? null ) ) {
						$decision = [ 'action' => 'core_flag_inconsistent', 'flag' => 'provider_done' ];
						return null;
					}
				}

				// record-only（人工記帳、未經金流）的請求不該有 provider ledger 終態。
				if ( 'paid' === $mark && true === ( $core_current['record_only'] ?? null ) ) {
					$decision = [ 'action' => 'core_record_only' ];
					return null;
				}

				// (2) 金額：core 端必須是 canonical 整數，attempt 端必須逐值相符。
				$core_amount = \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::canonical_int( $core_current['amount'] ?? null );
				$our_amount  = \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::canonical_int( $current['amount'] ?? null );
				if ( null === $core_amount || null === $our_amount ) {
					$decision = [ 'action' => 'amount_unverifiable' ];
					return null;
				}
				if ( $core_amount !== $our_amount ) {
					$decision = [ 'action' => 'amount_mismatch', 'core' => $core_amount, 'ours' => $our_amount ];
					return null;
				}

				// (3) 完整六欄指紋：attempt 保存的識別碼必須與**當下**訂單的授權資訊
				// 一致。legacy attempt（v0.3.0 之前建立）缺這些欄位——那不是「跳過
				// 檢查」的理由，而是「無法證明是同一筆」，一律不自動同步。
				$order_fp = [
					'trade_no'          => (string) ( $fresh['trade_no'] ?? '' ),
					'merchant_trade_no' => (string) ( $fresh['mer_trade_no'] ?? '' ),
					'gwsr'              => (string) ( $fresh['gwsr'] ?? $fresh['ecpay_gwsr'] ?? '' ),
					'merchant_id'       => (string) ( $fresh['ecpay_merchant_id'] ?? '' ),
					'environment'       => (string) ( $fresh['ecpay_environment'] ?? '' ),
				];
				foreach ( $order_fp as $field => $order_value ) {
					$attempt_value = (string) ( $current[ $field ] ?? '' );
					if ( '' === $attempt_value || '' === $order_value ) {
						$decision = [ 'action' => 'fingerprint_unverifiable', 'field' => $field ];
						return null;
					}
					if ( $attempt_value !== $order_value ) {
						$decision = [
							'action'  => 'fingerprint_mismatch',
							'field'   => $field,
							'attempt' => $attempt_value,
							'order'   => $order_value,
						];
						return null;
					}
				}

				// (4) 狀態仲裁
				$status = (string) ( $current['status'] ?? '' );
				if ( 'pending' !== $status ) {
					$decision = [ 'action' => $status === $target ? 'already' : 'conflict', 'status' => $status ];
					return null;
				}

				$current['status']      = $target;
				$current['resolved_by'] = 'core-finalization-sync';
				$current['resolved_at'] = current_time( 'mysql' );

				$ledger[ $request_id ]      = $current;
				$fresh['_ys_ecpay_refunds'] = $ledger;
				$decision                   = [ 'action' => 'synced' ];

				return $fresh;
			}
		);

		$sync_decision = $sync->get_decision();
		$sync_action   = is_array( $sync_decision ) ? (string) ( $sync_decision['action'] ?? '' ) : '';
		$manual        = '——請人工核對後重新執行 wp ys-cart refund-finalization resolve';

		if ( 'missing' === $sync_action ) {
			return $results; // 不是本外掛要回報的退款 → 不回報
		}

		// 記成已退款時，YS CART 已經把這筆記成退好了，本外掛卻沒有送出過它，要請人到綠界後台確認錢實際有沒有退。
		$no_attempt = 'paid' === $mark
			? '綠界外掛沒有送出過這筆退款，請到綠界後台確認這筆錢實際有沒有退。'
			: '綠界外掛沒有這筆退款的送出紀錄。';

		if ( 'not_sent' === $sync_action ) {
			$message = $no_attempt . '這筆沒有凍結要解除';
			if ( 'paid' === $mark ) {
				YSLogger::warning( 'ecpay', '核心核定為已退款，但本外掛沒有這筆退款的送出紀錄', [
					'order_id'   => $order_id,
					'request_id' => $request_id,
				] );
				// 同步成功時 YS CART 不顯示外掛的回報，所以在命令列另外印出來。
				if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
					\WP_CLI::warning( $message );
				}
			}
			$results[] = [
				'provider'   => 'ecpay',
				'gateway_id' => self::GATEWAY_ID,
				'success'    => true,
				'message'    => $message,
			];
			return $results;
		}

		// 還凍結的另一筆：請求編號格式不對時不組指令。
		$frozen_id     = is_array( $sync_decision ) ? (string) ( $sync_decision['frozen_id'] ?? '' ) : '';
		$frozen_paid   = \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::resolve_command( $order_id, $frozen_id, 'paid' );
		$other_pending = $no_attempt . ( null === $frozen_paid
			? '還凍結的是另一筆退款，它還沒有記下結果。' . \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::BAD_REQUEST_ID
			: sprintf( '還凍結的是另一筆退款（請求 %1$s），它還沒有記下結果。請到綠界後台核對那一筆：已經完成時執行 %2$s，沒有完成時把指令裡的 paid 改成 aborted 再執行', $frozen_id, $frozen_paid ) );

		$refusals = [
			'gateway_mismatch'         => sprintf(
				'core entry 的 gateway（%s）非本外掛——request_id 撞號或 legacy entry 缺 gateway_id%s',
				'' !== $snapshot_gateway ? $snapshot_gateway : '缺',
				$manual
			),
			'core_entry_gone'          => '同步時讀不到 core 的退款請求，這次沒有同步' . $manual,
			'core_status_inconsistent' => sprintf(
				'core 的狀態（%s）不是本次方向（%s）唯一接受的終態'
					. '（paid→provider_done／aborted→aborted_provider_rejected）%s',
				is_array( $sync_decision ) ? (string) ( $sync_decision['status'] ?? '?' ) : '?',
				$target,
				$manual
			),
			'core_flag_inconsistent'   => sprintf(
				'core 的終態旗標（%s）與狀態不一致——核定寫入只完成一半，現在同步會讓兩邊永久互相矛盾%s',
				is_array( $sync_decision ) ? (string) ( $sync_decision['flag'] ?? '?' ) : '?',
				$manual
			),
			'amount_unverifiable'      => 'core 或 ecpay 的退款紀錄沒有可用的 amount，金額沒有比對，這次沒有同步' . $manual,
			'amount_mismatch'          => 'attempt 金額不符——疑錯單' . $manual,
			'fingerprint_unverifiable' => 'attempt 或訂單缺少識別碼，交易 fingerprint 沒有比對，這次沒有同步' . $manual,
			'fingerprint_mismatch'     => 'attempt 交易 fingerprint 不符——疑錯單' . $manual,
			'not_sent_other_pending'   => $other_pending,
			'conflict'                 => sprintf(
				'attempt 已為 %s，與核心核定（%s）衝突——請人工核對兩邊紀錄',
				is_array( $sync_decision ) ? (string) ( $sync_decision['status'] ?? '?' ) : '?',
				$target
			),
		];

		if ( isset( $refusals[ $sync_action ] ) ) {
			$results[] = [
				'provider'   => 'ecpay',
				'gateway_id' => self::GATEWAY_ID,
				'success'    => false,
				'message'    => $refusals[ $sync_action ],
			];
			return $results;
		}

		if ( 'already' === $sync_action ) {
			$results[] = [
				'provider'   => 'ecpay',
				'gateway_id' => self::GATEWAY_ID,
				'success'    => true,
				'message'    => '已同步為 ' . $target . '（冪等）',
			];
			return $results;
		}


		if ( ! $sync->is_persisted() || 'synced' !== $sync_action ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 核心核定同步失敗（CAS 落敗，本外掛 attempt 仍 pending＝全單凍結）', [
				'order_id'   => $order_id,
				'request_id' => $request_id,
				'mark'       => $mark,
			] );
			// 回報失敗給 core，讓 CLI 明確顯示「核心已核定，但本外掛未解除凍結」
			// 並附上手動補救指令（請求編號格式不對時不組指令）。
			$retry     = \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::resolve_command( $order_id, $request_id, $mark );
			$results[] = [
				'provider'   => 'ecpay',
				'gateway_id' => self::GATEWAY_ID,
				'success'    => false,
				'message'    => 'CAS 落敗（payment_detail 於期間被改寫），退款 attempt 仍為 pending；'
					. ( null === $retry ? \YangSheep\YSCartEcpay\Payment\CoreRefundAuthorization::BAD_REQUEST_ID : '請重新執行 ' . $retry ),
			];
			return $results;
		}

		YSLogger::warning( 'ecpay', '已依核心核定同步退款 attempt 狀態（解除本外掛全單凍結）', [
			'order_id'   => $order_id,
			'request_id' => $request_id,
			'status'     => $target,
		] );

		$results[] = [
			'provider'   => 'ecpay',
			'gateway_id' => self::GATEWAY_ID,
			'success'    => true,
			'message'    => '已同步為 ' . $target,
		];

		return $results;
	}

	/**
	 * 核心核定的退款在本外掛沒有紀錄時，要回報什麼。
	 *
	 * 送到綠界之前一定先寫下紀錄，所以沒有紀錄＝本外掛沒有送出這筆退款，也沒有它的凍結要解除。不回報的話，
	 * 核心會當成沒有同步，顯示「尚未解除凍結」。還有別筆退款沒有記下結果時，這張訂單仍然凍結，要說是哪一筆。
	 *
	 * 回 `missing`（不回報）：不是本外掛送金流的退款、核心的終態不完整、本外掛的紀錄讀不出來，或另外留有送出時的事實。
	 *
	 * @param array<string,mixed> $detail 這一次 CAS 讀到的 payment_detail
	 * @return array{action:string, frozen_id?:string}
	 */
	private static function without_attempt( array $detail, string $request_id, string $mark, string $snapshot_gateway ): array {
		$ledger  = $detail['_ys_ecpay_refunds'] ?? [];
		$core    = $detail['_ys_refund_finalization'][ $request_id ] ?? null;
		$core    = is_array( $core ) ? $core : [];
		$done    = true === ( $core['provider_done'] ?? null );
		$settled = 'paid' === $mark
			? 'provider_done' === ( $core['status'] ?? null ) && $done
			: 'aborted_provider_rejected' === ( $core['status'] ?? null ) && true === ( $core['finalized'] ?? null ) && ! $done;

		if ( ! $settled
			|| self::GATEWAY_ID !== ( $core['gateway_id'] ?? null )
			|| self::GATEWAY_ID !== $snapshot_gateway
			|| ! empty( $core['record_only'] )
			|| ! is_array( $ledger )
			|| array_key_exists( $request_id, $ledger )
			|| ! empty( $detail['_ys_ecpay_orphan_facts'][ $request_id ] ) ) {
			return [ 'action' => 'missing' ];
		}

		foreach ( $ledger as $frozen_id => $entry ) {
			if ( 'pending' === ( $entry['status'] ?? '' ) ) {
				return [ 'action' => 'not_sent_other_pending', 'frozen_id' => (string) $frozen_id ];
			}
		}

		return [ 'action' => 'not_sent' ];
	}
}
