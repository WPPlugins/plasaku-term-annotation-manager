<?php

namespace ContentAnnotationManager\Extract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Page_View {

	// WP の generate_postdata() と get_the_content() を写す。ずれると、本文へ適用が個別の投稿のページに出ない所を初出にする。
	public static function single( string $content ): array {
		$pages = [ $content ];
		if ( false !== strpos( $content, '<!--nextpage-->' ) ) {
			$split = str_replace( "\n<!--nextpage-->\n", '<!--nextpage-->', $content );
			$split = str_replace( "\n<!--nextpage-->", '<!--nextpage-->', $split );
			$split = str_replace( "<!--nextpage-->\n", '<!--nextpage-->', $split );
			$split = str_replace( [ '<!-- wp:nextpage -->', '<!-- /wp:nextpage -->' ], '', $split );
			if ( 0 === strpos( $split, '<!--nextpage-->' ) ) {
				$split = substr( $split, strlen( '<!--nextpage-->' ) );
			}
			$pages = explode( '<!--nextpage-->', $split );
		}
		if ( false !== strpos( $content, '<!--noteaser-->' ) && preg_match( '/<!--more(.*?)?-->/', $pages[0], $m ) ) {
			$first    = preg_replace( '/<!-- \/?wp:more(.*?) -->/', '', $pages[0] );
			$parts    = explode( $m[0], $first, 2 );
			$pages[0] = $parts[1] ?? '';
		}
		return $pages;
	}
}
