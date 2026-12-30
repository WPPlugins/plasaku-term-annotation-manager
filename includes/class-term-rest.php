<?php
/**
 * REST controller for term lookup (editor term search).
 *
 * ブロックエディタの注釈ポップオーバーから、登録済みの有効な共通用語を検索する
 * ための軽量エンドポイント。`_plg_cam_term_*` は protected meta のためコア REST には
 * 露出せず、ここで必要項目だけを返す。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers `plg-cam/v1/terms` for editor-side term search.
 */
class Term_Rest {

	const NAMESPACE = 'plg-cam/v1';
	const ROUTE     = '/terms';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the search route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'search' ],
				'permission_callback' => [ $this, 'can_search' ],
				'args'                => [
					'search' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		// 選択語の完全一致照合（用語タイトル / 別名・表記ゆれ）。新規注釈の自動リンク用。
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE . '/match',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_match' ],
				'permission_callback' => [ $this, 'can_search' ],
				'args'                => [
					'text' => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		// 単一用語の取得（エディタで選択中用語の基底値をプレースホルダ表示するため）。
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE . '/(?P<id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_one' ],
				'permission_callback' => [ $this, 'can_search' ],
				'args'                => [
					'id' => [
						'type'     => 'integer',
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Permission check: only users who can edit posts may search terms.
	 *
	 * @return bool
	 */
	public function can_search() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Search enabled terms and return display fields.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function search( $request ) {
		$search = (string) $request->get_param( 'search' );

		$query = new \WP_Query(
			[
				'post_type'              => Term_Post_Type::SLUG,
				'post_status'            => 'publish',
				's'                      => wp_slash( $search ),
				'has_password'           => false,
				'posts_per_page'         => 20,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);

		$items = [];
		foreach ( $query->posts as $post ) {
			$fields = self::term_fields( $post->ID );
			if ( null !== $fields ) {
				$items[] = $fields;
			}
		}

		return new \WP_REST_Response( $items, 200 );
	}

	/**
	 * Get a single term's display fields by ID.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_one( $request ) {
		$fields = self::term_fields( (int) $request['id'] );
		if ( null === $fields ) {
			return new \WP_REST_Response( null, 404 );
		}
		return new \WP_REST_Response( $fields, 200 );
	}

	/**
	 * Look up a term by exact word (title or alias) for editor auto-linking.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_match( $request ) {
		$fields = self::match_term( (string) $request->get_param( 'text' ) );
		// 一致なしは 200 + null（apiFetch 側で catch せず素直に扱えるように）。
		return new \WP_REST_Response( $fields, 200 );
	}

	/**
	 * Find an enabled term whose title or alias exactly matches the given word.
	 *
	 * 表記ゆれ対応のため、用語タイトルの完全一致を優先し、無ければ別名（改行区切り）の
	 * 行単位完全一致を探す。比較は大文字小文字を無視する。
	 *
	 * @param string $word Selected word.
	 * @return array{id:int,title:string,reading:string,desc:string,url:string,format:string,detail:string,aliases:string}|null
	 */
	public static function match_term( $word ) {
		$word = trim( (string) $word );
		if ( '' === $word ) {
			return null;
		}
		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );

		// 1) 用語タイトルの完全一致を優先。
		$by_title = new \WP_Query(
			[
				'post_type'              => Term_Post_Type::SLUG,
				'post_status'            => 'publish',
				'title'                  => wp_slash( $word ),
				'has_password'           => false,
				'posts_per_page'         => 5,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);
		foreach ( $by_title->posts as $post ) {
			$fields = self::term_fields( $post->ID );
			if ( null !== $fields ) {
				return $fields;
			}
		}

		// 2) 別名・表記ゆれ（改行区切り）の行単位完全一致。
		$by_alias = new \WP_Query(
			[
				'post_type'              => Term_Post_Type::SLUG,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 20,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => Term_Meta_Box::META_ALIASES,
						'value'   => $word,
						'compare' => 'LIKE',
					],
				],
			]
		);
		foreach ( $by_alias->posts as $post ) {
			$aliases = (string) get_post_meta( $post->ID, Term_Meta_Box::META_ALIASES, true );
			$lines   = preg_split( '/\r\n|\r|\n/', $aliases );
			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$cmp = function_exists( 'mb_strtolower' ) ? mb_strtolower( $line ) : strtolower( $line );
				if ( $cmp === $needle ) {
					$fields = self::term_fields( $post->ID );
					if ( null !== $fields ) {
						return $fields;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Resolve a term's editor/front display fields by post ID.
	 *
	 * 無効・非公開・パスワード付き・存在しない用語は null を返す。フロント描画（基底値の解決）と
	 * REST の双方から利用する単一の真実源。
	 *
	 * @param int $post_id Term post ID.
	 * @return array{id:int,title:string,reading:string,desc:string,url:string,format:string,detail:string,aliases:string}|null
	 */
	public static function term_fields( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post || Term_Post_Type::SLUG !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}
		$enabled_raw = get_post_meta( $post_id, Term_Meta_Box::META_ENABLED, true );
		// 未設定は有効扱い（メタボックスの既定と一致）。
		if ( '' !== $enabled_raw && ! (bool) $enabled_raw ) {
			return null;
		}
		$format = (string) get_post_meta( $post_id, Term_Meta_Box::META_DEFAULT_FORMAT, true );
		if ( ! in_array( $format, Term_Meta_Box::allowed_formats(), true ) ) {
			$format = Term_Meta_Box::FORMAT_TOOLTIP;
		}
		// 既存6キー（id/title/reading/desc/url/format）はバイト安定で維持し、B 群の公開用投影
		// （用語集・構造化データ）が使う detail（詳細 HTML）/ aliases（改行文字列）を追加のみで足す。
		// categories はホットパス（マーク毎呼び出し）回避のため term_fields() には含めない
		// （ADR 2026-06-27-term-projection-layer）。
		return [
			'id'      => $post_id,
			// get_the_title() は & や引用符を実体参照に変え、本文の検出に当たらなくなる。出力する側でエスケープすること.
			'title'   => (string) $post->post_title,
			'reading' => (string) get_post_meta( $post_id, Term_Meta_Box::META_READING, true ),
			'desc'    => (string) get_post_meta( $post_id, Term_Meta_Box::META_SHORT_DESC, true ),
			'url'     => (string) get_post_meta( $post_id, Term_Meta_Box::META_DETAIL_URL, true ),
			'format'  => $format,
			'detail'  => (string) get_post_meta( $post_id, Term_Meta_Box::META_DETAIL, true ),
			'aliases' => (string) get_post_meta( $post_id, Term_Meta_Box::META_ALIASES, true ),
		];
	}
}
