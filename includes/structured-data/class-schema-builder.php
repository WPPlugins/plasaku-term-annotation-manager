<?php
/**
 * schema.org JSON-LD builder for terms (DefinedTerm / DefinedTermSet).
 *
 * 用語の **公開用投影**（`Term_Rest::term_fields`）だけを入力に、schema.org の
 * `DefinedTerm` / `DefinedTermSet` ノードを組み立てる唯一の生成器。生メタは読まない
 * （内部フィールド非漏洩）。出力は配列で返し、エンコード（`</script>` 脱出封じ含む）は
 * 呼び出し側 `Json_Ld_Emitter` が 1 回だけ行う。
 *
 * 空・無効データは null を返し、空グラフを絶対に作らない（ADR 2026-06-27-structured-data）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\StructuredData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure-ish builder: term projection -> schema.org node arrays.
 */
final class Schema_Builder {

	const CONTEXT = 'https://schema.org';

	/**
	 * Build a DefinedTerm node from a term projection.
	 *
	 * name が空なら null（意味の無いノードを作らない）。description/url/alternateName は
	 * 元が空なら省略する。
	 *
	 * @param array<string,mixed> $fields term_fields() projection.
	 * @param array<string,mixed> $ctx    { set_id?:string, base_url?:string }.
	 * @return array<string,mixed>|null
	 */
	public static function defined_term( $fields, $ctx = [] ) {
		$fields = is_array( $fields ) ? $fields : [];
		$name   = isset( $fields['title'] ) ? trim( wp_strip_all_tags( (string) $fields['title'] ) ) : '';
		if ( '' === $name ) {
			return null;
		}

		$node = [
			'@type' => 'DefinedTerm',
			'@id'   => self::term_at_id( $fields, $ctx ),
			'name'  => $name,
		];

		$desc = self::description( $fields );
		if ( '' !== $desc ) {
			$node['description'] = $desc;
		}

		$url = isset( $fields['url'] ) ? esc_url_raw( (string) $fields['url'] ) : '';
		if ( '' !== $url ) {
			$node['url'] = $url;
		}

		$alts = self::alternate_names( $fields );
		if ( ! empty( $alts ) ) {
			$node['alternateName'] = $alts;
		}

		if ( ! empty( $ctx['set_id'] ) ) {
			$node['inDefinedTermSet'] = [ '@id' => (string) $ctx['set_id'] ];
		}

		$lang = (string) get_bloginfo( 'language' );
		if ( '' !== $lang ) {
			$node['inLanguage'] = $lang;
		}

		return $node;
	}

	/**
	 * Build a lightweight DefinedTermSet node (no hasDefinedTerm).
	 *
	 * 単一投稿の @graph で `inDefinedTermSet` を解決させるためのアンカーノード。
	 *
	 * @param array<string,mixed> $ctx { set_id?:string, set_url?:string, set_name?:string }.
	 * @return array<string,mixed>
	 */
	public static function term_set_node( $ctx = [] ) {
		$ctx     = is_array( $ctx ) ? $ctx : [];
		$set_id  = ! empty( $ctx['set_id'] ) ? (string) $ctx['set_id'] : ( home_url( '/' ) . '#cam-glossary' );
		$default = sprintf(
			/* translators: %s: site name. */
			__( '%s Glossary', 'plasaku-term-annotation-manager' ),
			get_bloginfo( 'name' )
		);
		$name    = ! empty( $ctx['set_name'] ) ? trim( wp_strip_all_tags( (string) $ctx['set_name'] ) ) : $default;

		$node = [
			'@type' => 'DefinedTermSet',
			'@id'   => $set_id,
			'name'  => $name,
		];

		$set_url = ! empty( $ctx['set_url'] ) ? esc_url_raw( (string) $ctx['set_url'] ) : '';
		if ( '' !== $set_url ) {
			$node['url'] = $set_url;
		}

		$lang = (string) get_bloginfo( 'language' );
		if ( '' !== $lang ) {
			$node['inLanguage'] = $lang;
		}

		return $node;
	}

