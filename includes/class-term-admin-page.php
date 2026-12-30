<?php
/**
 * Term admin page (single-page CRUD).
 *
 * 「Term Annotations」最上位メニューの主画面。CPT `plg_cam_term` を保存先としつつ、
 * 用語の追加・編集・削除を画面遷移なしで行う 2 ペイン UI を提供する
 * （term-admin-screen ADR 2026-06-19）。実体はサーバ描画 HTML + バニラ JS で、
 * REST (`Term_Admin_Rest`) を介して読み書きする（React/wp.components 不使用、
 * drop-react-admin ADR 2026-06-21）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the top-level menu and renders the term management app.
 */
class Term_Admin_Page {

	/** screen hook suffix (set on menu registration). */
	private $hook = '';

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
	 * Constructor.
	 *
	 * @param string $dir_url  Plugin directory URL.
	 * @param string $dir_path Plugin directory path.
	 */
	public function __construct( $dir_url, $dir_path ) {
		$this->dir_url  = $dir_url;
		$this->dir_path = $dir_path;
	}

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		// 最上位メニューを作成する（設定サブメニューは priority 11 で後から付く）。
		add_action( 'admin_menu', [ $this, 'register_menu' ], 9 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * Register the top-level menu and the term management page.
	 *
	 * @return void
	 */
	public function register_menu() {
		$this->hook = add_menu_page(
			__( 'Term Annotations', 'plasaku-term-annotation-manager' ),
			__( 'Term Annotations', 'plasaku-term-annotation-manager' ),
			'edit_others_posts',
			Settings_Page::MENU_SLUG,
			[ $this, 'render' ],
			'dashicons-edit'
		);
		// 最上位メニューと同スラッグのサブメニューを「用語管理」にリネーム。
		add_submenu_page(
			Settings_Page::MENU_SLUG,
			_x( 'Terms', 'admin page title', 'plasaku-term-annotation-manager' ),
			_x( 'Terms', 'admin page title', 'plasaku-term-annotation-manager' ),
			'edit_others_posts',
			Settings_Page::MENU_SLUG,
			[ $this, 'render' ]
		);
	}

	/**
	 * Render the term management screen (server-rendered shell + vanilla JS app).
	 *
	 * React / wp.components は使わない（drop-react-admin ADR 2026-06-21）。HTML を
	 * サーバ描画し、リスト/フォームの動的部分だけ `cam-term-admin.js`（バニラ）が
	 * REST 経由で埋める。
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		$formats = Term_Meta_Box::format_labels();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( _x( 'Terms', 'admin page title', 'plasaku-term-annotation-manager' ) ); ?></h1>
			<div id="cam-term-admin" class="cam-term-admin">

				<div class="cam-term-admin__notice" data-role="notice" role="status" aria-live="polite" hidden></div>

				<div class="cam-tabs">
					<div class="cam-tabs__nav" role="tablist">
						<button type="button" class="cam-tabs__button is-active" role="tab" aria-selected="true" data-tab="terms"><?php echo esc_html( _x( 'Terms', 'admin tab', 'plasaku-term-annotation-manager' ) ); ?></button>
						<button type="button" class="cam-tabs__button" role="tab" aria-selected="false" tabindex="-1" data-tab="cats"><?php esc_html_e( 'Categories', 'plasaku-term-annotation-manager' ); ?></button>
					</div>

					<!-- 用語タブ -->
					<div class="cam-tabs__panel" data-panel="terms">
						<div class="cam-term-admin__cols">

							<div class="cam-term-admin__sidebar">
								<div class="cam-term-admin__toolbar">
									<button type="button" class="cam-btn cam-btn--primary cam-term-admin__new" data-action="new"><?php esc_html_e( '+ New', 'plasaku-term-annotation-manager' ); ?></button>
								</div>
								<div class="cam-term-admin__list">
									<input type="search" class="cam-input cam-term-search" data-role="search" placeholder="<?php esc_attr_e( 'Search terms…', 'plasaku-term-annotation-manager' ); ?>">
									<div class="cam-term-admin__catfilter">
										<select class="cam-input cam-term-catfilter" data-role="catfilter">
											<option value=""><?php esc_html_e( 'All categories', 'plasaku-term-annotation-manager' ); ?></option>
										</select>
									</div>

									<!-- 一斉操作バー（1 件以上選択したときだけ表示） -->
									<div class="cam-bulkbar" data-role="bulkbar" hidden>
										<div class="cam-bulkbar__count" data-role="bulk-count" aria-live="polite"></div>
										<div class="cam-bulkbar__actions">
											<button type="button" class="cam-btn cam-btn--secondary" data-bulk="enable"><?php esc_html_e( 'Enable', 'plasaku-term-annotation-manager' ); ?></button>
											<button type="button" class="cam-btn cam-btn--secondary" data-bulk="disable"><?php esc_html_e( 'Disable', 'plasaku-term-annotation-manager' ); ?></button>
											<span class="cam-bulkbar__group">
												<select class="cam-input cam-bulkbar__select" data-role="bulk-cat" aria-label="<?php esc_attr_e( 'Category for bulk actions', 'plasaku-term-annotation-manager' ); ?>">
													<option value=""><?php esc_html_e( 'Select a category…', 'plasaku-term-annotation-manager' ); ?></option>
												</select>
												<button type="button" class="cam-btn cam-btn--secondary" data-bulk="add_category"><?php esc_html_e( 'Assign', 'plasaku-term-annotation-manager' ); ?></button>
												<button type="button" class="cam-btn cam-btn--secondary" data-bulk="remove_category"><?php esc_html_e( 'Unassign', 'plasaku-term-annotation-manager' ); ?></button>
											</span>
											<span class="cam-bulkbar__group">
												<select class="cam-input cam-bulkbar__select" data-role="bulk-format" aria-label="<?php esc_attr_e( 'Display format for bulk actions', 'plasaku-term-annotation-manager' ); ?>">
													<option value=""><?php esc_html_e( 'Select a display format…', 'plasaku-term-annotation-manager' ); ?></option>
													<?php foreach ( $formats as $fmt_key => $fmt_label ) : ?>
														<option value="<?php echo esc_attr( $fmt_key ); ?>"><?php echo esc_html( $fmt_label ); ?></option>
													<?php endforeach; ?>
												</select>
												<button type="button" class="cam-btn cam-btn--secondary" data-bulk="set_format"><?php esc_html_e( 'Apply display format', 'plasaku-term-annotation-manager' ); ?></button>
											</span>
											<button type="button" class="cam-btn cam-btn--danger" data-bulk="delete"><?php esc_html_e( 'Delete', 'plasaku-term-annotation-manager' ); ?></button>
											<button type="button" class="cam-bulkbar__clear" data-role="bulk-clear"><?php esc_html_e( 'Clear selection', 'plasaku-term-annotation-manager' ); ?></button>
										</div>
									</div>

									<!-- 全選択ヘッダ -->
									<div class="cam-term-listhead">
										<label class="cam-term-listhead__all">
											<input type="checkbox" data-role="select-all">
											<span><?php esc_html_e( 'Select all', 'plasaku-term-annotation-manager' ); ?></span>
										</label>
										<span class="cam-term-listhead__total" data-role="list-total"></span>
									</div>

									<ul class="cam-term-list" data-role="list"></ul>

									<nav class="cam-term-pager" data-role="pager" aria-label="<?php esc_attr_e( 'Term list pages', 'plasaku-term-annotation-manager' ); ?>" hidden>
										<button type="button" class="cam-btn cam-btn--secondary" data-role="page-prev"><?php echo esc_html_x( 'Previous', 'page of the term list', 'plasaku-term-annotation-manager' ); ?></button>
										<span class="cam-term-pager__status" data-role="page-status" aria-live="polite"></span>
										<button type="button" class="cam-btn cam-btn--secondary" data-role="page-next"><?php echo esc_html_x( 'Next', 'page of the term list', 'plasaku-term-annotation-manager' ); ?></button>
									</nav>
								</div>
							</div>

							<div class="cam-term-admin__form" data-role="form" hidden>
								<div class="cam-term-form__row">
									<div class="cam-field">
										<label class="cam-field__label" for="cam-f-title"><?php esc_html_e( 'Term name', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--req"><?php esc_html_e( 'Required', 'plasaku-term-annotation-manager' ); ?></span></label>
										<input type="text" id="cam-f-title" class="cam-input" data-field="title">
									</div>
									<div class="cam-field">
										<label class="cam-field__label" for="cam-f-reading"><?php esc_html_e( 'Reading', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
										<input type="text" id="cam-f-reading" class="cam-input" data-field="reading">
										<p class="cam-help"><?php esc_html_e( 'Phonetic reading. Used to sort the glossary by reading.', 'plasaku-term-annotation-manager' ); ?></p>
									</div>
								</div>

								<div class="cam-field">
									<div class="cam-field__head">
										<label class="cam-field__label" for="cam-f-short"><?php esc_html_e( 'Short description (for tooltips, annotations and footnotes)', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
									</div>
									<textarea id="cam-f-short" class="cam-input" rows="2" data-field="short_desc"></textarea>
									<p class="cam-help"><?php esc_html_e( 'The explanation shown in tooltips, annotation boxes and footnotes. One or two sentences.', 'plasaku-term-annotation-manager' ); ?></p>
								</div>

								<div class="cam-field">
									<div class="cam-field__head">
										<label class="cam-field__label" for="cam-f-detail"><?php esc_html_e( 'Full description (for the glossary and structured data)', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
									</div>
									<textarea id="cam-f-detail" class="cam-input" rows="4" data-field="detail"></textarea>
									<p class="cam-help"><?php esc_html_e( 'A longer explanation, shown in the glossary when it is set to display the full description. Structured data uses it when the short description is empty.', 'plasaku-term-annotation-manager' ); ?></p>
								</div>

								<div class="cam-field">
									<label class="cam-field__label" for="cam-f-aliases"><?php esc_html_e( 'Aliases', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
									<textarea id="cam-f-aliases" class="cam-input" rows="3" data-field="aliases"></textarea>
									<p class="cam-help"><?php esc_html_e( 'One per line. Words listed here are also detected as this term in the content.', 'plasaku-term-annotation-manager' ); ?></p>
									<p class="cam-help" data-role="alias-short-note"><?php esc_html_e( 'The candidate panel does not find term names or aliases of two characters or fewer (such as “AI”).', 'plasaku-term-annotation-manager' ); ?></p>
								</div>

								<div class="cam-field">
									<label class="cam-field__label" for="cam-f-url"><?php esc_html_e( 'Reference URL', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
									<input type="url" id="cam-f-url" class="cam-input" data-field="detail_url">
									<p class="cam-help"><?php esc_html_e( 'Optional URL linked from annotations and footnotes as "Learn more".', 'plasaku-term-annotation-manager' ); ?></p>
								</div>

								<div class="cam-field">
									<label class="cam-field__label"><?php esc_html_e( 'Categories', 'plasaku-term-annotation-manager' ); ?> <span class="cam-badge cam-badge--opt"><?php esc_html_e( 'Optional', 'plasaku-term-annotation-manager' ); ?></span></label>
									<div class="cam-tokens" data-role="tokens">
										<span class="cam-tokens__list" data-role="token-list"></span>
										<input type="text" class="cam-tokens__input" data-role="token-input" placeholder="<?php esc_attr_e( 'Search for a category to add…', 'plasaku-term-annotation-manager' ); ?>" autocomplete="off">
										<ul class="cam-tokens__suggest" data-role="token-suggest" hidden></ul>
									</div>
								</div>

								<div class="cam-term-form__row3">
									<div class="cam-field cam-term-format">
										<span class="cam-field__label"><?php esc_html_e( 'Default display format', 'plasaku-term-annotation-manager' ); ?></span>
										<div class="cam-seg" role="tablist" data-field="default_format">
											<?php foreach ( $formats as $key => $label ) : ?>
												<button type="button" class="cam-seg__btn" role="tab" data-value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></button>
											<?php endforeach; ?>
										</div>
									</div>
									<div class="cam-field cam-term-form__toggle">
										<span class="cam-field__label"><?php esc_html_e( 'Enable this term', 'plasaku-term-annotation-manager' ); ?></span>
										<label class="cam-switch">
											<input type="checkbox" class="cam-switch__input" role="switch" data-field="enabled">
											<span class="cam-switch__track" aria-hidden="true"><span class="cam-switch__thumb"></span></span>
											<span class="cam-switch__label" data-role="enabled-label"><?php esc_html_e( 'Enabled', 'plasaku-term-annotation-manager' ); ?></span>
										</label>
									</div>
									<div class="cam-field cam-term-form__toggle">
										<span class="cam-field__label"><?php esc_html_e( 'Include in the glossary', 'plasaku-term-annotation-manager' ); ?></span>
										<label class="cam-switch">
											<input type="checkbox" class="cam-switch__input" role="switch" data-field="in_glossary">
											<span class="cam-switch__track" aria-hidden="true"><span class="cam-switch__thumb"></span></span>
											<span class="cam-switch__label" data-role="in-glossary-label"><?php esc_html_e( 'Include', 'plasaku-term-annotation-manager' ); ?></span>
										</label>
									</div>
								</div>

								<?php
								$detect_switches = [
									'auto_detect'    => __( 'Include in term detection', 'plasaku-term-annotation-manager' ),
									'first_only'     => _x( 'First occurrence only', 'term detection toggle', 'plasaku-term-annotation-manager' ),
									'whole_only'     => __( 'Exact matches only', 'plasaku-term-annotation-manager' ),
									'boundary_jp'    => __( 'Exclude when surrounded by Japanese characters', 'plasaku-term-annotation-manager' ),
									'allow_particle' => __( 'Do not exclude when followed by a Japanese particle', 'plasaku-term-annotation-manager' ),
									'boundary_alnum' => __( 'Exclude when surrounded by alphanumeric characters', 'plasaku-term-annotation-manager' ),
									'case_sensitive' => __( 'Case sensitive (Latin letters)', 'plasaku-term-annotation-manager' ),
								];

								// 無料版は全記事スキャンを持たないので、batch のセクションは出さない.
								$detect_profile = Detect_Settings::PROFILE_ARTICLE;
								?>
								<details class="cam-detect" data-role="detect" data-profile="<?php echo esc_attr( $detect_profile ); ?>" open>
									<summary class="cam-detect__summary"><?php esc_html_e( 'Detection in individual posts', 'plasaku-term-annotation-manager' ); ?></summary>
									<div class="cam-detect__body">
										<p class="cam-help"><?php esc_html_e( 'Conditions for detecting this term in the candidate panel and when applying it in the post editor.', 'plasaku-term-annotation-manager' ); ?></p>
										<div class="cam-field cam-detect__mode">
											<span class="cam-field__label"><?php esc_html_e( 'Match mode', 'plasaku-term-annotation-manager' ); ?></span>
											<div class="cam-seg" role="tablist" data-detect-seg="match_mode">
												<?php foreach ( Detect_Settings::mode_labels() as $mode_val => $mode_label ) : ?>
													<button type="button" class="cam-seg__btn" role="tab" data-value="<?php echo esc_attr( $mode_val ); ?>"><?php echo esc_html( $mode_label ); ?></button>
												<?php endforeach; ?>
											</div>
											<p class="cam-help cam-detect__mode-help"><?php esc_html_e( 'Choosing a mode sets the boundary toggles below all at once. After that, each toggle value is used as is for detection.', 'plasaku-term-annotation-manager' ); ?></p>
											<p class="cam-help" data-role="detect-jp-note"><?php esc_html_e( 'By default, a term with Japanese characters directly before or after it, as in most Japanese sentences, is not found. For terms in Japanese text, choose “Loose” or turn off “Exclude when surrounded by Japanese characters”.', 'plasaku-term-annotation-manager' ); ?></p>
											<p class="cam-help" data-role="detect-short-note"><?php esc_html_e( 'The candidate panel does not find term names or aliases of two characters or fewer (such as “AI”).', 'plasaku-term-annotation-manager' ); ?></p>
										</div>
										<div class="cam-detect__switches">
											<?php foreach ( $detect_switches as $detect_key => $detect_label ) : ?>
												<label class="cam-switch cam-switch--sm">
													<input type="checkbox" class="cam-switch__input" role="switch" data-detect="<?php echo esc_attr( $detect_key ); ?>">
													<span class="cam-switch__track" aria-hidden="true"><span class="cam-switch__thumb"></span></span>
													<span class="cam-switch__label"><?php echo esc_html( $detect_label ); ?></span>
												</label>
											<?php endforeach; ?>
										</div>
										<p class="cam-help" data-role="first-only-note">
											<?php
											/* translators: %s: label of the "First occurrence only" toggle. */
											echo esc_html( sprintf( __( '“%s” is used only for terms applied by the Pro version’s site-wide batch. When you insert terms from the candidate panel, the insertion scope decides.', 'plasaku-term-annotation-manager' ), $detect_switches['first_only'] ) );
											?>
										</p>
										<div class="cam-detect__row">
											<div class="cam-field cam-detect__priority-field">
												<label class="cam-field__label" for="cam-f-priority-<?php echo esc_attr( $detect_profile ); ?>"><?php esc_html_e( 'Priority', 'plasaku-term-annotation-manager' ); ?></label>
												<input type="number" id="cam-f-priority-<?php echo esc_attr( $detect_profile ); ?>" class="cam-input" data-detect="priority" min="-100" max="100" step="1" value="0">
											</div>
										</div>
									</div>
								</details>

								<div class="cam-term-form__actions">
									<button type="button" class="cam-btn cam-btn--primary" data-action="save"><?php esc_html_e( 'Save', 'plasaku-term-annotation-manager' ); ?></button>
									<button type="button" class="cam-btn cam-btn--danger" data-action="delete" hidden><?php esc_html_e( 'Delete', 'plasaku-term-annotation-manager' ); ?></button>
								</div>
							</div>

							<div class="cam-term-admin__form cam-term-admin__empty" data-role="empty">
								<p><?php esc_html_e( 'Select a term from the list on the left, or add one with "+ New".', 'plasaku-term-annotation-manager' ); ?></p>
							</div>

						</div>
					</div>

					<!-- カテゴリータブ -->
					<div class="cam-tabs__panel" data-panel="cats" hidden>
						<div class="cam-cat-admin">
							<p class="cam-cat-admin__intro"><?php esc_html_e( 'Manage the categories you assign to terms. Use them to classify and filter terms, for example by industry.', 'plasaku-term-annotation-manager' ); ?></p>
							<ul class="cam-cat-list" data-role="cat-list"></ul>
							<div class="cam-cat-add">
								<input type="text" class="cam-input cam-cat-new" data-role="cat-new" placeholder="<?php esc_attr_e( 'New category name', 'plasaku-term-annotation-manager' ); ?>">
								<button type="button" class="cam-btn cam-btn--primary" data-action="cat-add"><?php esc_html_e( '+ Add', 'plasaku-term-annotation-manager' ); ?></button>
							</div>
						</div>
					</div>

				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Enqueue the screen assets (vanilla JS + own CSS, no wp.components).
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( ! $this->hook || $hook !== $this->hook ) {
			return;
		}

		$js = $this->dir_path . '/assets/js/cam-term-admin.js';
		if ( ! is_readable( $js ) ) {
			return;
		}

		$css = $this->dir_path . '/assets/css/cam-admin.css';
		if ( is_readable( $css ) ) {
			wp_enqueue_style(
				'plg_cam_admin',
				$this->dir_url . 'assets/css/cam-admin.css',
				[],
				Plugin::version()
			);
		}

		$handle = 'plg_cam_term-admin';
		wp_enqueue_script(
			$handle,
			$this->dir_url . 'assets/js/cam-term-admin.js',
			[ 'wp-i18n' ],
			Plugin::version(),
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			// 消さない。WP はこれを呼んだハンドルにだけ言語パックの JS の訳を読む.
			wp_set_script_translations( $handle, 'plasaku-term-annotation-manager' );
		}
		wp_localize_script(
			$handle,
			'plgCamTermAdmin',
			[
				'restTerms'   => esc_url_raw( rest_url( Term_Admin_Rest::NAMESPACE . Term_Admin_Rest::BASE ) ),
				'restCats'    => esc_url_raw( rest_url( Term_Admin_Rest::NAMESPACE . Term_Admin_Rest::CAT_BASE ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'formats'     => Term_Meta_Box::format_labels(),
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			]
		);
	}
}
