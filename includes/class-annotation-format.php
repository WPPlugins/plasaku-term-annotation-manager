<?php
/**
 * Annotation rich-text format (block editor integration).
 *
 * リッチテキストツールバーに「注釈」ボタンを登録するエディタ用スクリプトを
 * enqueue する。本文には `<span class="cam-anno" data-cam-...>` の mark として
 * 保存され、フロントでは Content_Filter が描画する（表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the editor-side annotation format assets.
 */
class Annotation_Format {

	/** Mark の CSS クラス（保存形・検出キー）。 */
	const MARK_CLASS = 'cam-anno';

	/**
	 * Register hooks.
	 *
	 * @param string $dir_url  Plugin directory URL.
	 * @param string $dir_path Plugin directory path.
	 * @return void
	 */
	public function __construct( $dir_url, $dir_path ) {
		$this->dir_url  = $dir_url;
		$this->dir_path = $dir_path;
	}

	/**
	 * Plugin directory URL.
	 *
	 * @var string
	 */
	private $dir_url;

	/**
	 * Plugin directory path.
	 *
	 * @var string
	 */
	private $dir_path;

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor_assets' ] );
		// 本文キャンバス（iframe 内）へ注釈 mark のスタイルを注入する。
		add_action( 'enqueue_block_assets', [ $this, 'enqueue_editor_canvas_style' ] );
	}

	/**
	 * Enqueue the annotation styles into the editor canvas (iframe).
	 *
	 * `enqueue_block_assets` はフロントとエディタ双方で発火し、ここで enqueue した
	 * スタイルはブロックエディタの iframe 内にも読み込まれる。`is_admin()` で
	 * エディタ側に限定する（フロント表示は cam-front.css が担当）。
	 *
	 * @return void
	 */
	public function enqueue_editor_canvas_style() {
		if ( ! is_admin() ) {
			return;
		}
		$rel = 'assets/css/cam-editor.css';
		$abs = $this->dir_path . '/' . $rel;
		if ( ! is_readable( $abs ) ) {
			return;
		}
		wp_enqueue_style(
			'plg_cam_editor',
			$this->dir_url . $rel,
			[],
			Plugin::version()
		);
	}

	/**
	 * Enqueue the editor format script.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets() {
		$rel = 'assets/js/cam-editor.js';
		$abs = $this->dir_path . '/' . $rel;
		if ( ! is_readable( $abs ) ) {
			return;
		}
		$handle = 'plg_cam_editor';
		wp_enqueue_script(
			$handle,
			$this->dir_url . $rel,
			[
				'wp-rich-text',
				'wp-element',
				'wp-block-editor',
				'wp-components',
				'wp-primitives',
				'wp-i18n',
				'wp-data',
				'wp-plugins',
				'wp-edit-post',
				'wp-api-fetch',
			],
			Plugin::version(),
			true
		);
		wp_localize_script(
			$handle,
			'plgCamEditorData',
			[
				'termsPath'    => '/' . Term_Rest::NAMESPACE . Term_Rest::ROUTE,
				'scanPath'     => '/' . Extract_Rest::NAMESPACE . Extract_Rest::SCAN,
				'decoratePath' => '/' . Extract_Rest::NAMESPACE . Extract_Rest::DECORATE,
				'activePath'   => '/' . Extract_Rest::NAMESPACE . Extract_Rest::ACTIVE_BASE,
				'ignorePath'   => '/' . Extract_Rest::NAMESPACE . Extract_Rest::IGNORE_BASE,
				'adminUrl'     => current_user_can( 'edit_others_posts' ) ? admin_url( 'admin.php?page=' . Settings_Page::MENU_SLUG ) : '',
				'excludedTags' => Exclude_Settings::excluded_tags(),
			]
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			// 消すと言語パックの JS の訳が読まれない（WP は呼んだハンドルにだけ読む）。
			wp_set_script_translations( $handle, 'plasaku-term-annotation-manager' );
		}
	}
}
