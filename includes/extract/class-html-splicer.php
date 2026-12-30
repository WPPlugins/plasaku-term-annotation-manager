<?php

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Html_Splicer {

	const TAG    = '/<(?:!--.*?--|[A-Za-z\/!?](?:"[^"]*"|\'[^\']*\'|[^\'">])*)>/s';
	const ENTITY = '/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);/';

	public static function splice( string $html, string $dom_text, array $marks ): ?array {
		$units = self::units( $html );
		if ( implode( '', array_column( $units, 'text' ) ) !== $dom_text ) {
			return null;
		}

		$parts = [];
		$pos   = 0;
		$unit  = 0;
		foreach ( $marks as $mark ) {
			$start = self::source_offset( $units, $mark['start'], true, $unit );
			$end   = self::source_offset( $units, $mark['end'], false, $unit );
			if ( null === $start || null === $end || $start['segment'] !== $end['segment'] || $start['at'] < $pos || $end['at'] <= $start['at'] ) {
				return null;
			}
			if ( $start['at'] > $pos ) {
				$parts[] = substr( $html, $pos, $start['at'] - $pos );
			}
			$parts[] = [
				'term_id' => (int) $mark['term_id'],
				'open'    => (string) $mark['open'],
				'text'    => substr( $html, $start['at'], $end['at'] - $start['at'] ),
			];
			$pos     = $end['at'];
		}
		if ( $pos < strlen( $html ) ) {
			$parts[] = substr( $html, $pos );
		}
		return $parts;
	}

	public static function join( array $parts, bool $with_marks = true ): string {
		$out = '';
		foreach ( $parts as $part ) {
			if ( is_string( $part ) ) {
				$out .= $part;
			} else {
				$out .= $with_marks ? $part['open'] . $part['text'] . '</span>' : $part['text'];
			}
		}
		return $out;
	}

	private static function units( string $html ): array {
		$units   = [];
		$decoded = 0;
		$pos     = 0;
		$segment = 0;
		$len     = strlen( $html );
		while ( $pos < $len ) {
			$found = preg_match( self::TAG, $html, $m, PREG_OFFSET_CAPTURE, $pos );
			$stop  = $found ? $m[0][1] : $len;
			if ( $stop > $pos ) {
				self::text_units( substr( $html, $pos, $stop - $pos ), $pos, $segment, $decoded, $units );
				++$segment;
			}
			if ( ! $found ) {
				break;
			}
			$pos = $stop + strlen( $m[0][0] );
		}
		return $units;
	}

	private static function text_units( string $raw, int $base, int $segment, int &$decoded, array &$units ): void {
		$pos = 0;
		$len = strlen( $raw );
		while ( $pos < $len ) {
			$found = preg_match( self::ENTITY, $raw, $m, PREG_OFFSET_CAPTURE, $pos );
			$stop  = $found ? $m[0][1] : $len;
			if ( $stop > $pos ) {
				$units[] = self::unit( $decoded, $base + $pos, substr( $raw, $pos, $stop - $pos ), null, $segment );
			}
			if ( ! $found ) {
				break;
			}
			$entity  = $m[0][0];
			$value   = html_entity_decode( $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$units[] = self::unit( $decoded, $base + $stop, $value, ( $value !== $entity ) ? $entity : null, $segment );
			$pos     = $stop + strlen( $entity );
		}
	}

	private static function unit( int &$decoded, int $source, string $text, ?string $entity, int $segment ): array {
		$unit     = [
			'from'     => $decoded,
			'to'       => $decoded + strlen( $text ),
			'src_from' => $source,
			'src_to'   => $source + strlen( null === $entity ? $text : $entity ),
			'text'     => $text,
			'atomic'   => null !== $entity,
			'segment'  => $segment,
		];
		$decoded += strlen( $text );
		return $unit;
	}

	private static function source_offset( array $units, int $offset, bool $is_start, int &$from ): ?array {
		$count = count( $units );
		for ( ; $from < $count; $from++ ) {
			$u      = $units[ $from ];
			$inside = $is_start ? ( $offset >= $u['from'] && $offset < $u['to'] ) : ( $offset > $u['from'] && $offset <= $u['to'] );
			if ( ! $inside ) {
				continue;
			}
			if ( ! $u['atomic'] ) {
				$at = $u['src_from'] + ( $offset - $u['from'] );
			} elseif ( $is_start && $offset === $u['from'] ) {
				$at = $u['src_from'];
			} elseif ( ! $is_start && $offset === $u['to'] ) {
				$at = $u['src_to'];
			} else {
				return null;
			}
			return [
				'at'      => $at,
				'segment' => $u['segment'],
			];
		}
		return null;
	}
}
