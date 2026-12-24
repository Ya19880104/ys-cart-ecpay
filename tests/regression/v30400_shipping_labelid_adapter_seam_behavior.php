<?php
/**
 * TASK031：綠界已存物流單的通知接縫與常駐 adapter。
 * 真 Plugin、真 adapter／型錄；核心管線、開關及 DB 為有限替身（任何 DB 呼叫都會拋出）。
 * 整合無鎖收據後，原 S01～S04（交給 Core 的已驗標籤身分）改由 v087 走真 notify() 與真收據流程核對（I-S2）。
 * 整合 O-2（裁定）：R01～R03 在物流憑證已設時跑；R04 核物流憑證全未設時通知路由不註冊。
 * 非作者審 K-1／O-7 補格：R01～R03 呼叫真 register_public_routes()（路由註冊為記錄替身），
 * O7a／O7b 讀真型錄 manifest_methods() 的宣告型別。
 * 用法：php -n -d sys_temp_dir=G:/tmp 本檔 --core=<固定核心匯出> [--root=<外掛根>]
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $opts = getopt('', ['root:', 'core:']);
    $root = rtrim((string) ($opts['root'] ?? dirname(__DIR__, 2)), '/\\');
    $core = rtrim((string) ($opts['core'] ?? ''), '/\\');
    if (!is_file($core . '/src/Services/Shipping/YSCarrierAdapter.php')) {
        fwrite(STDERR, "usage: --core=<固定核心匯出> [--root=<外掛根>]\n");
        exit(2);
    }
    function __(string $value, string $domain = ''): string { return $value; }
    function current_time(string $kind): string { return '2026-12-06 00:00:00'; }
    function wp_json_encode(mixed $value): string { return (string) json_encode($value); }
    function wp_remote_post(mixed ...$args): never { throw new \LogicException('HTTP forbidden.'); }
    /** 路由註冊替身：只記下命名空間＋路徑與參數，不碰 WP REST server。 */
    $GLOBALS['seam_routes'] = [];
    function register_rest_route(string $namespace, string $route, array $args = []): bool {
        $GLOBALS['seam_routes'][] = ['route' => $namespace . $route, 'args' => $args];
        return true;
    }
    final class SeamNoDatabase {
        public static int $calls = 0;
        public function __call(string $name, array $args): never {
            ++self::$calls;
            throw new \LogicException('Business projection must not run after pipeline failure.');
        }
    }
    $GLOBALS['wpdb'] = new SeamNoDatabase();
}

namespace YangSheep\Ecommerce\Services\Shipping {
    final class YSShippingPipelineService {
        public static array $calls = [];
        public static function advance_from_carrier_status(int $id, string $status, string $reason = '', array $extra = [], bool $publish = true): array {
            self::$calls[] = compact('id', 'status', 'reason', 'extra', 'publish');
            return ['success' => false, 'persisted' => false];
        }
    }
}

namespace YangSheep\Ecommerce\Shipping {
    final class YSShippingRegistry {
        public static array $registered = [];
        public static function register(object $method): void { self::$registered[] = $method; }
    }
}

namespace YangSheep\YSCartEcpay\Support {
    final class ShippingMethodOperability {
        public static array $flags = ['provider' => true, 'capability' => true, 'method' => true];
        public static int $queries = 0;
        public static function has_operable_method(): bool {
            ++self::$queries;
            return !in_array(false, self::$flags, true);
        }
        public static function is_operable(string $id): bool { return !in_array(false, self::$flags, true); }
    }
    /** 舊核心路徑的付款總開關：一律關，讓路由格只看物流。 */
    final class Settings {
        public static function enabled(): bool { return false; }
        public static function gateway_enabled(string $alias): bool { return false; }
        /** 整合 D-0822（付款路由只看付款憑證）：付款憑證一律未設，付款路由不註冊，路由格只看物流。 */
        public static function has_payment_credentials(): bool { return false; }
        /** O-2（比照 D-0822）：物流通知路由只看任一物流憑證已設；R01～R03 設為已設，R04 設為未設。 */
        public static bool $logistics = true;
        public static function has_any_logistics_credentials(): bool { return self::$logistics; }
    }
}

namespace YangSheep\YSCartEcpay\Payment {
    final class EcpayPaymentCatalog {
        public static function id_to_alias(): array { return []; }
    }
}

