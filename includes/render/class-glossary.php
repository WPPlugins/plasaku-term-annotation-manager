<?php
/**
 * Glossary renderer (shortcode + block server render).
 *
 * 登録用語を一覧する用語集を、ショートコード `[plg_cam_glossary]` とブロック `plg-cam/glossary`
 * の 2 面で同じ `render()` から描画する。本文非破壊・ビルド非依存・公開面への内部
 * フィールド非漏洩（TIER1 投影 `Term_Rest::term_fields` のみ消費）を厳守する。
 *
 * ⭐ 自己注釈の回避: ショートコード出力は `the_content` に返り、`Content_Filter`（prio 20）が
 * DOM 走査するため、用語集の `<dt>/<dd>` に注釈が付くおそれがある。コンテナへ
 * `cam-glossary` クラス（`Exclude_Settings::default_selectors()` に登録済み）と
 * `data-cam-skip` を付け、`Extractor` が subtree をスキップするようにする。
 *
 * 構造化データ（DefinedTermSet）は inline でなく `wp_head`（`Json_Ld_Emitter`）から出す
 * （DOM 往復で壊さない・ADR 2026-06-27-glossary）。
 *
 * @package plasaku-term-annotation-manager
 */

namespace ContentAnnotationManager\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ContentAnnotationManager\Plugin;
use ContentAnnotationManager\Template_Settings;
use ContentAnnotationManager\Term_Meta_Box;
use ContentAnnotationManager\Term_Post_Type;
use ContentAnnotationManager\Term_Rest;

/**
 * Renders the term glossary for shortcode and block consumers.
 */
final class Glossary {

	/** Shortcode tag. */
	const SHORTCODE = 'plg_cam_glossary';

	/** Block name (namespace/name)。 */
	const BLOCK = 'plg-cam/glossary';

	/** Container CSS class（自己注釈回避: Exclude_Settings::default_selectors() に登録）。 */
	const CONTAINER_CLASS = 'cam-glossary';

	/** 1 ページに描画する用語数の上限（無言の切り詰め防止のため明示）。 */
	const MAX_TERMS = 500;

	/**
	 * Plugin directory URL（末尾スラッシュ付き）。
	 *
	 * @var string
	 */
	private $dir_url;

	/**
	 * Plugin directory path（末尾スラッシュ無し）。
	 *
	 * @var string
	 */
	private $dir_path;

	/**
	 * Constructor.
	 *
	 * @param string $dir_url  Plugin directory URL.
	 * @param string $dir_path Plugin directory path.
	 */
	public function __construct( $dir_url = '', $dir_path = '' ) {
		$this->dir_url  = (string) $dir_url;
		$this->dir_path = (string) $dir_path;
	}

	/**
	 * Register the shortcode + block (server-rendered, build-less) + editor script.
	 *
	 * ショートコードとブロックは同じ `render()` を共有する。
	 *
	 * @return void
	 */
	public function init() {
		add_shortcode( self::SHORTCODE, [ $this, 'shortcode' ] );
		add_action( 'init', [ $this, 'register_block' ] );
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor_assets' ] );
	}

	/**
	 * Register the dynamic block (block.json metadata + PHP render_callback).
	 *
	 * `save()=>null`（編集 JS 側）でブロック検証ミスマッチを避け、サーバ描画に集約する。
	 *
	 * @return void
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$dir = $this->dir_path . '/blocks/glossary';
		if ( ! is_readable( $dir . '/block.json' ) ) {
			return;
		}
		register_block_type(
			$dir,
			[ 'render_callback' => [ self::class, 'render_block' ] ]
		);
	}

	/**
	 * Block render callback. ServerSideRender からも来るため render() で全属性を再検証する。
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::render( is_array( $attributes ) ? $attributes : [] );
	}

	/**
	 * Enqueue the build-less editor script for the block (wp.* globals + ServerSideRender).
	 *
	 * block.json には editorScript を持たせず、手動 enqueue に一本化する（二重登録回避）。
	 *
	 * @return void
	 */
	public function enqueue_editor_assets() {
		$rel = 'assets/js/cam-glossary-editor.js';
		$abs = $this->dir_path . '/' . $rel;
		if ( ! is_readable( $abs ) ) {
			return;
		}
		$handle = 'plg_cam_glossary-editor';
		wp_enqueue_script(
			$handle,
			$this->dir_url . $rel,
			[ 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ],
			Plugin::version(),
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			// 消すと言語パックの JS の訳が読まれない（WP は呼んだハンドルにだけ読む）。
			wp_set_script_translations( $handle, 'plasaku-term-annotation-manager' );
		}
	}

