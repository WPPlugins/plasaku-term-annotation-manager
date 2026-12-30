<?php
/**
 * Display template settings.
 *
 * サイト全体の表示テンプレート（色 / 文字サイズ / アニメーション / 脚注見出し）を
 * 1 つの option (`plg_cam_template_settings`) にまとめて保持し、フロントへ CSS 変数として
 * 反映する（表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accessor + sanitizer for the site-wide display template settings.
 */
class Template_Settings {

	const OPTION = 'plg_cam_template_settings';

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return [
			'tip_bg'         => '#1f2933',
			'tip_fg'         => '#ffffff',
			'box_bg'         => '#f6f7f7',
			'box_border'     => '#c3c4c7',
			'accent'         => '#2271b1',
			'font_size'      => '0.85em',
			'animate'        => 1,
			'footnote_title' => __( 'Footnotes', 'plasaku-term-annotation-manager' ),
		];
	}

	/**
	 * Get merged settings (stored over defaults).
	 *
	 * @return array<string,mixed>
	 */
	public static function get() {
		$stored = get_option( self::OPTION, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Sanitize the settings array on save.
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$input    = is_array( $input ) ? $input : [];
		$out      = [];

		foreach ( [ 'tip_bg', 'tip_fg', 'box_bg', 'box_border', 'accent' ] as $color_key ) {
			$value             = isset( $input[ $color_key ] ) ? sanitize_hex_color( $input[ $color_key ] ) : '';
			$out[ $color_key ] = $value ? $value : $defaults[ $color_key ];
		}

		// font_size: 数値 + 単位 (em/rem/px/%) のみ許可。
		$font_size = isset( $input['font_size'] ) ? sanitize_text_field( $input['font_size'] ) : '';
		$out['font_size'] = preg_match( '/^\d+(\.\d+)?(em|rem|px|%)$/', $font_size ) ? $font_size : $defaults['font_size'];

		$out['animate']        = empty( $input['animate'] ) ? 0 : 1;
		$out['footnote_title'] = isset( $input['footnote_title'] )
			? sanitize_text_field( $input['footnote_title'] )
			: $defaults['footnote_title'];

		return $out;
	}

	/**
	 * Build the CSS custom-property block for the front-end.
	 *
	 * @return string CSS text (`.cam-anno, .cam-box, .cam-footnotes { --cam-...: ...; }` and the glossary's accent/border rule).
	 */
	public static function css_vars() {
		$s = self::get();

		$vars = [
			'--cam-tip-bg'    => $s['tip_bg'],
			'--cam-tip-fg'    => $s['tip_fg'],
			'--cam-box-bg'    => $s['box_bg'],
			'--cam-box-bd'    => $s['box_border'],
			'--cam-accent'    => $s['accent'],
			'--cam-font-size' => $s['font_size'],
			'--cam-anim'      => ( 1 === (int) $s['animate'] ) ? '120ms' : '0ms',
		];

		$decls = '';
		foreach ( $vars as $name => $value ) {
			$decls .= $name . ':' . $value . ';';
		}

		// 用語集に --cam-box-bg・--cam-font-size を渡すと、既定のままのサイトでも見た目が変わる。
		return '.cam-anno,.cam-box,.cam-footnotes{' . $decls . '}'
			. '.cam-glossary{--cam-box-bd:' . $s['box_border'] . ';--cam-accent:' . $s['accent'] . ';}';
	}
}