namespace YangSheep\YSCartEcpay\Ecpg {
    final class EcpgOrderContext {
        public const GATEWAY_ID = 'ys_ec_ecpay_ecpg_credit';
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService as Pipeline;
    use YangSheep\Ecommerce\Shipping\YSShippingRegistry as Registry;
    use YangSheep\YSCartEcpay\Api\EcpayLogisticsController as Controller;
    use YangSheep\YSCartEcpay\Plugin;
    use YangSheep\YSCartEcpay\Services\Shipping\Adapters\EcpayShippingAdapter;
    use YangSheep\YSCartEcpay\Shipping\Ecpay\EcpayShippingCatalog as Catalog;
    use YangSheep\YSCartEcpay\Support\ShippingMethodOperability as Operability;

    require $core . '/src/Enums/YSShippingPipelineState.php';
    require $core . '/src/Services/Shipping/YSCarrierAdapter.php';
    require $root . '/src/Shipping/Ecpay/EcpayShippingCatalog.php';
    require $root . '/src/Services/Shipping/Adapters/EcpayShippingAdapter.php';
    require $root . '/src/Api/EcpayLogisticsController.php';
    require $root . '/src/Plugin.php';

    $pass = 0; $fail = 0;
    $check = static function (string $cell, bool $ok) use (&$pass, &$fail): void {
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . $cell . PHP_EOL;
    };
    // I-S2：S01～S04（已驗出貨單身分、固定物流商、事件與延後發布）在整合無鎖收據後改由 v087 走真 notify() 與真收據流程核對；
    // 本檔不再以反射直呼投影入口（那會略過收據、也假設零 DB 呼叫，與無鎖收據流程不符）。
    $plugin = Plugin::instance();
    foreach (['provider', 'capability', 'method', 'all'] as $off) {
        Operability::$flags = ['provider' => true, 'capability' => true, 'method' => true];
        if ('all' === $off) Operability::$flags = array_fill_keys(array_keys(Operability::$flags), false);
        else Operability::$flags[$off] = false;
        Operability::$queries = 0;
        $adapter = $plugin->register_carrier_adapter(null, 'ecpay');
        $check('A01/' . $off . ' 關閉仍能提供真物流adapter', $adapter instanceof EcpayShippingAdapter && 'ecpay' === $adapter->get_id());
        $check('A02/' . $off . ' adapter解析不讀結帳開關', 0 === Operability::$queries);
        $check('A03/' . $off . ' 真adapter仍會轉譯到店與取貨', $adapter instanceof EcpayShippingAdapter
            && 'arrived_at_store' === $adapter->map_to_pipeline_state('2063') && 'delivered' === $adapter->map_to_pipeline_state('2067'));
        Registry::$registered = [];
        $plugin->register_shipping_methods();
        $check('A04/' . $off . ' 停用時結帳方式與新建單requester仍不開放', [] === Registry::$registered
            && null === $plugin->register_shipping_requester(null, new stdClass()));
    }
    $existing = new stdClass();
    $check('A05 既有adapter優先不覆寫', $existing === $plugin->register_carrier_adapter($existing, 'ecpay'));
    foreach (['payuni', 'manual', '', 'ECPAY'] as $other) {
        $check('A06/' . $other . ' 不認領其他provider', null === $plugin->register_carrier_adapter(null, $other));
    }

    // K-1：已存物流單的貨態通知路由不隨結帳方式開關消失（不在＝綠界收404，超過重送期就永久遺失）；
    // 門市回呼只服務結帳選店，仍隨開關。付款開關在替身一律關，這裡只看物流路由。
    $notify_route = 'ys-ecommerce/v1/ecpay/logistics-notify';
    $store_route = 'ys-ecommerce/v1/ecpay/store-callback';
    \YangSheep\YSCartEcpay\Support\Settings::$logistics = true;
    foreach (['none', 'provider', 'capability', 'method', 'all'] as $off) {
        Operability::$flags = ['provider' => true, 'capability' => true, 'method' => true];
        if ('all' === $off) Operability::$flags = array_fill_keys(array_keys(Operability::$flags), false);
        elseif ('none' !== $off) Operability::$flags[$off] = false;
        $GLOBALS['seam_routes'] = [];
        $plugin->register_public_routes();
        $routes = $GLOBALS['seam_routes'];
        $notify = array_values(array_filter($routes, static fn(array $r): bool => $notify_route === $r['route']));
        $store = array_values(array_filter($routes, static fn(array $r): bool => $store_route === $r['route']));
        $route_args = $notify[0]['args'] ?? [];
        $check('R01/' . $off . ' 物流通知路由恰註冊一次，方式全停用也在', 1 === count($notify));
        $check('R02/' . $off . ' 通知路由仍接真控制器notify與入站權限', 'POST' === ($route_args['methods'] ?? null)
            && ($route_args['callback'][0] ?? null) instanceof Controller && 'notify' === ($route_args['callback'][1] ?? null)
            && [Controller::class, 'notify_permission'] === ($route_args['permission_callback'] ?? null));
        $check('R03/' . $off . ' 門市回呼只在有可用方式時註冊，其他路由不多開', ('none' === $off ? 1 : 0) === count($store)
            && count($routes) === count($notify) + count($store));
    }