	/**
	 * Shortcode handler. Returns a string (echo しない＝本文非破壊).
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		return self::render( is_array( $atts ) ? $atts : [] );
	}

	/**
	 * Render the glossary to an HTML string.
	 *
	 * @param array<string,mixed> $atts Raw attributes (shortcode / block).
	 * @return string
	 */
	public static function render( $atts ) {
		// 用語集だけのページ（他に注釈マークが無い）では Content_Filter が front CSS を
		// enqueue しないため、用語集自身がフロントスタイルを読み込む。
		self::enqueue_front_style();

		$opts  = self::sanitize_atts( $atts );
		$items = self::collect( $opts );

		$classes = self::CONTAINER_CLASS
			. ' ' . self::CONTAINER_CLASS . '--cols-' . (int) $opts['columns']
			. ' ' . self::CONTAINER_CLASS . '--sort-' . $opts['sort'];

		$html  = '<div class="' . esc_attr( $classes ) . '" data-cam-skip="1">';

		if ( $opts['truncated'] ) {
			$html .= '<p class="cam-glossary__notice">'
				. esc_html(
					sprintf(
						/* translators: 1: max number of glossary terms allowed; 2: number of terms actually shown (same value). */
						__( 'The number of terms exceeds the display limit (%1$d). Only the first %2$d terms are shown.', 'plasaku-term-annotation-manager' ),
						self::MAX_TERMS,
						self::MAX_TERMS
					)
				)
				. '</p>';
		}

		if ( empty( $items['list'] ) ) {
			$html .= '<p class="cam-glossary__empty">' . esc_html__( 'There are no terms to display.', 'plasaku-term-annotation-manager' ) . '</p>';
			$html .= '</div>';
			return $html;
		}

		$html .= '<dl class="cam-glossary__list">';
		foreach ( $items['list'] as $it ) {
			$html .= self::render_item( $it, $opts );
		}
		$html .= '</dl></div>';

		return $html;
	}

	/**
	 * Public-projection list for the glossary structured data set (all gated terms).
	 *
	 * `Json_Ld_Emitter` が用語集ページの DefinedTermSet を組むために使う。TIER1 投影のみ。
	 *
	 * @param array<string,mixed> $atts Optional attributes (status/category filter).
	 * @return array<int,array<string,mixed>>
	 */
	public static function public_term_fields( $atts = [] ) {
		$opts  = self::sanitize_atts( is_array( $atts ) ? $atts : [] );
		$items = self::collect( $opts );
		return $items['list'];
	}

