<?php
declare(strict_types=1);

/**
 * 檢查沒過時把子行程說了什麼印出來：結束碼、錯誤輸出、記下的錯誤、標準輸出，全部合計最多 2,000 字。
 * 金鑰（16 碼英數混合）與 32 碼以上的雜湊、憑證、密文一律遮掉。
 *
 * @param array<string,array{exit?:mixed,stderr?:string,stdout?:string,log?:list<string>}> $children 名稱 => 結果
 */
function ecpay_child_output( array $children ): string {
	$text = '';
	foreach ( $children as $name => $child ) {
		$text .= "  CHILD {$name} exit=" . (string) ( $child['exit'] ?? '?' );
		foreach ( [ 'stderr' => $child['stderr'] ?? '', 'log' => implode( '；', $child['log'] ?? [] ), 'stdout' => $child['stdout'] ?? '' ] as $part => $value ) {
			$value = trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
			$text .= '' === $value ? '' : " {$part}={$value}";
		}
		$text .= "\n";
	}
	$text = (string) preg_replace( [
		'/(?<![A-Za-z0-9])(?=[A-Za-z]*[0-9])(?=[0-9]*[A-Za-z])[A-Za-z0-9]{16}(?![A-Za-z0-9])/',
		'/(?=[A-Za-z+%=]*[0-9])[A-Za-z0-9+%=]{32,}/',
	], '[遮蔽]', $text );

	return 1 === preg_match( '/\A.{2000}/us', $text, $head ) ? $head[0] . "…\n" : $text;
}
