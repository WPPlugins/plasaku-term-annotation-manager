/**
 * Plasaku Term Annotation Manager — term admin (vanilla).
 *
 * 用語を 1 画面で追加・編集・削除する 2 ペイン UI。React / wp.components は使わず、
 * サーバ描画済みの HTML（Term_Admin_Page::render）を素の DOM 操作で動かす
 * （drop-react-admin ADR 2026-06-21、japan-clickable-map と同方針）。
 * データ取得・保存は REST (plg-cam/v1/admin/...) を fetch + X-WP-Nonce で呼ぶ。
 *
 * 方針: vanilla / IIFE / 依存無し / 二重 init ガード。
 */
( function () {
	'use strict';

	if ( window.__plgCamTermAdminInit ) {
		return;
	}
	window.__plgCamTermAdminInit = true;

	const __      = wp.i18n.__;
	const _n      = wp.i18n._n;
	const sprintf = wp.i18n.sprintf;

	const cfg  = window.plgCamTermAdmin || {};
	const root = document.getElementById( 'cam-term-admin' );
	if ( ! root ) {
		return;
	}

	const FORMATS = cfg.formats || {};

	/* ---- state ---- */
	let list      = [];
	let cats      = [];
	let current   = null; // 編集中の用語（{id:0,...} は新規）
	let search    = '';
	let filterCat = '';
	let page      = 1;
	let pages     = 1;
	let total     = 0; // 絞り込みに合う用語の数（ほかのページの分も含む）
	let listSeq   = 0;
	let dirty     = false; // フォームに未保存の変更があるか
	const selected = new Set(); // 一斉操作で選択中の用語 id

	/* ---- element refs ---- */
	const $ = function ( sel ) { return root.querySelector( sel ); };
	const els = {
		notice:     $( '[data-role="notice"]' ),
		tabsNav:    $( '.cam-tabs__nav' ),
		newBtn:     $( '[data-action="new"]' ),
		search:     $( '[data-role="search"]' ),
		catFilter:  $( '[data-role="catfilter"]' ),
		bulkBar:    $( '[data-role="bulkbar"]' ),
		bulkCount:  $( '[data-role="bulk-count"]' ),
		bulkCat:    $( '[data-role="bulk-cat"]' ),
		bulkFormat: $( '[data-role="bulk-format"]' ),
		bulkClear:  $( '[data-role="bulk-clear"]' ),
		selectAll:  $( '[data-role="select-all"]' ),
		listTotal:  $( '[data-role="list-total"]' ),
		listEl:     $( '[data-role="list"]' ),
		pager:      $( '[data-role="pager"]' ),
		pagePrev:   $( '[data-role="page-prev"]' ),
		pageNext:   $( '[data-role="page-next"]' ),
		pageStatus: $( '[data-role="page-status"]' ),
		form:       $( '[data-role="form"]' ),
		empty:      $( '[data-role="empty"]' ),
		seg:        $( '[data-field="default_format"]' ),
		enabled:    $( '[data-field="enabled"]' ),
		enabledLbl: $( '[data-role="enabled-label"]' ),
		inGlossary:    $( '[data-field="in_glossary"]' ),
		inGlossaryLbl: $( '[data-role="in-glossary-label"]' ),
		deleteBtn:  $( '[data-action="delete"]' ),
		tokenList:  $( '[data-role="token-list"]' ),
		tokenInput: $( '[data-role="token-input"]' ),
		tokenSug:   $( '[data-role="token-suggest"]' ),
		catList:    $( '[data-role="cat-list"]' ),
		catNew:     $( '[data-role="cat-new"]' )
	};

	/* ---- REST helper ---- */
	function restWithHeaders( url, opts ) {
		opts = opts || {};
		const init = {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce }
		};
		if ( undefined !== opts.body ) {
			init.headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify( opts.body );
		}
		return fetch( url, init ).then( function ( r ) {
			return r.text().then( function ( t ) {
				const data = t ? JSON.parse( t ) : null;
				if ( ! r.ok ) { throw ( data || { message: '' } ); }
				return { data: data, headers: r.headers };
			} );
		} );
	}

	function rest( url, opts ) {
		return restWithHeaders( url, opts ).then( function ( res ) { return res.data; } );
	}

	function headerInt( headers, name, fallback ) {
		const n = parseInt( headers.get( name ), 10 );
		return isNaN( n ) ? fallback : n;
	}

	function errMsg( e, fallback ) {
		return ( e && e.message ) ? e.message : fallback;
	}

	/* ---- notice ---- */
	function notice( type, message ) {
		els.notice.textContent = message;
		els.notice.className = 'cam-term-admin__notice is-' + type;
		els.notice.hidden = false;
		if ( els.notice.scrollIntoView ) {
			els.notice.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	}
	function clearNotice() {
		els.notice.hidden = true;
		els.notice.textContent = '';
	}

	/* ---- 未保存変更（dirty）の管理 ---- */
	function markDirty() { dirty = true; }
	function clearDirty() { dirty = false; }
	// 変更が失われ得る操作の前に確認する。破棄してよければ true。
	function confirmDiscard() {
		return ! dirty || window.confirm( __( 'You have unsaved changes. Are you sure you want to discard them?', 'plasaku-term-annotation-manager' ) );
	}

	/* ---- small DOM helpers ---- */
	function eln( tag, cls, text ) {
		const n = document.createElement( tag );
		if ( cls ) { n.className = cls; }
		if ( undefined !== text && null !== text ) { n.textContent = text; }
		return n;
	}
	function chip( cls, text ) {
		return eln( 'span', 'cam-chip ' + cls, text );
	}
	function catName( id ) {
		for ( let i = 0; i < cats.length; i++ ) {
			if ( cats[ i ].id === id ) { return cats[ i ].name; }
		}
		return '';
	}

	/* ==========================================================================
	   一覧（左ペイン）
	   ========================================================================== */
	function loadList( toPage ) {
		const want = toPage || page;
		const qs = [ 'page=' + want ];
		if ( search ) { qs.push( 'search=' + encodeURIComponent( search ) ); }
		if ( filterCat ) { qs.push( 'category=' + encodeURIComponent( filterCat ) ); }
		// パーマリンクが「基本」のサイトでは、REST の URL に ? が入っている.
		const url = cfg.restTerms + ( cfg.restTerms.indexOf( '?' ) === -1 ? '?' : '&' ) + qs.join( '&' );
		const seq = ++listSeq;
		return restWithHeaders( url )
			.then( function ( res ) {
				// 後から送った読み込みがあれば捨てる（遅れて届いた前の絞り込みの一覧で上書きしない）.
				if ( seq !== listSeq ) { return; }
				list  = res.data || [];
				total = headerInt( res.headers, 'X-WP-Total', list.length );
				pages = Math.max( 1, headerInt( res.headers, 'X-WP-TotalPages', 1 ) );
				page  = Math.min( want, pages );
				renderList();
			} )
			.catch( function () {
				if ( seq !== listSeq ) { return; }
				notice( 'error', __( 'Failed to load the list.', 'plasaku-term-annotation-manager' ) );
			} );
	}

	function loadFirstPage() {
		return loadList( 1 );
	}

	function movePage( delta, button, other ) {
		loadList( page + delta ).then( function () {
			els.listEl.scrollTop = 0;
			// 端のページで押したボタンが無効になると、キーボードのフォーカスが失われる.
			if ( button.disabled && ! other.disabled ) { other.focus(); }
		} );
	}

	function renderPager() {
		els.pager.hidden = pages < 2;
		els.pagePrev.disabled = page <= 1;
		els.pageNext.disabled = page >= pages;
		/* translators: 1: current page number, 2: total number of pages. */
		els.pageStatus.textContent = pages < 2 ? '' : sprintf( __( 'Page %1$d of %2$d', 'plasaku-term-annotation-manager' ), page, pages );
	}

	function renderList() {
		// 検索/絞り込み/ページの移動で一覧から消えた用語は選択集合からも外す。
		pruneSelection();
		renderPager();

		els.listEl.textContent = '';
		if ( ! list.length ) {
			els.listEl.appendChild( eln( 'li', 'cam-term-empty', __( 'No terms found.', 'plasaku-term-annotation-manager' ) ) );
			updateBulk();
			return;
		}

		list.forEach( function ( item ) {
			const li = eln( 'li', 'cam-term-row' + ( current && current.id === item.id ? ' is-active' : '' ) );
			li.setAttribute( 'data-id', String( item.id ) );

			// 選択チェックボックス（行クリック＝編集とは独立）。
			const check = eln( 'span', 'cam-term-row__check' );
			const cb = document.createElement( 'input' );
			cb.type = 'checkbox';
			cb.className = 'cam-term-row__check-input';
			cb.checked = selected.has( item.id );
			/* translators: %s: term name. */
			cb.setAttribute( 'aria-label', sprintf( __( 'Select %s', 'plasaku-term-annotation-manager' ), item.title || __( '(no title)', 'plasaku-term-annotation-manager' ) ) );
			cb.addEventListener( 'change', function () { setSelected( item.id, cb.checked ); } );
			check.appendChild( cb );
			li.appendChild( check );

			const btn = eln( 'button', 'cam-term-row__main' );
			btn.type = 'button';
			btn.addEventListener( 'click', function () { edit( item ); } );
			btn.appendChild( eln( 'span', 'cam-term-row__title', item.title || __( '(no title)', 'plasaku-term-annotation-manager' ) ) );

			const chips = eln( 'span', 'cam-term-row__chips' );
			chips.appendChild( chip( 'cam-chip--fmt cam-chip--fmt-' + item.default_format, FORMATS[ item.default_format ] || item.default_format ) );
			( item.categories || [] ).forEach( function ( id ) {
				const n = catName( id );
				if ( n ) { chips.appendChild( chip( 'cam-chip--cat', n ) ); }
			} );
			btn.appendChild( chips );
			li.appendChild( btn );

			li.appendChild( buildSwitch( {
				checked: !! item.enabled,
				small: true,
				label: __( 'Enabled', 'plasaku-term-annotation-manager' ),
				cls: 'cam-term-row__toggle',
				onChange: function () { toggleEnabled( item ); }
			} ) );

			els.listEl.appendChild( li );
		} );

		updateBulk();
	}

	/* ==========================================================================
	   選択（一斉操作）
	   ========================================================================== */
	function setSelected( id, on ) {
		if ( on ) { selected.add( id ); } else { selected.delete( id ); }
		updateBulk();
	}
	function clearSelection() {
		selected.clear();
		updateBulk();
		syncRowChecks();
	}
	function toggleSelectAll( on ) {
		if ( on ) { list.forEach( function ( i ) { selected.add( i.id ); } ); }
		else { selected.clear(); }
		updateBulk();
		syncRowChecks();
	}
	// 一覧に存在しない id を選択から外す（再描画前に呼ぶ）。
	function pruneSelection() {
		const present = {};
		list.forEach( function ( i ) { present[ i.id ] = true; } );
		Array.from( selected ).forEach( function ( id ) {
			if ( ! present[ id ] ) { selected.delete( id ); }
		} );
	}
	// 再描画せずチェックボックスの見た目だけ同期（全選択/選択解除用）。
	function syncRowChecks() {
		Array.prototype.forEach.call( els.listEl.querySelectorAll( '.cam-term-row' ), function ( li ) {
			const cb = li.querySelector( '.cam-term-row__check-input' );
			if ( cb ) { cb.checked = selected.has( parseInt( li.getAttribute( 'data-id' ), 10 ) ); }
		} );
	}
	function updateBulk() {
		const count = selected.size;
		els.bulkBar.hidden = ( 0 === count );
		/* translators: %d: number of selected terms. */
		els.bulkCount.textContent = sprintf( __( '%d selected', 'plasaku-term-annotation-manager' ), count );
		/* translators: %d: number of terms that match the current search and filter, on all pages. */
		els.listTotal.textContent = total ? sprintf( __( '%d total', 'plasaku-term-annotation-manager' ), total ) : '';
		const all = list.length > 0 && count === list.length;
		els.selectAll.checked = all;
		els.selectAll.indeterminate = count > 0 && ! all;
	}

	// 成功メッセージはアクションごとに完結した文を持つ。翻訳済みラベルを
	// 「Applied %s to %d terms.」のような枠に差し込むと、屈折のある言語で訳せず
	// 英語でも非文 (Applied Enable to 3 terms.) になるため。
	const BULK_DONE = {
		enable: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Enabled %d term.', 'Enabled %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		},
		disable: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Disabled %d term.', 'Disabled %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		},
		add_category: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Assigned the category to %d term.', 'Assigned the category to %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		},
		remove_category: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Unassigned the category from %d term.', 'Unassigned the category from %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		},
		set_format: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Changed the display format of %d term.', 'Changed the display format of %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		},
		delete: function ( n ) {
			/* translators: %d: number of terms. */
			return sprintf( _n( 'Deleted %d term.', 'Deleted %d terms.', n, 'plasaku-term-annotation-manager' ), n );
		}
	};
	function bulkAction( action ) {
		const ids = Array.from( selected );
		if ( ! ids.length ) { notice( 'error', __( 'Please select one or more terms.', 'plasaku-term-annotation-manager' ) ); return; }
		const body = { action: action, ids: ids };
		if ( 'add_category' === action || 'remove_category' === action ) {
			const cat = parseInt( els.bulkCat.value, 10 );
			if ( ! cat ) { notice( 'error', __( 'Please select a target category.', 'plasaku-term-annotation-manager' ) ); return; }
			body.category = cat;
		}
		if ( 'set_format' === action ) {
			const fmt = els.bulkFormat.value;
			if ( ! fmt ) { notice( 'error', __( 'Please select a display format to apply.', 'plasaku-term-annotation-manager' ) ); return; }
			body.format = fmt;
		}
		/* translators: %d: number of terms to delete. */
		const confirmTpl = _n( 'Delete %d term? This cannot be undone.', 'Delete %d terms? This cannot be undone.', ids.length, 'plasaku-term-annotation-manager' );
		const confirmDelete = sprintf( confirmTpl, ids.length );
		if ( 'delete' === action && ! window.confirm( confirmDelete ) ) { return; }

		setBulkBusy( true );
		rest( cfg.restTerms + '/bulk', { method: 'POST', body: body } )
			.then( function ( res ) {
				const n = ( res && res.updated ) || 0;
				/* translators: %d: number of terms. */
				const fallbackDone = sprintf( _n( 'Updated %d term.', 'Updated %d terms.', n, 'plasaku-term-annotation-manager' ), n );
				notice( 'success', BULK_DONE[ action ] ? BULK_DONE[ action ]( n ) : fallbackDone );
				// 編集中の用語が削除されたらフォームを閉じる。
				if ( 'delete' === action && current && ids.indexOf( current.id ) !== -1 ) {
					current = null; clearDirty(); showForm( false );
				}
				clearSelection();
				return loadCats().then( function () { return loadList(); } );
			} )
			.catch( function ( e ) { notice( 'error', errMsg( e, __( 'Bulk action failed.', 'plasaku-term-annotation-manager' ) ) ); } )
			.then( function () { setBulkBusy( false ); } );
	}
	function setBulkBusy( on ) {
		Array.prototype.forEach.call( els.bulkBar.querySelectorAll( '.cam-btn' ), function ( b ) { b.disabled = on; } );
	}

	function buildSwitch( opts ) {
		const label = eln( 'label', 'cam-switch' + ( opts.small ? ' cam-switch--sm' : '' ) + ( opts.cls ? ' ' + opts.cls : '' ) );
		const input = document.createElement( 'input' );
		input.type = 'checkbox';
		input.className = 'cam-switch__input';
		input.setAttribute( 'role', 'switch' );
		input.checked = !! opts.checked;
		if ( opts.disabled ) { input.disabled = true; }
		input.addEventListener( 'change', function () { opts.onChange( input.checked ); } );
		const track = eln( 'span', 'cam-switch__track' );
		track.setAttribute( 'aria-hidden', 'true' );
		track.appendChild( eln( 'span', 'cam-switch__thumb' ) );
		label.appendChild( input );
		label.appendChild( track );
		if ( opts.label ) { label.appendChild( eln( 'span', 'cam-switch__label', opts.label ) ); }
		return label;
	}

	/* ==========================================================================
	   フォーム（右ペイン）
	   ========================================================================== */
	function emptyForm() {
		return {
			id: 0, title: '', reading: '', short_desc: '', detail: '',
			aliases: '', detail_url: '', default_format: 'tooltip',
			status: 'unconfirmed', enabled: 1, in_glossary: 1, categories: [],
			detect: defaultDetect()
		};
	}

	// 用語別検出設定の既定（サーバの Detect_Settings::profile_defaults と対応）。
	// 無料版は article だけを扱い、batch は読みも送りもしない.
	const DETECT_PROFILES = [ 'article' ];
	function defaultProfile() {
		return {
			auto_detect: true, match_mode: 'standard',
			whole_only: false, boundary_jp: true, boundary_alnum: true,
			case_sensitive: false, first_only: true, allow_particle: false, priority: 0
		};
	}
	function defaultDetect() {
		return { article: defaultProfile() };
	}

	function field( name ) {
		return els.form.querySelector( '[data-field="' + name + '"]' );
	}

	function showForm( on ) {
		els.form.hidden = ! on;
		els.empty.hidden = on;
	}

	function newTerm() {
		if ( ! confirmDiscard() ) { return; }
		current = emptyForm();
		fillForm();
		clearNotice();
		showForm( true );
		renderList();
		const t = field( 'title' );
		if ( t ) { t.focus(); }
	}

	function edit( item ) {
		// 既に同じ用語を開いているなら何もしない（誤クリックで破棄しない）。
		if ( current && current.id === item.id && ! els.form.hidden ) { return; }
		if ( ! confirmDiscard() ) { return; }
		current = Object.assign( emptyForm(), item );
		current.categories = ( item.categories || [] ).slice();
		fillForm();
		clearNotice();
		showForm( true );
		renderList();
	}

	function fillForm() {
		field( 'title' ).value      = current.title || '';
		field( 'reading' ).value    = current.reading || '';
		field( 'short_desc' ).value = current.short_desc || '';
		field( 'detail' ).value     = current.detail || '';
		field( 'aliases' ).value    = current.aliases || '';
		field( 'detail_url' ).value = current.detail_url || '';

		// セグメント（表示形式）
		Array.prototype.forEach.call( els.seg.querySelectorAll( '.cam-seg__btn' ), function ( b ) {
			const active = b.getAttribute( 'data-value' ) === ( current.default_format || 'tooltip' );
			b.classList.toggle( 'is-active', active );
			b.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );

		// 有効スイッチ
		els.enabled.checked = !! current.enabled;
		updateEnabledLabel();

		// 用語集に掲載スイッチ（未定義は既定 ON）
		els.inGlossary.checked = ( typeof current.in_glossary === 'undefined' ) ? true : !! current.in_glossary;
		updateInGlossaryLabel();

		// 削除ボタン（新規時は隠す）
		els.deleteBtn.hidden = ! current.id;

		fillDetect();
		renderTokens();
		clearDirty(); // 読み込み直後はクリーン
	}

	function updateEnabledLabel() {
		els.enabledLbl.textContent = els.enabled.checked
			? __( 'Enabled', 'plasaku-term-annotation-manager' )
			: __( 'Disabled', 'plasaku-term-annotation-manager' );
	}

	function updateInGlossaryLabel() {
		els.inGlossaryLbl.textContent = els.inGlossary.checked
			? __( 'Include', 'plasaku-term-annotation-manager' )
			: __( 'Exclude', 'plasaku-term-annotation-manager' );
	}

	/* ---- 用語別検出設定（detect セクション・無料版は個別記事用の 1 系統のみ） ---- */
	function detectEl( profile ) {
		return els.form.querySelector( '[data-role="detect"][data-profile="' + profile + '"]' );
	}
	const DETECT_BOOLS = [ 'auto_detect', 'first_only', 'whole_only', 'boundary_jp', 'boundary_alnum', 'case_sensitive', 'allow_particle' ];
	// 一致モード = プリセット適用（モデルA）。境界/完全一致トグルだけを既定値へ一括設定する。
	const MODE_PRESETS = {
		loose:    { boundary_jp: false, boundary_alnum: false, whole_only: false },
		standard: { boundary_jp: true,  boundary_alnum: true,  whole_only: false },
		strict:   { boundary_jp: true,  boundary_alnum: true,  whole_only: true }
	};
	const MODE_KEYS = [ 'boundary_jp', 'boundary_alnum', 'whole_only' ];
	function setSeg( root, key, val ) {
		const seg = root.querySelector( '[data-detect-seg="' + key + '"]' );
		if ( ! seg ) { return; }
		Array.prototype.forEach.call( seg.querySelectorAll( '.cam-seg__btn' ), function ( b ) {
			const active = b.getAttribute( 'data-value' ) === String( val );
			b.classList.toggle( 'is-active', active );
			b.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );
	}
	// 現トグル値がどのモードプリセットに一致するか（しなければ null = カスタム）。
	function detectedMode( root ) {
		const names = Object.keys( MODE_PRESETS );
		for ( let i = 0; i < names.length; i++ ) {
			const preset = MODE_PRESETS[ names[ i ] ];
			let hit = true;
			MODE_KEYS.forEach( function ( k ) {
				const cb = root.querySelector( '[data-detect="' + k + '"]' );
				if ( !! ( cb && cb.checked ) !== !! preset[ k ] ) { hit = false; }
			} );
			if ( hit ) { return names[ i ]; }
		}
		return null;
	}
	// セグメントのハイライトをトグル値から導出（一致プリセット or カスタム=非点灯）。
	function refreshModeSeg( root ) {
		setSeg( root, 'match_mode', detectedMode( root ) );
	}
	// モードボタンに応じて境界/完全一致トグルを一括セット（プリセット適用・一方向）。
	function applyMode( root, mode ) {
		const preset = MODE_PRESETS[ mode ];
		if ( ! preset ) { return; }
		MODE_KEYS.forEach( function ( k ) {
			const cb = root.querySelector( '[data-detect="' + k + '"]' );
			if ( cb ) { cb.checked = !! preset[ k ]; }
		} );
		refreshModeSeg( root );
	}
	function fillDetect() {
		const detect = current.detect || defaultDetect();
		DETECT_PROFILES.forEach( function ( profile ) {
			const root = detectEl( profile );
			if ( ! root ) { return; }
			const d = detect[ profile ] || defaultProfile();
			DETECT_BOOLS.forEach( function ( k ) {
				const cb = root.querySelector( '[data-detect="' + k + '"]' );
				if ( cb ) { cb.checked = !! d[ k ]; }
			} );
			const pr = root.querySelector( '[data-detect="priority"]' );
			if ( pr ) { pr.value = d.priority || 0; }
			// 一致モードの点灯はトグル値から導出（保存 match_mode には依存しない）。
			refreshModeSeg( root );
		} );
	}
	function gatherProfile( profile ) {
		const root = detectEl( profile );
		if ( ! root ) { return defaultProfile(); }
		const d = {};
		DETECT_BOOLS.forEach( function ( k ) {
			const cb = root.querySelector( '[data-detect="' + k + '"]' );
			d[ k ] = !! ( cb && cb.checked );
		} );
		const pr = root.querySelector( '[data-detect="priority"]' );
		d.priority = pr ? ( parseInt( pr.value, 10 ) || 0 ) : 0;
		// match_mode は表示用ヒント（エンジンはトグルを読む）。一致プリセット or 'standard'。
		d.match_mode = detectedMode( root ) || 'standard';
		return d;
	}
	// batch はキーごと省く。既定値を詰めて送ると保存済みの batch を上書きする.
	function gatherDetect() {
		const out = {};
		DETECT_PROFILES.forEach( function ( profile ) { out[ profile ] = gatherProfile( profile ); } );
		return out;
	}

	function gather() {
		return {
			title:          field( 'title' ).value.trim(),
			reading:        field( 'reading' ).value,
			short_desc:     field( 'short_desc' ).value,
			detail:         field( 'detail' ).value,
			aliases:        field( 'aliases' ).value,
			detail_url:     field( 'detail_url' ).value,
			// 確認ステータスは UI から撤去（bulk-and-status-retire ADR 2026-06-29）。
			// 既存値を保全するため、読み込んだ値をそのまま送り返す（新規は unconfirmed）。
			status:         current.status || 'unconfirmed',
			default_format: activeFormat(),
			enabled:        els.enabled.checked ? 1 : 0,
			in_glossary:    els.inGlossary.checked ? 1 : 0,
			categories:     current.categories.slice(),
			detect:         gatherDetect()
		};
	}

	function activeFormat() {
		const active = els.seg.querySelector( '.cam-seg__btn.is-active' );
		return active ? active.getAttribute( 'data-value' ) : 'tooltip';
	}

	function save() {
		const payload = gather();
		if ( ! payload.title ) {
			notice( 'error', __( 'Term name is required.', 'plasaku-term-annotation-manager' ) );
			return;
		}
		const isNew = ! current.id;
		setSaving( true );
		const url = current.id ? ( cfg.restTerms + '/' + current.id ) : cfg.restTerms;
		rest( url, { method: 'POST', body: payload } )
			.then( function ( saved ) {
				current = Object.assign( emptyForm(), saved );
				current.categories = ( saved.categories || [] ).slice();
				fillForm();
				notice( 'success', __( 'Saved.', 'plasaku-term-annotation-manager' ) );
				loadList();
			} )
			.catch( function ( e ) {
				notice( 'error', errMsg( e, __( 'Failed to save.', 'plasaku-term-annotation-manager' ) ) );
			} )
			.then( function () { setSaving( false ); } );
	}

	function remove() {
		if ( ! current.id || ! window.confirm( __( 'Delete this term?', 'plasaku-term-annotation-manager' ) ) ) {
			return;
		}
		setSaving( true );
		rest( cfg.restTerms + '/' + current.id, { method: 'DELETE' } )
			.then( function () {
				current = null;
				clearDirty();
				showForm( false );
				notice( 'success', __( 'Deleted.', 'plasaku-term-annotation-manager' ) );
				loadList();
			} )
			.catch( function () { notice( 'error', __( 'Failed to delete.', 'plasaku-term-annotation-manager' ) ); } )
			.then( function () { setSaving( false ); } );
	}

	function setSaving( on ) {
		els.form.querySelector( '[data-action="save"]' ).disabled = on;
		els.deleteBtn.disabled = on;
	}

	function toggleEnabled( item ) {
		const updated = Object.assign( {}, item, { enabled: item.enabled ? 0 : 1 } );
		rest( cfg.restTerms + '/' + item.id, { method: 'POST', body: updated } )
			.then( function () {
				if ( current && current.id === item.id ) {
					current.enabled = updated.enabled;
					els.enabled.checked = !! updated.enabled;
					updateEnabledLabel();
				}
				loadList();
			} )
			.catch( function () { notice( 'error', __( 'Failed to update.', 'plasaku-term-annotation-manager' ) ); } );
	}

	/* ==========================================================================
	   カテゴリー: 検索付きマルチセレクト（トークンフィールド）
	   ========================================================================== */
	function renderTokens() {
		els.tokenList.textContent = '';
		current.categories.forEach( function ( id ) {
			const name = catName( id );
			if ( ! name ) { return; }
			const tok = eln( 'span', 'cam-token' );
			tok.appendChild( eln( 'span', 'cam-token__text', name ) );
			const x = eln( 'button', 'cam-token__remove', '×' );
			x.type = 'button';
			/* translators: %s: category name. */
			x.setAttribute( 'aria-label', sprintf( __( 'Remove %s', 'plasaku-term-annotation-manager' ), name ) );
			x.addEventListener( 'click', function () { removeCat( id ); } );
			tok.appendChild( x );
			els.tokenList.appendChild( tok );
		} );
	}

	function addCat( id ) {
		if ( current.categories.indexOf( id ) === -1 ) {
			current.categories.push( id );
			renderTokens();
			markDirty();
		}
		els.tokenInput.value = '';
		hideSuggest();
		els.tokenInput.focus();
	}

	function removeCat( id ) {
		current.categories = current.categories.filter( function ( c ) { return c !== id; } );
		renderTokens();
		markDirty();
	}

	function showSuggest() {
		const q = els.tokenInput.value.trim().toLowerCase();
		const matches = cats.filter( function ( c ) {
			return current.categories.indexOf( c.id ) === -1 &&
				( ! q || c.name.toLowerCase().indexOf( q ) !== -1 );
		} );
		els.tokenSug.textContent = '';
		if ( ! matches.length ) { hideSuggest(); return; }
		matches.forEach( function ( c, idx ) {
			const li = eln( 'li', 'cam-tokens__option' + ( 0 === idx ? ' is-active' : '' ), c.name );
			li.setAttribute( 'data-id', String( c.id ) );
			li.addEventListener( 'mousedown', function ( e ) { e.preventDefault(); addCat( c.id ); } );
			els.tokenSug.appendChild( li );
		} );
		els.tokenSug.hidden = false;
	}
	function hideSuggest() {
		els.tokenSug.hidden = true;
		els.tokenSug.textContent = '';
	}
	function firstSuggestId() {
		const first = els.tokenSug.querySelector( '.cam-tokens__option' );
		return first ? parseInt( first.getAttribute( 'data-id' ), 10 ) : null;
	}

	/* ==========================================================================
	   カテゴリー絞り込み select + カテゴリー管理タブ
	   ========================================================================== */
	function loadCats() {
		return rest( cfg.restCats )
			.then( function ( items ) { cats = items || []; renderCatFilter(); renderBulkCat(); renderCatManager(); renderList(); } )
			.catch( function () {} );
	}

	function renderCatFilter() {
		const keep = els.catFilter.value;
		els.catFilter.textContent = '';
		els.catFilter.appendChild( new Option( __( 'All categories', 'plasaku-term-annotation-manager' ), '' ) );
		cats.forEach( function ( c ) { els.catFilter.appendChild( new Option( c.name, String( c.id ) ) ); } );
		els.catFilter.value = keep;
		if ( els.catFilter.value !== keep ) { els.catFilter.value = ''; filterCat = ''; }
	}

	// 一斉操作（付与/解除）の対象カテゴリー select を埋める。
	function renderBulkCat() {
		const keep = els.bulkCat.value;
		els.bulkCat.textContent = '';
		els.bulkCat.appendChild( new Option( __( 'Select a category…', 'plasaku-term-annotation-manager' ), '' ) );
		cats.forEach( function ( c ) { els.bulkCat.appendChild( new Option( c.name, String( c.id ) ) ); } );
		els.bulkCat.value = keep;
		if ( els.bulkCat.value !== keep ) { els.bulkCat.value = ''; }
	}

	function renderCatManager() {
		els.catList.textContent = '';
		if ( ! cats.length ) {
			els.catList.appendChild( eln( 'li', 'cam-cat-empty', __( 'No categories yet. Create one with the "+ Add" button.', 'plasaku-term-annotation-manager' ) ) );
			return;
		}
		cats.forEach( function ( c ) {
			const li = eln( 'li', 'cam-cat-row' );
			const input = document.createElement( 'input' );
			input.type = 'text';
			input.className = 'cam-input';
			input.value = c.name;
			li.appendChild( input );
			/* translators: %d: number of terms in the category. */
			li.appendChild( eln( 'span', 'cam-cat-row__count', sprintf( _n( '%d term', '%d terms', c.count || 0, 'plasaku-term-annotation-manager' ), c.count || 0 ) ) );

			const saveB = eln( 'button', 'cam-btn cam-btn--secondary', __( 'Save', 'plasaku-term-annotation-manager' ) );
			saveB.type = 'button';
			saveB.addEventListener( 'click', function () { renameCat( c.id, input.value ); } );
			li.appendChild( saveB );

			const delB = eln( 'button', 'cam-btn cam-btn--danger', __( 'Delete', 'plasaku-term-annotation-manager' ) );
			delB.type = 'button';
			delB.addEventListener( 'click', function () { deleteCat( c.id ); } );
			li.appendChild( delB );

			els.catList.appendChild( li );
		} );
	}

	function createCat() {
		const name = els.catNew.value.trim();
		if ( ! name ) { notice( 'error', __( 'Please enter a category name.', 'plasaku-term-annotation-manager' ) ); return; }
		rest( cfg.restCats, { method: 'POST', body: { name: name } } )
			.then( function () { els.catNew.value = ''; notice( 'success', __( 'Category added.', 'plasaku-term-annotation-manager' ) ); return loadCats(); } )
			.catch( function ( e ) { notice( 'error', errMsg( e, __( 'Failed to add.', 'plasaku-term-annotation-manager' ) ) ); } );
	}

	function renameCat( id, name ) {
		name = ( name || '' ).trim();
		if ( ! name ) { notice( 'error', __( 'Please enter a category name.', 'plasaku-term-annotation-manager' ) ); return; }
		rest( cfg.restCats + '/' + id, { method: 'POST', body: { name: name } } )
			.then( function () { notice( 'success', __( 'Saved.', 'plasaku-term-annotation-manager' ) ); return loadCats(); } )
			.catch( function ( e ) { notice( 'error', errMsg( e, __( 'Failed to save.', 'plasaku-term-annotation-manager' ) ) ); } );
	}

	function deleteCat( id ) {
		if ( ! window.confirm( __( 'Delete this category? It will be unassigned from any terms using it.', 'plasaku-term-annotation-manager' ) ) ) { return; }
		rest( cfg.restCats + '/' + id, { method: 'DELETE' } )
			.then( function () {
				if ( String( filterCat ) === String( id ) ) { filterCat = ''; }
				// 編集中フォームからも外す
				if ( current ) {
					current.categories = current.categories.filter( function ( c ) { return c !== id; } );
					if ( ! els.form.hidden ) { renderTokens(); }
				}
				notice( 'success', __( 'Deleted.', 'plasaku-term-annotation-manager' ) );
				return loadCats().then( function () { return loadList(); } );
			} )
			.catch( function ( e ) { notice( 'error', errMsg( e, __( 'Failed to delete.', 'plasaku-term-annotation-manager' ) ) ); } );
	}

	/* ==========================================================================
	   タブ
	   ========================================================================== */
	function setTab( name ) {
		Array.prototype.forEach.call( els.tabsNav.querySelectorAll( '.cam-tabs__button' ), function ( b ) {
			const active = b.getAttribute( 'data-tab' ) === name;
			b.classList.toggle( 'is-active', active );
			b.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			b.tabIndex = active ? 0 : -1;
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '.cam-tabs__panel' ), function ( p ) {
			p.hidden = p.getAttribute( 'data-panel' ) !== name;
		} );
	}

	/* ==========================================================================
	   イベント配線
	   ========================================================================== */
	function bind() {
		// タブ
		els.tabsNav.addEventListener( 'click', function ( e ) {
			const b = e.target.closest( '.cam-tabs__button' );
			if ( b ) { setTab( b.getAttribute( 'data-tab' ) ); }
		} );
		els.tabsNav.addEventListener( 'keydown', function ( e ) {
			if ( 'ArrowRight' !== e.key && 'ArrowLeft' !== e.key ) { return; }
			e.preventDefault();
			const btns = Array.prototype.slice.call( els.tabsNav.querySelectorAll( '.cam-tabs__button' ) );
			const idx = btns.findIndex( function ( b ) { return b.classList.contains( 'is-active' ); } );
			const next = 'ArrowRight' === e.key ? ( idx + 1 ) % btns.length : ( idx - 1 + btns.length ) % btns.length;
			setTab( btns[ next ].getAttribute( 'data-tab' ) );
			btns[ next ].focus();
		} );

		// 新規
		els.newBtn.addEventListener( 'click', newTerm );

		// 検索（簡易デバウンス）
		let searchTimer = null;
		els.search.addEventListener( 'input', function () {
			search = els.search.value;
			window.clearTimeout( searchTimer );
			searchTimer = window.setTimeout( loadFirstPage, 200 );
		} );

		// 一斉操作: 全選択 / 選択解除 / 各アクション
		els.selectAll.addEventListener( 'change', function () { toggleSelectAll( els.selectAll.checked ); } );
		els.bulkClear.addEventListener( 'click', clearSelection );
		els.bulkBar.addEventListener( 'click', function ( e ) {
			const b = e.target.closest( '[data-bulk]' );
			if ( b ) { bulkAction( b.getAttribute( 'data-bulk' ) ); }
		} );

		// カテゴリー絞り込み
		els.catFilter.addEventListener( 'change', function () {
			filterCat = els.catFilter.value;
			loadFirstPage();
		} );

		// ページ送り
		els.pagePrev.addEventListener( 'click', function () { movePage( -1, els.pagePrev, els.pageNext ); } );
		els.pageNext.addEventListener( 'click', function () { movePage( 1, els.pageNext, els.pagePrev ); } );

		// セグメント（表示形式）
		els.seg.addEventListener( 'click', function ( e ) {
			const b = e.target.closest( '.cam-seg__btn' );
			if ( ! b ) { return; }
			Array.prototype.forEach.call( els.seg.querySelectorAll( '.cam-seg__btn' ), function ( x ) {
				const active = x === b;
				x.classList.toggle( 'is-active', active );
				x.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			} );
			markDirty();
		} );

		// 有効スイッチ（フォーム）: ラベル文言を更新（見た目は CSS :has() が担当）
		els.enabled.addEventListener( 'change', updateEnabledLabel );
		els.inGlossary.addEventListener( 'change', updateInGlossaryLabel );

		// 検出設定のセグメント（一致モード）。default_format セグとは
		// data-detect-seg で区別するので二重処理しない。
		els.form.addEventListener( 'click', function ( e ) {
			const b = e.target.closest( '[data-detect-seg] .cam-seg__btn' );
			if ( ! b ) { return; }
			const seg = b.closest( '[data-detect-seg]' );
			const key = seg.getAttribute( 'data-detect-seg' );
			const profileRoot = b.closest( '[data-role="detect"]' );
			// 一致モードはプリセット適用（モデルA）: 境界/完全一致トグルを一括設定し、
			// 点灯はトグル値から導出する（自分でハイライトしない）。
			if ( 'match_mode' === key && profileRoot ) {
				applyMode( profileRoot, b.getAttribute( 'data-value' ) );
				markDirty();
				return;
			}
			Array.prototype.forEach.call( seg.querySelectorAll( '.cam-seg__btn' ), function ( x ) {
				const active = x === b;
				x.classList.toggle( 'is-active', active );
				x.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			} );
			markDirty();
		} );

		// テキスト/select/チェックボックスの編集は input/change で dirty 化。
		// data-field（実フィールド）と data-detect（検出設定）を対象（カテゴリー検索入力は除外）。
		// プログラムによる値設定では発火しないので誤検知しない。
		function onFieldEdit( e ) {
			if ( e.target && ( e.target.hasAttribute( 'data-field' ) || e.target.hasAttribute( 'data-detect' ) ) ) { markDirty(); }
			// 境界/完全一致トグルを手で変えたら一致モードの点灯を再計算（カスタム化）。
			if ( e.target && e.target.hasAttribute( 'data-detect' )
				&& MODE_KEYS.indexOf( e.target.getAttribute( 'data-detect' ) ) !== -1 ) {
				const profileRoot = e.target.closest( '[data-role="detect"]' );
				if ( profileRoot ) { refreshModeSeg( profileRoot ); }
			}
		}
		els.form.addEventListener( 'input', onFieldEdit );
		els.form.addEventListener( 'change', onFieldEdit );

		// ページ離脱（リロード/別画面遷移）時に未保存があれば警告
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( dirty ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );

		// 保存 / 削除
		els.form.querySelector( '[data-action="save"]' ).addEventListener( 'click', save );
		els.deleteBtn.addEventListener( 'click', remove );

		// トークンフィールド
		els.tokenInput.addEventListener( 'focus', showSuggest );
		els.tokenInput.addEventListener( 'input', showSuggest );
		els.tokenInput.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key ) {
				e.preventDefault();
				const id = firstSuggestId();
				if ( null !== id ) { addCat( id ); }
			} else if ( 'Backspace' === e.key && '' === els.tokenInput.value && current && current.categories.length ) {
				removeCat( current.categories[ current.categories.length - 1 ] );
			} else if ( 'Escape' === e.key ) {
				hideSuggest();
			}
		} );
		document.addEventListener( 'click', function ( e ) {
			if ( ! e.target.closest( '[data-role="tokens"]' ) ) { hideSuggest(); }
		} );

		// カテゴリー追加
		els.catNew.addEventListener( 'keydown', function ( e ) { if ( 'Enter' === e.key ) { e.preventDefault(); createCat(); } } );
		root.querySelector( '[data-action="cat-add"]' ).addEventListener( 'click', createCat );
	}

	// エディタの「用語へ移動」(?plg_cam_term=ID) から特定用語を開く。
	function openDeepLink() {
		const m = window.location.search.match( /[?&]plg_cam_term=(\d+)/ );
		if ( ! m ) { return; }
		rest( cfg.restTerms + '/' + m[ 1 ] )
			.then( function ( item ) { if ( item && item.id ) { edit( item ); } } )
			.catch( function () {} );
	}

	/* ---- init ---- */
	bind();
	loadCats().then( openDeepLink );
	loadList();
} )();
