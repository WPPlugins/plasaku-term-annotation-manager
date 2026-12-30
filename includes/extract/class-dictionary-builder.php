<?php
/**
 * Builds an engine Dictionary from WordPress term data (WP 依存層).
 *
 * 純ロジックのエンジン（Extractor / Dictionary）と WordPress を繋ぐ薄い層。有効な用語を
 * クエリし、用語名 + 別名を needle に展開、用語ごとの検出設定（Detect_Settings）を
 * プリセットに畳み込んで（resolve_effective）から Dictionary を組み立てる。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Detect_Settings;
use ContentAnnotationManager\Term_Meta_Box;
use ContentAnnotationManager\Term_Post_Type;
use ContentAnnotationManager\Term_Rest;

/**
 * Factory that turns plg_cam_term posts into a detection Dictionary.
 */
final class Dictionary_Builder {

	/** Safety cap for the "all terms" dictionary (全用語スキャン時の上限)。 */
	const MAX_TERMS = 500;

	/**
	 * Build a dictionary.
	 *
	 * 用語ごとに `$profile`（個別記事用／全体バッチ用）の検出設定を読む。バッチプロファイルは
	 * `batch_eligible=false` の用語を自動的に除外する（短語など）。
	 *
	 * @param int[]                       $term_ids 対象用語 ID。空配列なら全 auto_detect=true 有効用語。
	 * @param string|array<string,mixed>  $preset   Presets のモード文字列、または独立したプリセット配列
	 *                                              （描画用の no-cap プリセット等）。配列は SAFE に上書きマージ。
	 *                                              最小文字数・件数上限・見出し対象を担う（境界は用語別トグル）。
	 * @param string                      $profile  Detect_Settings::PROFILE_ARTICLE | PROFILE_BATCH。
	 * @param array<int,string>|null      $format_map term_id => 上書き表示形式。null なら用語既定を format に入れる
	 *                                              （scan の候補表示用）。配列なら decorate 用に上書き（'' = 継承）。
	 * @return Dictionary
	 */
	public static function build( $term_ids, $preset, $profile = Detect_Settings::PROFILE_ARTICLE, $format_map = null ) {
		$preset   = is_array( $preset ) ? array_merge( Presets::get( Presets::SAFE ), $preset ) : Presets::get( $preset );
		$is_batch = ( Detect_Settings::PROFILE_BATCH === $profile );
		$posts    = self::query_terms( $term_ids );
		$entries  = [];

		foreach ( $posts as $post ) {
			$post_id = (int) $post->ID;
			$fields  = Term_Rest::term_fields( $post_id );
			if ( null === $fields ) {
				continue; // 無効 / 非公開 / 非存在。
			}

			$settings = Detect_Settings::get( $post_id, $profile );
			if ( empty( $settings['auto_detect'] ) ) {
				continue; // 自動検出 OFF はエンジンに渡す前に弾く（プロファイル別）。
			}
			if ( $is_batch && empty( $settings['batch_eligible'] ) ) {
				continue; // バッチ非対象（短語など）はバッチスキャンに渡さない。
			}
			$effective = Detect_Settings::resolve_effective( $settings );

			// decorate 用の上書きマップがあればそれを、無ければ用語既定形式を format に入れる。
			if ( is_array( $format_map ) ) {
				$format = isset( $format_map[ $post_id ] ) ? (string) $format_map[ $post_id ] : '';
			} else {
				$format = (string) $fields['format'];
			}

			foreach ( self::needles_for( $post_id, $fields ) as $needle ) {
				$entries[] = [
					'term_id'  => $post_id,
					'needle'   => $needle,
					'format'   => $format,
					'settings' => $effective,
				];
			}
		}

		return Dictionary::from_array( $entries );
	}

	/**
	 * Build a dictionary of all batch-eligible auto-detect terms (全記事バッチ用)。
	 *
	 * @param string|array<string,mixed> $preset Preset mode or array.
	 * @return Dictionary
	 */
	public static function build_batch( $preset ) {
		return self::build( [], $preset, Detect_Settings::PROFILE_BATCH, null );
	}

	/**
	 * Collect needles (title + aliases) for a term.
	 *
	 * @param int                  $post_id Term post ID.
	 * @param array<string,mixed>  $fields  term_fields() result.
	 * @return string[]
	 */
	private static function needles_for( $post_id, $fields ) {
		$needles = [];
		$title   = trim( (string) $fields['title'] );
		if ( '' !== $title ) {
			$needles[] = $title;
		}
		$aliases = (string) get_post_meta( $post_id, Term_Meta_Box::META_ALIASES, true );
		$lines   = preg_split( '/\r\n|\r|\n/', $aliases );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$needles[] = $line;
			}
		}
		return $needles;
	}

	/**
	 * Query the plg_cam_term posts to build from.
	 *
	 * @param int[] $term_ids Specific IDs, or empty for all.
	 * @return \WP_Post[]
	 */
	private static function query_terms( $term_ids ) {
		$args = [
			'post_type'              => Term_Post_Type::SLUG,
			'post_status'            => 'publish',
			'has_password'           => false,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'orderby'                => 'title',
			'order'                  => 'ASC',
		];

		$term_ids = is_array( $term_ids ) ? array_values( array_filter( array_map( 'absint', $term_ids ) ) ) : [];
		if ( ! empty( $term_ids ) ) {
			$args['post__in']       = $term_ids;
			$args['posts_per_page'] = count( $term_ids );
			$args['orderby']        = 'post__in';
		} else {
			$args['posts_per_page'] = self::MAX_TERMS;
		}

		$query = new \WP_Query( $args );
		return $query->posts;
	}
}
