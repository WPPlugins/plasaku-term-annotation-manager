<?php
/**
 * Term projection layer (TIER 2 full serializer + shared sanitizer).
 *
 * 用語の **フル投影**（内部フィールドを意図的に全部運ぶ）と、保存/インポートが共有する
 * 「配列 → サニタイズ済みフィールド」関数を 1 箇所に集約する（term-projection-layer ADR）。
 *
 * - `admin_item()` … 管理 REST（Term_Admin_Rest::to_item）が返す形（公開面では使わない）。
 * - `record()`     … id/title/post_status を含む内部フルレコード。
 * - `export_term()` … JSON エクスポート用のポータブル形（category は slug・aliases は配列）。
 * - `sanitize_fields()` … 管理 REST 保存と JSON インポートが**同一**で呼ぶサニタイザ
 *   （`read_fields()` は private かつ Request 依存でインポートから呼べないため、ここへ集約）。
 *
 * TIER 2 は権限中立。`manage_options` 制約は**消費側（エクスポート/インポート）**に属する。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Io;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Detect_Settings;
use ContentAnnotationManager\Term_Meta_Box;
use ContentAnnotationManager\Term_Post_Type;

/**
 * Full (TIER 2) term serializer and the shared field sanitizer.
 */
final class Term_Serializer {

	/**
	 * Allowed post statuses for a term in import/export (公開事故対策のホワイトリスト)。
	 *
	 * @return string[]
	 */
	public static function allowed_post_statuses() {
		return [ 'publish', 'draft' ];
	}

	/**
	 * Read + normalize a term's persisted meta fields (single source for projections).
	 *
	 * @param \WP_Post $post Term post.
	 * @return array<string,mixed>
	 */
	private static function read_meta( $post ) {
		$id = (int) $post->ID;

		$format = (string) get_post_meta( $id, Term_Meta_Box::META_DEFAULT_FORMAT, true );
		if ( ! in_array( $format, Term_Meta_Box::allowed_formats(), true ) ) {
			$format = Term_Meta_Box::FORMAT_TOOLTIP;
		}
		$status = (string) get_post_meta( $id, Term_Meta_Box::META_STATUS, true );
		if ( ! in_array( $status, Term_Meta_Box::allowed_statuses(), true ) ) {
			$status = Term_Meta_Box::STATUS_UNCONFIRMED;
		}
		$ai_status = (string) get_post_meta( $id, Term_Meta_Box::META_AI_STATUS, true );
		if ( ! in_array( $ai_status, [ Term_Meta_Box::AI_STATUS_NONE, Term_Meta_Box::AI_STATUS_GENERATED ], true ) ) {
			$ai_status = Term_Meta_Box::AI_STATUS_NONE;
		}
		$enabled_raw = get_post_meta( $id, Term_Meta_Box::META_ENABLED, true );
		$enabled     = ( '' === $enabled_raw ) ? 1 : ( (bool) $enabled_raw ? 1 : 0 );

		// 用語集掲載トグル（未設定は ON＝既存用語は掲載）。
		$gloss_raw   = get_post_meta( $id, Term_Meta_Box::META_IN_GLOSSARY, true );
		$in_glossary = ( '' === $gloss_raw ) ? 1 : ( (bool) $gloss_raw ? 1 : 0 );

		$cats = wp_get_object_terms( $id, Term_Post_Type::TAXONOMY, [ 'fields' => 'ids' ] );

		return [
			'reading'        => (string) get_post_meta( $id, Term_Meta_Box::META_READING, true ),
			'short_desc'     => (string) get_post_meta( $id, Term_Meta_Box::META_SHORT_DESC, true ),
			'detail'         => (string) get_post_meta( $id, Term_Meta_Box::META_DETAIL, true ),
			'aliases'        => (string) get_post_meta( $id, Term_Meta_Box::META_ALIASES, true ),
			'detail_url'     => (string) get_post_meta( $id, Term_Meta_Box::META_DETAIL_URL, true ),
			'default_format' => $format,
			'status'         => $status,
			'ai_status'      => $ai_status,
			'enabled'        => $enabled,
			'in_glossary'    => $in_glossary,
			'category_ids'   => is_array( $cats ) ? array_map( 'intval', $cats ) : [],
			'detect'         => Detect_Settings::get_all( $id ),
		];
	}