	/**
	 * Enqueue the front stylesheet (+ template CSS vars) when rendering on the front-end.
	 *
	 * 未登録（管理画面）なら no-op。既に enqueue 済み（Content_Filter 等）
	 * なら何もしない＝インライン変数の二重付与を避ける。
	 *
	 * @return void
	 */
	private static function enqueue_front_style() {
		$handle = 'plg_cam_front';
		if ( ! function_exists( 'wp_style_is' ) || ! wp_style_is( $handle, 'registered' ) ) {
			return;
		}
		if ( wp_style_is( $handle, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, Template_Settings::css_vars() );
	}

	/**
	 * Validate + normalize attributes（すべてサーバ検証・ServerSideRender 経由も同じ）。
	 *
	 * @param array<string,mixed> $atts Raw attributes.
	 * @return array<string,mixed>
	 */
	public static function sanitize_atts( $atts ) {
		$atts = is_array( $atts ) ? $atts : [];

		$sort = isset( $atts['sort'] ) ? sanitize_key( (string) $atts['sort'] ) : 'kana';
		if ( ! in_array( $sort, [ 'kana', 'category', 'title' ], true ) ) {
			$sort = 'kana';
		}

		$format = isset( $atts['format'] ) ? sanitize_key( (string) $atts['format'] ) : 'short';
		if ( ! in_array( $format, [ 'short', 'detail', 'both' ], true ) ) {
			$format = 'short';
		}

		$status = isset( $atts['status'] ) ? sanitize_key( (string) $atts['status'] ) : 'all';
		if ( ! in_array( $status, [ 'all', 'published' ], true ) ) {
			$status = 'all';
		}

		$columns = isset( $atts['columns'] ) ? (int) $atts['columns'] : 1;
		$columns = max( 1, min( 4, $columns ) );

		$heading_level = isset( $atts['heading_level'] ) ? (int) $atts['heading_level'] : 2;
		$heading_level = max( 2, min( 6, $heading_level ) );

		// category: 数値なら term_id、それ以外は slug を plg_cam_term_category 限定で解決。
		$category_id  = 0;
		$category_raw = isset( $atts['category'] ) ? trim( (string) $atts['category'] ) : '';
		if ( '' !== $category_raw ) {
			if ( ctype_digit( $category_raw ) ) {
				$category_id = absint( $category_raw );
			} else {
				$term = get_term_by( 'slug', sanitize_title( $category_raw ), Term_Post_Type::TAXONOMY );
				if ( $term && ! is_wp_error( $term ) ) {
					$category_id = (int) $term->term_id;
				}
			}
		}

		return [
			'sort'          => $sort,
			'format'        => $format,
			'status'        => $status,
			'columns'       => $columns,
			'heading_level' => $heading_level,
			'category_id'   => $category_id,
			'truncated'     => false,
		];
	}

	/**
	 * Collect projected term fields via a single primed WP_Query.
	 *
	 * @param array<string,mixed> $opts Sanitized options (mutated: truncated flag).
	 * @return array{list:array<int,array<string,mixed>>}
	 */
	private static function collect( &$opts ) {
		$args = [
			'post_type'              => Term_Post_Type::SLUG,
			'post_status'            => 'publish',
			'has_password'           => false,
			// 超過検知のため上限 +1 件まで取得（true total は no_found_rows のため持たない）。
			'posts_per_page'         => self::MAX_TERMS + 1,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
		];
		if ( (int) $opts['category_id'] > 0 ) {
			$args['tax_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[
					'taxonomy' => Term_Post_Type::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => (int) $opts['category_id'],
				],
			];
		}

		$query = new \WP_Query( $args );
		$posts = $query->posts;

		if ( count( $posts ) > self::MAX_TERMS ) {
			$opts['truncated'] = true;
			$posts             = array_slice( $posts, 0, self::MAX_TERMS );
		}

		$list = [];
		foreach ( $posts as $post ) {
			$fields = Term_Rest::term_fields( $post->ID ); // publish+enabled ゲート。
			if ( null === $fields ) {
				continue;
			}
			// 用語集掲載トグル（既定 ON）。明示 OFF のときだけ一覧から除外する。
			$in_glossary = get_post_meta( $post->ID, Term_Meta_Box::META_IN_GLOSSARY, true );
			if ( '' !== $in_glossary && ! (bool) $in_glossary ) {
				continue;
			}
			if ( 'published' === $opts['status'] ) {
				$st = (string) get_post_meta( $post->ID, Term_Meta_Box::META_STATUS, true );
				if ( Term_Meta_Box::STATUS_PUBLISHED !== $st ) {
					continue;
				}
			}

			// category は用語集の文脈でのみ遅延解決（term_fields のホットパスには載せない）。
			$fields['categories'] = self::term_categories( $post->ID );

			// ソートキーを前計算（reading 優先・欠落は title でタイブレーク）。
			$reading             = (string) $fields['reading'];
			$fields['sort_key']  = '' !== trim( $reading ) ? $reading : (string) $fields['title'];
			$fields['cat_sort']  = isset( $fields['categories'][0] ) ? (string) $fields['categories'][0]['name'] : '';

			$list[] = $fields;
		}

		self::sort_items( $list, $opts['sort'] );

		return [ 'list' => $list ];
	}

