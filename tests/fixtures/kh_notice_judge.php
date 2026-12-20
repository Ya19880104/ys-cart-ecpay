<?php
/**
 * 重做頁存檔結果的畫法判讀（v30000、v077 共用）。
 * 核心有中央浮出通知與原位紅字時：浮出通知是 span[hidden][data-ysca-operation-feedback]（交付後刪掉 data-ysca-operation-query 列的網址鍵），
 * 原位紅字是 .ysca-notice-line（紅字一律 role=alert）。判讀只看實際畫面，不看外掛原始碼。
 */
declare( strict_types = 1 );

/** @return list<string> */
function kh_notice_classes( DOMElement $node ): array {
	return preg_split( '/\s+/', trim( $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
}

/** @return list<DOMElement> 畫面上所有浮出通知的隱藏節點。 */
function kh_notice_feedbacks( DOMXPath $xp ): array {
	$out = [];
	foreach ( $xp->query( '//*[@data-ysca-operation-feedback]' ) as $node ) {
		$out[] = $node;
	}
	return $out;
}

/** 浮出通知節點：span、hidden、種類、要清的網址鍵、文字都要對。 */
function kh_notice_feedback_is( DOMElement $node, string $type, string $query, string $text ): bool {
	return 'span' === $node->nodeName && $node->hasAttribute( 'hidden' )
		&& $type === $node->getAttribute( 'data-ysca-operation-feedback' )
		&& $query === $node->getAttribute( 'data-ysca-operation-query' )
		&& $text === trim( $node->textContent );
}

/** @return list<DOMElement> 畫面上所有原位紅字（含灰字）。 */
function kh_notice_lines( DOMXPath $xp ): array {
	$out = [];
	foreach ( $xp->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ysca-notice-line ")]' ) as $node ) {
		$out[] = $node;
	}
	return $out;
}

/** 原位紅字：重做頁的紅色、role=alert、文字對。 */
function kh_notice_line_is( DOMElement $node, string $text ): bool {
	return 'div' === $node->nodeName && 'alert' === $node->getAttribute( 'role' )
		&& in_array( 'text-danger-emphasis', kh_notice_classes( $node ), true )
		&& $text === trim( $node->textContent );
}

/** 某個語氣的帶框提示有幾個（核心提示元件的身分 class ysca-notice--{tone}）。 */
function kh_notice_boxes( DOMXPath $xp, string $tone ): int {
	return $xp->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ysca-notice--' . $tone . ' ")]' )->length;
}

/**
 * 紅字在哪裡：
 * - 表單內容最上方（前面只有隱藏欄位或其他紅字）回 ''；
 * - 段落開頭（段落內容那一疊的第一批，前面只有其他紅字）回段落標題；
 * - 頁面頂部那一疊（表單外、不在段落裡、在「綠界設定分頁」之前；前面只有浮出通知節點或其他紅字）回 'top'；
 * - 其他位置回 null。
 */
function kh_notice_slot( DOMXPath $xp, DOMElement $line ): ?string {
	for ( $before = $line->previousSibling; null !== $before; $before = $before->previousSibling ) {
		if ( ! $before instanceof DOMElement ) {
			if ( '' !== trim( $before->textContent ) ) {
				return null;
			}
			continue;
		}
		if ( in_array( 'ysca-notice-line', kh_notice_classes( $before ), true )
			|| ( 'input' === $before->nodeName && 'hidden' === $before->getAttribute( 'type' ) )
			|| $before->hasAttribute( 'data-ysca-operation-feedback' ) ) {
			continue;
		}
		return null;
	}
	$parent = $line->parentNode;
	if ( ! $parent instanceof DOMElement ) {
		return null;
	}
	if ( 'form' === $parent->nodeName ) {
		return 'ys-cart-ecpay-settings-form' === $parent->getAttribute( 'id' ) ? '' : null;
	}
	if ( 0 === $xp->query( 'ancestor::form | ancestor::section', $line )->length ) {
		return 1 === $xp->query( 'following::*[@aria-label="綠界設定分頁"]', $line )->length ? 'top' : null;
	}
	// 段落：section > 標題列 div ＋ 內容 div > 那一疊 div > 紅字。
	$body = $parent->parentNode;
	$section = $body instanceof DOMElement ? $body->parentNode : null;
	if ( 'div' !== $parent->nodeName || ! $body instanceof DOMElement || 'div' !== $body->nodeName
		|| ! $section instanceof DOMElement || 'section' !== $section->nodeName
		|| $body->firstElementChild !== $parent || $section->lastElementChild !== $body ) {
		return null;
	}
	$title = $xp->query( './div[1]//h6', $section );
	return 1 === $title->length ? trim( $title->item( 0 )->textContent ) : null;
}

/** 讓核心元件照重做頁畫（離線渲染器的 YSAdminAssets 替身看這兩個值），再收下輸出。 */
function kh_notice_capture( callable $draw ): string {
	$_GET = [ 'page' => 'ys-provider-ecpay', 'tab' => 'api' ];
	$GLOBALS['a9_core_enabled'] = true;
	ob_start();
	$draw();
	return (string) ob_get_clean();
}
