<?php
/**
 * Settings Page
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin settings admin page (top-level menu).
 *
 * 現状はアンインストール時のデータ完全削除オプションのみ。設定項目が増えたら
 * セクションを追加していく。
 */
class Settings_Page {

	/**
	 * 最上位メニューのスラッグ。最上位メニュー自体は Term_Admin_Page が作成する。
	 * ライセンス/バグ報告サブメニューの親にもなるため共有定数として保持する。
	 */
	const MENU_SLUG    = 'plg_cam_terms';

	/** 設定サブメニューのスラッグ。 */
	const PAGE_SLUG    = 'plg_cam_settings';
	const OPTION_GROUP = 'plg_cam_settings_group';
	const CAPABILITY   = 'manage_options';

	/**
	 * アンインストール時にデータを完全削除するかどうかのオプションキー。
	 * uninstall.php がこの値を直接参照するため、変更時はそちらも更新すること。
	 */
	const OPTION_UNINSTALL_REMOVE_ALL_DATA = 'plg_cam_uninstall_remove_all_data';

	/**
	 * schema.org JSON-LD（構造化データ）の出力 ON/OFF（既定 ON）。
	 * `StructuredData\Json_Ld_Emitter` が参照する。
	 */
	const OPTION_STRUCTURED_DATA = 'plg_cam_structured_data';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		// 最上位メニューは Term_Admin_Page が priority 9 で作成する。設定はその後
		// (priority 11) にサブメニューとして追加する。
		add_action( 'admin_menu', [ $this, 'register_menu' ], 11 );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
	}

	/**
	 * Register the settings submenu under the plugin's top-level menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'plasaku-term-annotation-manager' ),
			__( 'Settings', 'plasaku-term-annotation-manager' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Register settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_UNINSTALL_REMOVE_ALL_DATA,
			[
				'type'              => 'boolean',
				'sanitize_callback' => [ $this, 'sanitize_bool' ],
				'default'           => 0,
			]
		);
		register_setting(
			self::OPTION_GROUP,
			Template_Settings::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ Template_Settings::class, 'sanitize' ],
				'default'           => Template_Settings::defaults(),
			]
		);
		register_setting(
			self::OPTION_GROUP,
			Exclude_Settings::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ Exclude_Settings::class, 'sanitize' ],
				'default'           => Exclude_Settings::defaults(),
			]
		);
		register_setting(
			self::OPTION_GROUP,
			Exclude_Settings::OPTION_SELECTORS,
			[
				'type'              => 'string',
				'sanitize_callback' => [ Exclude_Settings::class, 'sanitize_selectors' ],
				'default'           => '',
			]
		);
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_STRUCTURED_DATA,
			[
				'type'              => 'boolean',
				'sanitize_callback' => [ $this, 'sanitize_bool' ],
				'default'           => 1,
			]
		);
		register_setting(
			self::OPTION_GROUP,
			StructuredData\Json_Ld_Emitter::OPTION_GLOSSARY_PAGE,
			[
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
				'default'           => 0,
			]
		);
	}

	/**
	 * Sanitize boolean checkbox values.
	 *
	 * @param mixed $value Raw input.
	 * @return int 1 or 0.
	 */
	public function sanitize_bool( $value ) {
		return ! empty( $value ) ? 1 : 0;
	}

	/**
	 * Render a labeled color input for an array-option field.
	 *
	 * @param string $option Option name.
	 * @param string $key    Array key inside the option.
	 * @param string $label  Field label.
	 * @param string $value  Current value.
	 * @return void
	 */
	private function color_field( $option, $key, $label, $value ) {
		// jcm 方式: 値を保持するのは hex テキスト入力（name 付き）。スウォッチ
		// （type=color）は name を持たず、JS でテキストと双方向同期する見た目用。
		// 不正な hex は Template_Settings::sanitize() が既定値へ丸める。
		$id = 'cam-color-' . sanitize_html_class( $key );
		?>
		<div class="cam-field cam-color-field">
			<label class="cam-field__label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<span class="cam-color">
				<input type="color" class="cam-color__swatch" value="<?php echo esc_attr( $value ); ?>" />
				<input type="text" id="<?php echo esc_attr( $id ); ?>" class="is-mono cam-color__hex"
					name="<?php echo esc_attr( $option . '[' . $key . ']' ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					maxlength="7" placeholder="#rrggbb"
					autocomplete="off" spellcheck="false" />
			</span>
		</div>
		<?php
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$remove_all = (bool) get_option( self::OPTION_UNINSTALL_REMOVE_ALL_DATA, false );
		$template   = Template_Settings::get();
		$exclude    = Exclude_Settings::get();
		$structured     = (bool) get_option( self::OPTION_STRUCTURED_DATA, 1 );
		$glossary_page  = (int) get_option( StructuredData\Json_Ld_Emitter::OPTION_GLOSSARY_PAGE, 0 );
		?>
		<div class="wrap cam-settings-page">
			<h1><?php esc_html_e( 'Settings', 'plasaku-term-annotation-manager' ); ?></h1>

			<form method="post" action="options.php" class="cam-meta">
				<?php settings_fields( self::OPTION_GROUP ); ?>

				<section class="cam-section">
					<h3 class="cam-section__title"><?php esc_html_e( 'Display template', 'plasaku-term-annotation-manager' ); ?></h3>
					<div class="cam-section__body">
						<p class="cam-meta__intro">
							<?php esc_html_e( 'Set the appearance of tooltips, annotation boxes and footnotes for the whole site. The annotation box border color and the accent color are also used in the glossary.', 'plasaku-term-annotation-manager' ); ?>
						</p>
						<div class="cam-color-grid">
							<?php
							$this->color_field( Template_Settings::OPTION, 'tip_bg', __( 'Tooltip background color', 'plasaku-term-annotation-manager' ), $template['tip_bg'] );
							$this->color_field( Template_Settings::OPTION, 'tip_fg', __( 'Tooltip text color', 'plasaku-term-annotation-manager' ), $template['tip_fg'] );
							$this->color_field( Template_Settings::OPTION, 'box_bg', __( 'Annotation box background color', 'plasaku-term-annotation-manager' ), $template['box_bg'] );
							$this->color_field( Template_Settings::OPTION, 'box_border', __( 'Annotation box border color', 'plasaku-term-annotation-manager' ), $template['box_border'] );
							$this->color_field( Template_Settings::OPTION, 'accent', __( 'Link and footnote accent color', 'plasaku-term-annotation-manager' ), $template['accent'] );
							?>
						</div>
						<p>
							<label><strong><?php esc_html_e( 'Font size', 'plasaku-term-annotation-manager' ); ?></strong><br />
								<input type="text" class="regular-text"
									name="<?php echo esc_attr( Template_Settings::OPTION . '[font_size]' ); ?>"
									value="<?php echo esc_attr( $template['font_size'] ); ?>"
									placeholder="0.85em" />
							</label>
							<span class="description"><?php esc_html_e( 'Example: 0.85em / 14px / 90%', 'plasaku-term-annotation-manager' ); ?></span>
						</p>
						<p>
							<label><strong><?php esc_html_e( 'Footnote heading', 'plasaku-term-annotation-manager' ); ?></strong><br />
								<input type="text" class="regular-text"
									name="<?php echo esc_attr( Template_Settings::OPTION . '[footnote_title]' ); ?>"
									value="<?php echo esc_attr( $template['footnote_title'] ); ?>" />
							</label>
						</p>
						<p>
							<label>
								<input type="checkbox" value="1"
									name="<?php echo esc_attr( Template_Settings::OPTION . '[animate]' ); ?>"
									<?php checked( (int) $template['animate'], 1 ); ?> />
								<?php esc_html_e( 'Use animation when displaying', 'plasaku-term-annotation-manager' ); ?>
							</label>
						</p>
					</div>
				</section>

				<section class="cam-section">
					<h3 class="cam-section__title"><?php esc_html_e( 'Exclusion rules', 'plasaku-term-annotation-manager' ); ?></h3>
					<div class="cam-section__body">
						<p class="cam-meta__intro">
							<?php esc_html_e( 'Annotations are never shown inside links, buttons and code (preformatted text included), so that your content is not broken. This cannot be turned off.', 'plasaku-term-annotation-manager' ); ?>
						</p>
						<p>
							<label>
								<input type="checkbox" value="1"
									name="<?php echo esc_attr( Exclude_Settings::OPTION . '[heading]' ); ?>"
									<?php checked( ! empty( $exclude['heading'] ), true ); ?> />
								<?php esc_html_e( 'Do not show annotations added by hand inside headings', 'plasaku-term-annotation-manager' ); ?>
							</label>
							<br />
							<span class="description"><?php esc_html_e( 'Term detection always skips headings, whether this is on or off.', 'plasaku-term-annotation-manager' ); ?></span>
						</p>

						<p style="margin-top:12px;">
							<label for="cam-exclude-selectors"><strong><?php esc_html_e( 'Excluded CSS selectors (term detection)', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
							<textarea id="cam-exclude-selectors" class="large-text" rows="3"
								name="<?php echo esc_attr( Exclude_Settings::OPTION_SELECTORS ); ?>"
								placeholder=".cta&#10;.no-tooltip&#10;#sidebar"><?php echo esc_textarea( (string) get_option( Exclude_Settings::OPTION_SELECTORS, '' ) ); ?></textarea>
							<span class="description">
								<?php esc_html_e( 'One per line. Simple selectors only: .class / #id / tag name. Term detection does not decorate anything inside them. Major blocks such as buttons and embeds are excluded by default.', 'plasaku-term-annotation-manager' ); ?>
							</span>
						</p>
					</div>
				</section>

				<section class="cam-section">
					<h3 class="cam-section__title"><?php esc_html_e( 'Structured data', 'plasaku-term-annotation-manager' ); ?></h3>
						<div class="cam-section__body">
							<p class="cam-meta__intro">
								<?php esc_html_e( 'Output the terms annotated in a post as schema.org structured data (JSON-LD). It is output only on pages that contain annotated terms, and nothing is output on pages without them.', 'plasaku-term-annotation-manager' ); ?>
							</p>
							<label>
								<input type="checkbox"
									name="<?php echo esc_attr( self::OPTION_STRUCTURED_DATA ); ?>"
									value="1"
									<?php checked( $structured, true ); ?> />
								<?php esc_html_e( 'Output structured data (JSON-LD)', 'plasaku-term-annotation-manager' ); ?>
							</label>
							<p class="description" style="margin-top:8px;">
								<?php esc_html_e( 'Note: DefinedTerm is not eligible for rich results in search. It only helps search engines and other services understand the meaning of your terms.', 'plasaku-term-annotation-manager' ); ?>
							</p>
						</div>
					</section>

					<section class="cam-section">
						<h3 class="cam-section__title"><?php esc_html_e( 'Glossary', 'plasaku-term-annotation-manager' ); ?></h3>
						<div class="cam-section__body">
							<p class="cam-meta__intro">
								<?php esc_html_e( 'Insert the [plg_cam_glossary] shortcode or the "Glossary" block into any post or page to display a list of the registered terms.', 'plasaku-term-annotation-manager' ); ?>
							</p>
							<p>
								<label for="cam-glossary-page"><strong><?php esc_html_e( 'Glossary page', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
								<?php
								/*
								 * `selected` は上で (int) 済み、`show_option_none` は
								 * wp_dropdown_pages() が内部で esc_html() する
								 * (wp-includes/post-template.php)。PHPCS はここまで
								 * 追えないので理由付きで抑止する。
								 */
								wp_dropdown_pages(
									[
										'id'                => 'cam-glossary-page',
										'name'              => esc_attr( StructuredData\Json_Ld_Emitter::OPTION_GLOSSARY_PAGE ),
										// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- int にキャスト済み。
										'selected'          => $glossary_page,
										// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_pages() が esc_html() する。
										'show_option_none'  => __( '(Not selected)', 'plasaku-term-annotation-manager' ),
										'option_none_value' => 0,
									]
								);
								?>
								<br />
								<span class="description">
									<?php esc_html_e( 'When you select the page that shows your glossary and structured data is enabled, the glossary structured data (DefinedTermSet) is output in the <head> of that page. The glossary itself is rendered by the shortcode or the block.', 'plasaku-term-annotation-manager' ); ?>
								</span>
							</p>
						</div>
					</section>

					<section class="cam-section">
						<h3 class="cam-section__title"><?php esc_html_e( 'Uninstall', 'plasaku-term-annotation-manager' ); ?></h3>
					<div class="cam-section__body">
						<p class="cam-meta__intro">
							<?php esc_html_e( 'Control what happens when this plugin is deleted (uninstalled) from the WordPress admin.', 'plasaku-term-annotation-manager' ); ?>
						</p>
						<label>
							<input type="checkbox"
								name="<?php echo esc_attr( self::OPTION_UNINSTALL_REMOVE_ALL_DATA ); ?>"
								value="1"
								<?php checked( $remove_all, true ); ?> />
							<?php esc_html_e( 'Delete all data of this plugin on uninstall', 'plasaku-term-annotation-manager' ); ?>
						</label>
						<div class="cam-settings-danger-callout">
							<p class="cam-settings-danger-title">
								<strong><?php esc_html_e( 'Warning: this action cannot be undone.', 'plasaku-term-annotation-manager' ); ?></strong>
							</p>
							<?php // 削除対象の説明は uninstall.php の実装と一致させる（「すべてのデータ」とは書かない。用語カテゴリーは残る）. ?>
							<p><?php esc_html_e( 'If you delete the plugin while this option is on, the following data is permanently removed: every registered term, all settings of this plugin, and the lists of applied and ignored terms it keeps for each post. Data that only the Pro version uses, such as its license and scan results, is kept while the Pro version is installed, even if it is not active; otherwise it is removed too. Term categories and the annotation marks already saved in your posts are kept.', 'plasaku-term-annotation-manager' ); ?></p>
							<p class="cam-settings-danger-switch"><strong><?php esc_html_e( 'Keep this off when switching between the free and Pro versions.', 'plasaku-term-annotation-manager' ); ?></strong> <?php esc_html_e( 'To switch, install and activate the other version first. Then deactivate and delete the one you use now. If this option is on and you delete the version you use now before the other version is active, every term is erased.', 'plasaku-term-annotation-manager' ); ?></p>
							<p><?php esc_html_e( 'Normally leave this off, and turn it on before deleting only when you really want to erase all plugin data. Simply deactivating the plugin does not trigger this behavior.', 'plasaku-term-annotation-manager' ); ?></p>
						</div>
					</div>
				</section>

				<?php submit_button( __( 'Save Changes', 'plasaku-term-annotation-manager' ) ); ?>
			</form>
		</div>
		<?php
	}
}
