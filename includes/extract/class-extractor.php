<?php
/**
 * Detection engine core (pure logic, WordPress 非依存).
 *
 * DOM のテキストノードのみを走査して、用語辞書に一致する箇所を検出する。タグ境界を
 * 絶対にまたがず（本文非破壊）、最長一致優先・境界条件・出現制御・除外ルールを適用する。
 *
 * 2 つの入口が走査コア `collect()` を共有する:
 *  - `scan()`    … 候補一覧を返す（読み取り専用。個別記事の候補パネル / バッチ用）。
 *  - `decorate_dom()` … 採用箇所に span.cam-anno を新規生成して包む（方式C描画）。
 * どちらも同じ判定を通すため、プレビューと実描画がずれない。
 *
 * span を包む処理は splitText を使わず **substring 再構築**（前後テキスト + 一致 span を
 * documentFragment に積んで元ノードを 1 回で置換）で行う。createTextNode が `<`/`&` を
 * 再エスケープし、saveHTML 往復で本文がバイト単位一致することを設計時に実測確認している。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scans HTML for dictionary terms and (optionally) decorates matches.
 */
final class Extractor {

	const MODE_SCAN     = 'scan';
	const MODE_DECORATE = 'decorate';

	const BLOCK_TAGS = [ 'p', 'li', 'dd', 'dt', 'blockquote', 'figcaption', 'td', 'th', 'div', 'section', 'article', 'aside', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

	/**
	 * Lowercased ancestor tag names that exclude their text from detection.
	 *
	 * @var string[]
	 */
	private $excluded_tags;

	/**
	 * Simple CSS selectors (`.class` / `#id` / `tag`) that exclude their subtree.
	 *
	 * @var string[]
	 */
	private $exclude_selectors;

	/**
	 * Resolved preset (min length / caps / headings).
	 *
	 * @var array<string,mixed>
	 */
	private $preset;

	/**
	 * Context window length (chars) for candidate output.
	 *
	 * @var int
	 */
	private $context_len;

	/**
	 * Whether scan() should also emit excluded matches (for reporting).
	 *
	 * @var bool
	 */
	private $collect_excluded;

	/**
	 * CSS class used for annotation marks (matches Annotation_Format::MARK_CLASS).
	 *
	 * @var string
	 */
	private $mark_class;

	/**
	 * Override for first-occurrence control: null | 'post' | 'paragraph' | 'none'.
	 *
	 * null は用語別設定（entry.settings.first_only、記事単位）を尊重する既定挙動。
	 * 採用の範囲指定（初出のみ=post / 全出現=none / 段落ごと=paragraph）で上書きする。
	 *
	 * @var string|null
	 */
	private $first_only_scope;

	private $mask_shortcode_content;

	private $hold_unwritable;

	private $held = [];

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $options See class doc. Keys: excluded_tags,
	 *                                      exclude_selectors, preset, context_len,
	 *                                      collect_excluded, mark_class.
	 */
	public function __construct( $options = [] ) {
		$tags                         = ( isset( $options['excluded_tags'] ) && is_array( $options['excluded_tags'] ) ) ? $options['excluded_tags'] : [];
		$this->excluded_tags          = array_map( 'strtolower', $tags );
		$this->exclude_selectors      = ( isset( $options['exclude_selectors'] ) && is_array( $options['exclude_selectors'] ) ) ? $options['exclude_selectors'] : [];
		$this->preset                 = ( isset( $options['preset'] ) && is_array( $options['preset'] ) )
			? array_merge( Presets::get( Presets::SAFE ), $options['preset'] )
			: Presets::get( Presets::SAFE );
		$this->context_len            = isset( $options['context_len'] ) ? max( 0, (int) $options['context_len'] ) : 60;
		$this->collect_excluded       = ! empty( $options['collect_excluded'] );
		$this->mark_class             = isset( $options['mark_class'] ) ? (string) $options['mark_class'] : 'cam-anno';
		$this->first_only_scope       = isset( $options['first_only_scope'] ) ? (string) $options['first_only_scope'] : null;
		$this->mask_shortcode_content = ! empty( $options['mask_shortcode_content'] );
		$this->hold_unwritable        = ! empty( $options['hold_unwritable'] );
	}

	/**
	 * Scan an HTML fragment and return candidate matches (read-only).
	 *
	 * @param string     $html       HTML fragment.
	 * @param Dictionary $dictionary Term dictionary.
	 * @return array<int,array<string,mixed>> Candidate rows (see make_candidate()).
	 */
	public function scan( $html, Dictionary $dictionary ) {
		if ( $dictionary->is_empty() ) {
			return [];
		}
		$dom = $this->load_dom( (string) $html );
		if ( null === $dom ) {
			return [];
		}
		$root = $dom->getElementById( 'cam-root' );
		if ( ! $root ) {
			return [];
		}
		return $this->collect( $dom, $root, $dictionary, self::MODE_SCAN );
	}

	/**
	 * Decorate matches in an already-loaded DOM by wrapping them in mark spans.
	 *
	 * @param \DOMDocument $dom        Owning document.
	 * @param \DOMElement  $root       Root element to scan within (cam-root).
	 * @param Dictionary   $dictionary Term dictionary.
	 * @return \DOMElement[] Generated mark spans in document order.
	 */
	public function decorate_dom( $dom, $root, Dictionary $dictionary ) {
		if ( $dictionary->is_empty() ) {
			return [];
		}
		return $this->collect( $dom, $root, $dictionary, self::MODE_DECORATE );
	}

	/**
	 * Decorate a set of HTML fragments (block contents) with shared occurrence state.
	 *
	 * 個別記事の「採用」用。各ブロック本文を 1 つの DOM にまとめて装飾するので、初出制御
	 * （first_only）や 1記事最大件数がブロックをまたいで正しく協調する。
	 *
	 * @param array<int,string> $fragments  ブロック本文 HTML（順序＝文書順）。
	 * @param Dictionary        $dictionary Term dictionary.
	 * @return array{fragments:array<int,string>,parts:array<int,array>,applied_by_fragment:array<int,int[]>,applied:int[],unplaced:int[],outside:int[]}
	 */
	public function decorate_fragments( $fragments, Dictionary $dictionary ) {
		$fragments = array_map( 'strval', array_values( (array) $fragments ) );
		$combined  = '';
		foreach ( $fragments as $i => $html ) {
			$combined .= '<div data-cam-frag="' . (int) $i . '">' . $html . '</div>';
		}
		return $this->decorate_marked( [ $combined ], $fragments, $dictionary );
	}

	// $context の data-cam-frag="i" の要素の中身は $fragments[i] と同じにする（合わない番号のマークは書かずに unplaced になる）。
	public function decorate_in_context( $context, $fragments, Dictionary $dictionary ) {
		$fragments = array_map( 'strval', array_values( (array) $fragments ) );
		return $this->decorate_marked( array_map( 'strval', (array) $context ), $fragments, $dictionary );
	}

	// $pages は 1 ページずつ別に走査する（初出・既存のマークをページごとに数える）。
	private function decorate_marked( array $pages, array $fragments, Dictionary $dictionary ): array {
		$result = [
			'fragments'           => $fragments,
			'parts'               => [],
			'applied_by_fragment' => [],
			'applied'             => [],
			'unplaced'            => [],
			'outside'             => [],
		];
		if ( $dictionary->is_empty() || empty( $fragments ) ) {
			return $result;
		}

		$this->held = [];
		$new        = new \SplObjectStorage();
		$frags      = [];
		$counts     = [];
		foreach ( $pages as $page ) {
			$dom  = $this->load_dom( $page );
			$root = $dom ? $dom->getElementById( 'cam-root' ) : null;
			if ( ! $root ) {
				continue;
			}
			foreach ( $this->collect( $dom, $root, $dictionary, self::MODE_DECORATE ) as $span ) {
				$new->attach( $span );
			}
			foreach ( ( new \DOMXPath( $dom ) )->query( './/*[@data-cam-frag]', $root ) as $frag ) {
				$i            = (int) $frag->getAttribute( 'data-cam-frag' );
				$frags[]      = [ $i, $frag ];
				$counts[ $i ] = ( $counts[ $i ] ?? 0 ) + 1;
			}
		}
		if ( 0 === $new->count() && ! $this->held ) {
			return $result;
		}

		$inside   = new \SplObjectStorage();
		$planned  = [];
		$unplaced = [];
		foreach ( $frags as [ $i, $frag ] ) {
			$text  = '';
			$marks = [];
			foreach ( ( new \DOMXPath( $frag->ownerDocument ) )->query( './/text()', $frag ) as $tn ) {
				$value = (string) $tn->nodeValue;
				if ( $new->contains( $tn->parentNode ) ) {
					$inside->attach( $tn->parentNode );
					$marks[] = [
						'start'   => strlen( $text ),
						'end'     => strlen( $text ) + strlen( $value ),
						'open'    => $this->open_tag( $tn->parentNode ),
						'term_id' => (int) $tn->parentNode->getAttribute( 'data-cam-term' ),
					];
				}
				$text .= $value;
			}
			if ( ! $marks ) {
				continue;
			}
			$parts = ( isset( $fragments[ $i ] ) && 1 === $counts[ $i ] ) ? Html_Splicer::splice( $fragments[ $i ], $text, $marks ) : null;
			if ( null === $parts ) {
				$unplaced = array_merge( $unplaced, array_column( $marks, 'term_id' ) );
				continue;
			}
			$planned[ $i ] = $parts;
		}
		$unplaced = array_values( array_unique( $unplaced ) );

		$outside = [];
		$placed  = [];
		foreach ( $new as $span ) {
			$term_id = (int) $span->getAttribute( 'data-cam-term' );
			if ( $inside->contains( $span ) ) {
				$placed[ $term_id ] = true;
			} else {
				$outside[ $term_id ] = true;
			}
		}
		if ( $this->hold_unwritable ) {
			// 公開ページが書けない所にも出す用語は、どこにも書かない。書くと、保存した後にそこの注釈が消えるか動く。
			$hold              = array_values( array_diff( array_unique( array_merge( array_keys( $outside ), array_keys( $this->held ) ) ), $unplaced ) );
			$result['outside'] = $hold;
			$skip              = array_merge( $unplaced, $hold );
		} else {
			$result['outside'] = array_values( array_diff( array_keys( $outside ), array_keys( $placed ), $unplaced ) );
			$skip              = $unplaced;
		}

		// 一部のブロックに入れられなかった用語は、どのブロックにも入れない。一部だけ入ると、押し直したときに同じ段落へ 2 つ目が入る。
		foreach ( $planned as $i => $parts ) {
			$kept = [];
			$ids  = [];
			foreach ( $parts as $part ) {
				if ( is_array( $part ) && in_array( $part['term_id'], $skip, true ) ) {
					$part = $part['text'];
				}
				if ( is_array( $part ) ) {
					$ids[] = $part['term_id'];
				}
				$kept[] = $part;
			}
			if ( ! $ids ) {
				continue;
			}
			$result['fragments'][ $i ]           = Html_Splicer::join( $kept );
			$result['parts'][ $i ]               = $kept;
			$result['applied_by_fragment'][ $i ] = array_values( array_unique( $ids ) );
			$result['applied']                   = array_merge( $result['applied'], $ids );
		}
		ksort( $result['parts'] );
		ksort( $result['applied_by_fragment'] );
		$result['applied']  = array_values( array_unique( $result['applied'] ) );
		$result['unplaced'] = $unplaced;
		return $result;
	}

	private function open_tag( \DOMElement $span ): string {
		$open = '<span';
		foreach ( $span->attributes as $attr ) {
			$open .= ' ' . $attr->name . '="' . htmlspecialchars( $attr->value, ENT_QUOTES, 'UTF-8' ) . '"';
		}
		return $open . '>';
	}

	/**
	 * Shared walk: detect matches and either collect candidates or plan decoration.
	 *
	 * @param \DOMDocument $dom        Owning document.
	 * @param \DOMElement  $root       Root element.
	 * @param Dictionary   $dictionary Term dictionary.
	 * @param string       $mode       MODE_SCAN | MODE_DECORATE.
	 * @return array<int,mixed> Candidates (scan) or generated spans (decorate).
	 */
	private function collect( $dom, $root, $dictionary, $mode ) {
		$sorted     = $dictionary->sorted();
		$text_nodes = $this->collect_text_nodes( $dom, $root );
		$blocks     = array_map( [ $this, 'containing_block' ], $text_nodes );
		$sc_masks   = $this->shortcode_masks( $text_nodes, $blocks );

		$per_post   = 0;
		$term_seen  = $this->seen_from_marks( $dom, $root );
		$marked     = $term_seen;
		$term_pos   = [];
		$para_count = [];
		$results    = [];
		$plan       = [];

		foreach ( $text_nodes as $ti => $tn ) {
			$node_reason = $this->node_excluded_reason( $tn );
			$block       = $blocks[ $ti ];
			$node_masks  = isset( $sc_masks[ $ti ] ) ? $sc_masks[ $ti ] : [];
			// spl_object_id は DOM ラッパが GC で再利用され衝突するため使わない。
			// getNodePath() は内部 libxml ノードに対し安定した一意 XPath を返す。
			$block_key  = ( $block instanceof \DOMElement ) ? $block->getNodePath() : '';
			$block_type = $this->block_type( $block );

			// 見出し内は include_headings=false なら除外。
			if ( null === $node_reason && $block instanceof \DOMElement
				&& empty( $this->preset['include_headings'] )
				&& 1 === preg_match( '/^h[1-6]$/', strtolower( $block->tagName ) ) ) {
				$node_reason = 'heading';
			}

			$s            = (string) $tn->nodeValue;
			$slen         = Char_Class::len( $s );
			$cursor       = 0;
			$node_matches = [];
			$index        = new Text_Index( $s );
			$next_ok      = [];

			while ( $cursor < $slen ) {
				$best = $this->best_match_at( $index, $sorted, $cursor, $next_ok );
				if ( null === $best ) {
					// best_match_at は cursor 以降の最左一致を返すので、無ければ残りに一致は無い。
					break;
				}

				$entry   = $best['entry'];
				$term_id = $entry['term_id'];

				// position は除外も含めた通番（候補レポート用）。
				$term_pos[ $term_id ] = ( isset( $term_pos[ $term_id ] ) ? $term_pos[ $term_id ] : 0 ) + 1;
				$position             = $term_pos[ $term_id ];

				// 初出制御のキー。null=この一致には first_only を適用しない。
				$fo_key = $this->first_only_key( $entry, $term_id, $block_key );

				$reason = $node_reason;
				// best_match_at に移さない。移すと、候補パネルに除外の理由 shortcode が返らなくなる。
				if ( null === $reason && $node_masks && $this->overlaps( $node_masks, $best['start'], $best['end'] ) ) {
					$reason = 'shortcode';
					// 公開ページは展開した出力（囲みの中身・属性を出すもの）に注釈しうる。そこが初出（または全出現）なら、その用語は書かない。
					if ( $this->hold_unwritable && ( null === $fo_key || ! isset( $term_seen[ $fo_key ] ) ) ) {
						$this->held[ $term_id ] = true;
						if ( null !== $fo_key ) {
							$term_seen[ $fo_key ] = true;
						}
					}
				}
				// 公開ページは、そのページにマークのある用語を差し込まない（「初回の出現だけ」が切の用語も）。
				if ( null === $reason && $this->hold_unwritable && isset( $marked[ (string) $term_id ] ) ) {
					$reason = 'first_only_dup';
				}
				if ( null === $reason && null !== $fo_key && isset( $term_seen[ $fo_key ] ) ) {
					$reason = 'first_only_dup';
				}
				if ( null === $reason && $this->preset['max_per_post'] > 0 && $per_post >= $this->preset['max_per_post'] ) {
					$reason = 'max_per_post';
				}
				if ( null === $reason && $this->preset['max_per_paragraph'] > 0
					&& isset( $para_count[ $block_key ] ) && $para_count[ $block_key ] >= $this->preset['max_per_paragraph'] ) {
					$reason = 'max_per_para';
				}

				if ( null === $reason ) {
					if ( null !== $fo_key ) {
						$term_seen[ $fo_key ] = true;
					}
					++$per_post;
					$para_count[ $block_key ] = ( isset( $para_count[ $block_key ] ) ? $para_count[ $block_key ] : 0 ) + 1;
					if ( self::MODE_DECORATE === $mode ) {
						$node_matches[] = [
							'start'   => $best['start'],
							'end'     => $best['end'],
							'term_id' => $term_id,
							'format'  => $entry['format'],
						];
					} else {
						$results[] = $this->make_candidate( $index, $best['start'], $best['end'], $entry, $position, null, $block_type );
					}
				} elseif ( self::MODE_SCAN === $mode && $this->collect_excluded ) {
					$results[] = $this->make_candidate( $index, $best['start'], $best['end'], $entry, $position, $reason, $block_type );
				}

				// 入れ子・重複防止: 確定した範囲は食わずに先へ進む。
				$cursor = $best['end'];
			}

			if ( self::MODE_DECORATE === $mode && ! empty( $node_matches ) ) {
				$plan[] = [
					'node'    => $tn,
					'index'   => $index,
					'matches' => $node_matches,
				];
			}
		}

		if ( self::MODE_DECORATE === $mode ) {
			$spans = [];
			foreach ( $plan as $item ) {
				foreach ( $this->wrap_node( $dom, $item['node'], $item['matches'], $item['index'] ) as $span ) {
					$spans[] = $span;
				}
			}
			return $spans;
		}

		return $results;
	}

	// 表側の Content_Filter::rendered_term_ids() と同じ判定にする（除外タグの中・data-cam-term の無いマークは数えない）。ずれると、表側と採用とで初出が変わる。
	private function seen_from_marks( \DOMDocument $dom, \DOMElement $root ): array {
		$seen  = [];
		$xpath = new \DOMXPath( $dom );
		$marks = $xpath->query( './/span[contains(concat(" ", normalize-space(@class), " "), " ' . $this->mark_class . ' ")][@data-cam-term]', $root );
		foreach ( $marks ? $marks : [] as $mark ) {
			$term_id = (int) $mark->getAttribute( 'data-cam-term' );
			if ( $term_id <= 0 || $this->inside_excluded_tag( $mark ) ) {
				continue;
			}
			$block                                = $this->containing_block( $mark );
			$block_key                            = ( $block instanceof \DOMElement ) ? $block->getNodePath() : '';
			$seen[ (string) $term_id ]            = true;
			$seen[ $term_id . '@' . $block_key ] = true;
		}
		return $seen;
	}

	private function inside_excluded_tag( \DOMElement $el ): bool {
		for ( $p = $el->parentNode; $p instanceof \DOMElement; $p = $p->parentNode ) {
			$tag = strtolower( $p->tagName );
			if ( 'div' === $tag && 'cam-root' === $p->getAttribute( 'id' ) ) {
				return false;
			}
			if ( in_array( $tag, $this->excluded_tags, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function shortcode_masks( array $text_nodes, array $blocks ): array {
		$has_bracket = false;
		foreach ( $text_nodes as $tn ) {
			if ( false !== strpos( (string) $tn->nodeValue, '[' ) ) {
				$has_bracket = true;
				break;
			}
		}
		if ( ! $has_bracket ) {
			return [];
		}

		$joined = '';
		$starts = [];
		$texts  = [];
		$prev   = null;
		foreach ( $text_nodes as $ti => $tn ) {
			$block = $blocks[ $ti ];
			// 区切りは本当のブロックの要素で決める。インラインの要素で切ると、<strong> を含む属性のタグが読めない。
			$key  = ( $block instanceof \DOMElement && in_array( strtolower( $block->tagName ), self::BLOCK_TAGS, true ) ) ? $block->getNodePath() : '';
			$text = (string) $tn->nodeValue;
			if ( $ti > 0 ) {
				$joined .= ( $key === $prev ) ? Shortcode_Ranges::NODE_SEP : Shortcode_Ranges::BLOCK_SEP;
			}
			$prev          = $key;
			$starts[ $ti ] = strlen( $joined );
			$texts[ $ti ]  = $text;
			$joined       .= ( '' === $key ) ? str_replace( "\n\n", "\n" . Shortcode_Ranges::BLOCK_SEP, $text ) : $text;
		}

		$ranges = Shortcode_Ranges::find( $joined, $this->mask_shortcode_content );
		$masks  = [];
		$ri     = 0;
		$rcount = count( $ranges );
		foreach ( $texts as $ti => $text ) {
			$a = $starts[ $ti ];
			$b = $a + strlen( $text );
			while ( $ri < $rcount && $ranges[ $ri ][1] <= $a ) {
				++$ri;
			}
			$byte = 0;
			$char = 0;
			for ( $rj = $ri; $rj < $rcount && $ranges[ $rj ][0] < $b; $rj++ ) {
				$s = max( $ranges[ $rj ][0], $a ) - $a;
				$e = min( $ranges[ $rj ][1], $b ) - $a;
				if ( $e > $s ) {
					$cs             = $char + Char_Class::len( substr( $text, $byte, $s - $byte ) );
					$ce             = $cs + Char_Class::len( substr( $text, $s, $e - $s ) );
					$masks[ $ti ][] = [ $cs, $ce ];
					$byte           = $e;
					$char           = $ce;
				}
			}
		}
		return $masks;
	}

	private function overlaps( array $masks, int $start, int $end ): bool {
		foreach ( $masks as $m ) {
			if ( $start < $m[1] && $m[0] < $end ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve the de-duplication key for first-occurrence control, or null.
	 *
	 * first_only_scope（採用の範囲指定）が優先。未指定（null）なら用語別 first_only を
	 * 記事単位で適用する既存挙動。
	 *
	 * @param array<string,mixed> $entry     Dictionary entry.
	 * @param int                 $term_id   Term ID.
	 * @param string              $block_key Containing block identity (getNodePath).
	 * @return string|null
	 */
	private function first_only_key( $entry, $term_id, $block_key ) {
		if ( null === $this->first_only_scope ) {
			return ! empty( $entry['settings']['first_only'] ) ? (string) $term_id : null;
		}
		if ( 'none' === $this->first_only_scope ) {
			return null;
		}
		if ( 'paragraph' === $this->first_only_scope ) {
			return $term_id . '@' . $block_key;
		}
		return (string) $term_id; // 'post'
	}

	/**
	 * Find the leftmost valid dictionary match at or after $cursor in $s.
	 *
	 * **最左一致**を採用し、同じ開始位置で複数一致するときは**最長一致**を優先する
	 * （辞書は長さ降順）。長い needle を辞書順で先に探して最初に見つかった位置へ飛ぶと、
	 * 本文中でより手前にある短い needle を取りこぼすため、全 needle を走査して最も左で
	 * 始まる一致を選ぶ。開始位置が cursor に達した時点で確定（それより左は無い）。
	 *
	 * @param Text_Index                      $index   Index of the text node.
	 * @param array<int,array<string,mixed>>  $sorted  Sorted dictionary entries (長さ降順)。
	 * @param int                             $cursor  Char offset to search from.
	 * @param array<int,int|false>            $next_ok Per entry, the first valid match at or after an earlier cursor.
	 * @return array{start:int,end:int,entry:array}|null
	 */
	private function best_match_at( Text_Index $index, $sorted, $cursor, array &$next_ok ) {
		$best = null;
		foreach ( $sorted as $i => $entry ) {
			$min = $entry['is_alnum'] ? (int) $this->preset['min_length_alnum'] : (int) $this->preset['min_length_jp'];
			if ( $entry['length'] < $min ) {
				continue;
			}
			// $next_ok は同じテキストノードの中だけで使う（cursor が戻らないので、cursor 以降の値ならそのまま使える）。
			if ( ! isset( $next_ok[ $i ] ) || ( false !== $next_ok[ $i ] && $next_ok[ $i ] < $cursor ) ) {
				$next_ok[ $i ] = $this->first_ok_at( $index, $entry, $cursor );
			}
			$pos = $next_ok[ $i ];
			if ( false === $pos ) {
				continue;
			}
			$end = $pos + $entry['length'];
			// 最も左で始まる一致を採用。同じ開始位置なら最長一致（辞書順で先＝長い）を優先。
			if ( null === $best || $pos < $best['start']
				|| ( $pos === $best['start'] && $entry['length'] > $best['entry']['length'] ) ) {
				$best = [
					'start' => $pos,
					'end'   => $end,
					'entry' => $entry,
				];
			}
			// cursor ちょうどで始まる一致が見つかれば、それ以上左は無いので確定。
			if ( null !== $best && $best['start'] === $cursor ) {
				break;
			}
		}
		return $best;
	}

	private function first_ok_at( Text_Index $index, array $entry, int $from ): int|false {
		$case_sensitive = ! empty( $entry['settings']['case_sensitive'] );
		while ( true ) {
			$at = $index->find( $entry['needle'], $case_sensitive, $from );
			if ( false === $at ) {
				return false;
			}
			if ( Boundary::ok_in( $index, $at, $at + $entry['length'], $entry['settings'] ) ) {
				return $at;
			}
			$from = $at + 1;
		}
	}

	/**
	 * Collect every descendant text node of $root into a PHP array.
	 *
	 * 走査中の DOM 変更で live NodeList が壊れるのを避けるため、先に配列へ写す。
	 *
	 * @param \DOMDocument $dom  Owning document.
	 * @param \DOMElement  $root Root element.
	 * @return \DOMText[]
	 */
	private function collect_text_nodes( $dom, $root ) {
		$xpath = new \DOMXPath( $dom );
		$nodes = $xpath->query( './/text()', $root );
		$out   = [];
		if ( $nodes ) {
			foreach ( $nodes as $node ) {
				if ( $node instanceof \DOMText && '' !== (string) $node->nodeValue ) {
					$out[] = $node;
				}
			}
		}
		return $out;
	}

	/**
	 * Reason a text node's content is excluded from detection, or null.
	 *
	 * 祖先を cam-root まで遡り、除外タグ / 既存 mark / 除外セレクタを判定する。
	 *
	 * @param \DOMText $node Text node.
	 * @return string|null `tag:<name>` / `existing_mark` / `selector` / null
	 */
	private function node_excluded_reason( $node ) {
		$parent = $node->parentNode;
		while ( $parent instanceof \DOMElement ) {
			$tag = strtolower( $parent->tagName );
			if ( 'div' === $tag && 'cam-root' === $parent->getAttribute( 'id' ) ) {
				break;
			}
			if ( in_array( $tag, $this->excluded_tags, true ) ) {
				return 'tag:' . $tag;
			}
			if ( 'span' === $tag && $this->has_class( $parent, $this->mark_class ) ) {
				return 'existing_mark';
			}
			if ( $this->selector_hit( $parent ) ) {
				return 'selector';
			}
			$parent = $parent->parentNode;
		}
		return null;
	}

	/**
	 * Whether an element carries a given class token.
	 *
	 * @param \DOMElement $el    Element.
	 * @param string      $class Class name.
	 * @return bool
	 */
	private function has_class( $el, $class ) {
		return false !== strpos( ' ' . trim( (string) $el->getAttribute( 'class' ) ) . ' ', ' ' . $class . ' ' );
	}

	/**
	 * Whether an element matches any configured simple exclude selector.
	 *
	 * `.class` → class, `#id` → id, `tag` → tag name.
	 *
	 * @param \DOMElement $el Element.
	 * @return bool
	 */
	private function selector_hit( $el ) {
		if ( empty( $this->exclude_selectors ) ) {
			return false;
		}
		$tag     = strtolower( $el->tagName );
		$id      = (string) $el->getAttribute( 'id' );
		$classes = preg_split( '/\s+/', trim( (string) $el->getAttribute( 'class' ) ) );
		foreach ( $this->exclude_selectors as $sel ) {
			$sel = trim( (string) $sel );
			if ( '' === $sel ) {
				continue;
			}
			$prefix = $sel[0];
			if ( '.' === $prefix ) {
				// 本体が空（'.' や '. '）の場合 in_array('', ...) が classless 要素に
				// 誤マッチして全要素を黙って除外してしまうため、空本体は no-op にする。
				$name = substr( $sel, 1 );
				if ( '' !== $name && in_array( $name, $classes, true ) ) {
					return true;
				}
			} elseif ( '#' === $prefix ) {
				$name = substr( $sel, 1 );
				if ( '' !== $name && '' !== $id && $id === $name ) {
					return true;
				}
			} elseif ( $tag === strtolower( $sel ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Nearest block-level ancestor (mirrors Annotation_Box_Renderer::containing_block).
	 *
	 * @param \DOMText $node Text node.
	 * @return \DOMElement|null
	 */
	private function containing_block( $node ) {
		$blocks = self::BLOCK_TAGS;
		$parent = $node->parentNode;
		$top    = null;
		while ( $parent instanceof \DOMElement ) {
			if ( 'div' === strtolower( $parent->tagName ) && 'cam-root' === $parent->getAttribute( 'id' ) ) {
				break;
			}
			if ( in_array( strtolower( $parent->tagName ), $blocks, true ) ) {
				return $parent;
			}
			$top    = $parent;
			$parent = $parent->parentNode;
		}
		return $top;
	}

	/**
	 * Best-effort block type (wp-block-* class on an ancestor, or tag heuristic).
	 *
	 * 候補表示用の参考情報。確定できなければ null。
	 *
	 * @param \DOMElement|null $block Containing block.
	 * @return string|null
	 */
	private function block_type( $block ) {
		$node = $block;
		while ( $node instanceof \DOMElement ) {
			if ( 'div' === strtolower( $node->tagName ) && 'cam-root' === $node->getAttribute( 'id' ) ) {
				break;
			}
			$class = (string) $node->getAttribute( 'class' );
			if ( '' !== $class && 1 === preg_match( '/\bwp-block-([a-z0-9-]+)\b/', $class, $m ) ) {
				return 'core/' . $m[1];
			}
			$node = $node->parentNode;
		}
		if ( $block instanceof \DOMElement ) {
			$map = [
				'p'          => 'core/paragraph',
				'figure'     => 'core/image',
				'blockquote' => 'core/quote',
				'ul'         => 'core/list',
				'ol'         => 'core/list',
				'table'      => 'core/table',
			];
			$tag = strtolower( $block->tagName );
			if ( isset( $map[ $tag ] ) ) {
				return $map[ $tag ];
			}
		}
		return null;
	}

	/**
	 * Build a candidate row.
	 *
	 * @param Text_Index          $s        Index of the text node.
	 * @param int                 $start    Match start char offset.
	 * @param int                 $end      Match end char offset.
	 * @param array<string,mixed> $entry    Dictionary entry.
	 * @param int                 $position Occurrence number for the term.
	 * @param string|null         $reason   Exclusion reason or null.
	 * @param string|null         $block    Block type.
	 * @return array<string,mixed>
	 */
	private function make_candidate( Text_Index $s, $start, $end, $entry, $position, $reason, $block ) {
		$cb_start = $start - $this->context_len;
		if ( $cb_start < 0 ) {
			$cb_start = 0;
		}
		return [
			'term_id'         => $entry['term_id'],
			'matched_text'    => $s->sub( $start, $end - $start ),
			'format'          => $entry['format'],
			'position'        => $position,
			'context_before'  => $s->sub( $cb_start, $start - $cb_start ),
			'context_after'   => $s->sub( $end, $this->context_len ),
			'excluded_reason' => $reason,
			'block_type'      => $block,
			'confidence'      => $this->confidence( $entry, $s, $start, $end ),
		];
	}

	/**
	 * Heuristic confidence score (0-100, display only — not used for rendering).
	 *
	 * @param array<string,mixed> $entry Dictionary entry.
	 * @param Text_Index          $s     Index of the text node.
	 * @param int                 $start Match start.
	 * @param int                 $end   Match end.
	 * @return int
	 */
	private function confidence( $entry, Text_Index $s, $start, $end ) {
		$score    = 60;
		$before   = $s->char( $start - 1 );
		$after    = $s->char( $end );
		if ( Char_Class::is_break( $before ) && Char_Class::is_break( $after ) ) {
			$score += 15;
		}
		if ( ! empty( $entry['settings']['whole_only'] ) ) {
			$score += 20;
		}
		if ( ! empty( $entry['settings']['boundary_jp'] ) && ! empty( $entry['settings']['boundary_alnum'] ) ) {
			$score += 10;
		}
		if ( $entry['length'] >= 4 ) {
			$score += 5;
		} elseif ( $entry['length'] <= 2 ) {
			$score -= 20;
		}
		if ( $score < 0 ) {
			$score = 0;
		}
		if ( $score > 100 ) {
			$score = 100;
		}
		return $score;
	}

	/**
	 * Replace a text node with [before-text, mark-span, ...] via substring rebuild.
	 *
	 * @param \DOMDocument        $dom     Owning document.
	 * @param \DOMText            $tn      Text node to replace.
	 * @param array<int,array>    $matches Confirmed matches in this node.
	 * @param Text_Index          $full    Index of the text node's value.
	 * @return \DOMElement[] Generated spans.
	 */
	private function wrap_node( $dom, $tn, $matches, Text_Index $full ) {
		$parent = $tn->parentNode;
		if ( ! $parent ) {
			return [];
		}
		usort(
			$matches,
			static function ( $a, $b ) {
				return $a['start'] - $b['start'];
			}
		);

		$frag  = $dom->createDocumentFragment();
		$pos   = 0;
		$spans = [];

		foreach ( $matches as $m ) {
			$before = $full->sub( $pos, $m['start'] - $pos );
			if ( '' !== $before ) {
				$frag->appendChild( $dom->createTextNode( $before ) );
			}
			$mid  = $full->sub( $m['start'], $m['end'] - $m['start'] );
			$span = $dom->createElement( 'span' );
			$span->setAttribute( 'class', $this->mark_class );
			$span->setAttribute( 'data-cam-term', (string) $m['term_id'] );
			if ( '' !== (string) $m['format'] ) {
				$span->setAttribute( 'data-cam-format', (string) $m['format'] );
			}
			$span->appendChild( $dom->createTextNode( $mid ) );
			$frag->appendChild( $span );
			$spans[] = $span;
			$pos     = $m['end'];
		}

		$tail = $full->sub( $pos, $full->length() - $pos );
		if ( '' !== $tail ) {
			$frag->appendChild( $dom->createTextNode( $tail ) );
		}

		$parent->replaceChild( $frag, $tn );
		return $spans;
	}

	/**
	 * Load an HTML fragment into a DOMDocument under a known root node.
	 *
	 * Content_Filter::load_dom() と同方式（エンコーディング保持）。
	 *
	 * @param string $content HTML fragment.
	 * @return \DOMDocument|null
	 */
	private function load_dom( $content ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$dom      = new \DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$wrapped  = '<?xml encoding="utf-8" ?><div id="cam-root">' . $content . '</div>';
		$loaded   = $dom->loadHTML( $wrapped, LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $loaded ? $dom : null;
	}
}