	/**
	 * Lazy-resolve a term's categories (id + name) in the glossary context.
	 *
	 * @param int $post_id Term post ID.
	 * @return array<int,array{id:int,name:string}>
	 */
	private static function term_categories( $post_id ) {
		$terms = wp_get_object_terms( (int) $post_id, Term_Post_Type::TAXONOMY );
		$out   = [];
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$out[] = [
					'id'   => (int) $term->term_id,
					'name' => (string) $term->name,
				];
			}
		}
		return $out;
	}

	/**
	 * Sort the collected items in place.
	 *
	 * 50 音は Collator('ja')、無ければ strcmp。category は カテゴリー名 → 読みの二段。
	 *
	 * @param array<int,array<string,mixed>> $list List (by reference).
	 * @param string                         $sort kana|category|title.
	 * @return void
	 */
	private static function sort_items( &$list, $sort ) {
		$collator = class_exists( '\Collator' ) ? collator_create( 'ja' ) : null;

		$compare = static function ( $x, $y ) use ( $collator ) {
			if ( $collator instanceof \Collator ) {
				$r = $collator->compare( (string) $x, (string) $y );
				if ( false !== $r ) {
					return (int) $r;
				}
			}
			return strcmp( (string) $x, (string) $y );
		};

		usort(
			$list,
			static function ( $a, $b ) use ( $sort, $compare ) {
				if ( 'category' === $sort ) {
					$c = $compare( $a['cat_sort'], $b['cat_sort'] );
					if ( 0 !== $c ) {
						return $c;
					}
				}
				if ( 'title' === $sort ) {
					$c = $compare( (string) $a['title'], (string) $b['title'] );
					if ( 0 !== $c ) {
						return $c;
					}
					return 0;
				}
				// kana / category の二段目: 読み（欠落は title）。
				$c = $compare( (string) $a['sort_key'], (string) $b['sort_key'] );
				if ( 0 !== $c ) {
					return $c;
				}
				return $compare( (string) $a['title'], (string) $b['title'] );
			}
		);
	}

	/**
	 * Render a single glossary entry (`<div><dt>…</dt><dd>…</dd></div>`).
	 *
	 * @param array<string,mixed> $it   Projected term fields (+categories).
	 * @param array<string,mixed> $opts Sanitized options.
	 * @return string
	 */
	private static function render_item( $it, $opts ) {
		$id   = (int) $it['id'];
		$html = '<div class="cam-glossary__item" id="cam-term-' . $id . '" tabindex="-1">';

		$html .= '<dt class="cam-glossary__term">';
		$html .= '<span class="cam-glossary__name">' . esc_html( (string) $it['title'] ) . '</span>';
		$reading = (string) $it['reading'];
		if ( '' !== trim( $reading ) ) {
			$html .= ' <span class="cam-glossary__reading">' . esc_html( $reading ) . '</span>';
		}
		if ( ! empty( $it['categories'] ) ) {
			$html .= '<span class="cam-glossary__cats">';
			foreach ( $it['categories'] as $cat ) {
				$html .= '<span class="cam-glossary__cat">' . esc_html( (string) $cat['name'] ) . '</span>';
			}
			$html .= '</span>';
		}
		$html .= '</dt>';

		$html .= '<dd class="cam-glossary__desc">';
		$format = (string) $opts['format'];
		if ( 'short' === $format || 'both' === $format ) {
			$short = (string) $it['desc'];
			if ( '' !== trim( $short ) ) {
				$html .= '<p class="cam-glossary__short">' . esc_html( $short ) . '</p>';
			}
		}
		if ( 'detail' === $format || 'both' === $format ) {
			$detail = (string) $it['detail'];
			if ( '' !== trim( $detail ) ) {
				$html .= '<div class="cam-glossary__detail">' . wp_kses_post( $detail ) . '</div>';
			}
		}
		$url = (string) $it['url'];
		if ( '' !== trim( $url ) ) {
			$safe = esc_url( $url );
			if ( '' !== $safe ) {
				$html .= '<a class="cam-glossary__link" href="' . $safe . '" rel="noopener">'
					. esc_html__( 'Learn more', 'plasaku-term-annotation-manager' ) . '</a>';
			}
		}
		$html .= '</dd>';

		$html .= '</div>';
		return $html;
	}
}
