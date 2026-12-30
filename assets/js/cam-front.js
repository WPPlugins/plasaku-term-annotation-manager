/**
 * Plasaku Term Annotation Manager - front interactions
 *
 * ツールチップのタップ対応とキーボード操作の補助。ホバー/フォーカス表示は CSS が
 * 担い、JS はタップ開閉と Escape クローズだけを担当する（progressive enhancement）。
 * 依存なし・IIFE・document 委譲リスナで、後から差し込まれる要素にも追従する。
 */
( function () {
	'use strict';

	const OPEN_CLASS = 'is-open';

	function closeAll( except ) {
		const open = document.querySelectorAll( '.cam-anno--tooltip.' + OPEN_CLASS );
		for ( let i = 0; i < open.length; i++ ) {
			if ( open[ i ] !== except ) {
				open[ i ].classList.remove( OPEN_CLASS );
			}
		}
	}

	document.addEventListener( 'click', function ( e ) {
		const trigger = e.target.closest ? e.target.closest( '.cam-anno--tooltip' ) : null;

		// ツールチップ外のクリックはすべて閉じる。
		if ( ! trigger ) {
			closeAll( null );
			return;
		}

		// tooltip 内のリンククリックはそのまま通す。
		if ( e.target.closest( '.cam-tip' ) ) {
			return;
		}

		e.preventDefault();
		const willOpen = ! trigger.classList.contains( OPEN_CLASS );
		closeAll( trigger );
		trigger.classList.toggle( OPEN_CLASS, willOpen );
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeAll( null );
		}
	} );

	// 脚注の行き来（本文→脚注 / 脚注→本文）は、既定の上端ジャンプではなく対象が
	// 画面の中央あたりに来るようスクロールさせる。JS 無効時は素のアンカー動作にフォールバック。
	const FN_LINK = '.cam-fn-ref a, .cam-footnotes__back';
	const prefersReducedMotion =
		window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	function targetFromHash( href ) {
		if ( ! href || '#' !== href.charAt( 0 ) || href.length < 2 ) {
			return null;
		}
		try {
			return document.getElementById( decodeURIComponent( href.slice( 1 ) ) );
		} catch ( err ) {
			return null;
		}
	}

	// li など元々フォーカスできない対象だけ tabindex を補う（アンカー等の tab 順は保つ）。
	function ensureFocusable( el ) {
		if ( el.hasAttribute( 'tabindex' ) ) {
			return;
		}
		if ( /^(?:a|button|input|select|textarea)$/i.test( el.tagName ) ) {
			return;
		}
		el.setAttribute( 'tabindex', '-1' );
	}

	// キャプチャフェーズで受ける。テーマ側が a[href^="#"] に独自のスムーススクロール
	// （ヘッダーオフセット付きの上端寄せ）を仕込んでいることがあり、それに上書きされて
	// 中央にならないため、stopImmediatePropagation でテーマのハンドラを止めて主導権を握る。
	document.addEventListener(
		'click',
		function ( e ) {
			const link = e.target.closest ? e.target.closest( FN_LINK ) : null;
			if ( ! link ) {
				return;
			}

			const target = targetFromHash( link.getAttribute( 'href' ) );
			if ( ! target ) {
				return;
			}

			e.preventDefault();
			e.stopImmediatePropagation();
			target.scrollIntoView( {
				behavior: prefersReducedMotion ? 'auto' : 'smooth',
				block: 'center',
			} );

			// URL のフラグメントは同期させつつ（共有・履歴戻る用）、上端への再ジャンプは避ける。
			if ( window.history && window.history.pushState ) {
				window.history.pushState( null, '', link.getAttribute( 'href' ) );
			}

			// キーボード / 支援技術のために、対象へフォーカスも移す（スクロールは再発火させない）。
			ensureFocusable( target );
			target.focus( { preventScroll: true } );
		},
		true
	);
} )();
