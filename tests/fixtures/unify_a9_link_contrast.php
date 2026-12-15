<?php
/** 讀取實際核心主題 token，核物流設定文字連結的淺深色對比。 */
declare( strict_types = 1 );

/** @return array<string,array<string,string>> */
function a9_link_theme_tokens( string $core ): array {
	$file = $core . '/assets/css/admin/ysca-kh-bootstrap.css';
	if ( ! is_file( $file ) ) { throw new RuntimeException( 'Missing core link-token stylesheet' ); }
	$css = (string) file_get_contents( $file );
	if ( ! preg_match( '/\.text-primary-emphasis\s*\{\s*color:\s*var\(--bs-primary-text-emphasis\)\s*!important\s*;?\s*\}/', $css ) ) {
		throw new RuntimeException( 'Primary text class must consume the semantic theme token' );
	}
	$themes = [];
	preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
	foreach ( $rules as $rule ) {
		if ( ! str_contains( $rule[1], '#ysca-admin.ysca-kh' ) || ! str_contains( $rule[2], '--bs-primary-text-emphasis:' ) || ! str_contains( $rule[2], '--bs-body-bg:' ) ) { continue; }
		$theme = str_contains( $rule[1], '[data-bs-theme=dark]' ) ? 'dark' : 'light';
		if ( isset( $themes[ $theme ] ) ) { throw new RuntimeException( 'Ambiguous theme token block' ); }
		preg_match_all( '/(?:^|;)\s*(--bs-[a-z0-9-]+)\s*:\s*([^;]+)/', $rule[2], $properties, PREG_SET_ORDER );
		foreach ( $properties as $property ) { $themes[ $theme ][ $property[1] ] = trim( $property[2] ); }
		foreach ( [ '--bs-primary-text-emphasis', '--bs-link-color', '--bs-body-bg', '--bs-tertiary-bg' ] as $name ) {
			if ( ! isset( $themes[ $theme ][ $name ] ) ) { throw new RuntimeException( 'Missing theme token: ' . $name ); }
		}
	}
	if ( ! isset( $themes['light'], $themes['dark'] ) ) { throw new RuntimeException( 'Both theme palettes are required' ); }
	return $themes;
}

/** @return array{float,float,float} */
function a9_link_rgb( string $hex ): array {
	if ( ! preg_match( '/\A#([0-9a-f]{3}|[0-9a-f]{6})\z/i', $hex, $match ) ) { throw new RuntimeException( 'Unresolved or non-opaque colour token' ); }
	$hex = $match[1];
	if ( strlen( $hex ) === 3 ) { $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2]; }
	return [ (float) hexdec( substr( $hex, 0, 2 ) ), (float) hexdec( substr( $hex, 2, 2 ) ), (float) hexdec( substr( $hex, 4, 2 ) ) ];
}

function a9_link_luminance( string $hex ): float {
	$rgb = array_map( static function ( float $channel ): float {
		$channel /= 255;
		return $channel <= 0.04045 ? $channel / 12.92 : ( ( $channel + 0.055 ) / 1.055 ) ** 2.4;
	}, a9_link_rgb( $hex ) );
	return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
}

function a9_link_ratio( string $foreground, string $background ): float {
	$a = a9_link_luminance( $foreground ); $b = a9_link_luminance( $background );
	return ( max( $a, $b ) + 0.05 ) / ( min( $a, $b ) + 0.05 );
}
