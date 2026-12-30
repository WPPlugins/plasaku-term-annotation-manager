<?php
/**
 * Per-post active terms model (方式C の反映先).
 *
 * 投稿ごとに「この投稿で注釈を有効化する用語」の参照リストを **本文を一切書き換えず**
 * 投稿メタ `_plg_cam_active_terms`（JSON）に保存する。フロントの Content_Filter はこの
 * リストの用語だけを初出装飾する（auto-extraction ADR §2/§6.2）。
 *
 * 最小形は `[ { "term_id": 123 } ]`。表示形式を用語既定から上書きしたい場合のみ
 * `format` を付ける（枠のみ確保。UI 化は後続）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accessor + sanitizer for the per-post active terms list.
 */
final class Active_Terms {

	const META_KEY = '_plg_cam_active_terms';

	/**
	 * Get the sanitized active terms for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get( $post_id ) {
		$raw = get_post_meta( (int) $post_id, self::META_KEY, true );
		return self::sanitize( $raw );
	}

	/**
	 * Save active terms for a post (sanitized + invalid terms dropped).
	 *
	 * 無効/非公開/非存在の用語は保存時に弾く（ゴミを溜めない）。
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $items   Raw items (array or JSON string).
	 * @return array<int,array<string,mixed>> The stored list.
	 */
	public static function set( $post_id, $items ) {
		$clean = self::sanitize( $items );
		$clean = array_values(
			array_filter(
				$clean,
				static function ( $item ) {
					return null !== Term_Rest::term_fields( $item['term_id'] );
				}
			)
		);
		update_post_meta( (int) $post_id, self::META_KEY, wp_json_encode( $clean ) );
		return $clean;
	}

	public static function remove( $post_id, $term_ids ) {
		$drop    = array_map( 'intval', (array) $term_ids );
		$current = self::get( $post_id );
		$kept    = array_values(
			array_filter(
				$current,
				static function ( $item ) use ( $drop ) {
					return ! in_array( (int) $item['term_id'], $drop, true );
				}
			)
		);
		// set() にしない。set() は非公開の用語も落とすので、公開に戻したときに描画されなくなる。
		if ( count( $kept ) !== count( $current ) ) {
			update_post_meta( (int) $post_id, self::META_KEY, wp_json_encode( $kept ) );
		}
		return $kept;
	}

	/**
	 * Sanitize a raw active-terms value (array or JSON string). Pure-ish.
	 *
	 * @param mixed $raw Raw value.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sanitize( $raw ) {
		if ( ! is_array( $raw ) ) {
			$decoded = json_decode( (string) $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		$out  = [];
		$seen = [];
		foreach ( $raw as $item ) {
			// `[term_id, ...]` だけでなく `[123, 456]` のような id 配列も許容。
			if ( is_array( $item ) ) {
				$term_id = isset( $item['term_id'] ) ? absint( $item['term_id'] ) : 0;
				$format  = isset( $item['format'] ) ? sanitize_key( (string) $item['format'] ) : '';
			} else {
				$term_id = absint( $item );
				$format  = '';
			}
			if ( $term_id <= 0 || isset( $seen[ $term_id ] ) ) {
				continue;
			}
			$seen[ $term_id ] = true;

			$entry = [ 'term_id' => $term_id ];
			if ( '' !== $format && in_array( $format, Term_Meta_Box::allowed_formats(), true ) ) {
				$entry['format'] = $format;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Active terms for the current main-query singular post (front-end guard).
	 *
	 * 抜粋/ウィジェット/他投稿への二次 the_content 適用を防ぐ。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_current_post() {
		if ( ! is_singular() || ! is_main_query() || ! in_the_loop() ) {
			return [];
		}
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return [];
		}
		return self::get( $post_id );
	}

	/**
	 * Extract the term IDs from a sanitized active list.
	 *
	 * @param array<int,array<string,mixed>> $items Active items.
	 * @return int[]
	 */
	public static function term_ids( $items ) {
		$ids = [];
		foreach ( $items as $item ) {
			if ( isset( $item['term_id'] ) ) {
				$ids[] = (int) $item['term_id'];
			}
		}
		return $ids;
	}

	/**
	 * Map of term_id => format override ('' means inherit term default).
	 *
	 * Dictionary_Builder に渡して decorate 時の data-cam-format 上書きに使う。
	 *
	 * @param array<int,array<string,mixed>> $items Active items.
	 * @return array<int,string>
	 */
	public static function format_map( $items ) {
		$map = [];
		foreach ( $items as $item ) {
			if ( isset( $item['term_id'] ) ) {
				$map[ (int) $item['term_id'] ] = isset( $item['format'] ) ? (string) $item['format'] : '';
			}
		}
		return $map;
	}
}