	/**
	 * Admin REST item shape (= legacy Term_Admin_Rest::to_item). 公開面では使わない。
	 *
	 * @param \WP_Post $post Term post.
	 * @return array<string,mixed>
	 */
	public static function admin_item( $post ) {
		$m = self::read_meta( $post );
		return [
			'id'             => (int) $post->ID,
			'title'          => (string) $post->post_title,
			'reading'        => $m['reading'],
			'short_desc'     => $m['short_desc'],
			'detail'         => $m['detail'],
			'aliases'        => $m['aliases'],
			'detail_url'     => $m['detail_url'],
			'default_format' => $m['default_format'],
			'status'         => $m['status'],
			'enabled'        => $m['enabled'],
			'in_glossary'    => $m['in_glossary'],
			'categories'     => $m['category_ids'],
			'detect'         => $m['detect'],
		];
	}

	/**
	 * Full internal record (id + title + post_status + all fields).
	 *
	 * @param \WP_Post $post Term post.
	 * @return array<string,mixed>
	 */
	public static function record( $post ) {
		$m = self::read_meta( $post );
		return array_merge(
			[
				'id'          => (int) $post->ID,
				'title'       => (string) $post->post_title,
				'post_status' => (string) $post->post_status,
			],
			$m
		);
	}

	/**
	 * Portable export term (no post_id / term_taxonomy_id; category=slug; aliases=array).
	 *
	 * @param \WP_Post $post Term post.
	 * @return array<string,mixed>
	 */
	public static function export_term( $post ) {
		$m           = self::read_meta( $post );
		$post_status = in_array( $post->post_status, self::allowed_post_statuses(), true ) ? (string) $post->post_status : 'draft';

		return [
			'title'          => (string) $post->post_title,
			'post_status'    => $post_status,
			'reading'        => $m['reading'],
			'short_desc'     => $m['short_desc'],
			'detail'         => $m['detail'],
			'aliases'        => self::aliases_to_array( $m['aliases'] ),
			'detail_url'     => $m['detail_url'],
			'default_format' => $m['default_format'],
			'status'         => $m['status'],
			'ai_status'      => $m['ai_status'],
			'enabled'        => (bool) $m['enabled'],
			'in_glossary'    => (bool) $m['in_glossary'],
			'categories'     => self::category_ids_to_slugs( $m['category_ids'] ),
			'detect'         => $m['detect'],
		];
	}

