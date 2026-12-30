<?php
/**
 * Immutable term dictionary for the detection engine (pure logic).
 *
 * 用語名・別名を 1 エントリずつに展開し、検出に必要な情報（needle / 文字長 /
 * 表示形式 / 英字用語か / 解決済み検出設定）を持つ不変オブジェクト。`from_array()`
 * で WordPress に依存せず注入でき、`sorted()` は最長一致優先のために決定的に並べる。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds the set of needles to search for, sorted longest-first.
 */
final class Dictionary {

	/**
	 * Normalized entries.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $entries;

	/**
	 * Constructor.
	 *
	 * @param array<int,array<string,mixed>> $entries Normalized entries.
	 */
	private function __construct( $entries ) {
		$this->entries = $entries;
	}

	/**
	 * Build a dictionary from raw entries.
	 *
	 * 各 raw エントリ: [ 'term_id'=>int, 'needle'=>string, 'format'=>string,
	 * 'settings'=>array(resolve_effective 済み), 'is_alnum'=>?bool ]。
	 * 空 needle・重複 (term_id+needle) は除去する。
	 *
	 * @param array<int,array<string,mixed>> $raw Raw entries.
	 * @return self
	 */
	public static function from_array( $raw ) {
		$entries = [];
		$seen    = [];
		$order   = 0;
		foreach ( (array) $raw as $e ) {
			$needle = isset( $e['needle'] ) ? (string) $e['needle'] : '';
			$length = Char_Class::len( $needle );
			if ( $length <= 0 || 1 !== preg_match( '//u', $needle ) ) {
				continue;
			}
			$term_id = isset( $e['term_id'] ) ? (int) $e['term_id'] : 0;
			$key     = $term_id . "\0" . $needle;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$entries[] = [
				'term_id'  => $term_id,
				'needle'   => $needle,
				'length'   => $length,
				'format'   => isset( $e['format'] ) ? (string) $e['format'] : '',
				'is_alnum' => isset( $e['is_alnum'] ) ? (bool) $e['is_alnum'] : Char_Class::looks_alnum( $needle ),
				'settings' => ( isset( $e['settings'] ) && is_array( $e['settings'] ) ) ? $e['settings'] : [],
				'order'    => $order++,
			];
		}
		return new self( $entries );
	}

	/**
	 * Entries sorted for longest-match-first scanning (決定的)。
	 *
	 * 長さ降順 → priority 降順 → term_id 昇順 → 元の順。usort は非安定なので
	 * 元インデックス (order) を最終キーにして再現性を担保する。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function sorted() {
		$entries = $this->entries;
		usort(
			$entries,
			static function ( $a, $b ) {
				if ( $a['length'] !== $b['length'] ) {
					return $b['length'] - $a['length'];
				}
				$pa = isset( $a['settings']['priority'] ) ? (int) $a['settings']['priority'] : 0;
				$pb = isset( $b['settings']['priority'] ) ? (int) $b['settings']['priority'] : 0;
				if ( $pa !== $pb ) {
					return $pb - $pa;
				}
				if ( $a['term_id'] !== $b['term_id'] ) {
					return $a['term_id'] - $b['term_id'];
				}
				return $a['order'] - $b['order'];
			}
		);
		return $entries;
	}

	/**
	 * Whether the dictionary has no entries.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return empty( $this->entries );
	}

	/**
	 * Raw (unsorted) entries.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function entries() {
		return $this->entries;
	}
}
