<?php
/**
 * Uninstall handler for Plasaku Term Annotation Manager.
 *
 * 既定では何も削除しない。設定ページ (Settings_Page) の
 * `plg_cam_uninstall_remove_all_data` オプションを有効化してからアンインストール
 * した場合のみ、以下のデータをすべて削除する。
 *
 * 削除対象:
 *   - 下の $option_names に列挙した options (前方一致では消さない)
 *   - 下の $post_meta_keys に列挙した post meta
 *   - `plg_cam_term` 投稿タイプの全投稿 (用語) と紐づく post meta
 *   - 有料版だけが作るデータ ($pro_* に列挙)。有料版が入っていれば残す
 *
 * オプション / メタキーを追加したら、対応する削除処理をここにも足すこと。
 * 削除対象を変えたら、設定画面 (Settings_Page) の「アンインストール」の説明も直す。
 *
 * マルチサイト非対応 (v1.0)。複数サイトをカバーする必要が出たら、
 * is_multisite() で wpdb->get_col(... ms blogs ...) を回す対応を入れる。
 *
 * @package plasaku-term-annotation-manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * 中身は無名関数に包んで実行する。ファイルスコープに変数を作らないため
 * (WordPress.NamingConventions.PrefixAllGlobals の警告を避ける)。
 */
