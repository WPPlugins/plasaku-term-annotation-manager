<?php

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Text_Index {

	private const STEP = 64;

	private string $text;
	private bool $bytewise;
	private ?string $folded = null;
	private array $marks = [];
	private array $counts = [];
	private array $folded_needles = [];

	public function __construct( string $text ) {
		$this->text = $text;
		// Char_Class::len / sub と同じ単位で数える。mb_strlen が無いときだけ、あちらもバイトで数える。
		$this->bytewise = ! function_exists( 'mb_strlen' ) || 1 !== preg_match( '/[\x80-\xFF]/', $text );
	}

	public function length(): int {
		if ( $this->bytewise ) {
			return strlen( $this->text );
		}
		$this->marks_for( 'text', $this->text );
		return $this->counts['text'];
	}

	public function find( string $needle, bool $case_sensitive, int $from ): int|false {
		if ( '' === $needle || $from < 0 ) {
			return false;
		}
		$key = $case_sensitive ? 'text' : 'folded';
		$hay = $case_sensitive ? $this->text : $this->folded();
		$n   = $case_sensitive ? $needle : $this->fold_needle( $needle );
		$b   = $this->byte_of( $key, $hay, $from );
		if ( null === $b ) {
			return false;
		}
		$at = strpos( $hay, $n, $b );
		return false === $at ? false : $this->char_of( $key, $hay, $at );
	}

	public function sub( int $start, int $length ): string {
		if ( $start < 0 || $length <= 0 ) {
			return '';
		}
		if ( $this->bytewise ) {
			return (string) substr( $this->text, $start, $length );
		}
		$n = $this->length();
		if ( $start >= $n ) {
			return '';
		}
		$from = $this->byte_of( 'text', $this->text, $start );
		$to   = $this->byte_of( 'text', $this->text, min( $start + $length, $n ) );
		return substr( $this->text, $from, $to - $from );
	}

	public function char( int $i ): string {
		return $this->sub( $i, 1 );
	}

	private function folded(): string {
		if ( null === $this->folded ) {
			$this->folded = $this->fold( $this->text );
		}
		return $this->folded;
	}

	private function fold_needle( string $needle ): string {
		if ( ! isset( $this->folded_needles[ $needle ] ) ) {
			$this->folded_needles[ $needle ] = $this->fold( $needle );
		}
		return $this->folded_needles[ $needle ];
	}

	private function fold( string $s ): string {
		if ( function_exists( 'mb_convert_case' ) && defined( 'MB_CASE_FOLD_SIMPLE' ) ) {
			// mb_stripos と同じ単純な畳み込みから変えると、文字の位置が元の文字列とずれる。
			return mb_convert_case( $s, MB_CASE_FOLD_SIMPLE, 'UTF-8' );
		}
		return strtolower( $s );
	}

	private function byte_of( string $key, string $hay, int $c ): ?int {
		if ( $this->bytewise ) {
			return $c <= strlen( $hay ) ? $c : null;
		}
		$marks = $this->marks_for( $key, $hay );
		if ( $c > $this->counts[ $key ] ) {
			return null;
		}
		$k   = intdiv( $c, self::STEP );
		$b   = $marks[ $k ];
		$len = strlen( $hay );
		for ( $r = $c - $k * self::STEP; $r > 0; $r-- ) {
			++$b;
			while ( $b < $len && 0x80 === ( ord( $hay[ $b ] ) & 0xC0 ) ) {
				++$b;
			}
		}
		return $b;
	}

	private function char_of( string $key, string $hay, int $b ): int {
		if ( $this->bytewise ) {
			return $b;
		}
		$marks = $this->marks_for( $key, $hay );
		$lo    = 0;
		$hi    = count( $marks ) - 1;
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi + 1 ) >> 1;
			if ( $marks[ $mid ] <= $b ) {
				$lo = $mid;
			} else {
				$hi = $mid - 1;
			}
		}
		$c = $lo * self::STEP;
		for ( $i = $marks[ $lo ]; $i < $b; $i++ ) {
			if ( 0x80 !== ( ord( $hay[ $i ] ) & 0xC0 ) ) {
				++$c;
			}
		}
		return $c;
	}

	private function marks_for( string $key, string $hay ): array {
		if ( ! isset( $this->marks[ $key ] ) ) {
			$marks = [];
			$n     = 0;
			$len   = strlen( $hay );
			for ( $b = 0; $b < $len; $b++ ) {
				if ( 0x80 !== ( ord( $hay[ $b ] ) & 0xC0 ) ) {
					if ( 0 === $n % self::STEP ) {
						$marks[] = $b;
					}
					++$n;
				}
			}
			if ( 0 === $n % self::STEP ) {
				$marks[] = $len;
			}
			$this->marks[ $key ]  = $marks;
			$this->counts[ $key ] = $n;
		}
		return $this->marks[ $key ];
	}
}
