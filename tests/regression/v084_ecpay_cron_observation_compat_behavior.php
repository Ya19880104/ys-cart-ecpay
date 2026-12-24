<?php
/** J-02: actual Core settlement consumer; HTTP/settings/storage only are fixtures. */
declare(strict_types=1);
namespace {
 define('ABSPATH', __DIR__ . '/');
 $core_root = '';
 foreach ($argv as $arg) { if (str_starts_with($arg, '--core-root=')) { $core_root = substr($arg, 12); } }
 if (!is_file($core_root . '/src/Services/Payment/YSPaymentSettlementPolicy.php')) { fwrite(STDERR, "--core-root must identify the reviewed Core source copy\n"); exit(2); }
 // 核心新版另外拆出來的付款類別（3.0.5 起讀付款明細用 YSPaymentDetailJson）用到時才載；舊版沒有這些檔。下面有替身的類別不經過這裡。
 spl_autoload_register(static function (string $class) use ($core_root): void {
  $prefix = 'YangSheep\\Ecommerce\\Services\\Payment\\';
  $file = $core_root . '/src/Services/Payment/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
  if (str_starts_with($class, $prefix) && is_file($file)) { require_once $file; }
 });
 foreach (['Enums/YSPaymentType.php','DTOs/YSPaymentDetailDTO.php','Services/Payment/YSPaymentReconcileResult.php','Services/Payment/YSPaymentReconcilerInterface.php','Services/Payment/YSPaymentReconcileRegistry.php','Services/Payment/YSPaymentReconciliationService.php','Services/Payment/YSPaymentSettlementPolicy.php'] as $file) { require_once $core_root . '/src/' . $file; }
}
namespace YangSheep\Ecommerce {
 final class YSEcommerce {
  public static function get_instance(): self { return new self(); }
  public function get_setting(string $key, mixed $default=null): mixed { if ('payment_reconcile_max_holds' === $key) { return 3; } throw new \LogicException('unexpected setting: ' . $key); }
 }
}
namespace YangSheep\Ecommerce\Models {
 final class YSOrder {
  public static function forget(int $id): void { if (501 !== $id) { throw new \LogicException('unexpected order id'); } }
  public static function find(int $id): object { if (501 !== $id) { throw new \LogicException('unexpected order id'); } return clone $GLOBALS['v084_order']; }
 }
}
namespace YangSheep\Ecommerce\Utils {
 final class YSLogger { public static function error(mixed ...$args): void { throw new \LogicException('unexpected exception in actual Core consumer'); } }
}
namespace YangSheep\Ecommerce\Services\Payment\Reconcilers {
 class YSPayuniPaymentReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {
  public function supports(object $order): bool { return false; }
  public function reconcile(object $order): \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult { throw new \LogicException('unrelated provider must not reconcile'); }
 }
 final class YSShoplinePaymentReconciler extends YSPayuniPaymentReconciler {}
}
namespace YangSheep\YSCartEcpay\Support {
	final class Settings {
		public static array $credentials = [];
		public static function payment_credentials(): array { return self::$credentials; }
		public static function payment_query_endpoint(): string { return self::$credentials['test_mode'] ? 'https://payment-stage.ecpay.com.tw/Cashier/QueryTradeInfo/V5' : 'https://payment.ecpay.com.tw/Cashier/QueryTradeInfo/V5'; }
	}
	final class ProviderMaintenanceLock {
		public static bool $ready = true;
		public static function reader_lease(): ?object { return self::$ready ? (object) [ 'token' => 'fixture-reader' ] : null; }
		public static function reader_fence( string $token ): bool { return self::$ready && 'fixture-reader' === $token; }
	}
}
namespace YangSheep\YSCartEcpay\Ecpg {
	final class EcpgOrderContext { public const GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit'; }
}
namespace {
	use YangSheep\YSCartEcpay\Support\Settings;
	use YangSheep\YSCartEcpay\Support\CheckMacValue;
	use YangSheep\YSCartEcpay\Support\ProviderMaintenanceLock;
	use YangSheep\YSCartEcpay\Ecpg\EcpgAesCodec;
	use YangSheep\YSCartEcpay\Payment\EcpgPaymentReconciler;
	use YangSheep\YSCartEcpay\Payment\EcpayPaymentReconciler;
	final class V084Error { public function get_error_message(): string { return 'fixture timeout'; } }
	function is_wp_error( mixed $value ): bool { return $value instanceof V084Error; }
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function wp_remote_post( string $url, array $args ): array|V084Error {
		++$GLOBALS['v084_http'];
		$credentials = Settings::$credentials;
		if ( ! empty( $GLOBALS['v084_rotate'] ) ) { Settings::$credentials = array_replace( $credentials, [ 'merchant_id' => 'ROTATED', 'test_mode' => false ] ); }
		if ( ! empty( $GLOBALS['v084_timeout'] ) ) { return new V084Error(); }
		$data = $GLOBALS['v084_response'];
		if ( str_contains( $url, '/1.0.0/' ) ) {
			$body = json_encode( [ 'TransCode' => 1, 'Data' => ! empty( $GLOBALS['v084_bad_auth'] ) ? 'invalid-cipher' : EcpgAesCodec::encrypt( $data, $credentials['hash_key'], $credentials['hash_iv'] ) ] );
		} else {
			$data['CheckMacValue'] = ! empty( $GLOBALS['v084_bad_auth'] ) ? 'BAD' : CheckMacValue::generate( $data, $credentials['hash_key'], $credentials['hash_iv'], 'sha256' );
			$body = http_build_query( $data );
		}
		return [ 'code' => $GLOBALS['v084_status'], 'body' => $body ];
	}
	$root = dirname( __DIR__, 2 );
	// 整合後：解析線（EcpayAmount::from_wire）是本線金額解析的唯一入口。
	foreach ( [ 'Support/EcpayAmount.php', 'Support/CheckMacValue.php', 'Support/HttpFormClient.php', 'Ecpg/EcpgAesCodec.php', 'Ecpg/EcpgClient.php', 'Payment/EcpayPaymentClient.php', 'Payment/EcpgPaymentReconciler.php', 'Payment/EcpayPaymentReconciler.php' ] as $file ) { require_once $root . '/src/' . $file; }

