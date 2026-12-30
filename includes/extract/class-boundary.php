<?php
/**
 * Word-boundary check for term matches (pure logic).
 *
 * 検出した一致の前後文字を見て、その位置で用語を切り出してよいかを判定する。
 * 前後文字は **同一テキストノード内のみ** を見る（タグ境界をまたがない＝本文非破壊）。
 * 設定（whole_only / boundary_jp / boundary_alnum）で厳密さを変える。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether a match at [start, end) is bounded acceptably.
 */
final class Boundary {

	/**
	 * 助詞許可（allow_particle）が認める、一致直後の助詞。
	 *
	 * 後続がこれらの助詞で始まるとき、`boundary_jp` の「直後が日本語なら除外」を免除する
	 * （用語の後ろが助詞なら独立した語と見なせるため）。出典: 設計メモ §2.1。形態素解析はせず
	 * 前方一致のみ見る（順序は結果に影響しない＝いずれか前方一致すれば許可）。
	 *
	 * @var string[]
	 */
	const PARTICLES = [ 'について', 'から', 'まで', 'とは', 'を', 'が', 'は', 'に', 'へ', 'と', 'の', 'で', 'も', 'や' ];

	/** 最長助詞「について」の文字数（先読み窓）。 */
	const PARTICLE_LOOKAHEAD = 4;

	/**
	 * Whether a match is acceptable given the resolved per-term settings.
	 *
	 * @param string             $text     Text node value the match was found in.
	 * @param int                $start    Match start char offset.
	 * @param int                $end      Match end char offset (exclusive).
	 * @param array<string,mixed> $settings Resolved per-term settings (whole_only / boundary_jp / boundary_alnum / allow_particle)。
	 * @return bool
	 */
	public static function ok( $text, $start, $end, $settings ) {
		return self::ok_in( new Text_Index( (string) $text ), (int) $start, (int) $end, (array) $settings );
	}

	public static function ok_in( Text_Index $index, int $start, int $end, array $settings ): bool {
		$before = $index->char( $start - 1 );
		$after  = $index->char( $end );

		// 完全一致のみ: 前後は端 or 非単語文字でなければならない。
		if ( ! empty( $settings['whole_only'] ) ) {
			return Char_Class::is_break( $before ) && Char_Class::is_break( $after );
		}

		// 前後が日本語なら除外。
		if ( ! empty( $settings['boundary_jp'] ) ) {
			if ( '' !== $before && Char_Class::is_japanese( $before ) ) {
				return false;
			}
			if ( '' !== $after && Char_Class::is_japanese( $after ) ) {
				// 助詞許可: 直後が助詞（を/が/は/に…）で始まるなら、後ろが日本語でも除外しない。
				if ( empty( $settings['allow_particle'] ) || ! self::starts_with_particle( $index->sub( $end, self::PARTICLE_LOOKAHEAD ) ) ) {
					return false;
				}
			}
		}

		// 前後が英数字なら除外。
		if ( ! empty( $settings['boundary_alnum'] ) ) {
			if ( '' !== $before && Char_Class::is_alnum( $before ) ) {
				return false;
			}
			if ( '' !== $after && Char_Class::is_alnum( $after ) ) {
				return false;
			}
		}

		// 記号 / 空白 / 句読点 / 括弧 / 端は常に許可。
		return true;
	}

	/**
	 * Whether the text immediately after a match begins with a trailing particle.
	 *
	 * 助詞許可（allow_particle）専用。同一テキストノード内だけを先読みする（タグ境界を
	 * またがない＝本文非破壊）。設計メモ §2.1 の助詞集合の前方一致のみを見る。
	 *
	 * @param string $ahead Text right after the match (up to PARTICLE_LOOKAHEAD chars).
	 * @return bool
	 */
	private static function starts_with_particle( string $ahead ): bool {
		if ( '' === $ahead ) {
			return false;
		}
		foreach ( self::PARTICLES as $particle ) {
			if ( Char_Class::sub( $ahead, 0, Char_Class::len( $particle ) ) === $particle ) {
				return true;
			}
		}
		return false;
	}
}