    // O-2（裁定，比照付款 D-0822）：任一物流憑證都沒設時物流通知路由不註冊（驗不了章，路由只會回 400）；
    // 方式開關照舊不影響通知路由，門市回呼照舊只看有沒有可用方式。
    \YangSheep\YSCartEcpay\Support\Settings::$logistics = false;
    foreach (['none', 'provider', 'capability', 'method', 'all'] as $off) {
        Operability::$flags = ['provider' => true, 'capability' => true, 'method' => true];
        if ('all' === $off) Operability::$flags = array_fill_keys(array_keys(Operability::$flags), false);
        elseif ('none' !== $off) Operability::$flags[$off] = false;
        $GLOBALS['seam_routes'] = [];
        $plugin->register_public_routes();
        $routes = $GLOBALS['seam_routes'];
        $notify = array_values(array_filter($routes, static fn(array $r): bool => $notify_route === $r['route']));
        $store = array_values(array_filter($routes, static fn(array $r): bool => $store_route === $r['route']));
        $check('R04/' . $off . ' 物流憑證全未設：通知路由不註冊，門市回呼照舊只看可用方式', 0 === count($notify)
            && ('none' === $off ? 1 : 0) === count($store) && count($routes) === count($store));
    }
    \YangSheep\YSCartEcpay\Support\Settings::$logistics = true;

    // O-7：核心只認 cvs／home 宣告；逐方式核手寫期待，宅配不可宣告成其他型別。
    $expected_types = [
        'ys_ec_ecpay_ship_family' => 'cvs', 'ys_ec_ecpay_ship_family_c2c' => 'cvs',
        'ys_ec_ecpay_ship_unimart' => 'cvs', 'ys_ec_ecpay_ship_unimart_c2c' => 'cvs',
        'ys_ec_ecpay_ship_hilife' => 'cvs', 'ys_ec_ecpay_ship_hilife_c2c' => 'cvs',
        'ys_ec_ecpay_ship_unimart_freeze' => 'cvs',
        'ys_ec_ecpay_ship_tcat' => 'home', 'ys_ec_ecpay_ship_tcat_chilled' => 'home',
        'ys_ec_ecpay_ship_tcat_frozen' => 'home', 'ys_ec_ecpay_ship_post' => 'home',
    ];
    $declared_types = [];
    foreach (Catalog::manifest_methods() as $entry) {
        $declared_types[(string) ($entry['id'] ?? '')] = $entry['shipping_type'] ?? null;
    }
    ksort($expected_types);
    ksort($declared_types);
    $only_core_types = [] !== $declared_types;
    foreach ($declared_types as $type) {
        $only_core_types = $only_core_types && in_array($type, ['cvs', 'home'], true);
    }
    $check('O7a manifest宣告型別全在核心接受的cvs/home內', $only_core_types);
    $check('O7b 逐方式等於手寫期待：7超商cvs、黑貓3與郵局home', $expected_types === $declared_types);

    // 停用的方式沒有註冊，YS CART 顯示的是宣告名稱；要和啟用時（方式類別的 get_title()）逐字相同，看得出是綠界的。
    require $core . '/src/Shipping/YSShippingInterface.php';
    require $root . '/src/Shipping/Ecpay/EcpayShipping.php';
    $enabled_titles = [];
    $declared_titles = [];
    foreach (Catalog::manifest_methods() as $entry) {
        $class = (string) $entry['class'];
        require_once $root . '/src/Shipping/Ecpay/' . substr($class, (int) strrpos($class, '\\') + 1) . '.php';
        $enabled_titles[$entry['id']] = (new $class())->get_title();
        $declared_titles[$entry['id']] = $entry['label'];
    }
    $check('N1 停用時的宣告名稱和啟用時逐字相同', 11 === count($enabled_titles) && $enabled_titles === $declared_titles);
    $check('N2 外掛設定頁的物流名稱也相同', $enabled_titles === array_column(Catalog::admin_rows(), 'label', 'id'));
    $check('N3 名稱寫出綠界，只寫一次', '綠界黑貓宅配（常溫）' === ($declared_titles['ys_ec_ecpay_ship_tcat'] ?? '')
        && [] === array_filter($declared_titles, static fn(string $title): bool => 1 !== substr_count($title, '綠界')));
    echo 'RESULT ' . $pass . ' PASS / ' . $fail . " FAIL; true Plugin/Controller/adapter, finite gates/pipeline; DB/HTTP/AES NOT_RUN\n";
    exit($fail ? 1 : 0);
}
