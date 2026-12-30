<?php
/**
 * Detection mode presets (safe / standard / aggressive).
 *
 * 検出エンジンに渡す「安全度」の基底値。最小文字数・1記事/1段落あたり上限・見出し対象を
 * 担う。境界（boundary_*）/初回のみ等の用語別トグルは Detect_Settings 側が真実源で、
 * モデルA（ADR 2026-06-24）以降このプリセットには重ねられない（boundary_* キーは配列形を
 * 保つだけで境界判定には使われない）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static accessor for detection presets.
 */
final class Presets {

	const SAFE       = 'safe';
	const STANDARD   = 'standard';
	const AGGRESSIVE = 'aggressive';

	/**
	 * All presets keyed by mode.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all() {
		return [
			self::SAFE       => [
				'min_length_jp'     => 3,
				'min_length_alnum'  => 3,
				'boundary_jp'       => true,
				'boundary_alnum'    => true,
				'first_only'        => true,
				'max_per_post'      => 3,
				'max_per_paragraph' => 1,
				'include_headings'  => false,
			],
			self::STANDARD   => [
				'min_length_jp'     => 2,
				'min_length_alnum'  => 2,
				'boundary_jp'       => true,
				'boundary_alnum'    => true,
				'first_only'        => true,
				'max_per_post'      => 5,
				'max_per_paragraph' => 1,
				'include_headings'  => false,
			],
			self::AGGRESSIVE => [
				'min_length_jp'     => 1,
				'min_length_alnum'  => 2,
				'boundary_jp'       => false,
				'boundary_alnum'    => true,
				'first_only'        => false,
				'max_per_post'      => 0,
				'max_per_paragraph' => 0,
				'include_headings'  => true,
			],
		];
	}

	/**
	 * Allowed mode keys.
	 *
	 * @return string[]
	 */
	public static function allowed() {
		return [ self::SAFE, self::STANDARD, self::AGGRESSIVE ];
	}

	/**
	 * Get a preset by mode (unknown falls back to safe).
	 *
	 * @param string $mode Mode key.
	 * @return array<string,mixed>
	 */
	public static function get( $mode ) {
		$all = self::all();
		return isset( $all[ $mode ] ) ? $all[ $mode ] : $all[ self::SAFE ];
	}

	// 公開ページの差し込みと「本文へ適用」の両方がこれを使う。ずれると、本文へ適用の前後で読者に見える注釈が変わる。
	public static function active(): array {
		return [
			'min_length_jp'     => 1,
			'min_length_alnum'  => 1,
			'boundary_jp'       => false,
			'boundary_alnum'    => false,
			'first_only'        => true,
			'max_per_post'      => 0,
			'max_per_paragraph' => 0,
			'include_headings'  => false,
		];
	}

	/*
	 * `labels()` (Safe / Standard / Aggressive) は無料版では呼び出し元が無いので
	 * 持たない。プリセットを UI から選ばせるのは全記事バッチの設定画面だけで、
	 * それは有料版の機能 (docs/decisions/2026-07-11-free-edition.md)。
	 * 翻訳対象に残すと Detect_Settings の一致モード「Standard」と msgid が衝突する。
	 */
}
