<?php
/**
 * Exclusion settings.
 *
 * 本文を壊さないために、注釈装飾を適用しないコンテキストを option
 * (`plg_cam_exclude_settings`) で制御する。Content_Filter が mark の祖先要素を見て
 * 該当タグ配下の mark を装飾対象から外す（表示方式 ADR 2026-06-19）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accessor + sanitizer for the annotation exclusion rules.
 */
class Exclude_Settings {

	const OPTION           = 'plg_cam_exclude_settings';
	const OPTION_SELECTORS = 'plg_cam_exclude_selectors';

	/**
	 * Tags whose content must never be annotated (本文非破壊の必須除外)。
	 *
	 * ユーザー設定に関係なく常に除外する。
	 *
	 * @return string[] Lowercase tag names.
	 */
	public static function mandatory_tags() {
		return [ 'a', 'button', 'code', 'pre', 'script', 'style', 'textarea', 'input', 'select', 'option' ];
	}

	/**
	 * Default CSS selector exclusions (ブロック種別をクラスで近似)。
	 *
	 * `.class` / `#id` / `tag` の単純セレクタのみ対応。core/button → .wp-block-button 等。
	 *
	 * @return string[]
	 */
	public static function default_selectors() {
		return [
			'.wp-block-button',
			'.wp-block-buttons',
			'.wp-block-embed',
			'.wp-block-navigation',
			'.no-tooltip',
			'.no-annotation',
			// 用語集（Render\Glossary）の自己注釈を防ぐ。Extractor が subtree をスキップする。
			'.cam-glossary',
		];
	}

	/**
	 * Exclusion keys mapped to the HTML tags they cover.
	 *
	 * @return array<string,string[]>
	 */
	public static function tag_map() {
		return [
			'link'    => [ 'a' ],
			'heading' => [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ],
			'button'  => [ 'button' ],
			'code'    => [ 'code', 'pre' ],
		];
	}

	/**
	 * Default settings (本文破壊リスクの高い箇所は既定で除外)。
	 *
	 * @return array<string,int>
	 */
	public static function defaults() {
		return [
			'link'    => 1,
			'heading' => 1,
			'button'  => 1,
			'code'    => 1,
		];
	}

	/**
	 * Get merged settings.
	 *
	 * @return array<string,int>
	 */
	public static function get() {
		$stored = get_option( self::OPTION, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Sanitize on save.
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,int>
	 */
	public static function sanitize( $input ) {
		$input  = is_array( $input ) ? $input : [];
		$stored = self::get();
		$out    = [];
		foreach ( array_keys( self::tag_map() ) as $key ) {
			// 見出しのほかは画面に無く、送られてこない。0 にすると、有料版と共有している保存済みの値が消える.
			$unsent      = 'heading' === $key ? 0 : $stored[ $key ];
			$out[ $key ] = empty( $input[ $key ] ?? $unsent ) ? 0 : 1;
		}
		return $out;
	}

	/**
	 * Resolve the set of ancestor tag names to exclude, given current settings.
	 *
	 * 必須除外タグ（mandatory_tags）は設定に関係なく常に含める。
	 *
	 * @return string[] Lowercase tag names.
	 */
	public static function excluded_tags() {
		$settings = self::get();
		$tags     = self::mandatory_tags();
		foreach ( self::tag_map() as $key => $tag_list ) {
			if ( ! empty( $settings[ $key ] ) ) {
				$tags = array_merge( $tags, $tag_list );
			}
		}
		return array_values( array_unique( $tags ) );
	}

	/**
	 * Resolve the set of simple CSS selectors to exclude (defaults + user).
	 *
	 * @return string[]
	 */
	public static function excluded_selectors() {
		$user = self::parse_selectors( (string) get_option( self::OPTION_SELECTORS, '' ) );
		return array_values( array_unique( array_merge( self::default_selectors(), $user ) ) );
	}

	/**
	 * Parse a newline-separated selector list into valid simple selectors.
	 *
	 * `.class` / `#id` / `tag` のみ許可（複合・結合子は本文非破壊優先で不可）。
	 *
	 * @param string $raw Raw textarea value.
	 * @return string[]
	 */
	public static function parse_selectors( $raw ) {
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$result = [];
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( 1 === preg_match( '/^[.#]?[A-Za-z][A-Za-z0-9_-]*$/', $line ) && ! in_array( $line, $result, true ) ) {
				$result[] = $line;
			}
		}
		return $result;
	}

	/**
	 * Sanitize the selectors option on save (returns a cleaned newline string).
	 *
	 * @param mixed $input Raw posted value.
	 * @return string
	 */
	public static function sanitize_selectors( $input ) {
		return implode( "\n", self::parse_selectors( (string) $input ) );
	}
}
