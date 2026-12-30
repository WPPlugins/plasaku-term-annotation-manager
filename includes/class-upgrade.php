<?php
/**
 * Upgrade page (free edition only).
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the "Upgrade to Pro" submenu and renders the upgrade page.
 *
 * 無料版の Pro 導線は **この 1 箇所だけ**。管理画面に常設の通知やバナーを
 * 出さない (WordPress.org ガイドライン 10「管理画面を占有しない」)。
 *
 * ここで紹介する機能は、いずれも無料版にコードが物理的に存在しない
 * (`includes/batch/` `includes/io/` の import/export `includes/ai/`)。
 * 「同梱済みの機能を自前コードで塞ぐ」形にしないことがガイドライン 5
 * (トライアルウェアの禁止) を満たす条件
 * (docs/decisions/2026-07-31-wporg-release.md の 5)。
 */
class Upgrade {

	/** サブメニューのスラッグ。 */
	const PAGE_SLUG = 'plg_cam_upgrade';

	/** 販売ページ。 */
	const UPGRADE_URL = 'https://plugear.net/plugins/content-annotation-manager/';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		// 最上位メニューは Term_Admin_Page が priority 9 で作成する。設定
		// (priority 11) より後ろに並べたいので 12 で登録する。
		add_action( 'admin_menu', [ $this, 'register_menu' ], 12 );
	}

	/**
	 * Register the upgrade submenu under the plugin's top-level menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			Settings_Page::MENU_SLUG,
			__( 'Upgrade to Pro', 'plasaku-term-annotation-manager' ),
			__( 'Upgrade to Pro', 'plasaku-term-annotation-manager' ),
			Settings_Page::CAPABILITY,
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Feature rows shown on the page.
	 *
	 * @return array<int, array{title:string, body:string}>
	 */
	private function features() {
		return [
			[
				'title' => __( 'Site-wide scanning and bulk apply', 'plasaku-term-annotation-manager' ),
				'body'  => __( 'Scan your posts in the background, review the detected terms in one report, approve the ones you want in bulk and apply them site-wide without editing the posts. The most recent approval can be undone with one click.', 'plasaku-term-annotation-manager' ),
			],
			[
				'title' => __( 'Dictionary import and export', 'plasaku-term-annotation-manager' ),
				'body'  => __( 'Move your term dictionary between sites as JSON, keep it under version control, or prepare it outside WordPress and import it in one go.', 'plasaku-term-annotation-manager' ),
			],
			[
				'title' => __( 'AI-assisted drafting', 'plasaku-term-annotation-manager' ),
				'body'  => __( 'Generate a first draft of the short and full descriptions for a term, then edit it yourself before publishing. Requires an AI service connected to your site.', 'plasaku-term-annotation-manager' ),
			],
			[
				'title' => __( 'Automatic updates and support', 'plasaku-term-annotation-manager' ),
				'body'  => __( 'License-based automatic updates from within WordPress, plus direct support from the developer.', 'plasaku-term-annotation-manager' ),
			],
		];
	}

	/**
	 * Render the upgrade page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			return;
		}
		$remove_all    = (bool) get_option( Settings_Page::OPTION_UNINSTALL_REMOVE_ALL_DATA, false );
		$setting_label = __( 'Delete all data of this plugin on uninstall', 'plasaku-term-annotation-manager' );
		$settings_url  = admin_url( 'admin.php?page=' . Settings_Page::PAGE_SLUG );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Upgrade to Pro', 'plasaku-term-annotation-manager' ); ?></h1>

			<p>
				<?php
				esc_html_e(
					'You are running the free version. Everything it does — the term dictionary, tooltips, annotation boxes, footnotes, the glossary and structured data — stays exactly as it is, with no limit on how many terms you can register. The Pro version adds the following on top.',
					'plasaku-term-annotation-manager'
				);
				?>
			</p>

			<?php foreach ( $this->features() as $feature ) : ?>
				<div class="card" style="max-width:40em;">
					<h2 class="title"><?php echo esc_html( $feature['title'] ); ?></h2>
					<p><?php echo esc_html( $feature['body'] ); ?></p>
				</div>
			<?php endforeach; ?>

			<p style="margin-top:1.5em;">
				<a class="button button-primary button-hero"
					href="<?php echo esc_url( self::UPGRADE_URL ); ?>"
					target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'See the Pro version', 'plasaku-term-annotation-manager' ); ?>
				</a>
			</p>
			<p class="description"><?php esc_html_e( 'The Pro version is currently available in Japanese only.', 'plasaku-term-annotation-manager' ); ?></p>

			<h2><?php esc_html_e( 'Switching to the Pro version', 'plasaku-term-annotation-manager' ); ?></h2>

			<p class="description">
				<?php
				esc_html_e(
					'Your terms carry over, because the Pro version stores them in the same place. Only one version runs at a time. Once the Pro version is active, this free version stops and you can delete it.',
					'plasaku-term-annotation-manager'
				);
				?>
			</p>

			<?php if ( $remove_all ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<strong>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: label of the "delete all data on uninstall" setting. */
									__( '“%s” is currently on. Turn it off before you delete the free version.', 'plasaku-term-annotation-manager' ),
									$setting_label
								)
							);
							?>
						</strong>
					</p>
				</div>
			<?php endif; ?>

			<ol class="cam-upgrade-steps">
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: label of the "delete all data on uninstall" setting. */
							__( 'On the Settings screen, make sure “%s” is turned off.', 'plasaku-term-annotation-manager' ),
							$setting_label
						)
					);
					?>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open settings', 'plasaku-term-annotation-manager' ); ?></a>
				</li>
				<li><?php esc_html_e( 'Upload the Pro version zip on the Plugins screen and activate it.', 'plasaku-term-annotation-manager' ); ?></li>
				<li><?php esc_html_e( 'On the Plugins screen, deactivate and then delete this free version.', 'plasaku-term-annotation-manager' ); ?></li>
			</ol>

			<p class="description">
				<?php
				esc_html_e(
					'If that setting is on and you delete the free version before the Pro version is active, every term is erased.',
					'plasaku-term-annotation-manager'
				);
				?>
			</p>
		</div>
		<?php
	}
}