	/**
	 * Build a DefinedTermSet node that lists its terms (hasDefinedTerm).
	 *
	 * 用語集ページ用。有効な用語が 0 件なら null。
	 *
	 * @param array<int,array<string,mixed>> $terms_fields term_fields() projections.
	 * @param array<string,mixed>            $ctx          { set_id?, set_url?, set_name?, base_url? }.
	 * @return array<string,mixed>|null
	 */
	public static function defined_term_set( $terms_fields, $ctx = [] ) {
		$terms_fields = is_array( $terms_fields ) ? $terms_fields : [];
		$ctx          = is_array( $ctx ) ? $ctx : [];
		$set_id       = ! empty( $ctx['set_id'] ) ? (string) $ctx['set_id'] : ( home_url( '/' ) . '#cam-glossary' );

		$term_nodes = [];
		foreach ( $terms_fields as $fields ) {
			$node = self::defined_term(
				$fields,
				[
					'set_id'   => $set_id,
					'base_url' => isset( $ctx['base_url'] ) ? $ctx['base_url'] : '',
				]
			);
			if ( null !== $node ) {
				$term_nodes[] = $node;
			}
		}

		if ( empty( $term_nodes ) ) {
			return null;
		}

		$set                   = self::term_set_node(
			[
				'set_id'   => $set_id,
				'set_url'  => isset( $ctx['set_url'] ) ? $ctx['set_url'] : '',
				'set_name' => isset( $ctx['set_name'] ) ? $ctx['set_name'] : '',
			]
		);
		$set['hasDefinedTerm'] = $term_nodes;
		return $set;
	}

	/**
	 * Wrap nodes into a @context + @graph document, deduped by @id.
	 *
	 * 空なら null（空グラフを出さない）。
	 *
	 * @param array<int,array<string,mixed>> $nodes Node arrays.
	 * @return array<string,mixed>|null
	 */
	public static function graph( $nodes ) {
		$nodes  = is_array( $nodes ) ? $nodes : [];
		$seen   = [];
		$unique = [];
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || empty( $node ) ) {
				continue;
			}
			$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';
			if ( '' !== $id ) {
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
			}
			$unique[] = $node;
		}
		if ( empty( $unique ) ) {
			return null;
		}
		return [
			'@context' => self::CONTEXT,
			'@graph'   => $unique,
		];
	}

	/**
	 * DefinedTerm.description: short_desc を優先し、空なら detail のタグ除去をフォールバック。
	 *
	 * @param array<string,mixed> $fields Projection.
	 * @return string
	 */
	private static function description( $fields ) {
		$short = isset( $fields['desc'] ) ? trim( wp_strip_all_tags( (string) $fields['desc'] ) ) : '';
		if ( '' !== $short ) {
			return $short;
		}
		return isset( $fields['detail'] ) ? trim( wp_strip_all_tags( (string) $fields['detail'] ) ) : '';
	}

	/**
	 * DefinedTerm.alternateName: 別名（改行文字列）を分割・タグ除去・重複除去した配列。
	 *
	 * @param array<string,mixed> $fields Projection.
	 * @return string[]
	 */
	private static function alternate_names( $fields ) {
		$raw = isset( $fields['aliases'] ) ? (string) $fields['aliases'] : '';
		if ( '' === trim( $raw ) ) {
			return [];
		}
		$out  = [];
		$seen = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( wp_strip_all_tags( (string) $line ) );
			if ( '' === $line || isset( $seen[ $line ] ) ) {
				continue;
			}
			$seen[ $line ] = true;
			$out[]         = $line;
		}
		return $out;
	}

	/**
	 * @id for a DefinedTerm node: base_url（投稿/用語集ページ URL）+ #cam-term-{id}。
	 *
	 * @param array<string,mixed> $fields Projection.
	 * @param array<string,mixed> $ctx    Context.
	 * @return string
	 */
	private static function term_at_id( $fields, $ctx ) {
		$base = ! empty( $ctx['base_url'] ) ? (string) $ctx['base_url'] : home_url( '/' );
		$id   = isset( $fields['id'] ) ? (int) $fields['id'] : 0;
		return $base . '#cam-term-' . $id;
	}
}
