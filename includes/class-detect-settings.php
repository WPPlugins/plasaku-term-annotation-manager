<?php
/**
 * Per-term detection settings model（個別記事用／全体バッチ用の2プロファイル）。
 *
 * 用語ごとの自動検出条件を **単一の JSON post meta** `_plg_cam_term_detect_settings` に集約する。
 * 値は `{ "article": {...}, "batch": {...} }` のネスト構造で、個別記事スキャンと全記事バッチで
 * 検出設定を独立して持てる（[ADR 2026-06-24](../docs/decisions/2026-06-24-detect-settings-split-and-mode.md)）。
 *
 * モデルA: 一致モード（ゆるい/標準/厳密）は **UI 上のプリセット適用** に過ぎず、エンジンは
 * 用語別トグル（whole_only / boundary_jp / boundary_alnum / case_sensitive / first_only / priority）
 * を **そのまま** 読む。`resolve_effective()` は隠れ上書きをせずトグル値をパススルーする。
 *
 * 旧フラット形（プロファイル分離前）は読み取り時に **遅延移行** する。当時の実効値
 * （旧 SAFE プリセット合成の結果）を両プロファイルへ焼き込み、現挙動を保つ。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Extract\Char_Class;

/**
 * Accessor + sanitizer + resolver for per-term detection settings.
 */
final class Detect_Settings {

	const META_KEY = '_plg_cam_term_detect_settings';

	const PROFILE_ARTICLE = 'article';
	const PROFILE_BATCH   = 'batch';

	const MODE_LOOSE    = 'loose';
	const MODE_STANDARD = 'standard';
	const MODE_STRICT   = 'strict';

	const MIN_LEN_JP    = 3;
	const MIN_LEN_ALNUM = 3;

	/**
	 * Engine-relevant per-term toggles (the source of truth read by the engine).
	 *
	 * @var string[]
	 */
	const TOGGLE_KEYS = [ 'whole_only', 'boundary_jp', 'boundary_alnum', 'case_sensitive', 'first_only', 'allow_particle' ];

	/**
	 * Allowed profiles.
	 *
	 * @return string[]
	 */
	public static function profiles() {
		return [ self::PROFILE_ARTICLE, self::PROFILE_BATCH ];
	}

	/**
	 * Allowed match modes (UI preset names).
	 *
	 * @return string[]
	 */
	public static function allowed_modes() {
		return [ self::MODE_LOOSE, self::MODE_STANDARD, self::MODE_STRICT ];
	}

	/**
	 * Human-readable mode labels keyed by value.
	 *
	 * @return array<string,string>
	 */
	public static function mode_labels() {
		return [
			self::MODE_LOOSE    => __( 'Loose', 'plasaku-term-annotation-manager' ),
			self::MODE_STANDARD => __( 'Standard', 'plasaku-term-annotation-manager' ),
			self::MODE_STRICT   => __( 'Strict', 'plasaku-term-annotation-manager' ),
		];
	}

	/**
	 * Default settings for a single profile (safe side).
	 *
	 * `batch_eligible` は batch プロファイルのみ持ち、null（= 文字数で自動判定。sanitize で確定）。
	 *
	 * @param bool $is_batch Whether this is the batch profile.
	 * @return array<string,mixed>
	 */
	public static function profile_defaults( $is_batch = false ) {
		$d = [
			'auto_detect'    => true,
			'match_mode'     => self::MODE_STANDARD,
			'whole_only'     => false,
			'boundary_jp'    => true,
			'boundary_alnum' => true,
			'case_sensitive' => false,
			'first_only'     => true,
			'allow_particle' => false,
			'priority'       => 0,
		];
		if ( $is_batch ) {
			$d['batch_eligible'] = null;
		}
		return $d;
	}

	/**
	 * Default nested settings (both profiles).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function defaults() {
		return [
			self::PROFILE_ARTICLE => self::profile_defaults( false ),
			self::PROFILE_BATCH   => self::profile_defaults( true ),
		];
	}

	/**
	 * Get the full nested (article + batch) settings for a term (WP 依存)。
	 *
	 * @param int $term_id Term post ID.
	 * @return array<string,array<string,mixed>>
	 */
	public static function get_all( $term_id ) {
		$term_id = (int) $term_id;
		$raw     = get_post_meta( $term_id, self::META_KEY, true );
		return self::sanitize_all( $raw, (string) get_post_field( 'post_title', $term_id, 'raw' ) );
	}

