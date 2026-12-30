<?php
/**
 * Annotation box renderer.
 *
 * 注釈 mark を「補足ボックス」表示に変換する。トリガ（mark）は本文中にそのまま残し、
 * 補足ボックスは mark を含む段落（ブロック）の末尾へまとめて挿入する。block 要素が
 * 文中に割り込んで文章が強制改行される問題を避けるためで、同じ段落に複数の注釈が
 * あれば出現順に積む。説明文はテキストノード、URL は esc_url_raw を通す
 * （表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decorates annotation marks and appends supplementary boxes at block end.
 */
class Annotation_Box_Renderer {

	/**
	 * Pending box groups keyed by the containing block's object id.
	 *
	 * Each entry: [ 'block' => \DOMElement, 'boxes' => \DOMElement[] ].
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $groups = [];

	/**
	 * Whether any box has been collected.
	 *
	 * @return bool
	 */
	public function has_boxes() {
		return ! empty( $this->groups );
	}

	/**
	 * Decorate a mark in place and queue its supplementary box for block-end output.
	 *
	 * @param \DOMDocument $dom   Owning document.
	 * @param \DOMElement  $node  The annotation mark (`span.cam-anno`).
	 * @param string       $desc  Description text.
	 * @param string       $url   Optional detail URL.
	 * @param int          $index Unique index for id generation.
	 * @return void
	 */
	public function collect( $dom, $node, $desc, $url, $index ) {
		$box_id = 'cam-box-' . $index;

		$class = trim( (string) $node->getAttribute( 'class' ) . ' cam-anno--annotation cam-anno--ready' );
		$node->setAttribute( 'class', $class );
		$node->setAttribute( 'aria-details', $box_id );

		$box = $dom->createElement( 'span' );
		$box->setAttribute( 'class', 'cam-box' );
		$box->setAttribute( 'role', 'note' );
		$box->setAttribute( 'id', $box_id );

		// 対象の用語（mark のテキスト）を見出しとして先頭に出し、どの語の説明か明示する。
		$term = trim( (string) $node->textContent );
		if ( '' !== $term ) {
			$term_el = $dom->createElement( 'span' );
			$term_el->setAttribute( 'class', 'cam-box__term' );
			$term_el->setAttribute( 'data-cam-sep', _x( ': ', 'between a term and its explanation in an annotation box', 'plasaku-term-annotation-manager' ) );
			$term_el->appendChild( $dom->createTextNode( $term ) );
			$box->appendChild( $term_el );
		}

		if ( '' !== (string) $desc ) {
			$box->appendChild( $dom->createTextNode( (string) $desc ) );
		}

		if ( '' !== (string) $url ) {
			$safe_url = esc_url_raw( $url );
			if ( '' !== $safe_url ) {
				$link = $dom->createElement( 'a' );
				$link->setAttribute( 'href', $safe_url );
				$link->setAttribute( 'class', 'cam-box__link' );
				$link->setAttribute( 'rel', 'noopener' );
				$link->appendChild( $dom->createTextNode( __( 'Learn more', 'plasaku-term-annotation-manager' ) ) );
				$box->appendChild( $link );
			}
		}

		$block = $this->containing_block( $node );
		if ( null === $block ) {
			// ブロックが特定できなければ従来どおり mark 直後へ挿入する。
			if ( $node->parentNode ) {
				$node->parentNode->insertBefore( $box, $node->nextSibling );
			}
			return;
		}

		$key = spl_object_id( $block );
		if ( ! isset( $this->groups[ $key ] ) ) {
			$this->groups[ $key ] = [
				'block' => $block,
				'boxes' => [],
			];
		}
		$this->groups[ $key ]['boxes'][] = $box;
	}

	/**
	 * Append every queued box to the end of its containing block.
	 *
	 * `.cam-box` は display:block なので、段落末尾へ追加するだけで段落本文の下へ
	 * 改行表示される。複数注釈は collect 時の出現順に積まれる。
	 *
	 * @param \DOMDocument $dom Owning document.
	 * @return void
	 */
	public function append_boxes( $dom ) {
		foreach ( $this->groups as $group ) {
			$block = $group['block'];
			if ( ! $block instanceof \DOMElement ) {
				continue;
			}
			foreach ( $group['boxes'] as $box ) {
				$block->appendChild( $box );
			}
		}
	}

	/**
	 * Find the nearest block-level ancestor that should host the boxes.
	 *
	 * mark が <strong> などインライン要素に包まれていても、その外側の段落
	 * （p / li / blockquote 等）を返す。該当が無ければ cam-root 直下の最上位要素を
	 * 返し、それも無ければ null。
	 *
	 * @param \DOMElement $node The mark node.
	 * @return \DOMElement|null
	 */
	private function containing_block( $node ) {
		$blocks = [ 'p', 'li', 'dd', 'dt', 'blockquote', 'figcaption', 'td', 'th', 'div', 'section', 'article', 'aside', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];
		$parent = $node->parentNode;
		$top    = null;
		while ( $parent instanceof \DOMElement ) {
			if ( 'div' === strtolower( $parent->tagName ) && 'cam-root' === $parent->getAttribute( 'id' ) ) {
				break;
			}
			if ( in_array( strtolower( $parent->tagName ), $blocks, true ) ) {
				return $parent;
			}
			$top    = $parent;
			$parent = $parent->parentNode;
		}
		return $top;
	}
}
