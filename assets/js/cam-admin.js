/* Plasaku Term Annotation Manager - admin scripts */

( function () {
	'use strict';

	/* --- 設定画面: カラースウォッチ ⇆ hex テキストの双方向同期（jcm 方式）--- */
	const pairs = document.querySelectorAll( '.cam-color' );
	if ( ! pairs.length ) {
		return;
	}
	const HEX = /^#[0-9a-fA-F]{6}$/;
	pairs.forEach( function ( pair ) {
		const swatch = pair.querySelector( 'input[type="color"]' );
		const hex = pair.querySelector( 'input[type="text"]' );
		if ( ! swatch || ! hex ) {
			return;
		}
		// 初期整合: 保存済み hex が有効ならスウォッチへ反映しておく。
		if ( HEX.test( hex.value.trim() ) ) {
			swatch.value = hex.value.trim();
		}
		swatch.addEventListener( 'input', function () {
			hex.value = swatch.value;
		} );
		hex.addEventListener( 'input', function () {
			const v = hex.value.trim();
			if ( HEX.test( v ) ) {
				swatch.value = v;
			}
		} );
	} );
} )();
