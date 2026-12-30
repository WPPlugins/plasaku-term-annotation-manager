<?php
/**
 * Character classification + multibyte string helpers (pure logic).
 *
 * 検出エンジンの境界判定に使う文字種別の判定と、mbstring を使った文字単位の
 * 部分文字列・検索ヘルパをまとめる。WordPress に一切依存しないため単体テスト可能。
 * mb_* が無い環境では byte 関数へフォールバックする（Term_Rest と同流儀）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static helpers for character classes and UTF-8 aware string operations.
 */
final class Char_Class {

	/**
	 * Whether a single character is Japanese (kanji / kana / 長音 / 半角カナ等)。
	 *
	 * @param string $ch Single character (may be empty).
	 * @return bool
	 */
	public static function is_japanese( $ch ) {
		if ( '' === $ch ) {
			return false;
		}
		return 1 === preg_match(
			'/[\x{3005}\x{3007}\x{303B}\x{3041}-\x{3096}\x{30A1}-\x{30FA}\x{30FC}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF66}-\x{FF9D}]/u',
			$ch
		);
	}

	/**
	 * Whether a single character is alphanumeric (ASCII word char or 全角英数字)。
	 *
	 * @param string $ch Single character (may be empty).
	 * @return bool
	 */
	public static function is_alnum( $ch ) {
		if ( '' === $ch ) {
			return false;
		}
		return 1 === preg_match( '/[A-Za-z0-9_\x{FF10}-\x{FF19}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}]/u', $ch );
	}

	/**
	 * Whether a character is a "break" (端 or 空白/句読点/括弧/記号 — 単語文字でない)。
	 *
	 * @param string $ch Single character (empty means edge → break).
	 * @return bool
	 */
	public static function is_break( $ch ) {
		if ( '' === $ch ) {
			return true;
		}
		return ! self::is_japanese( $ch ) && ! self::is_alnum( $ch );
	}

	/**
	 * Character immediately before a (char-unit) offset within a text node.
	 *
	 * 同一テキストノード内のみを見る（タグ境界をまたがない）。先頭は '' を返す。
	 *
	 * @param string $text   Text node value.
	 * @param int    $offset Char offset where the match starts.
	 * @return string
	 */
	public static function char_before( $text, $offset ) {
		if ( $offset <= 0 ) {
			return '';
		}
		return self::sub( $text, $offset - 1, 1 );
	}

	/**
	 * Character immediately after a (char-unit) end offset within a text node.
	 *
	 * @param string $text Text node value.
	 * @param int    $end  Char offset just past the match end.
	 * @return string
	 */
	public static function char_after( $text, $end ) {
		if ( $end >= self::len( $text ) ) {
			return '';
		}
		return self::sub( $text, $end, 1 );
	}

	/**
	 * UTF-8 aware string length (char units).
	 *
	 * @param string $s String.
	 * @return int
	 */
	public static function len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	/**
	 * UTF-8 aware substring (char units).
	 *
	 * @param string   $s      String.
	 * @param int      $start  Start char offset.
	 * @param int|null $length Length in chars, or null for the rest.
	 * @return string
	 */
	public static function sub( $s, $start, $length = null ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, $start, $length, 'UTF-8' );
		}
		return ( null === $length ) ? substr( $s, $start ) : substr( $s, $start, $length );
	}

	/**
	 * UTF-8 aware case-sensitive search (returns char offset or false).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @param int    $offset   Start char offset.
	 * @return int|false
	 */
	public static function pos( $haystack, $needle, $offset = 0 ) {
		return function_exists( 'mb_strpos' )
			? mb_strpos( $haystack, $needle, $offset, 'UTF-8' )
			: strpos( $haystack, $needle, $offset );
	}

	/**
	 * UTF-8 aware case-insensitive search (returns char offset or false).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @param int    $offset   Start char offset.
	 * @return int|false
	 */
	public static function ipos( $haystack, $needle, $offset = 0 ) {
		if ( function_exists( 'mb_stripos' ) ) {
			return mb_stripos( $haystack, $needle, $offset, 'UTF-8' );
		}
		if ( function_exists( 'mb_strtolower' ) && function_exists( 'mb_strpos' ) ) {
			return mb_strpos( mb_strtolower( $haystack, 'UTF-8' ), mb_strtolower( $needle, 'UTF-8' ), $offset, 'UTF-8' );
		}
		return stripos( $haystack, $needle, $offset );
	}

	/**
	 * UTF-8 aware lowercase.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function lower( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * Whether a term string looks alphanumeric/latin (英字主体)。
	 *
	 * 短語の最小文字数判定と batch_eligible 自動判定で「英字用語か日本語用語か」を
	 * 切り分けるのに使う。
	 *
	 * @param string $s Term string.
	 * @return bool
	 */
	public static function looks_alnum( $s ) {
		$s = trim( $s );
		if ( '' === $s ) {
			return false;
		}
		// is_alnum() と同じく全角英数字も英字用語として扱う（「ＡＰＩ」等）。
		return 1 === preg_match( '/^[A-Za-z0-9 ._\-\x{FF10}-\x{FF19}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}]+$/u', $s );
	}
}
