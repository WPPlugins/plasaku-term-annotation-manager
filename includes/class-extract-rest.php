<?php
/**
 * REST controller for auto-extraction (scan + active terms).
 *
 * 個別記事の候補パネルから使う。未保存本文をスキャンして候補を返す `scan` と、採用結果を
 * 投稿メタ `_plg_cam_active_terms` に読み書きする `active` を提供する。検出は純ロジックの
 * 検出エンジンに委譲し、本コントローラは権限・サニタイズ・整形のみを担う。
 *
 * 認証は WP REST 標準の cookie nonce（`wp_rest` / `X-WP-Nonce`）。apiFetch が自動付与する。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Extract\Dictionary_Builder;
use ContentAnnotationManager\Extract\Extractor;
use ContentAnnotationManager\Extract\Page_View;
use ContentAnnotationManager\Extract\Presets;

/**
 * Registers `plg-cam/v1/extract/*` routes.
 */
class Extract_Rest {

	const NAMESPACE   = 'plg-cam/v1';
	const SCAN        = '/extract/scan';
	const DECORATE    = '/extract/decorate';

	/** Max total content bytes to process per request (resource-exhaustion guard)。 */
	const MAX_CONTENT_BYTES = 524288;
	const ACTIVE      = '/extract/active/(?P<id>\d+)';
	const ACTIVE_BASE = '/extract/active/';
	const IGNORE      = '/extract/ignore/(?P<id>\d+)';
	const IGNORE_BASE = '/extract/ignore/';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Permission check: only users who can edit posts.
	 *
	 * @return bool
	 */
	public function can_edit() {
		return current_user_can( 'edit_posts' );
	}

