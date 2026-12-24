<?php
declare(strict_types=1);

namespace YangSheep\YSCartEcpay\Payment;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Gateways\YSGatewayInterface;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartEcpay\Plugin;
use YangSheep\YSCartEcpay\Support\OrderPaymentDetail;
use YangSheep\YSCartEcpay\Support\Settings;

abstract class EcpayGatewayBase implements YSGatewayInterface {
	private bool $merchant_trade_no_fallback = false;

	/**
	 * 這個方式在型錄裡的 descriptor。
	 *
	 * 🔴 型錄查不到就是**設定錯誤**，不是「用預設值頂一下」的情況：一個不在型錄裡
	 * 的方式，manifest 認不得它、後台列不出它、`is_method_enabled()` 也對不到
	 * alias——它會是一個半開的方式。與其讓它帶著空白的 ChoosePayment 去簽表單，
	 * 不如在這裡就停下來。
	 *
	 * @return array<string,mixed>
	 * @throws \LogicException 方式不在 {@see EcpayPaymentCatalog}
	 */
	protected function descriptor(): array {
		$descriptor = EcpayPaymentCatalog::get( $this->get_id() );
		if ( null === $descriptor ) {
			throw new \LogicException(
				sprintf( '付款方式 %s 不在 EcpayPaymentCatalog 型錄中。', $this->get_id() )
			);
		}

		return $descriptor;
	}

	/** 後台開關與 legacy 設定 key 用的短名（型錄導出）。 */
	protected function gateway_key(): string {
		return (string) $this->descriptor()['alias'];
	}

	/** 綠界 AIO `ChoosePayment` 欄位值（型錄導出）。 */
	protected function choose_payment(): string {
		return (string) $this->descriptor()['choose_payment'];
	}

	/**
	 * 這個方式額外要送的 AIO 欄位。
	 *
	 * 型錄裡的靜態值（例如銀聯的 `UnionPay=1`）由這裡導出；值取自設定的方式
	 * （例如分期期數）覆寫本方法。
	 *
	 * @return array<string,string>
	 */
	protected function extra_aio_fields(): array {
		$extra = $this->descriptor()['extra_fields'] ?? [];

		return is_array( $extra ) ? $extra : [];
	}

	public function get_title(): string {
		return (string) $this->descriptor()['title'];
	}

	public function get_description(): string {
		return '使用綠界 ECPay AIO 金流付款。';
	}

	public function get_icon(): string {
		return 'dashicons-money-alt';
	}

	/**
	 * YS CART「金流設置」用這個結果決定那一列能不能按。在那一頁只看供應商，單獨關掉的方式才按得回來；
	 * 其他地方照舊，關掉的方式就是沒有啟用（結帳另有 YS CART 自己的方式開關擋著）。
	 */
	public function is_enabled(): bool {
		$state = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
		if ( class_exists( $state )
			&& ! $state::is_method_enabled( 'payment', $this->get_id(), Plugin::manifest() )
			&& ! ( Plugin::is_payment_setup_screen() && $state::is_capability_enabled( 'ys_ecpay', 'payment', Plugin::manifest() ) ) ) {
			return false;
		}

		return Settings::gateway_enabled( $this->gateway_key() ) && Settings::has_payment_credentials();
	}

