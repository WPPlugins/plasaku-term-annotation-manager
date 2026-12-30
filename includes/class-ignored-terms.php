<?php
/**
 * Per-post "ignore forever" list for auto-extraction candidates.
 *
 * 候補パネルで「今後無視」した用語を投稿メタ `_plg_cam_ignored_terms`（JSON の term_id 配列）に
 * 記録する。スキャン時にこのリストの用語を候補から外す。Active_Terms（採用）とは別概念。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accessor for the per-post ignored term IDs.
 */
final class Ignored_Terms {

	const META_KEY = '_plg_cam_ignored_terms';

	/**
	 * Get ignored term IDs for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public static function get( $post_id ) {
		return self::sanitize( get_post_meta( (int) $post_id, self::META_KEY, true ) );
	}

	/**
	 * Sanitize a raw ignored list (array or JSON string) into unique positive IDs.
	 *
	 * @param mixed $raw Raw value.
	 * @return int[]
	 */
	public static function sanitize( $raw ) {
		if ( ! is_array( $raw ) ) {
			$decoded = json_decode( (string) $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		$out = [];
		foreach ( $raw as $id ) {
			$id = absint( $id );
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Replace the ignored list for a post.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $ids     Raw IDs.
	 * @return int[]
	 */
	public static function set( $post_id, $ids ) {
		$clean = self::sanitize( $ids );
		update_post_meta( (int) $post_id, self::META_KEY, wp_json_encode( $clean ) );
		return $clean;
	}

	/**
	 * Add a term ID to the ignored list.
	 *
	 * @param int $post_id Post ID.
	 * @param int $term_id Term ID.
	 * @return int[]
	 */
	public static function add( $post_id, $term_id ) {
		$ids     = self::get( $post_id );
		$term_id = absint( $term_id );
		if ( $term_id > 0 && ! in_array( $term_id, $ids, true ) ) {
			$ids[] = $term_id;
		}
		return self::set( $post_id, $ids );
	}

	/**
	 * Remove a term ID from the ignored list.
	 *
	 * @param int $post_id Post ID.
	 * @param int $term_id Term ID.
	 * @return int[]
	 */
	public static function remove( $post_id, $term_id ) {
		$term_id = absint( $term_id );
		$ids     = array_values(
			array_filter(
				self::get( $post_id ),
				static function ( $id ) use ( $term_id ) {
					return $id !== $term_id;
				}
			)
		);
		return self::set( $post_id, $ids );
	}
}