 use YangSheep\Ecommerce\Services\Payment\YSPaymentReconciliationService as CoreService;
 use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy as CorePolicy;
 function do_action(string $hook, mixed ...$args): void {
  if ('ys_ec_register_payment_reconcilers' !== $hook || 1 !== count($args)) { throw new \LogicException('unexpected hook'); }
  $args[0]->register($GLOBALS['v084_reconciler']);
 }
 $pass=0; $fail=0;
 $check=static function(string $label,bool $ok) use (&$pass,&$fail): void { echo ($ok?'PASS ':'FAIL ') . $label . "\n"; $ok?++$pass:++$fail; };
 $old_text='無法連線金流、金流回應無法解讀，或金流回覆仍在處理中。';
 foreach (['ecpg','legacy'] as $protocol) {
  $gateway='ecpg' === $protocol?'ys_ec_ecpay_ecpg_credit':'ys_ec_ecpay_credit';
  foreach (['unpaid','not_sent','http_timeout','unsupported'] as $scenario) {
   Settings::$credentials=['merchant_id'=>'3002607','test_mode'=>true,'hash_key'=>'0123456789abcdef','hash_iv'=>'fedcba9876543210'];
   ProviderMaintenanceLock::$ready='not_sent' !== $scenario;
   $GLOBALS['v084_http']=0; $GLOBALS['v084_rotate']=false; $GLOBALS['v084_timeout']='http_timeout' === $scenario;
   $GLOBALS['v084_status']=200; $GLOBALS['v084_bad_auth']=false;
   $data=['MerchantID'=>'3002607','MerchantTradeNo'=>'YSFIXTURE501','TradeNo'=>'PROVIDER501','TradeAmt'=>'100','TradeStatus'=>'0','PaymentType'=>'Credit','RtnCode'=>1];
   $GLOBALS['v084_response']='ecpg' === $protocol?['MerchantID'=>$data['MerchantID'],'RtnCode'=>1,'OrderInfo'=>['MerchantTradeNo'=>$data['MerchantTradeNo'],'TradeNo'=>$data['TradeNo'],'TradeAmt'=>$data['TradeAmt'],'TradeStatus'=>'0']]:$data;
   $pins=['ecpay_merchant_id'=>'3002607','ecpay_environment'=>'stage','ecpay_merchant_trade_no'=>'YSFIXTURE501','mer_trade_no'=>'YSFIXTURE501','ecpay_charged_amount'=>100,'payment_provider'=>'ecpay','payment_method'=>$gateway];
   if ('unsupported' === $scenario) { unset($pins['ecpay_merchant_trade_no'],$pins['mer_trade_no']); }
   $GLOBALS['v084_order']=(object)['id'=>501,'status'=>'pending','total'=>'100.00','currency'=>'TWD','gateway_id'=>$gateway,'payment_method'=>$gateway,'payment_detail'=>json_encode($pins)];
   $observer='ecpg' === $protocol?new EcpgPaymentReconciler():new EcpayPaymentReconciler();
   $GLOBALS['v084_reconciler']=$observer;
   $decision=CoreService::reconcile_before_timeout(clone $GLOBALS['v084_order'], CoreService::SETTLEMENT_CONTEXT);
   $facts=$observer->get_observation(); $label="$protocol $scenario";
   $check("$label actual Core retains legacy conservative queried count", ('unsupported' !== $scenario) === $decision['queried']);
   // 0.5.16：站內付查到「還沒付款」時只交出這兩格答案（沒有 kind，下面的文字與放行結果都照舊）；其他情況仍然什麼都不帶。
   $core_answer='ecpg' === $protocol && 'unpaid' === $scenario?['queried'=>true,'return_state'=>'unpaid']:[];
   $check("$label actual Core result does not gain private admin observation", $core_answer === $decision['observation']);
   $check("$label actual merchant wording projection remains old unknown text", $old_text === CorePolicy::observation_text((string)($decision['observation']['kind']??'unknown'),(string)($decision['observation']['reason']??'')));
   $check("$label private query facts remain independently accurate", ('unpaid' === $scenario?'unpaid':'unknown') === ($facts['kind']??null) && (in_array($scenario,['unpaid','http_timeout'],true)) === ($facts['queried']??null));
   $check("$label exactly expected mock HTTP calls", (in_array($scenario,['unpaid','http_timeout'],true)?1:0) === $GLOBALS['v084_http']);
   $check("$label no status change or payment authority", 'pending' === $GLOBALS['v084_order']->status && false === $decision['handled'] && false === $decision['allow_timeout']);
   if ('unsupported' !== $scenario) {
    $guard=$decision['query_guard'];
    $check("$label actual Core fresh row guard retains original claim", $guard($pins,$GLOBALS['v084_order']) && !$guard(array_replace($pins,['mer_trade_no'=>'OTHER']),$GLOBALS['v084_order']));
   }
  }
 }
 echo "v084 actual Core cron compatibility PASS={$pass} FAIL={$fail}\n";
 exit($fail?1:0);
}
