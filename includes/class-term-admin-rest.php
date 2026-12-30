<?php
/**
 * REST CRUD controller for the term admin screen.
 *
 * 専用管理画面（Term_Admin_Page）から用語を読み書きするための REST エンドポイント。
 * 保存先は CPT `plg_cam_term` + `_plg_cam_term_*` meta（term-admin-screen ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Io\Term_Serializer;

/**
 * Registers `plg-cam/v1/admin` term CRUD + category list routes.
 */
class Term_Admin_Rest {

	const NAMESPACE = 'plg-cam/v1';
	const BASE      = '/admin/terms';
	const CAT_BASE  = '/admin/term-categories';
	const PER_PAGE  = 100;

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Permission check shared by all routes.
	 *
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( 'edit_others_posts' );
	}

	public function can_create(): bool {
		$type = get_post_type_object( Term_Post_Type::SLUG );
		return $this->can_manage() && $type && current_user_can( $type->cap->create_posts ) && current_user_can( $type->cap->publish_posts );
	}

	public function can_show( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->item_permission( $request, 'read_post' );
	}

	public function can_update( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->item_permission( $request, 'edit_post' );
	}

	public function can_destroy( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->item_permission( $request, 'delete_post' );
	}

	public function can_create_category(): bool {
		return $this->can_manage() && $this->has_category_cap( 'manage_terms' ) && $this->has_category_cap( 'edit_terms' );
	}

	public function can_update_category( \WP_REST_Request $request ): bool {
		return $this->can_manage() && $this->has_category_cap( 'edit_terms' ) && $this->category_allows( 'edit_term', (int) $request['id'] );
	}

	public function can_delete_category( \WP_REST_Request $request ): bool {
		return $this->can_manage() && $this->has_category_cap( 'delete_terms' ) && $this->category_allows( 'delete_term', (int) $request['id'] );
	}

	private function item_permission( \WP_REST_Request $request, string $cap ): bool|\WP_Error {
		if ( ! $this->can_manage() ) {
			return false;
		}
		$post = $this->get_term_post( (int) $request['id'] );
		return $post ? current_user_can( $cap, $post->ID ) : $this->term_not_found();
	}

	private function has_category_cap( string $cap ): bool {
		$taxonomy = get_taxonomy( Term_Post_Type::TAXONOMY );
		return $taxonomy && current_user_can( $taxonomy->cap->$cap );
	}

	private function category_allows( string $cap, int $id ): bool {
		return ! $this->is_term_category( $id ) || current_user_can( $cap, $id );
	}

	private function term_not_found(): \WP_Error {
		return new \WP_Error( 'plg_cam_not_found', __( 'Term not found.', 'plasaku-term-annotation-manager' ), [ 'status' => 404 ] );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			self::BASE,
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'index' ],
					'permission_callback' => [ $this, 'can_manage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'create' ],
					'permission_callback' => [ $this, 'can_create' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/bulk',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'bulk' ],
					'permission_callback' => [ $this, 'can_manage' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/(?P<id>\d+)',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'show' ],
					'permission_callback' => [ $this, 'can_show' ],
				],
				[
					'methods'             => 'POST,PUT',
					'callback'            => [ $this, 'update' ],
					'permission_callback' => [ $this, 'can_update' ],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'destroy' ],
					'permission_callback' => [ $this, 'can_destroy' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::CAT_BASE,
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'categories' ],
					'permission_callback' => [ $this, 'can_manage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'create_category' ],
					'permission_callback' => [ $this, 'can_create_category' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			self::CAT_BASE . '/(?P<id>\d+)',
			[
				[
					'methods'             => 'POST,PUT',
					'callback'            => [ $this, 'update_category' ],
					'permission_callback' => [ $this, 'can_update_category' ],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'delete_category' ],
					'permission_callback' => [ $this, 'can_delete_category' ],
				],
			]
		);
	}

	/**
	 * List one page of terms, with optional filters.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function index( $request ) {
		$args = [
			'post_type'              => Term_Post_Type::SLUG,
			'post_status'            => [ 'publish', 'draft' ],
			'posts_per_page'         => -1,
			// 同じ題名の用語がページの境目で入れ替わらないよう、ID まで並べる.
			'orderby'                => [
				'title' => 'ASC',
				'ID'    => 'ASC',
			],
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		];

		$search = (string) $request->get_param( 'search' );
		if ( '' !== $search ) {
			$args['s'] = wp_slash( $search );
		}
		$category = (int) $request->get_param( 'category' );
		if ( $category > 0 ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- 管理画面で明示的に絞り込んだときだけ実行。対象は用語辞書のみ。
			$args['tax_query'] = [
				[
					'taxonomy' => Term_Post_Type::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => $category,
				],
			];
		}

		$query = new \WP_Query( $args );
		// 読めない行を除いてから数えて切る。SQL の LIMIT で切ると、件数に読めない行が入り、ページに穴があく.
		$posts = array_values( array_filter( $query->posts, [ Term_Post_Type::class, 'can_read' ] ) );
		$total = count( $posts );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $pages, max( 1, (int) $request->get_param( 'page' ) ) );
		$posts = array_slice( $posts, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		update_post_caches( $posts, Term_Post_Type::SLUG );

		$response = new \WP_REST_Response( array_map( [ $this, 'to_item' ], $posts ), 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		return $response;
	}

	/**
	 * Show a single term.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( $request ) {
		$post = $this->get_term_post( (int) $request['id'] );
		if ( ! $post ) {
			return $this->term_not_found();
		}
		return new \WP_REST_Response( $this->to_item( $post ), 200 );
	}

	/**
	 * Create a term.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $request ) {
		$fields = $this->read_fields( $request );
		if ( '' === $fields['title'] ) {
			return new \WP_Error( 'plg_cam_title_required', __( 'Term name is required.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}

		$post_id = wp_insert_post(
			[
				'post_type'   => Term_Post_Type::SLUG,
				'post_status' => 'publish',
				'post_title'  => wp_slash( $fields['title'] ),
			],
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return new \WP_Error( 'plg_cam_create_failed', $post_id->get_error_message(), [ 'status' => 500 ] );
		}

		$this->save_fields( (int) $post_id, $fields );
		return new \WP_REST_Response( $this->to_item( get_post( (int) $post_id ) ), 201 );
	}

	/**
	 * Update a term.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $request ) {
		$post = $this->get_term_post( (int) $request['id'] );
		if ( ! $post ) {
			return $this->term_not_found();
		}
		// 送られてこなかった検出プロファイル（無料版の画面は batch を送らない）は保存済みの値で補う.
		$fields = $this->read_fields( $request, Detect_Settings::get_all( $post->ID ) );
		if ( '' === $fields['title'] ) {
			return new \WP_Error( 'plg_cam_title_required', __( 'Term name is required.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}

		wp_update_post(
			[
				'ID'         => $post->ID,
				'post_title' => wp_slash( $fields['title'] ),
			]
		);
		$this->save_fields( $post->ID, $fields );
		return new \WP_REST_Response( $this->to_item( get_post( $post->ID ) ), 200 );
	}

	/**
	 * Delete a term.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destroy( $request ) {
		$post = $this->get_term_post( (int) $request['id'] );
		if ( ! $post ) {
			return $this->term_not_found();
		}
		wp_delete_post( $post->ID, true );
		return new \WP_REST_Response( [ 'deleted' => true, 'id' => $post->ID ], 200 );
	}

	/**
	 * Bulk action on selected terms (enable / disable / add_category / remove_category / delete).
	 *
	 * 左一覧の複数選択から呼ぶ単一エンドポイント（bulk-and-status-retire ADR 2026-06-29）。
	 * 非 `plg_cam_term` の id と、変える権限が無い用語の id は黙ってスキップする。HTML は返さない。
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk( $request ) {
		$action  = sanitize_key( (string) $request->get_param( 'action' ) );
		$allowed = [ 'enable', 'disable', 'add_category', 'remove_category', 'set_format', 'delete' ];
		if ( ! in_array( $action, $allowed, true ) ) {
			return new \WP_Error( 'plg_cam_bulk_bad_action', __( 'Invalid bulk action.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}

		$ids_raw = $request->get_param( 'ids' );
		$ids     = is_array( $ids_raw )
			? array_values( array_unique( array_filter( array_map( 'absint', $ids_raw ) ) ) )
			: [];
		if ( empty( $ids ) ) {
			return new \WP_Error( 'plg_cam_bulk_no_ids', __( 'No terms are selected.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}

		$category = 0;
		if ( 'add_category' === $action || 'remove_category' === $action ) {
			$category = (int) $request->get_param( 'category' );
			if ( ! $this->is_term_category( $category ) ) {
				return new \WP_Error( 'plg_cam_bulk_bad_category', __( 'Please select a category.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
			}
		}

		$format = '';
		if ( 'set_format' === $action ) {
			$format = sanitize_key( (string) $request->get_param( 'format' ) );
			if ( ! in_array( $format, Term_Meta_Box::allowed_formats(), true ) ) {
				return new \WP_Error( 'plg_cam_bulk_bad_format', __( 'Please select a display format.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
			}
		}

		$done = [];
		foreach ( $ids as $id ) {
			$post = $this->get_term_post( $id );
			if ( ! $post || ! current_user_can( 'delete' === $action ? 'delete_post' : 'edit_post', $id ) ) {
				continue;
			}
			switch ( $action ) {
				case 'enable':
					update_post_meta( $id, Term_Meta_Box::META_ENABLED, 1 );
					break;
				case 'disable':
					update_post_meta( $id, Term_Meta_Box::META_ENABLED, 0 );
					break;
				case 'add_category':
					wp_set_object_terms( $id, [ $category ], Term_Post_Type::TAXONOMY, true );
					break;
				case 'remove_category':
					wp_remove_object_terms( $id, [ $category ], Term_Post_Type::TAXONOMY );
					break;
				case 'set_format':
					update_post_meta( $id, Term_Meta_Box::META_DEFAULT_FORMAT, $format );
					break;
				case 'delete':
					wp_delete_post( $id, true );
					break;
			}
			$done[] = $id;
		}

		return new \WP_REST_Response(
			[
				'action'  => $action,
				'updated' => count( $done ),
				'ids'     => $done,
			],
			200
		);
	}

	/**
	 * List term categories.
	 *
	 * @return \WP_REST_Response
	 */
	public function categories() {
		$terms = get_terms(
			[
				'taxonomy'   => Term_Post_Type::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
			]
		);
		$items = [];
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$items[] = [
					'id'    => (int) $term->term_id,
					'name'  => $term->name,
					'count' => (int) $term->count,
				];
			}
		}
		return new \WP_REST_Response( $items, 200 );
	}

	/**
	 * Create a category.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_category( $request ) {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'plg_cam_cat_name_required', __( 'Category name is required.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}
		$result = wp_insert_term( wp_slash( $name ), Term_Post_Type::TAXONOMY );
		if ( is_wp_error( $result ) ) {
			$status = ( 'term_exists' === $result->get_error_code() ) ? 409 : 500;
			return new \WP_Error( 'plg_cam_cat_create_failed', $result->get_error_message(), [ 'status' => $status ] );
		}
		return new \WP_REST_Response( $this->category_item( (int) $result['term_id'] ), 201 );
	}

	/**
	 * Rename a category.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_category( $request ) {
		$id = (int) $request['id'];
		if ( ! $this->is_term_category( $id ) ) {
			return new \WP_Error( 'plg_cam_not_found', __( 'Category not found.', 'plasaku-term-annotation-manager' ), [ 'status' => 404 ] );
		}
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'plg_cam_cat_name_required', __( 'Category name is required.', 'plasaku-term-annotation-manager' ), [ 'status' => 400 ] );
		}
		$result = wp_update_term( $id, Term_Post_Type::TAXONOMY, [ 'name' => wp_slash( $name ) ] );
		if ( is_wp_error( $result ) ) {
			$status = ( 'duplicate_term_slug' === $result->get_error_code() ) ? 409 : 500;
			return new \WP_Error( 'plg_cam_cat_update_failed', $result->get_error_message(), [ 'status' => $status ] );
		}
		return new \WP_REST_Response( $this->category_item( $id ), 200 );
	}

	/**
	 * Delete a category.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_category( $request ) {
		$id = (int) $request['id'];
		if ( ! $this->is_term_category( $id ) ) {
			return new \WP_Error( 'plg_cam_not_found', __( 'Category not found.', 'plasaku-term-annotation-manager' ), [ 'status' => 404 ] );
		}
		$result = wp_delete_term( $id, Term_Post_Type::TAXONOMY );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'plg_cam_cat_delete_failed', $result->get_error_message(), [ 'status' => 500 ] );
		}
		return new \WP_REST_Response( [ 'deleted' => true, 'id' => $id ], 200 );
	}

	/**
	 * Whether the id is an existing term in our category taxonomy.
	 *
	 * @param int $id Term ID.
	 * @return bool
	 */
	private function is_term_category( $id ) {
		$term = get_term( $id, Term_Post_Type::TAXONOMY );
		return ( $term && ! is_wp_error( $term ) );
	}

	/**
	 * Serialize a category term into an API item.
	 *
	 * @param int $id Term ID.
	 * @return array<string,mixed>
	 */
	private function category_item( $id ) {
		$term = get_term( $id, Term_Post_Type::TAXONOMY );
		if ( ! $term || is_wp_error( $term ) ) {
			return [ 'id' => 0, 'name' => '', 'count' => 0 ];
		}
		return [
			'id'    => (int) $term->term_id,
			'name'  => $term->name,
			'count' => (int) $term->count,
		];
	}

	/**
	 * Fetch a post ensuring it is a plg_cam_term the current user can read.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|null
	 */
	private function get_term_post( $id ) {
		$post = get_post( $id );
		if ( ! $post || Term_Post_Type::SLUG !== $post->post_type || ! Term_Post_Type::can_read( $post ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Read + sanitize incoming fields from the request via the shared sanitizer.
	 *
	 * 保存とインポートで分岐しないよう、サニタイズは `Io\Term_Serializer::sanitize_fields`
	 * に一本化する（term-projection-layer ADR）。ai_status / post_status は管理 REST では
	 * 渡さない（既定 none / publish 維持＝従来挙動）。
	 *
	 * @param \WP_REST_Request                       $request       Request.
	 * @param array<string,array<string,mixed>>|null $stored_detect Stored detect settings of the term being updated.
	 * @return array<string,mixed>
	 */
	private function read_fields( $request, $stored_detect = null ) {
		$detect = $request->get_param( 'detect' );
		if ( null !== $stored_detect ) {
			$detect = Detect_Settings::keep_missing_profiles( $detect, $stored_detect );
		}

		$raw = [
			'title'          => $request->get_param( 'title' ),
			'reading'        => $request->get_param( 'reading' ),
			'short_desc'     => $request->get_param( 'short_desc' ),
			'detail'         => $request->get_param( 'detail' ),
			'aliases'        => $request->get_param( 'aliases' ),
			'detail_url'     => $request->get_param( 'detail_url' ),
			'default_format' => $request->get_param( 'default_format' ),
			'status'         => $request->get_param( 'status' ),
			'enabled'        => $request->get_param( 'enabled' ),
			'categories'     => $request->get_param( 'categories' ),
			'detect'         => $detect,
		];
		// in_glossary は既定 ON。送られたときだけ渡す（未送信は sanitize_fields 既定 ON を維持）。
		if ( $request->has_param( 'in_glossary' ) ) {
			$raw['in_glossary'] = $request->get_param( 'in_glossary' );
		}
		return Term_Serializer::sanitize_fields( $raw );
	}

	/**
	 * Persist fields to post meta + taxonomy.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $fields  Sanitized fields.
	 * @return void
	 */
	private function save_fields( $post_id, $fields ) {
		update_post_meta( $post_id, Term_Meta_Box::META_READING, wp_slash( $fields['reading'] ) );
		update_post_meta( $post_id, Term_Meta_Box::META_SHORT_DESC, wp_slash( $fields['short_desc'] ) );
		update_post_meta( $post_id, Term_Meta_Box::META_DETAIL, wp_slash( $fields['detail'] ) );
		update_post_meta( $post_id, Term_Meta_Box::META_ALIASES, wp_slash( $fields['aliases'] ) );
		update_post_meta( $post_id, Term_Meta_Box::META_DETAIL_URL, wp_slash( $fields['detail_url'] ) );
		update_post_meta( $post_id, Term_Meta_Box::META_DEFAULT_FORMAT, $fields['format'] );
		update_post_meta( $post_id, Term_Meta_Box::META_STATUS, $fields['status'] );
		update_post_meta( $post_id, Term_Meta_Box::META_ENABLED, $fields['enabled'] );
		update_post_meta( $post_id, Term_Meta_Box::META_IN_GLOSSARY, $fields['in_glossary'] );
		Detect_Settings::save( $post_id, $fields['detect'] );
		wp_set_object_terms( $post_id, $fields['categories'], Term_Post_Type::TAXONOMY );
	}

	/**
	 * Serialize a term post into an API item (shared TIER 2 serializer の管理形)。
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string,mixed>
	 */
	private function to_item( $post ) {
		return Term_Serializer::admin_item( $post );
	}
}
