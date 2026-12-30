<?php
/**
 * Front-end content filter.
 *
 * `the_content` をフィルタし、本文中の注釈 mark (`span.cam-anno`) を表示形式ごとに
 * 装飾する。本文非破壊を最優先とし、文字列正規表現ではなく DOMDocument で mark
 * 要素にのみ作用する（表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Active_Terms;
use ContentAnnotationManager\Annotation_Format;
use ContentAnnotationManager\Detect_Settings;
use ContentAnnotationManager\Exclude_Settings;
use ContentAnnotationManager\Extract\Dictionary_Builder;
use ContentAnnotationManager\Extract\Extractor;
use ContentAnnotationManager\Extract\Presets;
use ContentAnnotationManager\Template_Settings;
use ContentAnnotationManager\Term_Rest;

/**
 * Transforms annotation marks into their front-end representation.
 */
class Content_Filter {

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'the_content', [ $this, 'filter' ], 20 );
	}

	/**
	 * Filter post content, decorating annotation marks.
	 *
	 * @param string $content Post content HTML.
	 * @return string
	 */
	public function filter( $content ) {
		// 抜粋はタグが剥がされ、フィードは CSS・JS 無しで読まれるので、描画すると説明文や脚注の番号が文に混ざる。
		if ( is_admin() || ! is_string( $content ) || doing_filter( 'get_the_excerpt' ) || is_feed() ) {
			return $content;
		}
		// パスワードの入力フォームにも the_content が通るので、描画するとフォームの文に用語が付く。
		if ( post_password_required() ) {
			return $content;
		}

		$active     = Active_Terms::for_current_post();
		$has_mark   = false !== strpos( $content, Annotation_Format::MARK_CLASS );
		$has_active = ! empty( $active );

		// 二段高速パス: 手動 mark も active 用語も無ければ DOM パースしない（既存軽量性を維持）。
		if ( ! $has_mark && ! $has_active ) {
			return $content;
		}

		$dom = $this->load_dom( $content );
		if ( null === $dom ) {
			return $content;
		}

		// (A) 方式C: active_terms をマッチ箇所で span.cam-anno に包む（本文は無改変、(B) より先に実行）。
		// 既にレンダリング済み（--ready を含む）の本文には再注入しない。the_content の多重適用で
		// 2 回目以降に別の出現箇所へ装飾が"伝播"して重複するのを防ぐ（テキストマッチ特有の冪等性対策）。
		if ( $has_active && false === strpos( $content, 'cam-anno--ready' ) ) {
			// 本文に描画されるマークがある用語は差し込まない。差し込むと同じ用語に注釈が二重に付く。
			$marked = $has_mark ? $this->mark_term_ids( $dom ) : [];
			$active = array_values(
				array_filter(
					$active,
					static function ( $item ) use ( $marked ) {
						return ! in_array( (int) $item['term_id'], $marked, true );
					}
				)
			);
			$root   = $dom->getElementById( 'cam-root' );
			if ( $root && ! empty( $active ) ) {
				$this->inject_active_terms( $dom, $root, $active );
			}
		}

		// (B) 既存: span.cam-anno（手動 mark + (A) で生成した分）を 3 レンダラで装飾する。
		$xpath = new \DOMXPath( $dom );
		$nodes = $xpath->query(
			'//span[contains(concat(" ", normalize-space(@class), " "), " ' . Annotation_Format::MARK_CLASS . ' ")]'
		);
		if ( ! $nodes || 0 === $nodes->length ) {
			return $content;
		}

		$tooltip   = new Tooltip_Renderer();
		$box       = new Annotation_Box_Renderer();
		$footnotes = new Footnote_Collector();
		$excluded  = Exclude_Settings::excluded_tags();
		$index     = 0;
		$processed = false;

		foreach ( $nodes as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			// 二重処理ガード（the_content が複数回適用されるケース）。
			$class = (string) $node->getAttribute( 'class' );
			if ( false !== strpos( $class, 'cam-anno--ready' ) ) {
				continue;
			}
			// 除外コンテキスト（リンク内 / 見出し内 / コード内 等）はそのまま残す。
			if ( $this->is_excluded( $node, $excluded ) ) {
				continue;
			}

			$format = $node->getAttribute( 'data-cam-format' );
			$desc   = $node->getAttribute( 'data-cam-desc' );
			$url    = $node->getAttribute( 'data-cam-url' );

			// 登録用語にリンクしている場合は用語の内容をベースにし、span に保存された
			// 上書き（エディタで入力された項目のみ）が空でなければそれを優先する。
			// これにより用語編集画面の修正が再保存なしでフロントへ反映される。
			$term_id = (int) $node->getAttribute( 'data-cam-term' );
			if ( $term_id > 0 ) {
				$base = Term_Rest::term_fields( $term_id );
				if ( null !== $base ) {
					if ( '' === $format ) {
						$format = $base['format'];
					}
					if ( '' === $desc ) {
						$desc = $base['desc'];
					}
					if ( '' === $url ) {
						$url = $base['url'];
					}
				}
			}

			++$index;
			switch ( $format ) {
				case 'annotation':
					$box->collect( $dom, $node, $desc, $url, $index );
					break;
				case 'footnote':
					$footnotes->collect( $dom, $node, $desc, $url );
					break;
				default:
					$tooltip->render( $dom, $node, $desc, $url, $index );
					break;
			}
			$processed = true;
		}

		if ( ! $processed ) {
			return $content;
		}

		// 補足ボックスは各段落（mark を含むブロック）の末尾へまとめて出す。
		if ( $box->has_boxes() ) {
			$box->append_boxes( $dom );
		}

		if ( $footnotes->has_entries() ) {
			$root = $dom->getElementById( 'cam-root' );
			if ( $root ) {
				$footnotes->append_list( $dom, $root );
			}
		}

		$this->enqueue_front_assets();

		return $this->extract_dom( $dom );
	}

	/**
	 * Load a content fragment into a DOMDocument under a known root node.
	 *
	 * @param string $content HTML fragment.
	 * @return \DOMDocument|null
	 */
	private function load_dom( $content ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$dom      = new \DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$wrapped  = '<?xml encoding="utf-8" ?><div id="cam-root">' . $content . '</div>';
		$loaded   = $dom->loadHTML( $wrapped, LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $loaded ? $dom : null;
	}

	/**
	 * Serialize the inner HTML of the known root node.
	 *
	 * @param \DOMDocument $dom Document.
	 * @return string
	 */
	private function extract_dom( $dom ) {
		$root = $dom->getElementById( 'cam-root' );
		if ( ! $root ) {
			return $dom->saveHTML();
		}
		$html = '';
		foreach ( $root->childNodes as $child ) {
			$html .= $dom->saveHTML( $child );
		}
		return $html;
	}

	/**
	 * Determine whether a mark node sits inside an excluded ancestor.
	 *
	 * @param \DOMElement $node          The mark node.
	 * @param string[]    $excluded_tags Lowercase tag names to exclude.
	 * @return bool
	 */
	private function is_excluded( $node, $excluded_tags ) {
		if ( empty( $excluded_tags ) ) {
			return false;
		}
		$parent = $node->parentNode;
		while ( $parent instanceof \DOMElement ) {
			if ( in_array( strtolower( $parent->tagName ), $excluded_tags, true ) ) {
				return true;
			}
			$parent = $parent->parentNode;
		}
		return false;
	}

	/**
	 * Wrap the post's active terms in mark spans (方式C: 本文は無改変)。
	 *
	 * `_plg_cam_active_terms` の用語だけを対象に、検出エンジンの decorate_dom で初出を
	 * span.cam-anno に包む。生成した span は手動 mark と同形なので、後段 (B) の既存
	 * ループが term_fields() で内容を解決し 3 レンダラへ流す（レンダラは無改修）。
	 *
	 * @param \DOMDocument $dom    Document.
	 * @param \DOMElement  $root   cam-root element.
	 * @param array<int,array<string,mixed>> $active Sanitized active terms.
	 * @return void
	 */
	private function inject_active_terms( $dom, $root, $active ) {
		$term_ids   = Active_Terms::term_ids( $active );
		$format_map = Active_Terms::format_map( $active );
		$preset     = Presets::active();

		$dict = Dictionary_Builder::build( $term_ids, $preset, Detect_Settings::PROFILE_ARTICLE, $format_map );
		if ( $dict->is_empty() ) {
			return;
		}

		$extractor = new Extractor(
			[
				'excluded_tags'     => Exclude_Settings::excluded_tags(),
				'exclude_selectors' => Exclude_Settings::excluded_selectors(),
				'preset'            => $preset,
				'mark_class'        => Annotation_Format::MARK_CLASS,
			]
		);
		$extractor->decorate_dom( $dom, $root, $dict );
	}

	public function rendered_term_ids( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, Annotation_Format::MARK_CLASS ) ) {
			return [];
		}
		$dom = $this->load_dom( $content );
		if ( null === $dom ) {
			return [];
		}
		return $this->mark_term_ids( $dom );
	}

	private function mark_term_ids( $dom ) {
		$xpath    = new \DOMXPath( $dom );
		$nodes    = $xpath->query(
			'//span[contains(concat(" ", normalize-space(@class), " "), " ' . Annotation_Format::MARK_CLASS . ' ")][@data-cam-term]'
		);
		$excluded = Exclude_Settings::excluded_tags();
		$ids      = [];
		foreach ( $nodes ? $nodes : [] as $node ) {
			if ( ! $node instanceof \DOMElement || $this->is_excluded( $node, $excluded ) ) {
				continue;
			}
			$term_id = (int) $node->getAttribute( 'data-cam-term' );
			if ( $term_id > 0 ) {
				$ids[ $term_id ] = $term_id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Enqueue the front-end assets registered by Plugin and inject template CSS vars.
	 *
	 * @return void
	 */
	private function enqueue_front_assets() {
		$handle = 'plg_cam_front';
		if ( wp_style_is( $handle, 'registered' ) && ! wp_style_is( $handle, 'enqueued' ) ) {
			wp_enqueue_style( $handle );
			wp_add_inline_style( $handle, Template_Settings::css_vars() );
		}
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_enqueue_script( $handle );
		}
	}
}