	public function is_available( array $order_data ): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		$total = $order_data['total'] ?? $order_data['order_total'] ?? null;
		// 核心算不出金額（null）或金額是 0 時照樣列出，和藍新、街口一致；送出付款時仍以訂單的實際金額檢查。
		if ( ! is_numeric( $total ) || ! ( $total > 0 ) ) {
			return true;
		}
		$total = (float) $total;
		return $total >= $this->get_min_amount()
			&& ( 0.0 === $this->get_max_amount() || $total <= $this->get_max_amount() );
	}

	/**
	 * 這個方式的最低金額（型錄導出）。
	 *
	 * 🔴 BNPL 的 3,000 元下限寫在型錄，意義是「金額不足時結帳頁就不顯示這個
	 * 方式」——而不是讓消費者選了、填完資料、才在綠界那邊收到
	 * 「BNPL 金額未達最低」被退回來。
	 */
	public function get_min_amount(): float {
		return (float) $this->descriptor()['min_amount'];
	}

	public function get_max_amount(): float {
		return 0.0;
	}

	public function process_payment( int $order_id ): array {
		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => __( '找不到這張訂單，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。', 'ys-cart-ecpay' ),
			];
		}

		if ( ! Settings::has_payment_credentials() ) {
			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => __( '綠界金流設定不完整，付款沒有送出，也沒有扣款。請改用其他付款方式。', 'ys-cart-ecpay' ),
			];
		}

		// 讀取失敗不得當成空陣列：續作時要靠它認出「這個 operation 已經有交易編號」。
		$payment_detail_before = OrderPaymentDetail::read( $order_id );
		if ( null === $payment_detail_before ) {
			return [
				'success'   => false,
				'outcome'   => 'provider_unavailable',
				'retryable' => true,
				'message'   => __( '這次沒有讀到這張訂單的付款紀錄，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳。', 'ys-cart-ecpay' ),
			];
		}

		// 同一次付款重用已記錄的編號。新編號必須先落盤，才能交出付款表單。
		$merchant_trade_no = $this->make_merchant_trade_no( $order_id, $payment_detail_before, (string) ( $order->order_number ?? '' ) );
		if ( '' === $merchant_trade_no ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 無法導出穩定的交易識別，拒絕簽發付款表單', [
				'order_id' => $order_id,
			] );

			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => __( '這次沒有產生綠界訂單編號，付款沒有送出，也沒有扣款。請重新整理頁面後再結帳，或改用其他付款方式。', 'ys-cart-ecpay' ),
			];
		}

		// v0.3.0：先算出實際要送出的金額（非 canonical TWD 正整數會直接拋例外），
		// 並在**送出付款表單之前**連同環境與商店身分一起持久化。
		try {
			$form_data = ( new EcpayPaymentClient() )->build_aio_form(
				$order,
				$merchant_trade_no,
				$this->choose_payment(),
				$this->extra_aio_fields()
			);
		} catch ( \InvalidArgumentException $e ) {
			YSLogger::error( 'ecpay', '建單金額不合法，拒絕簽發付款表單', [
				'order_id' => $order_id,
				'message'  => $e->getMessage(),
			] );

			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => $e->getMessage(),
			];
		} catch ( \RuntimeException $e ) {
			// 🔴 v0.2.16：表單建構受 reader lease 保護——設定 commit 期間（或
			// 前次 commit crash 未修復）丟例外＝本次未送出任何付款，可重試。
			return [
				'success'   => false,
				'outcome'   => 'provider_unavailable',
				'retryable' => true,
				'message'   => $e->getMessage(),
			];
		}

		$credential_context = is_array( $form_data['credential_context'] ?? null )
			? $form_data['credential_context']
			: null;
		unset( $form_data['credential_context'] );
		$error = $this->persist_payment_identity(
			$order_id,
			$merchant_trade_no,
			(int) ( $form_data['charged_amount'] ?? 0 ),
			[],
			$credential_context
		);
		if ( null !== $error ) {
			return $error;
		}

		return [
			'success'      => true,
			'redirect_url' => $form_data['action_url'],
			'form_data'    => $form_data,
			'message'      => '',
		];
	}

	/**
	 * 建單識別的持久化（v0.5.0 由 process_payment 抽出，導轉與站內付共用）
	 *
	 * payment_detail 走核心共用 CAS（YSPaymentDetailStore），其餘為獨立純量欄位。
	 *
	 * 🔴 兩段寫入任一失敗都**必須**中止建單：
	 *   - `mer_trade_no` 是這筆交易與綠界之間唯一的對應鍵——付款通知靠它找回訂單、退款靠它
	 *     送 DoAction。舊版忽略回傳值仍把付款表單交給使用者，於是消費者付了款，而我們沒有
	 *     任何欄位可以認回這筆錢。
	 *   - gateway identity：付款通知回來時核心以 gateway_id 決定由哪個 provider 處理、退款以
	 *     它判定歸屬；沒寫進去卻讓使用者付了款，這筆交易在系統裡不屬於任何 gateway。
	 *
	 * @param int                 $order_id
	 * @param string              $merchant_trade_no 穩定交易識別（見 make_merchant_trade_no）
	 * @param int                 $charged_amount    **實際送出的金額**——退款端據此判定全額／部分
	 * @param array<string,mixed> $extra_detail      方式專屬的額外 payment_detail 鍵（例如站內付的流程種類）
	 * @param array{merchant_id:string,environment:string}|null $credential_context 已簽表單／請求的非機密憑證快照
	 * @return array<string,mixed>|null null＝全部落盤；否則是可直接回傳的失敗結果
	 */
	protected function persist_payment_identity( int $order_id, string $merchant_trade_no, int $charged_amount, array $extra_detail = [], ?array $credential_context = null ): ?array {
		$method_id = $this->get_id();
		if ( null === $credential_context ) {
			$credentials = Settings::payment_credentials();
			$environment = ! empty( $credentials['test_mode'] ) ? 'stage' : 'live';
			$merchant_id = (string) ( $credentials['merchant_id'] ?? '' );
		} else {
			$environment = is_string( $credential_context['environment'] ?? null )
				? $credential_context['environment']
				: '';
			$merchant_id = is_string( $credential_context['merchant_id'] ?? null )
				? trim( $credential_context['merchant_id'] )
				: '';
		}
		if ( '' === $merchant_id || ! in_array( $environment, [ 'stage', 'live' ], true ) ) {
			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => __( '綠界金流設定不完整，付款沒有送出，也沒有扣款。請改用其他付款方式。', 'ys-cart-ecpay' ),
			];
		}

		$persisted = EcpayPaymentAttempt::bind_payment_identity(
			$order_id,
			$method_id,
			$merchant_trade_no,
			$charged_amount,
			$environment,
			$merchant_id,
			$extra_detail
		);

		if ( ! $persisted->is_persisted() ) {
			YSLogger::error( 'ecpay', 'CRITICAL: 建單 payment_detail 寫入失敗，拒絕簽發付款表單', array_merge(
				[
					'order_id'          => $order_id,
					'merchant_trade_no' => $merchant_trade_no,
					'method'            => $method_id,
				],
				$persisted->to_log_context()
			) );

			return [
				'success'   => false,
				'outcome'   => 'rejected_terminal',
				'retryable' => false,
				'message'   => __( '沒有收到付款資料寫入完成的回覆，付款沒有送出，也沒有扣款。請重新整理頁面後再付款一次，或改用其他付款方式。', 'ys-cart-ecpay' ),
			];
		}

		if ( $this->merchant_trade_no_fallback ) {
			YSPaymentMerchantTradeNo::record_fallback( $order_id, 'ecpay' );
		}

		return null;
	}

	/** Declare record-only refunds; credit overrides this with its existing option. */
	public function supports_gateway_refund(): bool {
		return false;
	}

	public function process_refund( int $order_id, float $amount, string $reason = '', array $context = [] ): array {
		unset( $order_id, $amount, $reason, $context );
		return [ 'success' => false, 'message' => __( '這個綠界付款方式不能從本站退款，這次沒有送出退款。請到綠界後台處理退款。', 'ys-cart-ecpay' ) ];
	}

	public function supports_token(): bool {
		return false;
	}

	public function process_token_charge( int $subscription_id, float $override_amount = 0.0 ): array {
		unset( $subscription_id, $override_amount );
		return [ 'success' => false, 'message' => __( '這個綠界付款方式不能自動扣款，這次沒有送出扣款。請改用人工付款。', 'ys-cart-ecpay' ) ];
	}

	public function get_settings_fields(): array {
		return [];
	}

	/**
	 * 沿用已綁定的交易編號，否則預留這次送給綠界的編號。
	 */
	protected function make_merchant_trade_no( int $order_id, array $payment_detail = [], string $order_number = '' ): string {
		$this->merchant_trade_no_fallback = false;
		$dispatch = '\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch';

		if ( ! class_exists( $dispatch ) || ! method_exists( $dispatch, 'current_operation_key' ) ) {
			return '';
		}

		$key = (string) $dispatch::current_operation_key();
		if ( '' === $key ) {
			return '';
		}

		$legacy = 'YS' . strtoupper( substr( hash( 'sha256', $key ), 0, 18 ) );
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			$selection = EcpayPaymentAttempt::reserve_merchant_trade_no( $order_id, $this->get_id(), $order_number, $legacy );
			$this->merchant_trade_no_fallback = $selection['fallback'];
			return $selection['number'];
		}

		$recorded_key = (string) ( $payment_detail['ecpay_operation_key'] ?? '' );
		$recorded_mtn = (string) ( $payment_detail['mer_trade_no'] ?? '' );
		if ( '' !== $recorded_key && '' !== $recorded_mtn && hash_equals( $key, $recorded_key ) ) {
			return $recorded_mtn;
		}

		return $legacy;
	}
}