	/**
	 * Get one profile's flat settings for a term (WP 依存)。
	 *
	 * @param int    $term_id Term post ID.
	 * @param string $profile self::PROFILE_ARTICLE | self::PROFILE_BATCH.
	 * @return array<string,mixed>
	 */
	public static function get( $term_id, $profile = self::PROFILE_ARTICLE ) {
		$all     = self::get_all( $term_id );
		$profile = self::PROFILE_BATCH === $profile ? self::PROFILE_BATCH : self::PROFILE_ARTICLE;
		return $all[ $profile ];
	}

	/**
	 * Persist already-sanitized nested settings (WP 依存)。
	 *
	 * 呼び出し側で sanitize_all() 済みの配列を渡すこと。
	 *
	 * @param int                                  $term_id Term post ID.
	 * @param array<string,array<string,mixed>>    $clean   Sanitized nested settings.
	 * @return void
	 */
	public static function save( $term_id, $clean ) {
		update_post_meta( (int) $term_id, self::META_KEY, wp_json_encode( $clean ) );
	}

	/**
	 * Whether a term qualifies for batch scanning by length (短語は既定で対象外)。
	 *
	 * 英字主体は MIN_LEN_ALNUM、日本語を含むものは MIN_LEN_JP 以上で true。
	 *
	 * @param string $title Term title.
	 * @return bool
	 */
	public static function auto_batch_eligible( $title ) {
		$title = trim( (string) $title );
		if ( '' === $title ) {
			return false;
		}
		$length = Char_Class::len( $title );
		if ( Char_Class::looks_alnum( $title ) ) {
			return $length >= self::MIN_LEN_ALNUM;
		}
		return $length >= self::MIN_LEN_JP;
	}

