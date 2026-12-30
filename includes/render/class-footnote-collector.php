<?php
/**
 * Footnote collector.
 *
 * 注釈 mark を「脚注」表示に変換する。本文には連番の参照リンクを付け、説明を蓄積して
 * `the_content` 末尾に脚注リストを 1 回だけ出力する。説明はテキストノード、URL は
 * esc_url_raw を通す（表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Template_Settings;

/**
 * Accumulates footnote marks and appends a single end-of-content list.
 */
class Footnote_Collector {

	/**
	 * Collected entries: list of [ 'n' => int, 'desc' => string, 'url' => string ].
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $entries = [];

	/**
	 * Whether any footnote has been collected.
	 *
	 * @return bool
	 */
	public function has_entries() {
		return ! empty( $this->entries );
	}

	/**
	 * Mark a footnote reference in place and store its content for the list.
	 *
	 * @param \DOMDocument $dom  Owning document.
	 * @param \DOMElement  $node The annotation mark (`span.cam-anno`).
	 * @param string       $desc Description text.
	 * @param string       $url  Optional detail URL.
	 * @return void
	 */
	public function collect( $dom, $node, $desc, $url ) {
		$n      = count( $this->entries ) + 1;
		$ref_id = 'cam-fnref-' . $n;
		$fn_id  = 'cam-fn-' . $n;

		$class = trim( (string) $node->getAttribute( 'class' ) . ' cam-anno--footnote cam-anno--ready' );
		$node->setAttribute( 'class', $class );

		// 参照リンク <sup><a id=ref href=#fn>[n]</a></sup> を mark の直後に挿入。
		$sup = $dom->createElement( 'sup' );
		$sup->setAttribute( 'class', 'cam-fn-ref' );

		$a = $dom->createElement( 'a' );
		$a->setAttribute( 'id', $ref_id );
		$a->setAttribute( 'href', '#' . $fn_id );
		$a->appendChild( $dom->createTextNode( '[' . $n . ']' ) );
		$sup->appendChild( $a );

		if ( $node->parentNode ) {
			$node->parentNode->insertBefore( $sup, $node->nextSibling );
		}

		$this->entries[] = [
			'n'    => $n,
			'desc' => (string) $desc,
			'url'  => (string) $url,
		];
	}

	/**
	 * Append the footnote list to the given container node.
	 *
	 * @param \DOMDocument $dom  Owning document.
	 * @param \DOMElement  $root Container to append the list into.
	 * @return void
	 */
	public function append_list( $dom, $root ) {
		if ( empty( $this->entries ) ) {
			return;
		}

		$section = $dom->createElement( 'section' );
		$section->setAttribute( 'class', 'cam-footnotes' );

		$heading = $dom->createElement( 'h2' );
		$heading->setAttribute( 'class', 'cam-footnotes__title' );
		$settings = Template_Settings::get();
		$heading->appendChild( $dom->createTextNode( (string) $settings['footnote_title'] ) );
		$section->appendChild( $heading );

		$list = $dom->createElement( 'ol' );
		$list->setAttribute( 'class', 'cam-footnotes__list' );

		foreach ( $this->entries as $entry ) {
			$li = $dom->createElement( 'li' );
			$li->setAttribute( 'id', 'cam-fn-' . $entry['n'] );

			if ( '' !== $entry['desc'] ) {
				$li->appendChild( $dom->createTextNode( $entry['desc'] . ' ' ) );
			}

			if ( '' !== $entry['url'] ) {
				$safe_url = esc_url_raw( $entry['url'] );
				if ( '' !== $safe_url ) {
					$link = $dom->createElement( 'a' );
					$link->setAttribute( 'href', $safe_url );
					$link->setAttribute( 'class', 'cam-footnotes__link' );
					$link->setAttribute( 'rel', 'noopener' );
					$link->appendChild( $dom->createTextNode( __( 'Learn more', 'plasaku-term-annotation-manager' ) ) );
					$li->appendChild( $link );
					$li->appendChild( $dom->createTextNode( ' ' ) );
				}
			}

			// 本文へ戻るリンク。
			$back = $dom->createElement( 'a' );
			$back->setAttribute( 'href', '#cam-fnref-' . $entry['n'] );
			$back->setAttribute( 'class', 'cam-footnotes__back' );
			$back->setAttribute( 'aria-label', __( 'Back to content', 'plasaku-term-annotation-manager' ) );
			$back->appendChild( $dom->createTextNode( '↩' ) );
			$li->appendChild( $back );

			$list->appendChild( $li );
		}

		$section->appendChild( $list );
		$root->appendChild( $section );
	}
}