( static function () {
	// 別のコピーが有効なら何も消さない（データを共有している）。自分自身は __FILE__ ではなくエントリのパスで除く.
	$other_copy_candidates = array_diff(
		[
			'content-annotation-manager/plugin-base.php',                          // 有料版.
			'plasaku-term-annotation-manager/plasaku-term-annotation-manager.php', // 無料版 (wp.org のフォルダ名).
			'content-annotation-manager-free/plasaku-term-annotation-manager.php', // 無料版 (開発環境のフォルダ名).
			'plugear-term-annotation-manager/plugear-term-annotation-manager.php', // 無料版 (自サイトで配った 1.0.2 までのフォルダ名).
		],
		[ plugin_basename( __DIR__ . '/plasaku-term-annotation-manager.php' ) ]
	);

	$active_plugins = (array) get_option( 'active_plugins', [] );
	if ( is_multisite() ) {
		$active_plugins = array_merge(
			$active_plugins,
			array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) )
		);
	}

	if ( array_intersect( $other_copy_candidates, $active_plugins ) ) {
		return;
	}

	// Settings_Page::OPTION_UNINSTALL_REMOVE_ALL_DATA (uninstall 時はプラグイン
	// 本体がロードされないためリテラルで参照する).
	if ( ! get_option( 'plg_cam_uninstall_remove_all_data' ) ) {
		return;
	}

	global $wpdb;

	/*
	 * オプションは前方一致 (LIKE 'plg_cam_%') ではなく既知キーの列挙で消す。
	 * 他プラグインが同じ接頭辞を使っていた場合に巻き込むため。
	 */
	$option_names = [
		'plg_cam_installed_version',          // エントリの activation フックが記録.
		'plg_cam_uninstall_remove_all_data',  // Settings_Page::OPTION_UNINSTALL_REMOVE_ALL_DATA.
		'plg_cam_structured_data',            // Settings_Page::OPTION_STRUCTURED_DATA.
		'plg_cam_template_settings',          // Template_Settings::OPTION.
		'plg_cam_exclude_settings',           // Exclude_Settings::OPTION.
		'plg_cam_exclude_selectors',          // Exclude_Settings::OPTION_SELECTORS.
		'plg_cam_glossary_page_id',           // StructuredData\Json_Ld_Emitter::OPTION_GLOSSARY_PAGE.
		'plg_cam_term_category_children',     // WP が階層のある分類 (Term_Post_Type::TAXONOMY) に作るキャッシュ.
	];

	// post meta も既知キーのみ。
	$post_meta_keys = [
		// 用語 (plg_cam_term) のフィールド — Term_Meta_Box::META_*.
		'_plg_cam_term_reading',
		'_plg_cam_term_short_desc',
		'_plg_cam_term_detail',
		'_plg_cam_term_aliases',
		'_plg_cam_term_detail_url',
		'_plg_cam_term_default_format',
		'_plg_cam_term_enabled',
		'_plg_cam_term_status',
		'_plg_cam_term_ai_status',
		'_plg_cam_term_in_glossary',
		// 用語ごとの検出設定 — Detect_Settings::META_KEY.
		'_plg_cam_term_detect_settings',
		// 通常の投稿側に付く注釈状態 — Active_Terms / Ignored_Terms::META_KEY.
		'_plg_cam_active_terms',
		'_plg_cam_ignored_terms',
	];

	$post_type_slugs = [ 'plg_cam_term' ];

	// 有効でなくても、有料版が入っていれば、有料版だけが作るデータは有料版のもの.
	$pro_installed = file_exists( WP_PLUGIN_DIR . '/content-annotation-manager/plugin-base.php' );

	// 有料版だけが作るデータ。有料版にキーが増えたらここにも足す（tests/cli/wp-uninstall-keys.php が突き合わせる）.
	$pro_option_names = [
		// 全記事バッチ (includes/batch/).
		'plg_cam_autoextract_batch_settings', // Batch\Batch_Settings::OPTION.
		'plg_cam_batch_state',                // Batch\Batch_State::OPTION.
		'plg_cam_batch_seq',                  // Batch\Batch_State::SEQ.
		'plg_cam_batch_last_apply',           // Batch\Applier::UNDO_OPTION.
		'plg_cam_candidates_db_version',      // Batch\Candidate_Table::OPTION_DB_VERSION.
		// AI 下書き (includes/ai/).
		'plg_cam_ai_settings',                // Ai\Config::OPTION.
		// ライセンス / 自動更新 (vendored plugin-client の License_Manager。option_prefix = 'plg_cam_').
		'plg_cam_license_key',
		'plg_cam_license_status',
		'plg_cam_license_expires_at',
		'plg_cam_license_last_check',
		'plg_cam_license_max_activations',
		'plg_cam_license_current_activations',
		// バグ報告ウィジェットの無効化フラグ (vendored plugin-bug-report の Client が読む).
		'plg_cam_pbr_disabled',
	];

	$pro_post_meta_keys = [
		'_plg_cam_active_terms_backup', // Batch\Applier::BACKUP_META (バッチ承認の取り消し用退避).
	];

	// 名前が固定の transient (plugin-client)。delete_transient() は object cache も消す.
	$pro_transients = [
		'plg_cam_license_notice', // Admin_Page: ライセンス操作の結果通知 (60 秒).
		'plg_cam_releases_data',  // Update_Manager: リリース一覧のキャッシュ.
	];

	// 名前の後ろが可変の transient。接頭辞は十分に長く固有なので、この接頭辞に限って
	// 前方一致で消す (plg_cam_ だけの前方一致では消さない).
	$pro_transient_prefixes = [
		'plg_cam_dict_import_report_', // Io\Dictionary_Import::REPORT_PREFIX . uid.
		'plg_cam_update_data_',        // Update_Manager: 'plg_cam_update_data_' . md5( version ).
	];

	// WP-Cron のフック。plg_cam_batch_run_chunk は引数 (batch_id) 付きで積まれるため、
	// 引数を問わず全件外せる wp_unschedule_hook() を使う
	// (wp_clear_scheduled_hook() は引数が一致したものしか外さない).
	$pro_cron_hooks = [
		'plg_cam_daily_license_check', // plugin-client の Cron_Handler (毎日).
		'plg_cam_batch_run_chunk',     // Batch\Scheduler::HOOK (単発).
	];

	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}

	foreach ( $post_meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall は単発、cache 不要、bulk 削除のため query を直接実行。

	// Drop plg_cam_term posts and their meta.
	foreach ( $post_type_slugs as $slug ) {
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
				$slug
			)
		);
		if ( empty( $post_ids ) ) {
			continue;
		}
		foreach ( $post_ids as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
	}

	if ( $pro_installed ) {
		return;
	}

	foreach ( $pro_option_names as $option_name ) {
		delete_option( $option_name );
	}

	foreach ( $pro_post_meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	foreach ( $pro_transients as $transient ) {
		delete_transient( $transient );
	}

	foreach ( $pro_cron_hooks as $hook ) {
		wp_unschedule_hook( $hook );
	}
	// 有料版は Action Scheduler があればそちらにチャンクを積む (group 'plg-cam-batch').
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'plg_cam_batch_run_chunk' );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall の一度きり。有料版が残したテーブルを掃除する以外に手段が無い。
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plg_cam_extraction_candidates" ); // 有料版の Batch\Candidate_Table のテーブル.

	// transient は options に `_transient_` / `_transient_timeout_` を前置して保存される
	// (外部 object cache が無い場合).
	foreach ( $pro_transient_prefixes as $transient_prefix ) {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . $transient_prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $transient_prefix ) . '%'
			)
		);
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
} )();