	/**
	 * Sanitize raw settings into the nested {article, batch} shape (accepts array or JSON).
	 *
	 * ネスト形ならそのまま各プロファイルを sanitize。旧フラット形は遅延移行（当時の実効値を
	 * 両プロファイルへ焼き込み）する。
	 *
	 * @param mixed  $raw   Raw value (nested array, legacy flat array, JSON string, or other).
	 * @param string $title Term title (for batch_eligible auto judgement).
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_all( $raw, $title = '' ) {
		if ( ! is_array( $raw ) ) {
			$decoded = json_decode( (string) $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}

		if ( array_key_exists( self::PROFILE_ARTICLE, $raw ) || array_key_exists( self::PROFILE_BATCH, $raw ) ) {
			$a = ( isset( $raw[ self::PROFILE_ARTICLE ] ) && is_array( $raw[ self::PROFILE_ARTICLE ] ) ) ? $raw[ self::PROFILE_ARTICLE ] : [];
			$b = ( isset( $raw[ self::PROFILE_BATCH ] ) && is_array( $raw[ self::PROFILE_BATCH ] ) ) ? $raw[ self::PROFILE_BATCH ] : [];
			return [
				self::PROFILE_ARTICLE => self::sanitize_profile( $a, $title, false ),
				self::PROFILE_BATCH   => self::sanitize_profile( $b, $title, true ),
			];
		}

		// 旧フラット形 → 遅延移行。当時の実効値を各プロファイルが駆動していたパスに応じて
		// 焼き込む（article=旧描画パス, batch=旧バッチ/スキャンパス）。標準モードでは両者の
		// 境界の扱いが異なっていたため、プロファイルごとに別々に焼き込む。
		$flat = self::read_legacy_flat( $raw, $title );
		return [
			self::PROFILE_ARTICLE => self::sanitize_profile( self::bake_legacy( $flat, self::PROFILE_ARTICLE ), $title, false ),
			self::PROFILE_BATCH   => self::sanitize_profile( self::bake_legacy( $flat, self::PROFILE_BATCH ), $title, true ),
		];
	}

	/**
	 * Fill the profiles an incoming payload does not carry with the stored ones. Pure logic.
	 *
	 * @param mixed                             $raw    Incoming detect payload (nested array, JSON string, null, ...).
	 * @param array<string,array<string,mixed>> $stored Stored nested settings, as returned by get_all().
	 * @return mixed Value to hand to sanitize_all().
	 */
	public static function keep_missing_profiles( $raw, $stored ) {
		$stored = is_array( $stored ) ? $stored : [];

		if ( ! is_array( $raw ) ) {
			$decoded = ( is_string( $raw ) && '' !== $raw ) ? json_decode( $raw, true ) : null;
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		if ( [] === $raw ) {
			return $stored;
		}
		if ( ! array_key_exists( self::PROFILE_ARTICLE, $raw ) && ! array_key_exists( self::PROFILE_BATCH, $raw ) ) {
			return $raw;
		}

		foreach ( self::profiles() as $profile ) {
			$sent = isset( $raw[ $profile ] ) && is_array( $raw[ $profile ] );
			if ( ! $sent && isset( $stored[ $profile ] ) && is_array( $stored[ $profile ] ) ) {
				$raw[ $profile ] = $stored[ $profile ];
			}
		}
		return $raw;
	}

	/**
	 * Sanitize one flat profile. Pure logic.
	 *
	 * @param mixed  $raw      Raw profile (array or other).
	 * @param string $title    Term title (for batch_eligible auto judgement).
	 * @param bool   $is_batch Whether this is the batch profile (adds batch_eligible).
	 * @return array<string,mixed>
	 */
	public static function sanitize_profile( $raw, $title, $is_batch ) {
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$defaults = self::profile_defaults( $is_batch );
		$out      = [];

		$out['auto_detect'] = array_key_exists( 'auto_detect', $raw ) ? self::to_bool( $raw['auto_detect'] ) : $defaults['auto_detect'];

		$mode              = isset( $raw['match_mode'] ) ? (string) $raw['match_mode'] : $defaults['match_mode'];
		$out['match_mode'] = in_array( $mode, self::allowed_modes(), true ) ? $mode : $defaults['match_mode'];

		foreach ( self::TOGGLE_KEYS as $key ) {
			$out[ $key ] = array_key_exists( $key, $raw ) ? self::to_bool( $raw[ $key ] ) : $defaults[ $key ];
		}

		$priority = isset( $raw['priority'] ) ? (int) $raw['priority'] : 0;
		if ( $priority < -100 ) {
			$priority = -100;
		}
		if ( $priority > 100 ) {
			$priority = 100;
		}
		$out['priority'] = $priority;

		if ( $is_batch ) {
			// batch_eligible: null/''/'auto' は文字数で自動判定、それ以外は明示真偽。
			if ( ! array_key_exists( 'batch_eligible', $raw )
				|| null === $raw['batch_eligible'] || '' === $raw['batch_eligible'] || 'auto' === $raw['batch_eligible'] ) {
				$out['batch_eligible'] = self::auto_batch_eligible( $title );
			} else {
				$out['batch_eligible'] = self::to_bool( $raw['batch_eligible'] );
			}
		}

		return $out;
	}

	/**
	 * Pass-through resolver: the engine reads the per-term toggles directly (モデルA)。
	 *
	 * 旧版はプリセット＋モードを畳み込んでいたが、隠れ上書きを廃止し、sanitize 済みプロファイルの
	 * トグル値をそのままエンジン用フラグへ写すだけにした（最小文字数・件数上限・見出し対象は
	 * 引き続きプリセット側 `Extract\Presets` が持つ）。
	 *
	 * @param array<string,mixed> $term_settings Sanitized profile settings.
	 * @return array<string,mixed>
	 */
	public static function resolve_effective( $term_settings ) {
		$t = is_array( $term_settings ) ? $term_settings : [];
		return [
			'whole_only'     => ! empty( $t['whole_only'] ),
			'boundary_jp'    => ! empty( $t['boundary_jp'] ),
			'boundary_alnum' => ! empty( $t['boundary_alnum'] ),
			'case_sensitive' => ! empty( $t['case_sensitive'] ),
			'first_only'     => ! empty( $t['first_only'] ),
			'allow_particle' => ! empty( $t['allow_particle'] ),
			'priority'       => isset( $t['priority'] ) ? (int) $t['priority'] : 0,
		];
	}

	/**
	 * Bake a normalized legacy flat setting into one profile's toggles, reproducing the
	 * OLD effective behavior of the path that profile drives.
	 *
	 * 旧実装は境界の実効値がパスごとに異なっていた（旧 `resolve_effective` のモード分岐＋
	 * 呼び出し側プリセットの OR）。プロファイルごとに当時のパスを再現する:
	 *  - ゆるい → 両プロファイル OFF（モード分岐が強制 false）。
	 *  - 厳密  → 両プロファイル ON（モード分岐が強制 true）。
	 *  - 標準  → article は **保存値**（旧描画パス `Content_Filter::render_preset` は境界=false で
	 *            `false OR 用語値` ＝保存値が実効だった）/ batch は **ON**（旧バッチ/スキャンパスは
	 *            SAFE プリセット境界=true の OR で常に true）。
	 *  - first_only = 常時 ON（旧 SAFE / render_preset とも first_only=true の OR）。
	 * これにより、移行後もフロント描画（article）と全記事バッチ（batch）の挙動を維持する。
	 *
	 * @param array<string,mixed> $flat    Normalized legacy flat settings (read_legacy_flat 済み)。
	 * @param string              $profile self::PROFILE_ARTICLE | self::PROFILE_BATCH。
	 * @return array<string,mixed>
	 */
	private static function bake_legacy( $flat, $profile ) {
		$mode = $flat['match_mode'];
		if ( self::MODE_LOOSE === $mode ) {
			$jp = false;
			$al = false;
		} elseif ( self::MODE_STRICT === $mode ) {
			$jp = true;
			$al = true;
		} elseif ( self::PROFILE_ARTICLE === $profile ) {
			// 旧描画パス（境界=false の preset との OR）＝保存値がそのまま実効。
			$jp = $flat['boundary_jp'];
			$al = $flat['boundary_alnum'];
		} else {
			// 旧バッチ/スキャンパス（SAFE プリセット境界=true との OR）＝常に ON。
			$jp = true;
			$al = true;
		}
		return [
			'auto_detect'    => $flat['auto_detect'],
			'match_mode'     => $mode,
			'whole_only'     => $flat['whole_only'],
			'boundary_jp'    => $jp,
			'boundary_alnum' => $al,
			'case_sensitive' => $flat['case_sensitive'],
			'first_only'     => true,
			// 旧フラット形に助詞許可は存在しない（新機能）。常に OFF で焼き込み現挙動を保つ。
			'allow_particle' => false,
			'priority'       => $flat['priority'],
			'batch_eligible' => $flat['batch_eligible'],
		];
	}

	/**
	 * Read a legacy flat raw setting into normalized flat keys (pre-split sanitize).
	 *
	 * @param array<string,mixed> $raw   Legacy flat raw.
	 * @param string              $title Term title.
	 * @return array<string,mixed>
	 */
	private static function read_legacy_flat( $raw, $title ) {
		$out = [];

		$bool_keys = [ 'auto_detect', 'whole_only', 'boundary_jp', 'boundary_alnum', 'case_sensitive', 'first_only' ];
		$defaults  = [
			'auto_detect'    => true,
			'whole_only'     => false,
			'boundary_jp'    => true,
			'boundary_alnum' => true,
			'case_sensitive' => false,
			'first_only'     => true,
		];
		foreach ( $bool_keys as $key ) {
			$out[ $key ] = array_key_exists( $key, $raw ) ? self::to_bool( $raw[ $key ] ) : $defaults[ $key ];
		}

		if ( ! array_key_exists( 'batch_eligible', $raw )
			|| null === $raw['batch_eligible'] || '' === $raw['batch_eligible'] || 'auto' === $raw['batch_eligible'] ) {
			$out['batch_eligible'] = self::auto_batch_eligible( $title );
		} else {
			$out['batch_eligible'] = self::to_bool( $raw['batch_eligible'] );
		}

		$mode              = isset( $raw['match_mode'] ) ? (string) $raw['match_mode'] : self::MODE_STANDARD;
		$out['match_mode'] = in_array( $mode, self::allowed_modes(), true ) ? $mode : self::MODE_STANDARD;

		$priority = isset( $raw['priority'] ) ? (int) $raw['priority'] : 0;
		if ( $priority < -100 ) {
			$priority = -100;
		}
		if ( $priority > 100 ) {
			$priority = 100;
		}
		$out['priority'] = $priority;

		return $out;
	}

	/**
	 * Cast a value to boolean (REST-friendly, with non-WP fallback for tests).
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( function_exists( 'rest_sanitize_boolean' ) ) {
			return rest_sanitize_boolean( $value );
		}
		return (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}
}
