<?php
/**
 * Meta box for the plg_cam_term post type.
 *
 * 用語の属性（読み方 / 短い説明 / 別名・表記ゆれ / 詳細URL / デフォルト表示形式 /
 * 有効無効 / 用語集掲載 / AI 生成ステータス）を `_plg_cam_term_*` post meta に保存する。
 * 詳細説明は投稿本文（editor support）で扱うためここには含めない。
 * 「確認ステータス」(_plg_cam_term_status) は UI から撤去（bulk-and-status-retire ADR 2026-06-29）。
 * 定数・サニタイズは残し、送信時のみ保存する（既存データは温存）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and persists per-term metadata.
 */
class Term_Meta_Box {

	const NONCE_NAME   = '_plg_cam_term_nonce';
	const NONCE_ACTION = 'plg_cam_save_term';

	const META_READING        = '_plg_cam_term_reading';
	const META_SHORT_DESC     = '_plg_cam_term_short_desc';
	const META_DETAIL         = '_plg_cam_term_detail';
	const META_ALIASES        = '_plg_cam_term_aliases';
	const META_DETAIL_URL     = '_plg_cam_term_detail_url';
	const META_DEFAULT_FORMAT = '_plg_cam_term_default_format';
	const META_ENABLED        = '_plg_cam_term_enabled';
	const META_STATUS         = '_plg_cam_term_status';
	const META_AI_STATUS      = '_plg_cam_term_ai_status';
	const META_IN_GLOSSARY    = '_plg_cam_term_in_glossary';

	const FORMAT_TOOLTIP    = 'tooltip';
	const FORMAT_ANNOTATION = 'annotation';
	const FORMAT_FOOTNOTE   = 'footnote';

	const STATUS_UNCONFIRMED = 'unconfirmed';
	const STATUS_CONFIRMED   = 'confirmed';
	const STATUS_PUBLISHED   = 'published';

	const AI_STATUS_NONE      = 'none';
	const AI_STATUS_GENERATED = 'ai-generated';

	/**
	 * Allowed display formats.
	 *
	 * @return string[]
	 */
	public static function allowed_formats() {
		return [ self::FORMAT_TOOLTIP, self::FORMAT_ANNOTATION, self::FORMAT_FOOTNOTE ];
	}

	/**
	 * Human-readable format labels keyed by value.
	 *
	 * @return array<string,string>
	 */
	public static function format_labels() {
		return [
			self::FORMAT_TOOLTIP    => __( 'Tooltip', 'plasaku-term-annotation-manager' ),
			self::FORMAT_ANNOTATION => __( 'Annotation', 'plasaku-term-annotation-manager' ),
			self::FORMAT_FOOTNOTE   => __( 'Footnote', 'plasaku-term-annotation-manager' ),
		];
	}

	/**
	 * Allowed confirmation statuses.
	 *
	 * @return string[]
	 */
	public static function allowed_statuses() {
		return [ self::STATUS_UNCONFIRMED, self::STATUS_CONFIRMED, self::STATUS_PUBLISHED ];
	}