	public function can_edit_content( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! $this->can_edit() ) {
			return false;
		}
		$post_id = (int) $request->get_param( 'post_id' );
		return $post_id > 0 ? $this->post_permission( $post_id ) : true;
	}

	public function can_edit_target( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->can_edit() ? $this->post_permission( (int) $request['id'] ) : false;
	}

	private function post_permission( int $post_id ): bool|\WP_Error {
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}
		return new \WP_Error( 'plg_cam_forbidden', __( 'You do not have permission to edit this post.', 'plasaku-term-annotation-manager' ), [ 'status' => 403 ] );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			self::SCAN,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'scan' ],
				'permission_callback' => [ $this, 'can_edit_content' ],
				'args'                => [
					'content' => [
						'type'     => 'string',
						'required' => true,
					],
					'post_id' => [
						'type'     => 'integer',
						'required' => false,
					],
					'scope'   => [
						'type'     => 'string',
						'required' => false,
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::DECORATE,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'decorate' ],
				'permission_callback' => [ $this, 'can_edit_content' ],
				'args'                => [
					'blocks'   => [
						'type'     => 'array',
						'required' => true,
					],
					'post_id'  => [
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_request_arg',
					],
					'term_ids' => [
						'type'              => 'array',
						'items'             => [ 'type' => 'integer' ],
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_request_arg',
					],
					'scope'    => [
						'type'     => 'string',
						'required' => false,
					],
					'context'  => [
						'type'     => 'string',
						'required' => false,
					],
					'source'   => [
						'type'     => 'string',
						'required' => false,
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::ACTIVE,
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_active' ],
					'permission_callback' => [ $this, 'can_edit_target' ],
					'args'                => [
						'id' => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'save_active' ],
					'permission_callback' => [ $this, 'can_edit_target' ],
					'args'                => [
						'id'            => [
							'type'     => 'integer',
							'required' => true,
						],
						'items'         => [
							'type'              => 'array',
							'required'          => false,
							'sanitize_callback' => 'rest_sanitize_request_arg',
						],
						'remove_marked' => [
							'type'              => 'boolean',
							'required'          => false,
							'sanitize_callback' => 'rest_sanitize_request_arg',
						],
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::IGNORE,
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_ignored' ],
					'permission_callback' => [ $this, 'can_edit_target' ],
					'args'                => [
						'id' => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'add_ignored' ],
					'permission_callback' => [ $this, 'can_edit_target' ],
					'args'                => [
						'id'      => [
							'type'     => 'integer',
							'required' => true,
						],
						'term_id' => [
							'type'              => 'integer',
							'required'          => false,
							'sanitize_callback' => 'rest_sanitize_request_arg',
						],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'remove_ignored' ],
					'permission_callback' => [ $this, 'can_edit_target' ],
					'args'                => [
						'id'      => [
							'type'     => 'integer',
							'required' => true,
						],
						'term_id' => [
							'type'              => 'integer',
							'required'          => false,
							'sanitize_callback' => 'rest_sanitize_request_arg',
						],
					],
				],
			]
		);
	}

	/**
	 * Scan unsaved content and return detection candidates.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan( $request ) {
		$post_id = (int) $request->get_param( 'post_id' );

		// 描画条件を揃えるためブロックを展開（the_content と同じ HTML をスキャン）。
		// ショートコードは展開しない（既知の制約・実行も避ける）。
		$content = (string) $request->get_param( 'content' );
		if ( strlen( $content ) > self::MAX_CONTENT_BYTES ) {
			return new \WP_Error( 'plg_cam_oversized', __( 'The content is too large to process.', 'plasaku-term-annotation-manager' ), [ 'status' => 413 ] );
		}
		if ( function_exists( 'do_blocks' ) ) {
			$content = do_blocks( $content );
		}

		// 候補パネルは人が 1 件ずつ採否を判断するため、件数上限（max_per_post/paragraph）は
		// 外して用語ごとの初出をすべて拾う。最小文字数・境界・見出し除外は安全モードのまま。
		$scan_preset = array_merge(
			Presets::get( Presets::SAFE ),
			[
				'max_per_post'      => 0,
				'max_per_paragraph' => 0,
			]
		);

		$dict = Dictionary_Builder::build( [], $scan_preset );
		if ( $dict->is_empty() ) {
			return new \WP_REST_Response( [], 200 );
		}

		$extractor   = new Extractor(
			[
				'excluded_tags'          => Exclude_Settings::excluded_tags(),
				'exclude_selectors'      => Exclude_Settings::excluded_selectors(),
				'preset'                 => $scan_preset,
				'collect_excluded'       => true,
				'mark_class'             => Annotation_Format::MARK_CLASS,
				// decorate と同じにする（ずれると、候補に出ていない所へ「すべて採用」がマークを入れる）。
				'mask_shortcode_content' => true,
				'first_only_scope'       => self::first_only_scope( $request->get_param( 'scope' ) ),
			]
		);
		$candidates  = $extractor->scan( $content, $dict );
		$active      = $post_id > 0 ? Active_Terms::get( $post_id ) : [];
		$active_ids  = Active_Terms::term_ids( $active );
		$overrides   = array_filter( Active_Terms::format_map( $active ) );
		$ignored_ids = $post_id > 0 ? Ignored_Terms::get( $post_id ) : [];

		$out = [];
		foreach ( $candidates as $c ) {
			// 「今後無視」した用語は候補から外す。
			if ( in_array( (int) $c['term_id'], $ignored_ids, true ) ) {
				continue;
			}
			$fields   = Term_Rest::term_fields( (int) $c['term_id'] );
			$override = isset( $overrides[ (int) $c['term_id'] ] ) ? $overrides[ (int) $c['term_id'] ] : '';
			$out[]    = [
				'term_id'         => (int) $c['term_id'],
				'term_title'      => ( null !== $fields ) ? $fields['title'] : '',
				'matched_text'    => sanitize_text_field( wp_strip_all_tags( (string) $c['matched_text'] ) ),
				'format'          => sanitize_key( '' !== $override ? $override : (string) $c['format'] ),
				'format_override' => '' !== $override,
				'position'        => (int) $c['position'],
				'context_before'  => self::context_text( (string) $c['context_before'] ),
				'context_after'   => self::context_text( (string) $c['context_after'] ),
				'excluded_reason' => ( null !== $c['excluded_reason'] ) ? sanitize_text_field( (string) $c['excluded_reason'] ) : null,
				'block_type'      => ( null !== $c['block_type'] ) ? sanitize_text_field( (string) $c['block_type'] ) : null,
				'confidence'      => (int) $c['confidence'],
				'already_active'  => in_array( (int) $c['term_id'], $active_ids, true ),
			];
		}

		return new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Decorate block contents with annotation marks (個別記事の採用＝マークアップ)。
	 *
	 * 入力: { blocks:[{id, html}], context?, term_ids?:[…]（空＝全 auto_detect）, scope:first|all|paragraph, post_id?, source?:active }
	 * 出力: { blocks:[{id, html, parts, applied}]（新しいマークが入るブロックだけ）, applied, unplaced, outside }
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decorate( $request ) {
		$post_id = (int) $request->get_param( 'post_id' );

		$blocks = $request->get_param( 'blocks' );
		$blocks = is_array( $blocks ) ? $blocks : [];

		$term_ids = $request->get_param( 'term_ids' );
		$term_ids = is_array( $term_ids ) ? array_values( array_filter( array_map( 'absint', $term_ids ) ) ) : [];

		$fo_scope = self::first_only_scope( $request->get_param( 'scope' ) ) ?? 'post';

		// 件数上限は外す（範囲は first_only_scope で制御）。境界・最小文字数は安全モード。
		$preset = array_merge(
			Presets::get( Presets::SAFE ),
			[
				'max_per_post'      => 0,
				'max_per_paragraph' => 0,
			]
		);

		// 本文へ適用は、公開ページの差し込みと同じ付け方にする。一覧に無い用語は入れず、空の指定を「すべての用語」にしない。
		$from_active = ( 'active' === sanitize_key( (string) $request->get_param( 'source' ) ) );
		if ( $from_active ) {
			$active_ids = $post_id > 0 ? Active_Terms::term_ids( Active_Terms::get( $post_id ) ) : [];
			$term_ids   = array_values( array_intersect( $term_ids, $active_ids ) );
			$preset     = Presets::active();
			$fo_scope   = null;
		}

		// 形式はクライアントから受け取らず、投稿のメタからだけ読む。
		$format_map = $post_id > 0 ? Active_Terms::format_map( Active_Terms::get( $post_id ) ) : [];
		$dict       = ( $from_active && ! $term_ids ) ? null : Dictionary_Builder::build( $term_ids, $preset, Detect_Settings::PROFILE_ARTICLE, $format_map );
		if ( null === $dict || $dict->is_empty() ) {
			return new \WP_REST_Response(
				[
					'blocks'   => [],
					'applied'  => [],
					'unplaced' => [],
					'outside'  => [],
				],
				200
			);
		}

		$ids   = [];
		$htmls = [];
		$total = 0;
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$html    = isset( $block['html'] ) ? (string) $block['html'] : '';
			$total  += strlen( $html );
			$ids[]   = isset( $block['id'] ) ? (string) $block['id'] : '';
			$htmls[] = $html;
		}
		$context = (string) $request->get_param( 'context' );
		// 文脈が大きすぎるときは、失敗させずに送られたブロックだけで決める。
		if ( strlen( $context ) > self::MAX_CONTENT_BYTES ) {
			$context = '';
		}
		if ( $total > self::MAX_CONTENT_BYTES ) {
			return new \WP_Error( 'plg_cam_oversized', __( 'The content is too large to process.', 'plasaku-term-annotation-manager' ), [ 'status' => 413 ] );
		}

		$extractor = new Extractor(
			[
				'excluded_tags'          => Exclude_Settings::excluded_tags(),
				'exclude_selectors'      => Exclude_Settings::excluded_selectors(),
				'preset'                 => $preset,
				'mark_class'             => Annotation_Format::MARK_CLASS,
				'first_only_scope'       => $fo_scope,
				'mask_shortcode_content' => true,
				'hold_unwritable'        => $from_active,
			]
		);
		// 本文へ適用は投稿全体を見ないと公開ページと同じ所を決められないので、文脈が無ければ何も書かずに一覧に残す。
		if ( $from_active && ( '' === $context || ! function_exists( 'do_blocks' ) ) ) {
			return new \WP_REST_Response(
				[
					'blocks'   => [],
					'applied'  => [],
					'unplaced' => [],
					'outside'  => $term_ids,
				],
				200
			);
		}
		if ( $from_active ) {
			// 個別の投稿のページと同じ分け方（改ページ・続きの抜粋を隠す設定）にしてから、ページごとにブロックを描画する。
			$result = $extractor->decorate_in_context( array_map( 'do_blocks', Page_View::single( $context ) ), $htmls, $dict );
		} elseif ( '' !== $context && function_exists( 'do_blocks' ) ) {
			$result = $extractor->decorate_in_context( do_blocks( $context ), $htmls, $dict );
		} else {
			$result = $extractor->decorate_fragments( $htmls, $dict );
		}

		$out = [];
		foreach ( $result['parts'] as $i => $parts ) {
			$out[] = [
				'id'      => isset( $ids[ $i ] ) ? $ids[ $i ] : '',
				'html'    => $result['fragments'][ $i ],
				'parts'   => $parts,
				'applied' => array_map( 'intval', $result['applied_by_fragment'][ $i ] ),
			];
		}

		return new \WP_REST_Response(
			[
				'blocks'   => $out,
				'applied'  => array_map( 'intval', $result['applied'] ),
				'unplaced' => array_map( 'intval', $result['unplaced'] ),
				'outside'  => array_map( 'intval', $result['outside'] ),
			],
			200
		);
	}

	// 指定が無ければ null（用語ごとの first_only を使う）。
	private static function first_only_scope( $scope ): ?string {
		$scope = sanitize_key( (string) $scope );
		if ( '' === $scope ) {
			return null;
		}
		return ( 'all' === $scope ) ? 'none' : ( ( 'paragraph' === $scope ) ? 'paragraph' : 'post' );
	}

	/**
	 * Get the current active terms for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_active( $request ) {
		return new \WP_REST_Response( self::with_titles( Active_Terms::get( (int) $request['id'] ) ), 200 );
	}

	/**
	 * Replace the active terms for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_active( $request ) {
		$id = (int) $request['id'];
		if ( rest_sanitize_boolean( $request->get_param( 'remove_marked' ) ) ) {
			// 非表示のブロックやショートコードの中のマークは数えない（外さずに残しても、表側は二重に描画しない）。
			$content = strip_shortcodes( do_blocks( (string) get_post_field( 'post_content', $id ) ) );
			$marked  = ( new Render\Content_Filter() )->rendered_term_ids( $content );
			return new \WP_REST_Response( self::with_titles( Active_Terms::remove( $id, $marked ) ), 200 );
		}
		$items = $request->get_param( 'items' );
		$saved = Active_Terms::set( $id, is_array( $items ) ? $items : [] );
		return new \WP_REST_Response( self::with_titles( $saved ), 200 );
	}

	/**
	 * Get the ignored terms for a post (with display titles).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_ignored( $request ) {
		return new \WP_REST_Response( self::ids_with_titles( Ignored_Terms::get( (int) $request['id'] ) ), 200 );
	}

	/**
	 * Add a term to the post's ignored list.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_ignored( $request ) {
		$ids = Ignored_Terms::add( (int) $request['id'], (int) $request->get_param( 'term_id' ) );
		return new \WP_REST_Response( self::ids_with_titles( $ids ), 200 );
	}

	/**
	 * Remove a term from the post's ignored list.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_ignored( $request ) {
		$ids = Ignored_Terms::remove( (int) $request['id'], (int) $request->get_param( 'term_id' ) );
		return new \WP_REST_Response( self::ids_with_titles( $ids ), 200 );
	}

	/**
	 * Map a list of term IDs to {term_id, title} items.
	 *
	 * @param int[] $ids Term IDs.
	 * @return array<int,array<string,mixed>>
	 */
	private static function ids_with_titles( $ids ) {
		$out = [];
		foreach ( $ids as $tid ) {
			$fields = Term_Rest::term_fields( (int) $tid );
			$out[]  = [
				'term_id' => (int) $tid,
				'title'   => ( null !== $fields ) ? $fields['title'] : '#' . (int) $tid,
			];
		}
		return $out;
	}

	/**
	 * Attach display titles to a list of active items.
	 *
	 * @param array<int,array<string,mixed>> $items Active items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_titles( $items ) {
		$out = [];
		foreach ( $items as $item ) {
			$fields = Term_Rest::term_fields( (int) $item['term_id'] );
			$entry  = [
				'term_id' => (int) $item['term_id'],
				'title'   => ( null !== $fields ) ? $fields['title'] : '',
			];
			if ( isset( $item['format'] ) ) {
				$entry['format'] = (string) $item['format'];
			}
			$out[] = $entry;
		}
		return $out;
	}

	private static function context_text( string $raw ): string {
		$clean = sanitize_text_field( wp_strip_all_tags( $raw ) );
		if ( '' === $clean ) {
			return '';
		}
		// sanitize_text_field() は両端の空白を落とす。戻さないと英語の文脈で前後の語と一致した語がくっつく.
		$lead  = preg_match( '/^\s/u', $raw ) ? ' ' : '';
		$trail = preg_match( '/\s$/u', $raw ) ? ' ' : '';
		return $lead . $clean . $trail;
	}
}
