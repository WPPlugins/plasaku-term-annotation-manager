<?php
/**
 * Plugin Name: Plasaku Term Annotation Manager
 * Plugin URI: https://plugear.net/docs/plasaku-term-annotation-manager/en/
 * Description: Add tooltips, annotation boxes and footnotes to terms in your content. Manage a term dictionary, publish a glossary page and output schema.org structured data. Posts store only a small mark; everything else is generated when the page is displayed.
 * Author: Plugear
 * Author URI: https://plugear.net/
 * Version: 1.0.3
 * Requires at least: 6.3
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: plasaku-term-annotation-manager
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 無料版のコピーが 2 つ有効になると両方が読み込まれるので、関数と定数を二重に宣言しない。
if ( ! function_exists( __NAMESPACE__ . '\free_edition_should_bail' ) ) {
	/**
	 * Whether this (free) edition must stand down because the paid edition is present.
	 *
	 * 両版はクラスを共有していて両方を読み込むと二重宣言で fatal になるので、require_once より前に判定する。
	 *
	 * @return bool
	 */
	function free_edition_should_bail() {
		$candidates = array_diff(
			[ 'content-annotation-manager/plugin-base.php' ],
			[ plugin_basename( __FILE__ ) ]
		);

		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge(
				$active,
				array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) )
			);
		}

		if ( array_intersect( $candidates, $active ) ) {
			return true;
		}

		// 「想定外のパスから有料版が先に読み込まれた」場合の保険（旧・自己ホスト無料版が先に読まれた場合もここで降りる）.
		return class_exists( __NAMESPACE__ . '\Plugin', false );
	}
}

if ( free_edition_should_bail() ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__(
					'Plasaku Term Annotation Manager is not running because Plasaku Term Annotation Manager Pro is active. Only one version runs at a time: delete this one to keep using the Pro version, or deactivate and delete the Pro version to switch back to this one.',
					'plasaku-term-annotation-manager'
				)
			);
		}
	);
	return;
}

/**
 * Absolute path to this entry file.
 *
 * ファイル名に依存する処理 (plugin_basename() の基準、プラグインヘッダの
 * 読み取り) は必ずこの定数を経由する。エントリ名をハードコードしないため。
 */
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-plugin-base.php';
require_once __DIR__ . '/includes/class-plugin.php';

( new Plugin() )->init();

register_activation_hook(
	__FILE__,
	function () {
		// 投稿タイプを先に登録してから rewrite をフラッシュする
		// (通常の `init` フックはこの時点でまだ発火していないため).
		( new Term_Post_Type() )->register();

		// バージョンはヘッダーが唯一のソース (japan-clickable-map と同じ方式)。
		// 定数との二重管理をしない.
		if ( false === get_option( 'plg_cam_installed_version' ) ) {
			update_option( 'plg_cam_installed_version', Plugin::version() );
		}

		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		flush_rewrite_rules();
	}
);
