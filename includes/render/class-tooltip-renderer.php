<?php
/**
 * Tooltip renderer.
 *
 * 注釈 mark を「ツールチップ」表示に変換する。トリガ（mark）に a11y 属性を付け、
 * 説明文を内包する tooltip 要素を子として追加する。説明文はテキストノードとして
 * 追加し、URL は esc_url_raw を通すことで本文非破壊と XSS 耐性を確保する。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decorates an annotation mark as an accessible tooltip.
 */
class Tooltip_Renderer {

	/**
	 * Transform the given mark node in place into a tooltip trigger.
	 *
	 * @param \DOMDocument $dom   Owning document.
	 * @param \DOMElement  $node  The annotation mark (`span.cam-anno`).
	 * @param string       $desc  Description text.
	 * @param string       $url   Optional detail URL.
	 * @param int          $index Unique index for id generation.
	 * @return void
	 */
	public function render( $dom, $node, $desc, $url, $index ) {
		$tip_id = 'cam-tip-' . $index;

		$class = trim( (string) $node->getAttribute( 'class' ) . ' cam-anno--tooltip cam-anno--ready' );
		$node->setAttribute( 'class', $class );
		$node->setAttribute( 'tabindex', '0' );
		$node->setAttribute( 'aria-describedby', $tip_id );

		$tip = $dom->createElement( 'span' );
		$tip->setAttribute( 'class', 'cam-tip' );
		$tip->setAttribute( 'role', 'tooltip' );
		$tip->setAttribute( 'id', $tip_id );

		if ( '' !== (string) $desc ) {
			$tip->appendChild( $dom->createTextNode( (string) $desc ) );
		}

		if ( '' !== (string) $url ) {
			$safe_url = esc_url_raw( $url );
			if ( '' !== $safe_url ) {
				$link = $dom->createElement( 'a' );
				$link->setAttribute( 'href', $safe_url );
				$link->setAttribute( 'class', 'cam-tip__link' );
				$link->setAttribute( 'rel', 'noopener' );
				$link->appendChild( $dom->createTextNode( __( 'Learn more', 'plasaku-term-annotation-manager' ) ) );
				$tip->appendChild( $link );
			}
		}

		$node->appendChild( $tip );
	}
}
