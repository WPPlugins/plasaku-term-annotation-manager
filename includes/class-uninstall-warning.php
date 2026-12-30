<?php
/**
 * Plugins screen warning while "delete all data on uninstall" is on.
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// サイト全体の admin_notice にしない（WordPress.org ガイドライン 10）.
class Uninstall_Warning {

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'after_plugin_row_' . plugin_basename( PLUGIN_FILE ), [ $this, 'render_row' ], 10, 1 );
	}

	/**
	 * Whether the warning row should be shown to the current user.
	 *
	 * @return bool
	 */
	public static function should_show() {
		if ( ! get_option( Settings_Page::OPTION_UNINSTALL_REMOVE_ALL_DATA ) ) {
			return false;
		}
		// データが消えるのは「削除」したとき。削除できる人にだけ出す.
		return current_user_can( 'delete_plugins' );
	}

	/**
	 * Print the warning row right after this plugin's row on the Plugins screen.
	 *
	 * @param string $plugin_file Plugin basename (relative to the plugins directory).
	 * @return void
	 */
	public function render_row( $plugin_file ) {
		if ( ! self::should_show() ) {
			return;
		}

		$row_class = ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ) ? 'active' : 'inactive';

		global $wp_list_table;
		$colspan = ( isset( $wp_list_table ) && $wp_list_table instanceof \WP_List_Table )
			? (int) $wp_list_table->get_column_count()
			: 4;

		$setting_label = __( 'Delete all data of this plugin on uninstall', 'plasaku-term-annotation-manager' );
		// data-plugin を付けない。付けると本体の updates.js が更新・削除のときにこの行も操作する.
		?>
		<tr class="plugin-update-tr <?php echo esc_attr( $row_class ); ?> cam-uninstall-warning">
			<td colspan="<?php echo esc_attr( (string) max( 1, $colspan ) ); ?>" class="plugin-update colspanchange">
				<div class="notice inline notice-warning notice-alt">
					<p>
						<strong><?php esc_html_e( 'Deleting this plugin will erase its terms and settings.', 'plasaku-term-annotation-manager' ); ?></strong>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: label of the "delete all data on uninstall" setting. */
								__( '“%s” is turned on. If you are switching between the free and Pro versions, install and activate the other version before you delete this one, or turn this setting off first.', 'plasaku-term-annotation-manager' ),
								$setting_label
							)
						);
						?>
						<?php if ( current_user_can( Settings_Page::CAPABILITY ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Settings_Page::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Open settings', 'plasaku-term-annotation-manager' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			</td>
		</tr>
		<?php
	}
}
