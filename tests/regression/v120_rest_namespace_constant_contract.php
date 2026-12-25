<?php
declare(strict_types=1);

/**
 * PHP 8.6 棄用名稱是 namespace 的類別常數（宣告時就出警告）。外掛自己的程式不再宣告；
 * 站內付 2.0 的六條路由照舊註冊在 ys-ecommerce/v1。
 *
 * Run: php tests/regression/v120_rest_namespace_constant_contract.php
 */

$root  = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
$pass  = 0;
$fail  = 0;
$check = static function ( string $label, bool $ok, mixed $seen = null ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $seen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
};

$declared = [];
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( 'php' !== $file->getExtension() ) {
		continue;
	}
	$tokens = array_values( array_filter( PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ), static fn( PhpToken $t ): bool => ! $t->isIgnorable() ) );
	foreach ( $tokens as $i => $token ) {
		if ( ! $token->is( T_CONST ) ) {
			continue;
		}
		// const 之後到等號之間最後一個 token 是常數名（中間可能有型別）。
		$name = '';
		for ( $j = $i + 1; isset( $tokens[ $j ] ) && '=' !== $tokens[ $j ]->text && ';' !== $tokens[ $j ]->text; $j++ ) {
			$name = $tokens[ $j ]->text;
		}
		if ( 'namespace' === strtolower( $name ) ) {
			$declared[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) ) . ':' . $token->line;
		}
	}
}
$check( 'src declares no class constant named namespace', [] === $declared, $declared );

define( 'ABSPATH', $root . '/' );
$routes = [];
function register_rest_route( string $namespace, string $route, array $args ): void { $GLOBALS['routes'][] = $namespace . $route; }
require $root . '/src/Api/EcpgPaymentController.php';
\YangSheep\YSCartEcpay\Api\EcpgPaymentController::register_checkout_routes();
\YangSheep\YSCartEcpay\Api\EcpgPaymentController::register_callback_routes();
sort( $routes );
$check( 'the six routes stay under ys-ecommerce/v1', array_map( static fn( string $path ): string => 'ys-ecommerce/v1/ecpay/ecpg/' . $path, [ 'charge-saved', 'confirm', 'pay', 'result', 'return', 'token' ] ) === $routes, $routes );

echo "RESULT {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
