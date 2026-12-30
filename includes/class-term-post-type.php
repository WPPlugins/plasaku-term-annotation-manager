<?php
/**
 * Post type registration: plg_cam_term
 *
 * 共通用語（サイト全体で使い回す専門用語辞書）を管理するカスタム投稿タイプ。
 * 用語名 = 投稿タイトル、詳細説明 = 投稿本文（リッチテキスト）、その他の属性は
 * `_plg_cam_term_*` post meta に保存する（データモデル ADR 2026-06-19 参照）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the `plg_cam_term` custom post type and its category taxonomy.
 */
class Term_Post_Type {

	const SLUG     = 'plg_cam_term';
	const TAXONOMY = 'plg_cam_term_category';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'init', [ $this, 'register' ] );
		add_filter( 'manage_' . self::SLUG . '_posts_columns', [ $this, 'columns' ] );
		add_action( 'manage_' . self::SLUG . '_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
	}

	/**
	 * Register the post type and taxonomy.
	 *
	 * @return void
	 */
	public function register() {
		register_post_type(
			self::SLUG,
			[
				'labels'              => [
					'name'               => _x( 'Terms', 'post type general name', 'plasaku-term-annotation-manager' ),
					'singular_name'      => _x( 'Term', 'post type singular name', 'plasaku-term-annotation-manager' ),
					'menu_name'          => _x( 'Terms', 'admin menu', 'plasaku-term-annotation-manager' ),
					'all_items'          => __( 'All terms', 'plasaku-term-annotation-manager' ),
					'add_new'            => _x( 'Add new', 'plg_cam_term', 'plasaku-term-annotation-manager' ),
					'add_new_item'       => __( 'Add new term', 'plasaku-term-annotation-manager' ),
					'edit_item'          => __( 'Edit term', 'plasaku-term-annotation-manager' ),
					'view_item'          => __( 'View term', 'plasaku-term-annotation-manager' ),
					'search_items'       => __( 'Search terms', 'plasaku-term-annotation-manager' ),
					'not_found'          => __( 'No terms found', 'plasaku-term-annotation-manager' ),
					'not_found_in_trash' => __( 'No terms found in Trash', 'plasaku-term-annotation-manager' ),
				],
				'public'              => false,
				// 編集導線は専用管理画面 (Term_Admin_Page) に集約するため、標準の
				// CPT 編集画面はメニューから隠す。show_ui は残し直接 URL での
				// フォールバック編集は可能 (term-admin-screen ADR 2026-06-19)。
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_admin_bar'   => false,
				'show_in_nav_menus'   => false,
				'menu_icon'           => 'dashicons-edit',
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				// 既定の能力に戻すと、寄稿者・投稿者が標準の画面から用語を作り、自分の用語を変えられる。
				'capabilities'        => [
					'edit_posts'             => 'edit_others_posts',
					'edit_published_posts'   => 'edit_others_posts',
					'delete_posts'           => 'delete_others_posts',
					'delete_published_posts' => 'delete_others_posts',
					'create_posts'           => 'edit_others_posts',
				],
				'hierarchical'        => false,
				'supports'            => [ 'title' ],
				'has_archive'         => false,
				'rewrite'             => false,
				'exclude_from_search' => true,
				'show_in_rest'        => false,
			]
		);

		register_taxonomy(
			self::TAXONOMY,
			self::SLUG,
			[
				'labels'            => [
					'name'          => _x( 'Term categories', 'taxonomy general name', 'plasaku-term-annotation-manager' ),
					'singular_name' => _x( 'Term category', 'taxonomy singular name', 'plasaku-term-annotation-manager' ),
					'all_items'     => __( 'All categories', 'plasaku-term-annotation-manager' ),
					'edit_item'     => __( 'Edit category', 'plasaku-term-annotation-manager' ),
					'add_new_item'  => __( 'Add new category', 'plasaku-term-annotation-manager' ),
					'search_items'  => __( 'Search categories', 'plasaku-term-annotation-manager' ),
				],
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'hierarchical'      => true,
				'show_in_rest'      => false,
				'capabilities'      => [
					'assign_terms' => 'edit_others_posts',
				],
				'rewrite'           => false,
			]
		);
	}

	/**
	 * Customize the term list table columns.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function columns( $columns ) {
		$new = [];
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['plg_cam_reading'] = __( 'Reading', 'plasaku-term-annotation-manager' );
				$new['plg_cam_format']  = __( 'Default display format', 'plasaku-term-annotation-manager' );
			}
		}
		return $new;
	}

	/**
	 * Render custom column values.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_column( $column, $post_id ) {
		if ( ! in_array( $column, [ 'plg_cam_reading', 'plg_cam_format' ], true ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! self::can_read( $post ) ) {
			echo '—';
			return;
		}
		switch ( $column ) {
			case 'plg_cam_reading':
				echo esc_html( (string) get_post_meta( $post_id, Term_Meta_Box::META_READING, true ) );
				break;
			case 'plg_cam_format':
				$format = (string) get_post_meta( $post_id, Term_Meta_Box::META_DEFAULT_FORMAT, true );
				$labels = Term_Meta_Box::format_labels();
				echo esc_html( $labels[ $format ] ?? '—' );
				break;
		}
	}

	public static function can_read( \WP_Post $post ): bool {
		if ( ! current_user_can( 'read_post', $post->ID ) ) {
			return false;
		}
		// `read_post` は公開の投稿なら誰にでも通るので、パスワード付きの用語はこれだけでは守れない。
		return '' === $post->post_password || current_user_can( 'edit_post', $post->ID );
	}
}
