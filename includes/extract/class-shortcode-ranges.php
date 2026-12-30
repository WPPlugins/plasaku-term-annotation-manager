<?php

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Shortcode_Ranges {

	const NODE_SEP  = '<';
	const BLOCK_SEP = "\x00";

	// 属性の部分に \x00 を通さない。通すと閉じ忘れた [ がブロックの区切りをまたぎ、後ろの段落がすべて除外される。
	const TAG = '/\G\[(\/?)([^<>&\/\[\]\x00-\x20=]++)([^\]\/\x00]*+(?:\/(?!\])[^\]\/\x00]*+)*+)(\/?)\]/';

	const NAME_START = '/\G\[\/?[^<>&\/\[\]\x00-\x20=]/';

	const INNER = '/\[(\/?)([^<>&\/\[\]\x00-\x20=]++)/';

	public static function find( string $text, bool $with_content ): array {
		if ( false === strpos( $text, '[' ) ) {
			return [];
		}

		$ranges  = [];
		$openers = [];
		$closers = [];
		$len     = strlen( $text );
		$pos     = 0;
		$dead    = -1;
		while ( true ) {
			$at = strpos( $text, '[', $pos );
			if ( false === $at ) {
				break;
			}
			if ( $at < $dead ) {
				$pos = $dead;
				continue;
			}
			$found = preg_match( self::TAG, $text, $m, PREG_OFFSET_CAPTURE, $at );
			if ( false === $found ) {
				return [ [ 0, $len ] ];
			}
			if ( ! $found ) {
				// 名前まで読めて閉じられなかったなら、ブロックの区切りまでのどの [ からも閉じられない（読み直すと長い本文で二乗の時間になる）。
				if ( preg_match( self::NAME_START, $text, $unused, 0, $at ) ) {
					$sep  = strpos( $text, self::BLOCK_SEP, $at );
					$dead = ( false === $sep ) ? $len : $sep;
				}
				$pos = $at + 1;
				continue;
			}
			$end = $at + strlen( $m[0][0] );
			self::add( $ranges, $at, $end );
			if ( '/' === $m[1][0] ) {
				if ( '' === $m[3][0] && '' === $m[4][0] ) {
					$closers[ $m[2][0] ][] = [ $at, $end ];
				}
			} elseif ( $with_content && '' === $m[4][0] ) {
				$openers[] = [ $at, $end, $m[2][0] ];
			}
			if ( $with_content && '' !== $m[3][0] ) {
				// 閉じ忘れた [ がタグとして飲み込んだ本物の開きタグ・閉じタグも対にする（WP は登録済みの名前だけを読むので、それらを見る）。
				self::add_inner( $text, $at, $end, '' !== $m[4][0], $openers, $closers );
			}
			$pos = $end;
		}

		if ( $openers && $closers ) {
			$longest = max( array_map( 'strlen', array_map( 'strval', array_keys( $closers ) ) ) );
			foreach ( $openers as $opener ) {
				$close = self::first_closer( $opener, $closers, $longest );
				if ( null !== $close ) {
					$ranges[] = [ $opener[0], $close ];
				}
			}
			return self::merge( $ranges );
		}
		return $ranges;
	}

	private static function add( array &$ranges, int $start, int $end ): void {
		$last = count( $ranges ) - 1;
		if ( $last >= 0 && $start <= $ranges[ $last ][1] ) {
			$ranges[ $last ][1] = max( $ranges[ $last ][1], $end );
		} else {
			$ranges[] = [ $start, $end ];
		}
	}

	private static function add_inner( string $text, int $at, int $end, bool $self_closing, array &$openers, array &$closers ): void {
		$span = substr( $text, $at + 1, $end - $at - 1 );
		if ( ! preg_match_all( self::INNER, $span, $inner, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $inner as $in ) {
			$start = $at + 1 + $in[0][1];
			if ( '/' === $in[1][0] ) {
				if ( $start + strlen( $in[0][0] ) === $end - 1 ) {
					$closers[ $in[2][0] ][] = [ $start, $end ];
				}
			} elseif ( ! $self_closing ) {
				$openers[] = [ $start, $end, $in[2][0] ];
			}
		}
	}

	private static function first_closer( array $opener, array $closers, int $longest ): ?int {
		$name  = $opener[2];
		$len   = strlen( $name );
		$cuts  = [];
		$limit = min( $len, $longest );
		for ( $k = 1; $k <= $limit; $k++ ) {
			if ( $k === $len || 1 !== preg_match( '/[A-Za-z0-9_-]/', $name[ $k ] ) ) {
				$cuts[] = $k;
			}
		}
		$best = null;
		foreach ( $cuts as $cut ) {
			$prefix = substr( $name, 0, $cut );
			if ( ! isset( $closers[ $prefix ] ) ) {
				continue;
			}
			$list = $closers[ $prefix ];
			$lo   = 0;
			$hi   = count( $list );
			while ( $lo < $hi ) {
				$mid = intdiv( $lo + $hi, 2 );
				if ( $list[ $mid ][0] < $opener[1] ) {
					$lo = $mid + 1;
				} else {
					$hi = $mid;
				}
			}
			if ( $lo < count( $list ) && ( null === $best || $list[ $lo ][1] < $best ) ) {
				$best = $list[ $lo ][1];
			}
		}
		return $best;
	}

	private static function merge( array $ranges ): array {
		usort(
			$ranges,
			static function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);
		$out = [];
		foreach ( $ranges as $r ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $r[0] <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $r[1] );
			} else {
				$out[] = $r;
			}
		}
		return $out;
	}
}
