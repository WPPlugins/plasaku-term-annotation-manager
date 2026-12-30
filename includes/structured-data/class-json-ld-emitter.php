<?php
/**
 * Emits schema.org JSON-LD into <head> for singular posts (構造化データ).
 *
 * 設定 ON のときだけ `wp_head` にフックし、表示中の単一投稿で注釈されている用語を
 * `DefinedTerm` の @graph として出力する。妥当データが無ければ何も出さない。
 *
 * 用語ソースは **方式C（`Active_Terms`）と本文マーク（`data-cam-term`）の和集合**。
 * 個別記事の採用は本文へ `span.cam-anno[data-cam-term]` を挿す方式（ADR 2026-06-22）に
 * 変わっており、方式C だけでは編集画面で注釈した記事を取りこぼすため両方を見る。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\StructuredData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Active_Terms;
use ContentAnnotationManager\Render\Content_Filter;
use ContentAnnotationManager\Render\Glossary;
use ContentAnnotationManager\Settings_Page;
use ContentAnnotationManager\Term_Rest;

/**
 * wp_head emitter for term structured data.
 */
final class Json_Ld_Emitter {

	/** 用語集ページ ID を保持する共有 option（用語集フェーズで UI 化）。 */
	const OPTION_GLOSSARY_PAGE = 'plg_cam_glossary_page_id';

	/**
	 * Register hooks (ON のときだけ wp_head に乗る)。
	 *
	 * @return void
	 */
	public function init() {
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'wp_head', [ $this, 'emit_singular' ], 10 );
	}

	/**
	 * Whether structured data output is enabled (既定 ON)。
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( Settings_Page::OPTION_STRUCTURED_DATA, 1 );
	}

	/**
	 * Emit the JSON-LD <script> for the current singular post (or nothing).
	 *
	 * @return void
	 */
	public function emit_singular() {
		if ( ! self::enabled() || ! is_singular() ) {
			return;
		}
		// wp_head はループ前なので get_the_ID()/for_current_post() は使えない。
		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return;
		}

		$json = self::build_json( $post_id );
		if ( '' === $json ) {
			return;
		}

		// JSON に esc_* / wp_kses をかけると壊れる。
		wp_print_inline_script_tag( $json, [ 'type' => 'application/ld+json' ] );
	}

	/**
	 * Build the encoded JSON-LD string for a post, or '' when nothing to emit.
	 *
	 * 通常の単一投稿: 注釈用語の `DefinedTerm` ＋ 軽量 set ノード。
	 * 用語集ページ（OPTION_GLOSSARY_PAGE 指定）: 全用語の `DefinedTermSet`（hasDefinedTerm）も
	 * 出す。set ノードの `@id` は graph() がデデュープする。
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function build_json( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || '' !== $post->post_password ) {
			return '';
		}
		$permalink = get_permalink( $post_id );
		$base_url  = is_string( $permalink ) ? $permalink : '';

		$nodes       = self::annotated_nodes( $post_id, $base_url );
		$is_glossary = self::is_glossary_page( $post_id );

		// 注釈も無く用語集ページでもなければ何も出さない。
		if ( empty( $nodes ) && ! $is_glossary ) {
			return '';
		}

		if ( $is_glossary ) {
			$set = Schema_Builder::defined_term_set(
				Glossary::public_term_fields(),
				[
					'set_id'   => self::set_id(),
					'set_url'  => self::set_url(),
					'base_url' => $base_url,
				]
			);
			if ( null !== $set ) {
				$nodes[] = $set;
			}
		} else {
			$nodes[] = Schema_Builder::term_set_node(
				[
					'set_id'  => self::set_id(),
					'set_url' => self::set_url(),
				]
			);
		}

		if ( empty( $nodes ) ) {
			return '';
		}

		$graph = Schema_Builder::graph( $nodes );
		if ( null === $graph ) {
			return '';
		}

		$json = wp_json_encode(
			$graph,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
		);
		return ( is_string( $json ) && '' !== $json ) ? $json : '';
	}

	/**
	 * Build DefinedTerm nodes for a post's annotated terms (publish+enabled ゲート)。
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $base_url Permalink used for @id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function annotated_nodes( $post_id, $base_url ) {
		$term_ids = self::resolve_term_ids( $post_id );
		if ( empty( $term_ids ) ) {
			return [];
		}
		$set_id = self::set_id();
		$nodes  = [];
		foreach ( $term_ids as $term_id ) {
			$fields = Term_Rest::term_fields( $term_id ); // 無効はここで落ちる。
			if ( null === $fields ) {
				continue;
			}
			$node = Schema_Builder::defined_term(
				$fields,
				[
					'set_id'   => $set_id,
					'base_url' => $base_url,
				]
			);
			if ( null !== $node ) {
				$nodes[] = $node;
			}
		}
		return $nodes;
	}

	/**
	 * Whether the given post is the configured glossary page.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_glossary_page( $post_id ) {
		$page_id = (int) get_option( self::OPTION_GLOSSARY_PAGE, 0 );
		return $page_id > 0 && $page_id === (int) $post_id;
	}

	/**
	 * Resolve annotated term IDs for a post: 方式C ∪ 表側で描画される本文のマーク（和集合・重複除去）。
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public static function resolve_term_ids( $post_id ) {
		$post_id = (int) $post_id;
		$ids     = Active_Terms::term_ids( Active_Terms::get( $post_id ) );

		$post = get_post( $post_id );
		if ( $post && false !== strpos( $post->post_content, 'data-cam-term' ) ) {
			$html = self::visible_html( parse_blocks( $post->post_content ) );
			$ids  = array_merge( $ids, ( new Content_Filter() )->rendered_term_ids( $html ) );
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		return $ids;
	}

	private static function visible_html( array $blocks ): string {
		// 6.9 より前のコアは非表示のブロックも表側に描くので、落とすと注釈のある用語が抜ける。
		$can_hide = function_exists( 'wp_render_block_visibility_support' );
		$html     = '';
		foreach ( $blocks as $block ) {
			if ( $can_hide && false === ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ) {
				continue;
			}
			$next = 0;
			foreach ( $block['innerContent'] as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : self::visible_html( [ $block['innerBlocks'][ $next++ ] ] );
			}
		}
		return $html;
	}

	/**
	 * DefinedTermSet の @id（用語集ページがあればその URL、無ければ home の合成）。
	 *
	 * @return string
	 */
	private static function set_id() {
		$url = self::set_url();
		return ( '' !== $url ? $url : home_url( '/' ) ) . '#cam-glossary';
	}

	/**
	 * 用語集ページの permalink（未設定、または誰でも読めるページでなければ ''）。
	 *
	 * @return string
	 */
	private static function set_url() {
		$page_id = (int) get_option( self::OPTION_GLOSSARY_PAGE, 0 );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return '';
		}
		$url = get_permalink( $page );
		return is_string( $url ) ? $url : '';
	}
}
