<?php
/**
 * Plugin
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin class.
 *
 * 各サブモジュールのインスタンス化とフック登録の入口。
 * 要件が固まったら init() に機能クラス (Post_Type / Meta_Box / Shortcode 等) を
 * 追加していく。
 */
class Plugin extends Plugin_Base {

	/**
	 * Memoized plugin version read from the entry file header.
	 *
	 * @var string|null
	 */
	private static $version_cache = null;

	/**
	 * Plugin version, read from the entry file header.
	 *
	 * バージョンはプラグインヘッダを唯一のソースにする方針 (定数と二重管理しない)
	 * なので `get_file_data()` で読む。アセットの `ver` に使うため 1 リクエストで
	 * 何度も呼ばれる → static にメモ化して stat を 1 回に抑える。
	 *
	 * アセット版数を `filemtime()` ではなくこれに寄せているのは、配布物で
	 * ファイルの mtime に依存しないため (WordPress.org 配布ではインストール時の
	 * mtime がサイトごとにばらつく)。
	 *
	 * @return string
	 */
	public static function version() {
		if ( null !== self::$version_cache ) {
			return self::$version_cache;
		}
		$header              = get_file_data( PLUGIN_FILE, [ 'version' => 'Version' ] );
		self::$version_cache = isset( $header['version'] ) && '' !== $header['version']
			? $header['version']
			: '0';
		return self::$version_cache;
	}

	/**
	 * Initialize the plugin: wire submodules and register hooks.
	 *
	 * @return void
	 */
	public function init() {
		( new Settings_Page() )->init();
		( new Term_Post_Type() )->init();
		( new Term_Meta_Box() )->init();
		( new Term_Admin_Page( $this->dir_url, $this->dir_path ) )->init();
		( new Term_Admin_Rest() )->init();
		( new Annotation_Format( $this->dir_url, $this->dir_path ) )->init();
		( new Term_Rest() )->init();
		( new Extract_Rest() )->init();
		( new Render\Content_Filter() )->init();
		( new Render\Glossary( $this->dir_url, $this->dir_path ) )->init();
		( new StructuredData\Json_Ld_Emitter() )->init();
		( new Upgrade() )->init();

		if ( is_admin() ) {
			( new Uninstall_Warning() )->init();
		}

		// wp_enqueue_scripts にしない。ブロックテーマは wp_head より前に本文を描画し、未登録だと enqueue されない。
		add_action( 'init', [ $this, 'styles' ] );
		add_action( 'init', [ $this, 'scripts' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_styles' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_scripts' ] );
	}

	/**
	 * Register front-end styles.
	 *
	 * 機能を実装したら wp_register_style / wp_enqueue_style をここに追加する。
	 *
	 * @return void
	 */
	public function styles() {
		if ( is_admin() ) {
			return;
		}
		$css = $this->dir_path . '/assets/css/cam-front.css';
		if ( is_readable( $css ) ) {
			wp_register_style(
				'plg_cam_front',
				$this->dir_url . 'assets/css/cam-front.css',
				[],
				self::version()
			);
		}
	}

	/**
	 * Register front-end scripts.
	 *
	 * Content_Filter が注釈を描画したときだけ実際に enqueue する。
	 *
	 * @return void
	 */
	public function scripts() {
		if ( is_admin() ) {
			return;
		}
		$js = $this->dir_path . '/assets/js/cam-front.js';
		if ( is_readable( $js ) ) {
			wp_register_script(
				'plg_cam_front',
				$this->dir_url . 'assets/js/cam-front.js',
				[],
				self::version(),
				true
			);
		}
	}

	/**
	 * Enqueue admin styles on this plugin's screens.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function admin_styles( $hook ) {
		if ( ! $this->is_plugin_admin_screen( $hook ) ) {
			return;
		}
		$css = $this->dir_path . '/assets/css/cam-admin.css';
		if ( is_readable( $css ) ) {
			wp_enqueue_style(
				'plg_cam_admin',
				$this->dir_url . 'assets/css/cam-admin.css',
				[],
				self::version()
			);
		}
	}

	/**
	 * Enqueue admin scripts on this plugin's screens.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function admin_scripts( $hook ) {
		if ( ! $this->is_plugin_admin_screen( $hook ) ) {
			return;
		}
		$js = $this->dir_path . '/assets/js/cam-admin.js';
		if ( is_readable( $js ) ) {
			wp_enqueue_script(
				'plg_cam_admin',
				$this->dir_url . 'assets/js/cam-admin.js',
				[],
				self::version(),
				true
			);
		}
	}

	/**
	 * Whether the current admin screen belongs to this plugin.
	 *
	 * @param string $hook Current admin page hook.
	 * @return bool
	 */
	private function is_plugin_admin_screen( $hook ) {
		// サブメニューのフック名の頭は訳されたメニュー名から作られるので、末尾の「_page_<slug>」だけで見分ける.
		foreach ( [ Settings_Page::MENU_SLUG, Settings_Page::PAGE_SLUG ] as $page_slug ) {
			if ( str_ends_with( (string) $hook, '_page_' . $page_slug ) ) {
				return true;
			}
		}
		return $this->is_term_edit_screen( $hook );
	}

	/**
	 * Whether the current screen edits a `plg_cam_term` post.
	 *
	 * @param string $hook Current admin page hook.
	 * @return bool
	 */
	private function is_term_edit_screen( $hook ) {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return false;
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && Term_Post_Type::SLUG === $screen->post_type;
	}
}