	/**
	 * Export the term-category taxonomy as portable records (slug + parent slug).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function export_categories() {
		$terms = get_terms(
			[
				'taxonomy'   => Term_Post_Type::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			]
		);
		$out = [];
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$parent_slug = '';
				if ( (int) $term->parent > 0 ) {
					$parent = get_term( (int) $term->parent, Term_Post_Type::TAXONOMY );
					if ( $parent && ! is_wp_error( $parent ) ) {
						$parent_slug = (string) $parent->slug;
					}
				}
				$out[] = [
					'slug'        => (string) $term->slug,
					'name'        => (string) $term->name,
					'parent'      => $parent_slug,
					'description' => (string) $term->description,
				];
			}
		}
		return $out;
	}

	/**
	 * Shared sanitizer: raw associative array -> sanitized persistable fields.
	 *
	 * 管理 REST 保存・JSON インポートが同一で呼ぶ。`categories` は呼び出し側が解決した
	 * **整数 term_id の配列**を渡す（インポートは slug→id 解決後に渡す）。
	 *
	 * @param array<string,mixed> $raw   Raw fields (request params or decoded JSON term).
	 * @param string|null         $title Pre-resolved title (省略時は $raw['title']).
	 * @return array<string,mixed>
	 */
	public static function sanitize_fields( $raw, $title = null ) {
		$raw         = is_array( $raw ) ? $raw : [];
		$clean_title = sanitize_text_field( (string) ( null !== $title ? $title : ( $raw['title'] ?? '' ) ) );

		$format = sanitize_key( (string) ( $raw['default_format'] ?? $raw['format'] ?? '' ) );
		if ( ! in_array( $format, Term_Meta_Box::allowed_formats(), true ) ) {
			$format = Term_Meta_Box::FORMAT_TOOLTIP;
		}
		$status = sanitize_key( (string) ( $raw['status'] ?? '' ) );
		if ( ! in_array( $status, Term_Meta_Box::allowed_statuses(), true ) ) {
			$status = Term_Meta_Box::STATUS_UNCONFIRMED;
		}
		$ai_status = sanitize_key( (string) ( $raw['ai_status'] ?? '' ) );
		if ( ! in_array( $ai_status, [ Term_Meta_Box::AI_STATUS_NONE, Term_Meta_Box::AI_STATUS_GENERATED ], true ) ) {
			$ai_status = Term_Meta_Box::AI_STATUS_NONE;
		}
		// 不明/欠落は draft（**自動公開させない**・往復公開事故対策）。
		$post_status = sanitize_key( (string) ( $raw['post_status'] ?? '' ) );
		if ( ! in_array( $post_status, self::allowed_post_statuses(), true ) ) {
			$post_status = 'draft';
		}

		$categories = ( isset( $raw['categories'] ) && is_array( $raw['categories'] ) )
			? array_values( array_filter( array_map( 'absint', $raw['categories'] ) ) )
			: [];

		return [
			'title'       => $clean_title,
			'reading'     => sanitize_text_field( (string) ( $raw['reading'] ?? '' ) ),
			'short_desc'  => sanitize_textarea_field( (string) ( $raw['short_desc'] ?? '' ) ),
			'detail'      => wp_kses_post( (string) ( $raw['detail'] ?? '' ) ),
			'aliases'     => self::sanitize_aliases( self::aliases_to_string( $raw['aliases'] ?? '' ) ),
			'detail_url'  => esc_url_raw( (string) ( $raw['detail_url'] ?? '' ) ),
			'format'      => $format,
			'status'      => $status,
			'ai_status'   => $ai_status,
			'post_status' => $post_status,
			'enabled'     => empty( $raw['enabled'] ) ? 0 : 1,
			// 用語集掲載は既定 ON。キー欠落（旧エクスポート/部分更新）は ON、present-falsy は OFF。
			'in_glossary' => array_key_exists( 'in_glossary', $raw ) ? ( empty( $raw['in_glossary'] ) ? 0 : 1 ) : 1,
			'categories'  => $categories,
			'detect'      => Detect_Settings::sanitize_all( $raw['detect'] ?? null, $clean_title ),
		];
	}

	/**
	 * Normalize a newline-separated aliases string (shared by meta box + REST + import).
	 *
	 * 行ごとに sanitize_text_field、空行・重複を除き改行で連結する。
	 *
	 * @param string $raw Raw value (already unslashed).
	 * @return string
	 */
	public static function sanitize_aliases( $raw ) {
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$result = [];
		foreach ( $lines as $line ) {
			$clean = sanitize_text_field( $line );
			if ( '' !== $clean && ! in_array( $clean, $result, true ) ) {
				$result[] = $clean;
			}
		}
		return implode( "\n", $result );
	}

	/**
	 * Split a newline-separated aliases string into a clean array (export).
	 *
	 * @param string $aliases Newline string.
	 * @return string[]
	 */
	public static function aliases_to_array( $aliases ) {
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $aliases ) as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Coerce an aliases value (array or string) into a newline string for sanitize.
	 *
	 * @param mixed $aliases Array of lines or newline string.
	 * @return string
	 */
	private static function aliases_to_string( $aliases ) {
		if ( is_array( $aliases ) ) {
			return implode( "\n", array_map( 'strval', $aliases ) );
		}
		return (string) $aliases;
	}

	/**
	 * Map term-category ids to portable slugs.
	 *
	 * @param int[] $ids Term ids.
	 * @return string[]
	 */
	private static function category_ids_to_slugs( $ids ) {
		$out = [];
		foreach ( (array) $ids as $id ) {
			$term = get_term( (int) $id, Term_Post_Type::TAXONOMY );
			if ( $term && ! is_wp_error( $term ) ) {
				$out[] = (string) $term->slug;
			}
		}
		return $out;
	}
}