	/**
	 * Human-readable status labels keyed by value.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return [
			self::STATUS_UNCONFIRMED => __( 'Unconfirmed', 'plasaku-term-annotation-manager' ),
			self::STATUS_CONFIRMED   => __( 'Confirmed', 'plasaku-term-annotation-manager' ),
			self::STATUS_PUBLISHED   => __( 'Published', 'plasaku-term-annotation-manager' ),
		];
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'add_meta_boxes_' . Term_Post_Type::SLUG, [ $this, 'add_box' ] );
		add_action( 'save_post_' . Term_Post_Type::SLUG, [ $this, 'save' ], 10, 2 );
	}

	/**
	 * Register the meta box.
	 *
	 * @return void
	 */
	public function add_box() {
		add_meta_box(
			'plg_cam_term_details',
			__( 'Term settings', 'plasaku-term-annotation-manager' ),
			[ $this, 'render' ],
			Term_Post_Type::SLUG,
			'normal',
			'high'
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$reading     = (string) get_post_meta( $post->ID, self::META_READING, true );
		$short_desc  = (string) get_post_meta( $post->ID, self::META_SHORT_DESC, true );
		$detail      = (string) get_post_meta( $post->ID, self::META_DETAIL, true );
		$aliases     = (string) get_post_meta( $post->ID, self::META_ALIASES, true );
		$detail_url  = (string) get_post_meta( $post->ID, self::META_DETAIL_URL, true );
		$format      = (string) get_post_meta( $post->ID, self::META_DEFAULT_FORMAT, true );
		$ai_status   = (string) get_post_meta( $post->ID, self::META_AI_STATUS, true );
		$enabled_raw = get_post_meta( $post->ID, self::META_ENABLED, true );
		$gloss_raw   = get_post_meta( $post->ID, self::META_IN_GLOSSARY, true );

		// 新規作成時 (meta 未設定) は「有効」「用語集に掲載」を既定とする。
		$enabled     = ( '' === $enabled_raw ) ? true : (bool) $enabled_raw;
		$in_glossary = ( '' === $gloss_raw ) ? true : (bool) $gloss_raw;
		$format  = in_array( $format, self::allowed_formats(), true ) ? $format : self::FORMAT_TOOLTIP;
		?>
		<div class="cam-meta">
			<p class="cam-meta__intro">
				<?php esc_html_e( 'Enter the term name in the title field above. The descriptions, the display format and the other options are in this box.', 'plasaku-term-annotation-manager' ); ?>
			</p>

			<p>
				<label for="cam-term-reading"><strong><?php esc_html_e( 'Reading', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<input type="text" id="cam-term-reading" class="regular-text"
					name="<?php echo esc_attr( self::META_READING ); ?>"
					value="<?php echo esc_attr( $reading ); ?>" />
			</p>

			<p>
				<label for="cam-term-short-desc"><strong><?php esc_html_e( 'Short description (for tooltips, annotations and footnotes)', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<textarea id="cam-term-short-desc" class="large-text" rows="2"
					name="<?php echo esc_attr( self::META_SHORT_DESC ); ?>"><?php echo esc_textarea( $short_desc ); ?></textarea>
			</p>
			<input type="hidden" id="cam-term-ai-status"
				name="<?php echo esc_attr( self::META_AI_STATUS ); ?>"
				value="<?php echo esc_attr( '' !== $ai_status ? $ai_status : self::AI_STATUS_NONE ); ?>" />

			<p>
				<label for="cam-term-detail"><strong><?php esc_html_e( 'Full description (for the glossary and structured data)', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<textarea id="cam-term-detail" class="large-text" rows="5"
					name="<?php echo esc_attr( self::META_DETAIL ); ?>"><?php echo esc_textarea( $detail ); ?></textarea>
			</p>

			<p>
				<label for="cam-term-aliases"><strong><?php esc_html_e( 'Aliases (one per line)', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<textarea id="cam-term-aliases" class="large-text" rows="3"
					name="<?php echo esc_attr( self::META_ALIASES ); ?>"><?php echo esc_textarea( $aliases ); ?></textarea>
			</p>

			<p>
				<label for="cam-term-detail-url"><strong><?php esc_html_e( 'Reference URL', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<input type="url" id="cam-term-detail-url" class="regular-text" placeholder="https://"
					name="<?php echo esc_attr( self::META_DETAIL_URL ); ?>"
					value="<?php echo esc_attr( $detail_url ); ?>" />
			</p>

			<p>
				<label for="cam-term-format"><strong><?php esc_html_e( 'Default display format', 'plasaku-term-annotation-manager' ); ?></strong></label><br />
				<select id="cam-term-format" name="<?php echo esc_attr( self::META_DEFAULT_FORMAT ); ?>">
					<?php foreach ( self::format_labels() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $format, $value ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</p>

			<p>
				<label>
					<input type="checkbox" value="1"
						name="<?php echo esc_attr( self::META_ENABLED ); ?>"
						<?php checked( $enabled, true ); ?> />
					<?php esc_html_e( 'Enable this term (disabled terms are not used for annotations)', 'plasaku-term-annotation-manager' ); ?>
				</label>
			</p>

			<p>
				<label>
					<input type="checkbox" value="1"
						name="<?php echo esc_attr( self::META_IN_GLOSSARY ); ?>"
						<?php checked( $in_glossary, true ); ?> />
					<?php esc_html_e( 'Include in the glossary (when unchecked, the term does not appear in the glossary list)', 'plasaku-term-annotation-manager' ); ?>
				</label>
			</p>

		</div>
		<?php
	}

	/**
	 * Persist meta box values.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function save( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// 読み方 / 詳細 URL。
		$reading = isset( $_POST[ self::META_READING ] )
			? sanitize_text_field( wp_unslash( $_POST[ self::META_READING ] ) )
			: '';
		update_post_meta( $post_id, self::META_READING, wp_slash( $reading ) );

		$detail_url = isset( $_POST[ self::META_DETAIL_URL ] )
			? esc_url_raw( wp_unslash( $_POST[ self::META_DETAIL_URL ] ) )
			: '';
		update_post_meta( $post_id, self::META_DETAIL_URL, wp_slash( $detail_url ) );

		// 短い説明 / 別名（複数行テキスト）。
		$short_desc = isset( $_POST[ self::META_SHORT_DESC ] )
			? sanitize_textarea_field( wp_unslash( $_POST[ self::META_SHORT_DESC ] ) )
			: '';
		update_post_meta( $post_id, self::META_SHORT_DESC, wp_slash( $short_desc ) );

		// 詳細説明（リッチ HTML を限定許可）。
		$detail = isset( $_POST[ self::META_DETAIL ] )
			? wp_kses_post( wp_unslash( $_POST[ self::META_DETAIL ] ) )
			: '';
		update_post_meta( $post_id, self::META_DETAIL, wp_slash( $detail ) );

		$aliases = '';
		if ( isset( $_POST[ self::META_ALIASES ] ) ) {
			// sanitize_aliases() は改行で分割して 1 行ずつ sanitize_text_field() を
			// かける (Io\Term_Serializer::sanitize_aliases)。PHPCS はこの間接呼び出しを
			// 追えないので理由付きで抑止する。
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_aliases() が行単位で sanitize_text_field() する。
			$aliases = $this->sanitize_aliases( wp_unslash( $_POST[ self::META_ALIASES ] ) );
		}
		update_post_meta( $post_id, self::META_ALIASES, wp_slash( $aliases ) );

		// デフォルト表示形式（許可リスト照合）。
		$format = isset( $_POST[ self::META_DEFAULT_FORMAT ] )
			? sanitize_key( wp_unslash( $_POST[ self::META_DEFAULT_FORMAT ] ) )
			: self::FORMAT_TOOLTIP;
		if ( ! in_array( $format, self::allowed_formats(), true ) ) {
			$format = self::FORMAT_TOOLTIP;
		}
		update_post_meta( $post_id, self::META_DEFAULT_FORMAT, $format );

		// 確認ステータスは UI から撤去（bulk-and-status-retire ADR 2026-06-29）。
		// フィールドが送られてきたときだけ更新し、未送信なら既存値を温存する（データ維持）。
		if ( isset( $_POST[ self::META_STATUS ] ) ) {
			$status = sanitize_key( wp_unslash( $_POST[ self::META_STATUS ] ) );
			if ( ! in_array( $status, self::allowed_statuses(), true ) ) {
				$status = self::STATUS_UNCONFIRMED;
			}
			update_post_meta( $post_id, self::META_STATUS, $status );
		}

		// 有効 / 無効。
		$enabled = ! empty( $_POST[ self::META_ENABLED ] ) ? 1 : 0;
		update_post_meta( $post_id, self::META_ENABLED, $enabled );

		// 用語集に掲載するか（チェックボックス未送信＝オフ）。
		$in_glossary = ! empty( $_POST[ self::META_IN_GLOSSARY ] ) ? 1 : 0;
		update_post_meta( $post_id, self::META_IN_GLOSSARY, $in_glossary );

		// AI 生成ステータス（none | ai-generated のみ許可）。
		$ai_status = isset( $_POST[ self::META_AI_STATUS ] )
			? sanitize_key( wp_unslash( $_POST[ self::META_AI_STATUS ] ) )
			: self::AI_STATUS_NONE;
		if ( ! in_array( $ai_status, [ self::AI_STATUS_NONE, self::AI_STATUS_GENERATED ], true ) ) {
			$ai_status = self::AI_STATUS_NONE;
		}
		update_post_meta( $post_id, self::META_AI_STATUS, $ai_status );
	}

	/**
	 * Sanitize the newline-separated aliases textarea（共有ヘルパへ委譲）。
	 *
	 * @param string $raw Raw textarea value (already unslashed).
	 * @return string
	 */
	private function sanitize_aliases( $raw ) {
		return \ContentAnnotationManager\Io\Term_Serializer::sanitize_aliases( $raw );
	}
}
