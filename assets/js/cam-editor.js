/**
 * Plasaku Term Annotation Manager - block editor format
 *
 * リッチテキストツールバーに「注釈」ボタンを追加する。選択テキストに対し
 * 説明文と表示形式を付与し、本文へ <span class="cam-anno" data-cam-...> として
 * 保存する。ビルド不要にするため JSX を使わず wp.* グローバル + createElement
 * で実装している（必要になれば @wordpress/scripts へ移行可）。
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.richText || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	const __ = wp.i18n.__;
	const _x = wp.i18n._x;
	const _n = wp.i18n._n;
	const sprintf = wp.i18n.sprintf;
	const el = wp.element.createElement;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const useRef = wp.element.useRef;
	const registerFormatType = wp.richText.registerFormatType;
	const applyFormat = wp.richText.applyFormat;
	const removeFormat = wp.richText.removeFormat;
	const getActiveFormat = wp.richText.getActiveFormat;
	const useAnchor = wp.richText.useAnchor;
	const RichTextToolbarButton = wp.blockEditor.RichTextToolbarButton;
	const Popover = wp.components.Popover;
	const TextareaControl = wp.components.TextareaControl;
	const SelectControl = wp.components.SelectControl;
	const TextControl = wp.components.TextControl;
	const Button = wp.components.Button;
	const PanelBody = wp.components.PanelBody;

	const apiFetch = wp.apiFetch;
	const data = wp.data;
	const FORMAT_NAME = 'plg-cam/annotation';
	const TERMS_PATH = ( window.plgCamEditorData && window.plgCamEditorData.termsPath ) || '/plg-cam/v1/terms';

	// コア標準フォーマットと揃えるため、Dashicon 文字列ではなく 24×24 SVG を使う。
	// Dashicon (20px) だとメニュー内でアイコン幅が異なり、テキストとの間隔がずれる。
	const ANNO_ICON = ( wp.primitives && wp.primitives.SVG )
		? el(
			wp.primitives.SVG,
			{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24' },
			el( wp.primitives.Path, {
				d: 'M12 4.75a7.25 7.25 0 100 14.5 7.25 7.25 0 000-14.5zM3.25 12a8.75 8.75 0 1117.5 0 8.75 8.75 0 01-17.5 0zM12 8.75a1.5 1.5 0 01.167 2.99c-.465.052-.917.44-.917 1.01V14h1.5v-.845A3 3 0 109 10.25h1.5a1.5 1.5 0 011.5-1.5zM11.25 15v1.5h1.5V15h-1.5z'
			} )
		)
		: 'editor-help';

	const FORMAT_OPTIONS = [
		{ label: __( 'Tooltip', 'plasaku-term-annotation-manager' ), value: 'tooltip' },
		{ label: __( 'Annotation', 'plasaku-term-annotation-manager' ), value: 'annotation' },
		{ label: __( 'Footnote', 'plasaku-term-annotation-manager' ), value: 'footnote' }
	];

	/* translators: %s: the phonetic reading of a term. */
	const READING_SUFFIX = _x( ' (%s)', 'term reading suffix', 'plasaku-term-annotation-manager' );

	// 用語名の後ろに付ける読み仮名。括弧の種類をロケールごとに変えられるよう、
	// 連結ではなく書式文字列にしている（ja は全角括弧）。
	function readingSuffix( reading ) {
		return reading ? sprintf( READING_SUFFIX, reading ) : '';
	}

	// Extract\Shortcode_Ranges::TAG と同じ規則にする（所有量指定子は先読みと後方参照で代える）。ずれると、採用と手動とで守る所が変わる。
	const SC_TAG = /\[(\/?)(?=([^<>&\/\[\]\x00-\x20=]+))\2(?=([^\]\/\x00]*(?:\/(?!\])[^\]\/\x00]*)*))\3(\/?)\]/y;

	function shortcodeRanges( text ) {
		const tags = [];
		const openers = [];
		const closers = {};
		let at = text.indexOf( '[' );
		while ( -1 !== at ) {
			SC_TAG.lastIndex = at;
			const m = SC_TAG.exec( text );
			let next = at + 1;
			if ( m ) {
				next = at + m[ 0 ].length;
				tags.push( [ at, next ] );
				if ( '/' === m[ 1 ] ) {
					if ( '' === m[ 3 ] && '' === m[ 4 ] ) { ( closers[ m[ 2 ] ] = closers[ m[ 2 ] ] || [] ).push( at ); }
				} else if ( '' === m[ 4 ] ) {
					openers.push( { end: next, name: m[ 2 ] } );
				}
				if ( '' !== m[ 3 ] ) {
					const inner = /\[(\/?)(?=([^<>&\/\[\]\x00-\x20=]+))\2/g;
					const span = text.substring( at + 1, next - 1 );
					for ( let im = inner.exec( span ); im; im = inner.exec( span ) ) {
						const start = at + 1 + im.index;
						if ( '/' === im[ 1 ] ) {
							if ( start + im[ 0 ].length === next - 1 ) { ( closers[ im[ 2 ] ] = closers[ im[ 2 ] ] || [] ).push( start ); }
						} else if ( '' === m[ 4 ] ) {
							openers.push( { end: next, name: im[ 2 ] } );
						}
					}
				}
			}
			at = text.indexOf( '[', next );
		}
		const contents = [];
		openers.forEach( function ( o ) {
			let close = -1;
			for ( let k = 1; k <= o.name.length; k++ ) {
				if ( k < o.name.length && /[A-Za-z0-9_-]/.test( o.name.charAt( k ) ) ) { continue; }
				( closers[ o.name.substring( 0, k ) ] || [] ).forEach( function ( at ) {
					if ( at >= o.end && ( -1 === close || at < close ) ) { close = at; }
				} );
			}
			if ( -1 !== close ) { contents.push( [ o.end, close ] ); }
		} );
		return { tags: tags, contents: contents };
	}

	function overlapsAny( ranges, start, end ) {
		return ranges.some( function ( r ) { return start < r[ 1 ] && end > r[ 0 ]; } );
	}

	function annotationExtent( value ) {
		const formats = value.formats || [];
		function has( i ) {
			return !! ( formats[ i ] && formats[ i ].some( function ( f ) { return f && FORMAT_NAME === f.type; } ) );
		}
		let start = value.start;
		let end = value.end;
		if ( start === end ) {
			if ( start > 0 && has( start - 1 ) ) { start--; } else if ( has( start ) ) { end++; } else { return null; }
		}
		while ( start > 0 && has( start - 1 ) ) { start--; }
		while ( end < formats.length && has( end ) ) { end++; }
		return [ start, end ];
	}

	// 'tag' | 'content' | null。見るのはこのブロックのテキストだけ。
	function shortcodeGuard( value, range ) {
		if ( ! value || 'string' !== typeof value.text || ! range || -1 === value.text.indexOf( '[' ) ) { return null; }
		const r = shortcodeRanges( value.text );
		if ( overlapsAny( r.tags, range[ 0 ], range[ 1 ] ) ) { return 'tag'; }
		if ( overlapsAny( r.contents, range[ 0 ], range[ 1 ] ) ) { return 'content'; }
		return null;
	}

	function Edit( props ) {
		const value = props.value;
		const onChange = props.onChange;
		const isActive = props.isActive;

		// Popover を現在の選択範囲（または注釈 span）にアンカーする。
		// 指定しないと wp.components.Popover は画面左上 (0,0) に表示される。
		const popoverAnchor = useAnchor( {
			editableContentElement: props.contentRef ? props.contentRef.current : null,
			settings: { isActive: isActive, tagName: 'span', className: 'cam-anno' }
		} );

		const state = useState( false );
		const isOpen = state[ 0 ];
		const setOpen = state[ 1 ];

		const guardState = useState( null );
		const guard = guardState[ 0 ];
		const setGuard = guardState[ 1 ];

		const active = getActiveFormat( value, FORMAT_NAME );
		const current = ( active && active.attributes ) ? active.attributes : {};

		const descState = useState( current[ 'data-cam-desc' ] || '' );
		const desc = descState[ 0 ];
		const setDesc = descState[ 1 ];

		const fmtState = useState( current[ 'data-cam-format' ] || 'tooltip' );
		const fmt = fmtState[ 0 ];
		const setFmt = fmtState[ 1 ];

		const urlState = useState( current[ 'data-cam-url' ] || '' );
		const url = urlState[ 0 ];
		const setUrl = urlState[ 1 ];

		const termState = useState( current[ 'data-cam-term' ] || '' );
		const termId = termState[ 0 ];
		const setTermId = termState[ 1 ];

		// 選択中用語の基底値（タイトル/よみ/説明文/URL/形式）。プレースホルダ表示と
		// リンク解除時の展開に使う。
		const termInfoState = useState( null );
		const termInfo = termInfoState[ 0 ];
		const setTermInfo = termInfoState[ 1 ];

		// アクティブな注釈がリンクしている用語 ID（プレビュー表示の判定に使う）。
		const activeTermId = current[ 'data-cam-term' ] || '';

		// カーソルが用語リンク注釈に入ったら、プレビュー用に用語情報を取得する
		// （core/link のカーソルインで出るプレビューと同じ挙動）。
		useEffect( function () {
			if ( isActive && activeTermId && ! isOpen ) {
				fetchTermInfo( activeTermId );
			}
		}, [ isActive, activeTermId, isOpen ] );

		const queryState = useState( '' );
		const query = queryState[ 0 ];
		const setQuery = queryState[ 1 ];

		const resultsState = useState( [] );
		const results = resultsState[ 0 ];
		const setResults = resultsState[ 1 ];

		function fetchTermInfo( id ) {
			if ( ! apiFetch || ! id ) {
				return;
			}
			apiFetch( { path: TERMS_PATH + '/' + encodeURIComponent( id ) } )
				.then( function ( term ) { setTermInfo( term || null ); } )
				.catch( function () { setTermInfo( null ); } );
		}

		function open() {
			const linkedId = current[ 'data-cam-term' ] || '';
			const g = shortcodeGuard( value, isActive ? annotationExtent( value ) : [ value.start, value.end ] );
			setGuard( g );
			// 用語にリンク中なら形式の既定は「用語に従う」(空文字)。単独注釈なら tooltip。
			setDesc( current[ 'data-cam-desc' ] || '' );
			setFmt( current[ 'data-cam-format' ] || ( linkedId ? '' : 'tooltip' ) );
			setUrl( current[ 'data-cam-url' ] || '' );
			setTermId( linkedId );
			setTermInfo( null );
			setQuery( '' );
			setResults( [] );
			setOpen( true );
			if ( 'tag' === g ) {
				return;
			}
			if ( linkedId ) {
				fetchTermInfo( linkedId );
			} else if ( ! isActive ) {
				// 新規注釈: 選択語が登録用語のタイトル/別名に一致すれば自動でリンク選択。
				autoMatchTerm();
			}
		}

		function autoMatchTerm() {
			if ( ! apiFetch || ! value || typeof value.text !== 'string' ) {
				return;
			}
			let text = value.text.substring( value.start, value.end );
			text = ( text || '' ).trim();
			if ( ! text ) {
				return;
			}
			apiFetch( { path: TERMS_PATH + '/match?text=' + encodeURIComponent( text ) } )
				.then( function ( term ) {
					if ( term && term.id ) {
						pickTerm( term );
					}
				} )
				.catch( function () {} );
		}

		function runSearch() {
			if ( ! apiFetch ) {
				return;
			}
			apiFetch( { path: TERMS_PATH + '?search=' + encodeURIComponent( query ) } )
				.then( function ( items ) { setResults( items || [] ); } )
				.catch( function () { setResults( [] ); } );
		}

		function pickTerm( term ) {
			// 用語をベースにリンクする。説明文/形式/URL は空（＝用語を継承）にし、
			// エディタの入力欄に書かれた項目だけを上書きとして保存する。
			setTermId( String( term.id ) );
			setTermInfo( term );
			setDesc( '' );
			setFmt( '' );
			setUrl( '' );
			setResults( [] );
			setQuery( '' );
		}

		function clearTermSelection() {
			// リンク解除。用語の基底値を入力欄へ展開し、単独注釈として編集可能にする。
			if ( termInfo ) {
				if ( ! desc ) { setDesc( termInfo.desc || '' ); }
				if ( ! url ) { setUrl( termInfo.url || '' ); }
				setFmt( fmt || termInfo.format || 'tooltip' );
			} else if ( ! fmt ) {
				setFmt( 'tooltip' );
			}
			setTermId( '' );
			setTermInfo( null );
		}

		function apply() {
			if ( 'tag' === shortcodeGuard( value, isActive ? annotationExtent( value ) : [ value.start, value.end ] ) ) {
				setGuard( 'tag' );
				return;
			}
			const attributes = {};
			if ( termId ) {
				// 用語リンク: 入力された項目のみ上書き保存。空欄はフロントで用語値が使われる。
				attributes[ 'data-cam-term' ] = String( termId );
				if ( desc ) { attributes[ 'data-cam-desc' ] = desc; }
				if ( fmt ) { attributes[ 'data-cam-format' ] = fmt; }
				if ( url ) { attributes[ 'data-cam-url' ] = url; }
			} else {
				// 単独注釈: 従来どおり入力値をそのまま保存。
				attributes[ 'data-cam-desc' ] = desc;
				attributes[ 'data-cam-format' ] = fmt || 'tooltip';
				if ( url ) { attributes[ 'data-cam-url' ] = url; }
			}
			onChange(
				applyFormat( value, {
					type: FORMAT_NAME,
					attributes: attributes
				} )
			);
			setOpen( false );
		}

		function clear() {
			onChange( removeFormat( value, FORMAT_NAME ) );
			setOpen( false );
		}

		const termSelected = !! termId;
		const fmtLabelByValue = {};
		FORMAT_OPTIONS.forEach( function ( o ) { fmtLabelByValue[ o.value ] = o.label; } );
		const baseFmtLabel = ( termInfo && fmtLabelByValue[ termInfo.format ] ) || __( 'Tooltip', 'plasaku-term-annotation-manager' );
		// 用語リンク中は「用語の既定に従う」(空文字) を先頭に追加し、未入力なら継承する。
		/* translators: %s: the term's default display format (Tooltip / Annotation / Footnote). */
		const followDefaultTpl = __( 'Follow the term default (%s)', 'plasaku-term-annotation-manager' );
		const fmtOptions = termSelected
			? [ { label: sprintf( followDefaultTpl, baseFmtLabel ), value: '' } ].concat( FORMAT_OPTIONS )
			: FORMAT_OPTIONS;
		const inheritHelp = __( 'Leave blank to use the content of the term.', 'plasaku-term-annotation-manager' );

		// 説明文・表示形式・URL の入力欄。用語選択時はアコーディオンに畳む。
		const fieldControls = [
			el( TextareaControl, {
				key: 'desc',
				label: __( 'Description', 'plasaku-term-annotation-manager' ),
				value: desc,
				onChange: setDesc,
				rows: 3,
				placeholder: termSelected ? ( termInfo ? termInfo.desc : '' ) : '',
				help: termSelected ? inheritHelp : undefined
			} ),
			el( SelectControl, {
				key: 'fmt',
				label: __( 'Display format', 'plasaku-term-annotation-manager' ),
				value: fmt,
				options: fmtOptions,
				onChange: setFmt
			} ),
			el( TextControl, {
				key: 'url',
				label: __( 'Reference URL (optional)', 'plasaku-term-annotation-manager' ),
				value: url,
				type: 'url',
				onChange: setUrl,
				placeholder: termSelected ? ( termInfo ? termInfo.url : '' ) : '',
				help: termSelected ? inheritHelp : undefined
			} )
		];

		const children = [
			el( RichTextToolbarButton, {
				key: 'btn',
				icon: ANNO_ICON,
				title: __( 'Annotation', 'plasaku-term-annotation-manager' ),
				isActive: isActive,
				onClick: open
			} )
		];

		const tagMessage = isActive
			? __( 'This annotation is inside a shortcode tag, so saving the post will break the shortcode. Remove the annotation.', 'plasaku-term-annotation-manager' )
			: __( 'Annotations cannot be added inside a shortcode tag, because saving the post would break the shortcode. Select a word outside the tag, or replace the square brackets with other brackets.', 'plasaku-term-annotation-manager' );
		const contentWarning = __( 'This is inside a shortcode. Depending on the shortcode, the annotation may not be shown, or the content may break (as with [embed]).', 'plasaku-term-annotation-manager' );
		const warningStyle = { margin: '0 0 8px', padding: '6px 8px', fontSize: '12px', lineHeight: 1.5, background: '#fef2f2', border: '1px solid #fecaca', borderRadius: '2px', color: '#7f1d1d' };

		if ( isOpen && 'tag' === guard ) {
			children.push(
				el(
					Popover,
					{ key: 'pop', className: 'cam-anno-popover', anchor: popoverAnchor, placement: 'bottom-start', onClose: function () { setOpen( false ); } },
					el(
						'div',
						{ className: 'cam-anno-popover__inner', style: { minWidth: '300px', maxWidth: '360px', padding: '12px' } },
						el( 'p', { key: 'why', role: 'alert', style: warningStyle }, tagMessage ),
						el(
							'div',
							{ key: 'actions', style: { display: 'flex', gap: '8px' } },
							isActive
								? el( Button, { key: 'remove', variant: 'primary', isDestructive: true, onClick: clear }, __( 'Remove annotation', 'plasaku-term-annotation-manager' ) )
								: el( Button, { key: 'close', variant: 'secondary', onClick: function () { setOpen( false ); } }, __( 'Close', 'plasaku-term-annotation-manager' ) )
						)
					)
				)
			);
		} else if ( isOpen ) {
			children.push(
				el(
					Popover,
					{ key: 'pop', className: 'cam-anno-popover', anchor: popoverAnchor, placement: 'bottom-start', onClose: function () { setOpen( false ); } },
					el(
						'div',
						{ className: 'cam-anno-popover__inner', style: { minWidth: '300px', padding: '12px' } },
						'content' === guard
							? el( 'p', { key: 'warn', role: 'note', style: warningStyle }, contentWarning )
							: null,
						termSelected
							? el(
								'div',
								{ key: 'selected', className: 'cam-anno-popover__selected', style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '8px', marginBottom: '8px', padding: '6px 8px', background: '#f0f6fc', border: '1px solid #c5d9ed', borderRadius: '2px' } },
								el(
									'span',
									{ style: { fontSize: '12px', lineHeight: 1.4 } },
									el( 'span', { key: 'lbl', style: { color: '#757575' } }, __( 'Selected term:', 'plasaku-term-annotation-manager' ) ),
									el( 'br', { key: 'br' } ),
									el( 'strong', { key: 'title' }, termInfo ? termInfo.title : ( '#' + termId ) ),
									readingSuffix( termInfo && termInfo.reading )
								),
								el( Button, { variant: 'link', isDestructive: true, onClick: clearTermSelection }, __( 'Remove term link', 'plasaku-term-annotation-manager' ) )
							)
							: null,
						el(
							'div',
							{ key: 'search', style: { display: 'flex', gap: '6px', alignItems: 'flex-end', marginBottom: '8px' } },
							el( TextControl, {
								key: 'q',
								label: termSelected ? __( 'Change to another registered term', 'plasaku-term-annotation-manager' ) : __( 'Choose from registered terms', 'plasaku-term-annotation-manager' ),
								value: query,
								onChange: setQuery
							} ),
							el( Button, { key: 'go', variant: 'secondary', onClick: runSearch }, __( 'Search', 'plasaku-term-annotation-manager' ) )
						),
						results.length
							? el(
								'ul',
								{ key: 'results', className: 'cam-anno-popover__results', style: { listStyle: 'none', margin: '0 0 8px', maxHeight: '140px', overflowY: 'auto' } },
								results.map( function ( term ) {
									return el(
										'li',
										{ key: term.id, style: { marginBottom: '2px' } },
										el(
											Button,
											{ variant: 'tertiary', onClick: function () { pickTerm( term ); } },
											term.title + readingSuffix( term.reading )
										)
									);
								} )
							)
							: null,
						termSelected
							? el(
								PanelBody,
								{ key: 'override', className: 'cam-anno-popover__override', title: __( 'Override for this annotation only (optional)', 'plasaku-term-annotation-manager' ), initialOpen: false },
								fieldControls
							)
							: el( wp.element.Fragment, { key: 'fields' }, fieldControls ),
						el(
							'div',
							{ key: 'actions', style: { display: 'flex', gap: '8px', marginTop: '8px' } },
							el( Button, { key: 'apply', variant: 'primary', onClick: apply }, __( 'Apply', 'plasaku-term-annotation-manager' ) ),
							isActive
								? el( Button, { key: 'remove', variant: 'tertiary', isDestructive: true, onClick: clear }, __( 'Remove annotation', 'plasaku-term-annotation-manager' ) )
								: null
						)
					)
				)
			);
		} else if ( isActive && activeTermId ) {
			// カーソルが用語リンク注釈に入ったときの自動プレビュー（core/link 相当）。
			// focusOnMount: false で本文のキャレットからフォーカスを奪わない。
			const inTag = 'tag' === shortcodeGuard( value, annotationExtent( value ) );
			const previewDesc = current[ 'data-cam-desc' ] || ( termInfo ? termInfo.desc : '' );
			children.push(
				el(
					Popover,
					{ key: 'preview', className: 'cam-anno-popover cam-anno-popover--preview', anchor: popoverAnchor, placement: 'bottom-start', focusOnMount: false },
					el(
						'div',
						{ className: 'cam-anno-popover__inner cam-anno-popover__preview', style: { minWidth: '240px', maxWidth: '320px', padding: '10px 12px' } },
						el(
							'div',
							{ key: 'head', style: { fontSize: '13px', fontWeight: 600, marginBottom: '4px' } },
							termInfo ? termInfo.title : __( 'Registered term', 'plasaku-term-annotation-manager' ),
							( termInfo && termInfo.reading )
								? el( 'span', { style: { fontWeight: 400, color: '#757575', fontSize: '11px' } }, readingSuffix( termInfo.reading ) )
								: null
						),
						previewDesc
							? el( 'div', { key: 'desc', style: { fontSize: '12px', color: '#50575e', marginBottom: '8px', whiteSpace: 'pre-wrap' } }, previewDesc )
							: null,
						inTag ? el( 'p', { key: 'why', role: 'alert', style: warningStyle }, tagMessage ) : null,
						el(
							'div',
							{ key: 'actions', style: { display: 'flex', gap: '8px' } },
							inTag ? null : el( Button, { key: 'edit', variant: 'secondary', onClick: open }, __( 'Edit', 'plasaku-term-annotation-manager' ) ),
							el( Button, { key: 'remove', variant: 'tertiary', isDestructive: true, onClick: clear }, __( 'Remove annotation', 'plasaku-term-annotation-manager' ) )
						)
					)
				)
			);
		}

		return el( wp.element.Fragment, null, children );
	}

	registerFormatType( FORMAT_NAME, {
		title: __( 'Annotation', 'plasaku-term-annotation-manager' ),
		tagName: 'span',
		className: 'cam-anno',
		attributes: {
			'data-cam-desc': 'data-cam-desc',
			'data-cam-format': 'data-cam-format',
			'data-cam-url': 'data-cam-url',
			'data-cam-term': 'data-cam-term'
		},
		edit: Edit
	} );

	/* ------------------------------------------------------------------ *
	 * 投稿内の注釈一覧（サイドバーパネル）
	 * ------------------------------------------------------------------ */

	const registerPlugin = wp.plugins && wp.plugins.registerPlugin;
	const PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	const FORMAT_LABEL = {
		tooltip: __( 'Tooltip', 'plasaku-term-annotation-manager' ),
		annotation: __( 'Annotation', 'plasaku-term-annotation-manager' ),
		footnote: __( 'Footnote', 'plasaku-term-annotation-manager' )
	};

	/**
	 * 編集中の本文 HTML から注釈 mark を抽出する（表示専用、本文は変更しない）。
	 */
	function parseAnnotations( html ) {
		const list = [];
		if ( ! html || ! window.DOMParser ) {
			return list;
		}
		const doc = new window.DOMParser().parseFromString( html, 'text/html' );
		const nodes = doc.querySelectorAll( 'span.cam-anno' );
		for ( let i = 0; i < nodes.length; i++ ) {
			const n = nodes[ i ];
			const term = n.getAttribute( 'data-cam-term' ) || '';
			list.push( {
				text: ( n.textContent || '' ).trim(),
				desc: n.getAttribute( 'data-cam-desc' ) || '',
				// 用語リンクで形式未指定なら「用語の既定」表示（フロントで用語値が使われる）。
				format: n.getAttribute( 'data-cam-format' ) || ( term ? '' : 'tooltip' ),
				term: term
			} );
		}
		return list;
	}

	function ListPanel() {
		if ( ! PluginDocumentSettingPanel ) {
			return null;
		}
		const content = data.useSelect( function ( select ) {
			const editor = select( 'core/editor' );
			return editor ? editor.getEditedPostContent() : '';
		}, [] );

		const items = parseAnnotations( content );

		const rows = items.length
			? items.map( function ( item, idx ) {
				return el(
					'li',
					{ key: idx, className: 'cam-anno-list__item', style: { padding: '6px 0', borderBottom: '1px solid #f0f0f1' } },
					el( 'strong', null, item.text || __( '(No text)', 'plasaku-term-annotation-manager' ) ),
					el( 'span', { style: { float: 'right', color: '#757575', fontSize: '11px' } }, FORMAT_LABEL[ item.format ] || ( item.term ? __( 'Term default', 'plasaku-term-annotation-manager' ) : item.format ) ),
					item.desc
						? el( 'div', { style: { color: '#50575e', fontSize: '12px' } }, item.desc )
						: ( item.term ? el( 'div', { style: { color: '#757575', fontSize: '12px', fontStyle: 'italic' } }, __( 'Uses the content of the registered term', 'plasaku-term-annotation-manager' ) ) : null )
				);
			} )
			: [ el( 'li', { key: 'empty', style: { color: '#757575' } }, __( 'There are no annotations in this post.', 'plasaku-term-annotation-manager' ) ) ];

		return el(
			PluginDocumentSettingPanel,
			/* translators: %d: number of annotations in the current post. */
			{ name: 'plg-cam-annotation-list', title: sprintf( __( 'Annotations in this post (%d)', 'plasaku-term-annotation-manager' ), items.length ) },
			el( 'ul', { className: 'cam-anno-list', style: { margin: 0, maxHeight: '40vh', overflowY: 'auto' } }, rows )
		);
	}

	if ( registerPlugin && PluginDocumentSettingPanel ) {
		registerPlugin( 'plg-cam-annotation-list', { render: ListPanel, icon: null } );
	}

	/* ------------------------------------------------------------------ *
	 * エディタキャンバスの形式バッジ解決
	 *
	 * 用語リンク注釈は形式を上書きしていない限り data-cam-format を保存しないため、
	 * CSS だけでは既定の "用" バッジしか出せない。ここで用語 ID から既定形式を解決し、
	 * 用語 ID 別の CSS ルール（バッジ文字・差し色）をキャンバスへ動的注入する。
	 * span 自体は書き換えず <style> を入れ替えるだけなので、ブロックエディタの
	 * 再描画と競合しない。上書き形式がある注釈は :not([data-cam-format]) で除外し、
	 * 既存の data-cam-format ルール（上書き）を優先させる。
	 * ------------------------------------------------------------------ */

	( function setupCanvasFormatBadges() {
		if ( ! apiFetch || ! data || ! data.select || ! window.DOMParser ) {
			return;
		}

		const STYLE_ID = 'cam-term-format-hints';
		const BADGE = {
			tooltip: { label: _x( 'tip', 'editor canvas format badge', 'plasaku-term-annotation-manager' ), accent: '#6366f1' },
			annotation: { label: _x( 'note', 'editor canvas format badge', 'plasaku-term-annotation-manager' ), accent: '#f59e0b' },
			footnote: { label: _x( 'fn', 'editor canvas format badge', 'plasaku-term-annotation-manager' ), accent: '#0ea5e9' }
		};
		// 用語 ID の既定形式を解決するまでのフォールバックバッジ。
		const TERM_BADGE = _x( 'term', 'editor canvas format badge', 'plasaku-term-annotation-manager' );

		// 訳文をそのまま CSS の content: に埋めると、`"` を含む訳で文字列が閉じて
		// スタイルシート全体が無効になる（訳文は GlotPress 経由で第三者が書ける）。
		// JSON 文字列リテラルは CSS 文字列としてもそのまま妥当なので流用する。
		function cssString( value ) {
			return JSON.stringify( String( value ) );
		}

		// 形式を明示した注釈と、未解決の用語リンクのバッジ。CSS ファイルではなく
		// ここから出す（`content:` は翻訳できないため）。
		function baseCss() {
			let css = '.cam-anno[data-cam-term]::before{content:' + cssString( TERM_BADGE ) + ';}';
			Object.keys( BADGE ).forEach( function ( fmt ) {
				css += '.cam-anno[data-cam-format="' + fmt + '"]::before{content:'
					+ cssString( BADGE[ fmt ].label ) + ';}';
			} );
			return css;
		}

		const formatCache = {}; // id -> format
		const pending = {};     // id -> true（取得中）

		function resolveFormat( id, onDone ) {
			if ( formatCache[ id ] ) { onDone(); return; }
			if ( pending[ id ] ) { return; }
			pending[ id ] = true;
			apiFetch( { path: TERMS_PATH + '/' + encodeURIComponent( id ) } )
				.then( function ( term ) {
					pending[ id ] = false;
					formatCache[ id ] = ( term && BADGE[ term.format ] ) ? term.format : 'tooltip';
					onDone();
				} )
				.catch( function () { pending[ id ] = false; } );
		}

		function collectTermIds( html ) {
			const ids = [];
			const seen = {};
			if ( ! html ) { return ids; }
			const doc = new window.DOMParser().parseFromString( html, 'text/html' );
			const nodes = doc.querySelectorAll( 'span.cam-anno[data-cam-term]' );
			for ( let i = 0; i < nodes.length; i++ ) {
				const n = nodes[ i ];
				// 形式を上書きしている注釈は既存ルールに任せる。
				if ( n.getAttribute( 'data-cam-format' ) ) { continue; }
				const id = n.getAttribute( 'data-cam-term' );
				if ( id && ! seen[ id ] ) { seen[ id ] = true; ids.push( id ); }
			}
			return ids;
		}

		function buildCss( ids ) {
			// 静的規則を先に出し、ID 別の上書きを後ろに積む（ソース順で後勝ち）。
			let css = baseCss();
			for ( let i = 0; i < ids.length; i++ ) {
				const id = ids[ i ];
				const fmt = formatCache[ id ];
				if ( ! fmt || ! BADGE[ fmt ] ) { continue; }
				const sel = '.cam-anno[data-cam-term="' + id + '"]:not([data-cam-format])';
				css += sel + '{--cam-anno-accent:' + BADGE[ fmt ].accent + ';}';
				css += sel + '::before{content:' + cssString( BADGE[ fmt ].label ) + ';}';
			}
			return css;
		}

		function canvasDocs() {
			const docs = [ document ];
			const iframes = document.querySelectorAll( 'iframe[name="editor-canvas"]' );
			for ( let i = 0; i < iframes.length; i++ ) {
				try {
					if ( iframes[ i ].contentDocument ) { docs.push( iframes[ i ].contentDocument ); }
				} catch ( e ) {}
			}
			return docs;
		}

		function injectCss( css ) {
			const docs = canvasDocs();
			for ( let i = 0; i < docs.length; i++ ) {
				const doc = docs[ i ];
				const head = doc.head || doc.documentElement;
				if ( ! head ) { continue; }
				let style = doc.getElementById( STYLE_ID );
				if ( ! style ) {
					style = doc.createElement( 'style' );
					style.id = STYLE_ID;
					head.appendChild( style );
				}
				if ( style.textContent !== css ) { style.textContent = css; }
			}
		}

		function update() {
			const editor = data.select( 'core/editor' );
			const content = editor ? editor.getEditedPostContent() : '';
			const ids = collectTermIds( content );
			injectCss( buildCss( ids ) );
			for ( let i = 0; i < ids.length; i++ ) {
				if ( ! formatCache[ ids[ i ] ] ) {
					resolveFormat( ids[ i ], scheduleUpdate );
				}
			}
		}

		let scheduled = false;
		function scheduleUpdate() {
			if ( scheduled ) { return; }
			scheduled = true;
			window.setTimeout( function () { scheduled = false; update(); }, 250 );
		}

		if ( data.subscribe ) {
			data.subscribe( scheduleUpdate );
		}
		// 初期描画と iframe マウント待ち（数秒だけ再試行）。
		let tries = 0;
		const iv = window.setInterval( function () {
			update();
			if ( ++tries >= 20 ) { window.clearInterval( iv ); }
		}, 300 );
	} )();

	/* ------------------------------------------------------------------ *
	 * 自動抽出候補パネル（個別記事）
	 *
	 * 未保存本文（getEditedPostContent）を REST でスキャンし、検出された登録用語を候補と
	 * して提示する。採用すると本文ブロックへ手動注釈と同形の <span class="cam-anno"> を
	 * 挿入する。解除は手動注釈と同じく本文側で行う（パネルに解除ボタンは無い）。
	 * ------------------------------------------------------------------ */

	( function setupAutoExtractPanel() {
		if ( ! registerPlugin || ! PluginDocumentSettingPanel || ! apiFetch || ! data ) {
			return;
		}

		const cfg = window.plgCamEditorData || {};
		const SCAN_PATH = cfg.scanPath || '/plg-cam/v1/extract/scan';
		const DECORATE_PATH = cfg.decoratePath || '/plg-cam/v1/extract/decorate';
		const ACTIVE_PATH = cfg.activePath || '/plg-cam/v1/extract/active/';
		const IGNORE_PATH = cfg.ignorePath || '/plg-cam/v1/extract/ignore/';
		const ADMIN_URL = cfg.adminUrl || '';
		const EXCLUDED_TAGS = ( cfg.excludedTags || [] ).map( function ( t ) { return String( t ).toLowerCase(); } );

		// マーク書き戻し対象のリッチテキスト系ブロックと、その本文属性名。
		// これ以外（見出しは安全側で対象外、未知ブロック等）は自動マークしない。
		// 詩（core/verse）を足さない。保存すると pre になり、候補パネル・表側は pre の中を除外する。
		const RICHTEXT_ATTR = {
			'core/paragraph': 'content',
			'core/list-item': 'content',
			'core/quote': 'citation',
			'core/pullquote': 'value'
		};

		const SCOPE_OPTIONS = [
			{ label: _x( 'First occurrence only', 'insertion scope', 'plasaku-term-annotation-manager' ), value: 'first' },
			{ label: __( 'All occurrences', 'plasaku-term-annotation-manager' ), value: 'all' },
			{ label: __( 'Once per paragraph', 'plasaku-term-annotation-manager' ), value: 'paragraph' }
		];

		function scopeLabel( value ) {
			return SCOPE_OPTIONS.filter( function ( o ) { return o.value === value; } )[ 0 ].label;
		}

		// 出現単位の候補を用語単位に畳む（除外の理由が無い最初の出現を代表にする）。
		// first_only_dup を代表にしない。マークのある用語が、入れられる所が無いのに候補に出る。
		function groupByTerm( cands ) {
			const byTerm = {};
			const order = [];
			for ( let i = 0; i < cands.length; i++ ) {
				const c = cands[ i ];
				if ( c.excluded_reason ) { continue; }
				if ( ! byTerm[ c.term_id ] ) { byTerm[ c.term_id ] = c; order.push( c.term_id ); }
			}
			return order.map( function ( id ) { return byTerm[ id ]; } );
		}

		// 本文ブロックを再帰的に集め、マーク対象（リッチテキスト系）のみ抽出する。
		// WP 6.4+ では content 属性が文字列ではなく RichTextData オブジェクトのことがあるため
		// String() で HTML 文字列へ正規化する（RichTextData.toString() は内部 HTML を返す）。
		function collectEditableBlocks( be ) {
			const out = [];
			function walk( blocks ) {
				for ( let i = 0; i < blocks.length; i++ ) {
					const b = blocks[ i ];
					if ( isHiddenBlock( b ) ) { continue; }
					const attr = RICHTEXT_ATTR[ b.name ];
					if ( attr && b.attributes && null != b.attributes[ attr ] ) {
						out.push( { clientId: b.clientId, attr: attr, html: String( b.attributes[ attr ] ) } );
					}
					if ( b.innerBlocks && b.innerBlocks.length ) { walk( b.innerBlocks ); }
				}
			}
			walk( be.getBlocks() );
			return out;
		}

		function isHiddenBlock( b ) {
			return !! ( b.attributes && b.attributes.metadata && false === b.attributes.metadata.blockVisibility );
		}

		// サーバーが初出を投稿全体で決めるための文脈。書けるブロックの本文属性を data-cam-frag="i"（i は blocks の番号）で包む。
		// 非表示のブロックも外さない。表側と同じく、サーバーの do_blocks に落とさせる（改ページの位置も表側と同じになる）。
		function buildContext( be, blocks ) {
			if ( ! wp.blocks || ! wp.blocks.serialize ) { return ''; }
			const index = {};
			blocks.forEach( function ( b, i ) { index[ b.clientId ] = i; } );
			function wrap( list ) {
				return list.map( function ( b ) {
					const copy = Object.assign( {}, b, { innerBlocks: wrap( b.innerBlocks || [] ) } );
					const i = index[ b.clientId ];
					if ( undefined !== i ) {
						copy.attributes = Object.assign( {}, b.attributes );
						copy.attributes[ blocks[ i ].attr ] = '<span data-cam-frag="' + i + '">' + blocks[ i ].html + '</span>';
					}
					return copy;
				} );
			}
			try {
				return wp.blocks.serialize( wrap( be.getBlocks() ) );
			} catch ( e ) {
				return '';
			}
		}

		// 表側（Content_Filter::rendered_term_ids）と同じ判定にする。ずれると、保存しても外れない用語をいつまでも挿入しない。
		function markedTermIds( be ) {
			const ids = [];
			if ( ! be || ! window.DOMParser || ! wp.blocks || ! wp.blocks.serialize ) { return ids; }
			function visible( blocks ) {
				return blocks.filter( function ( b ) { return ! isHiddenBlock( b ); } ).map( function ( b ) {
					return Object.assign( {}, b, { innerBlocks: visible( b.innerBlocks || [] ) } );
				} );
			}
			const html = wp.blocks.serialize( visible( be.getBlocks() ) );
			if ( -1 === html.indexOf( 'cam-anno' ) ) { return ids; }
			const nodes = new window.DOMParser().parseFromString( html, 'text/html' ).querySelectorAll( 'span.cam-anno[data-cam-term]' );
			for ( let i = 0; i < nodes.length; i++ ) {
				let excluded = false;
				for ( let p = nodes[ i ].parentElement; p && ! excluded; p = p.parentElement ) {
					excluded = EXCLUDED_TAGS.indexOf( p.tagName.toLowerCase() ) !== -1;
				}
				const id = parseInt( nodes[ i ].getAttribute( 'data-cam-term' ), 10 );
				if ( ! excluded && id > 0 && ids.indexOf( id ) === -1 ) { ids.push( id ); }
			}
			return ids;
		}

		function rawOf( parts ) {
			return parts.map( function ( p ) { return 'string' === typeof p ? p : p.text; } ).join( '' );
		}

		function termsOf( parts ) {
			const ids = [];
			parts.forEach( function ( p ) {
				if ( 'string' !== typeof p && ids.indexOf( p.term_id ) === -1 ) { ids.push( p.term_id ); }
			} );
			return ids;
		}

		// 日本語の変換中はストアの内容が変わらないので、内容の比較だけでは書き込みを止められない。
		function editingClientIds( be ) {
			let active = document.activeElement;
			if ( active && 'IFRAME' === active.tagName ) {
				try { active = active.contentDocument ? active.contentDocument.activeElement : null; } catch ( e ) { active = null; }
			}
			if ( ! active ) { return []; }
			const holder = active.closest ? active.closest( '[data-block]' ) : null;
			// 「HTML として編集」のテキストエリアも、フォーカスを外すまでストアに書かない。
			if ( ! active.isContentEditable && ! ( holder && 'TEXTAREA' === active.tagName ) ) { return []; }
			const ids = [];
			if ( holder ) { ids.push( holder.getAttribute( 'data-block' ) ); }
			[ be.getSelectionStart(), be.getSelectionEnd() ].forEach( function ( sel ) {
				if ( sel && sel.clientId ) { ids.push( sel.clientId ); }
			} );
			return ids;
		}

		// 出すのは REST のエラー（素のオブジェクト）の文言だけ。JS の例外（Error）と、PHP が止まったときの HTML の文言は出さない。
		function restMessage( e, fallback ) {
			const message = ( e && ! ( e instanceof Error ) && 'string' === typeof e.message ) ? e.message : '';
			return message && message.indexOf( '<' ) === -1 ? message : fallback;
		}

		function AutoExtractPanel() {
			const postId = data.useSelect( function ( select ) {
				const e = select( 'core/editor' );
				return e ? e.getCurrentPostId() : 0;
			}, [] );

			const scanningS = useState( false ); const scanning = scanningS[ 0 ]; const setScanning = scanningS[ 1 ];
			const scannedS = useState( false ); const scanned = scannedS[ 0 ]; const setScanned = scannedS[ 1 ];
			const candsS = useState( [] ); const cands = candsS[ 0 ]; const setCands = candsS[ 1 ];
			const pendingS = useState( [] ); const pending = pendingS[ 0 ]; const setPending = pendingS[ 1 ];
			const ignoredS = useState( [] ); const ignored = ignoredS[ 0 ]; const setIgnored = ignoredS[ 1 ];
			const dismissedS = useState( [] ); const dismissed = dismissedS[ 0 ]; const setDismissed = dismissedS[ 1 ];
			const appliedS = useState( [] ); const appliedIds = appliedS[ 0 ]; const setAppliedIds = appliedS[ 1 ];
			const busyS = useState( false ); const busy = busyS[ 0 ]; const setBusy = busyS[ 1 ];
			const scopeS = useState( 'first' ); const scope = scopeS[ 0 ]; const setScope = scopeS[ 1 ];
			const noticeS = useState( '' ); const notice = noticeS[ 0 ]; const setNotice = noticeS[ 1 ];
			const previewsS = useState( {} ); const previews = previewsS[ 0 ]; const setPreviews = previewsS[ 1 ];
			const sessionMarkedS = useState( [] ); const sessionMarked = sessionMarkedS[ 0 ]; const setSessionMarked = sessionMarkedS[ 1 ];

			const saveState = data.useSelect( function ( select ) {
				const e = select( 'core/editor' );
				return {
					saving: !! e && e.isSavingPost() && ! e.isAutosavingPost(),
					ok: !! e && e.didPostSaveRequestSucceed()
				};
			}, [] );
			const wasSaving = useRef( false );

			useEffect( function () {
				if ( ! postId ) { return; }
				// 方式C（バッチで適用された未反映の用語）と「今後無視」を読み込む。
				// 保存済みの本文にマークがある用語は、開いた時点で外す（保存の後の片付けが走らなかった分）。
				apiFetch( { path: ACTIVE_PATH + postId } )
					.then( function ( items ) {
						if ( ! items || ! items.length ) { return items || []; }
						return apiFetch( { path: ACTIVE_PATH + postId, method: 'POST', data: { remove_marked: true } } );
					} )
					.then( function ( items ) { setPending( items || [] ); } ).catch( function () {} );
				apiFetch( { path: IGNORE_PATH + postId } )
					.then( function ( items ) { setIgnored( items || [] ); } ).catch( function () {} );
			}, [ postId ] );

			useEffect( function () {
				const was = wasSaving.current;
				wasSaving.current = saveState.saving;
				if ( ! was || saveState.saving || ! saveState.ok || ! postId || ! pending.length ) { return; }
				// 保存の後に外す。保存前に外すと、保存されなかったときに用語が表側から消える。
				apiFetch( { path: ACTIVE_PATH + postId, method: 'POST', data: { remove_marked: true } } )
					.then( function ( items ) { setPending( items || [] ); setSessionMarked( [] ); } )
					.catch( function () {} );
			}, [ saveState.saving, saveState.ok ] );

			const ignoredIds = ignored.map( function ( i ) { return i.term_id; } );

			function runScan() {
				const editor = data.select( 'core/editor' );
				const content = editor ? editor.getEditedPostContent() : '';
				setScanning( true ); setNotice( '' );
				// 再スキャンではセッションの採用済みフィルタをリセットする。本文に残るマークは
				// スキャン側が existing_mark で除外するので、削除済み・未マークの語だけが再び候補になる。
				setAppliedIds( [] );
				apiFetch( { path: SCAN_PATH, method: 'POST', data: { content: content, post_id: postId, scope: scope } } )
					.then( function ( items ) { setCands( items || [] ); setScanned( true ); setScanning( false ); } )
					.catch( function ( e ) { setNotice( restMessage( e, __( 'The scan failed.', 'plasaku-term-annotation-manager' ) ) ); setScanning( false ); } );
			}

			// 候補は採用範囲で変わる（マークのある用語は、初出のみでは出ない）ので、切り替えたらスキャンし直す。
			useEffect( function () {
				if ( scanned ) { runScan(); }
			}, [ scope ] );

			function applyMarks( termIds, opts ) {
				opts = opts || {};
				const be = data.select( 'core/block-editor' );
				if ( ! be ) { setNotice( __( 'Could not access the editor.', 'plasaku-term-annotation-manager' ) ); return; }
				const blocks = collectEditableBlocks( be );
				if ( ! blocks.length ) { setNotice( __( 'There are no content blocks that can be marked.', 'plasaku-term-annotation-manager' ) ); return; }

				setBusy( true ); setNotice( '' );
				const sent = {};
				blocks.forEach( function ( b ) { sent[ b.clientId ] = b; } );

				apiFetch( { path: DECORATE_PATH, method: 'POST', data: {
					blocks: blocks.map( function ( b ) { return { id: b.clientId, html: b.html }; } ),
					term_ids: termIds || [],
					context: buildContext( be, blocks ),
					scope: scope,
					// 本文へ適用は、採用範囲ではなく公開ページの差し込みと同じ付け方で書く（サーバーが決める）。
					source: opts.bridge ? 'active' : undefined,
					post_id: postId
				} } ).then( function ( res ) {
					const returned = ( res && res.blocks ) ? res.blocks : [];
					const unplaced = ( res && res.unplaced ) ? res.unplaced.slice() : [];
					const outside = ( res && res.outside ) ? res.outside : [];
					const editing = editingClientIds( be );
					const now = {};
					collectEditableBlocks( be ).forEach( function ( b ) { now[ b.clientId ] = b; } );
					const skippedTerms = [];
					const ready = [];
					let skipped = 0;
					returned.forEach( function ( u ) {
						const s = sent[ u.id ];
						const parts = ( s && Array.isArray( u.parts ) && rawOf( u.parts ) === s.html ) ? u.parts : null;
						if ( ! parts ) {
							( Array.isArray( u.applied ) ? u.applied : [] ).forEach( function ( id ) { if ( unplaced.indexOf( id ) === -1 ) { unplaced.push( id ); } } );
							return;
						}
						const cur = now[ u.id ];
						// 送った後に変わったブロックへ書くと、通信中に打った文字が巻き戻る。
						if ( cur && cur.attr === s.attr && cur.html === s.html && editing.indexOf( u.id ) === -1 ) {
							ready.push( { id: u.id, attr: s.attr, parts: parts } );
							return;
						}
						skipped++;
						termsOf( parts ).forEach( function ( id ) { if ( skippedTerms.indexOf( id ) === -1 ) { skippedTerms.push( id ); } } );
					} );

					// 一部のブロックにしか書けない用語は、どこにも書かない（押し直したときに同じ段落へ 2 つ目が入るため）。
					const held = unplaced.concat( skippedTerms );
					const ids = [];
					const attrs = {};
					const written = [];
					ready.forEach( function ( r ) {
						let html = '';
						let marked = false;
						r.parts.forEach( function ( p ) {
							if ( 'string' === typeof p ) { html += p; return; }
							if ( held.indexOf( p.term_id ) !== -1 ) { html += p.text; return; }
							html += p.open + p.text + '</span>';
							marked = true;
							if ( written.indexOf( p.term_id ) === -1 ) { written.push( p.term_id ); }
						} );
						if ( ! marked ) { return; }
						ids.push( r.id );
						attrs[ r.id ] = {};
						attrs[ r.id ][ r.attr ] = html;
					} );
					if ( ids.length ) {
						data.dispatch( 'core/block-editor' ).updateBlockAttributes( ids, attrs, true );
					}

					setAppliedIds( function ( prev ) {
						return prev.concat( written.filter( function ( id ) { return prev.indexOf( id ) === -1; } ) );
					} );
					setBusy( false );

					const notes = [];
					if ( written.length ) {
						/* translators: %d: number of terms applied to the content. */
						const appliedTpl = _n( 'Applied to the content (%d term). It is saved when you update the post.', 'Applied to the content (%d terms). They are saved when you update the post.', written.length, 'plasaku-term-annotation-manager' );
						/* translators: %d: number of terms inserted into the content. */
						const insertedTpl = _n( 'Inserted into the content (%d term). It is saved when you update the post.', 'Inserted into the content (%d terms). They are saved when you update the post.', written.length, 'plasaku-term-annotation-manager' );
						notes.push( sprintf( opts.bridge ? appliedTpl : insertedTpl, written.length ) );
					}
					if ( skipped ) {
						/* translators: %d: number of blocks that were being edited while the request was in progress. */
						const skippedTpl = _n( 'Nothing was inserted into %d block because it was being edited. Click again to insert.', 'Nothing was inserted into %d blocks because they were being edited. Click again to insert.', skipped, 'plasaku-term-annotation-manager' );
						notes.push( sprintf( skippedTpl, skipped ) );
					}
					const notInserted = ( termIds || [] ).filter( function ( id ) {
						return written.indexOf( id ) === -1 && skippedTerms.indexOf( id ) === -1;
					} ).length;
					if ( ! opts.bridge && outside.length ) {
						/* translators: 1: number of terms whose first occurrence is in a block that cannot be marked, 2: label of the "All occurrences" insertion scope, 3: label of the "Once per paragraph" insertion scope. */
						const outsideFirstTpl = _n( '%1$d term was not inserted because its first occurrence is in a place that cannot be marked, such as a table cell or a caption. If it also appears in other paragraphs, you can insert it by setting the insertion scope to “%2$s” or “%3$s”. Annotate table cells and similar places by hand.', '%1$d terms were not inserted because their first occurrences are in places that cannot be marked, such as table cells or captions. If they also appear in other paragraphs, you can insert them by setting the insertion scope to “%2$s” or “%3$s”. Annotate table cells and similar places by hand.', outside.length, 'plasaku-term-annotation-manager' );
						/* translators: %d: number of terms that could only be inserted into blocks that cannot be marked. */
						const outsideOnlyTpl = _n( '%d term was not inserted because it could only go in places that cannot be marked, such as table cells or captions (annotate it by hand).', '%d terms were not inserted because they could only go in places that cannot be marked, such as table cells or captions (annotate them by hand).', outside.length, 'plasaku-term-annotation-manager' );
						notes.push( 'first' === scope
							? sprintf( outsideFirstTpl, outside.length, scopeLabel( 'all' ), scopeLabel( 'paragraph' ) )
							: sprintf( outsideOnlyTpl, outside.length ) );
					}
					if ( opts.bridge && notInserted > 0 ) {
						/* translators: %d: number of terms that could not be inserted into the content. */
						const keptTpl = _n( '%d term could not be inserted into the content and remains applied by a batch run.', '%d terms could not be inserted into the content and remain applied by a batch run.', notInserted, 'plasaku-term-annotation-manager' );
						notes.push( sprintf( keptTpl, notInserted ) );
					} else if ( ! opts.bridge && unplaced.length && ( written.length || skipped ) ) {
						/* translators: %d: number of terms that were not inserted because the HTML of their block could not be read. */
						const unplacedTpl = _n( '%d term was not inserted because the HTML of its block could not be read.', '%d terms were not inserted because the HTML of their blocks could not be read.', unplaced.length, 'plasaku-term-annotation-manager' );
						notes.push( sprintf( unplacedTpl, unplaced.length ) );
					}
					if ( ! notes.length ) {
						notes.push( unplaced.length
							? __( 'Nothing was inserted because the HTML of the blocks could not be read.', 'plasaku-term-annotation-manager' )
							: __( 'There was no place in the content to insert into (text inside links, headings, code and shortcodes is excluded).', 'plasaku-term-annotation-manager' ) );
					}
					/* translators: 1: a sentence of a notice, 2: the sentence that follows it. */
					const joinTpl = _x( '%1$s %2$s', 'two sentences of a notice', 'plasaku-term-annotation-manager' );
					setNotice( notes.reduce( function ( all, note ) { return sprintf( joinTpl, all, note ); } ) );
					if ( opts.afterApply ) { opts.afterApply( written ); }
				} ).catch( function ( e ) { setBusy( false ); setNotice( restMessage( e, __( 'Insertion failed.', 'plasaku-term-annotation-manager' ) ) ); } );
			}

			function addSessionMarked( ids ) {
				setSessionMarked( function ( prev ) {
					return prev.concat( ids.filter( function ( id ) { return prev.indexOf( id ) === -1; } ) );
				} );
			}

			function applyBridge( ids ) {
				const marked = markedTermIds( data.select( 'core/block-editor' ) );
				const already = ids.filter( function ( id ) { return marked.indexOf( id ) !== -1; } );
				const toInsert = ids.filter( function ( id ) { return marked.indexOf( id ) === -1; } );
				setSessionMarked( already );
				if ( ! toInsert.length ) {
					setNotice( __( 'Already marked in the content. Update the post to finalize.', 'plasaku-term-annotation-manager' ) );
					return;
				}
				applyMarks( toInsert, { bridge: true, afterApply: addSessionMarked } );
			}

			function dismiss( term ) { setDismissed( dismissed.concat( [ term.term_id ] ) ); }

			function ignoreForever( term ) {
				apiFetch( { path: IGNORE_PATH + postId, method: 'POST', data: { term_id: term.term_id } } )
					.then( function ( list ) { setIgnored( list || [] ); } ).catch( function () {} );
			}

			function restore( id ) {
				apiFetch( { path: IGNORE_PATH + postId, method: 'DELETE', data: { term_id: id } } )
					.then( function ( list ) { setIgnored( list || [] ); } ).catch( function () {} );
			}

			function goToTerm( term ) {
				window.open( ADMIN_URL + '&plg_cam_term=' + encodeURIComponent( term.term_id ), '_blank' );
			}

			// プレビュー: 採用したらどう表示されるか（形式 + 説明文 + URL）を行内に展開する。
			function togglePreview( term ) {
				const id = term.term_id;
				if ( previews[ id ] ) {
					setPreviews( function ( prev ) { const n = Object.assign( {}, prev ); delete n[ id ]; return n; } );
					return;
				}
				setPreviews( function ( prev ) { const n = Object.assign( {}, prev ); n[ id ] = { loading: true }; return n; } );
				apiFetch( { path: TERMS_PATH + '/' + encodeURIComponent( id ) } )
					.then( function ( t ) { setPreviews( function ( prev ) { const n = Object.assign( {}, prev ); n[ id ] = t || {}; return n; } ); } )
					.catch( function () { setPreviews( function ( prev ) { const n = Object.assign( {}, prev ); n[ id ] = { error: true }; return n; } ); } );
			}

			const visible = groupByTerm( cands ).filter( function ( c ) {
				return appliedIds.indexOf( c.term_id ) === -1 &&
					ignoredIds.indexOf( c.term_id ) === -1 &&
					dismissed.indexOf( c.term_id ) === -1;
			} );
			const visibleIds = visible.map( function ( c ) { return c.term_id; } );

			const children = [];

			children.push( el( 'div', { key: 'top', style: { display: 'flex', gap: '6px', alignItems: 'flex-end', marginBottom: '8px' } },
				el( Button, {
					variant: 'secondary', onClick: runScan, isBusy: scanning, disabled: scanning || busy || ! postId
				}, scanning ? __( 'Scanning…', 'plasaku-term-annotation-manager' ) : __( 'Scan the content', 'plasaku-term-annotation-manager' ) ),
				el( SelectControl, {
					label: __( 'Insertion scope', 'plasaku-term-annotation-manager' ),
					value: scope, options: SCOPE_OPTIONS, onChange: setScope, disabled: scanning || busy,
					__nextHasNoMarginBottom: true
				} )
			) );

			if ( visible.length ) {
				/* translators: %d: number of candidate terms that will be inserted. */
				const insertAllTpl = __( 'Insert all into the content (%d)', 'plasaku-term-annotation-manager' );
				children.push( el( Button, {
					key: 'all', variant: 'primary', isBusy: busy, disabled: busy,
					onClick: function () { applyMarks( visibleIds ); },
					style: { marginBottom: '8px' }
				}, sprintf( insertAllTpl, visible.length ) ) );
			}

			if ( notice ) {
				children.push( el( 'p', { key: 'notice', style: { color: '#50575e', fontSize: '12px', margin: '4px 0 8px' } }, notice ) );
			}

			// 方式C（バッチで適用済み・本文未反映）の用語があればブリッジを出す。
			const pendingIds = pending.map( function ( i ) { return i.term_id; } );
			const bridgeCount = pendingIds.filter( function ( id ) { return sessionMarked.indexOf( id ) === -1; } ).length;
			if ( pending.length ) {
				/* translators: %d: number of terms applied by a batch run. */
				const bridgeTpl = _n( 'There is %d term applied by a batch run (not yet in the content).', 'There are %d terms applied by a batch run (not yet in the content).', bridgeCount, 'plasaku-term-annotation-manager' );
				children.push( el( 'div', { key: 'bridge', className: 'cam-bridge', style: { margin: '0 0 10px', padding: '8px 10px', background: '#eff6ff', border: '1px solid #bfdbfe', borderRadius: '4px' } },
					el( 'div', { style: { fontSize: '12px', color: '#1e40af', marginBottom: '6px' } },
						bridgeCount
							? sprintf( bridgeTpl, bridgeCount )
							: __( 'The terms applied by a batch run are now marked in the content. They are finalized when you update the post.', 'plasaku-term-annotation-manager' ) ),
					el( Button, {
						variant: 'secondary', isBusy: busy, disabled: busy,
						onClick: function () { applyBridge( pendingIds ); }
					}, __( 'Apply to the content', 'plasaku-term-annotation-manager' ) )
				) );
			}

			if ( scanned && ! visible.length ) {
				children.push( el( 'p', { key: 'empty', style: { color: '#757575', fontSize: '12px' } },
					__( 'There are no candidates to insert.', 'plasaku-term-annotation-manager' ) ) );
			}

			const rows = visible.map( function ( c, idx ) {
				const fmtLabel = FORMAT_LABEL[ c.format ] || c.format;
				const rowKids = [
					el( 'div', { key: 'head', style: { display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', gap: '6px' } },
						el( 'strong', { style: { fontSize: '13px' } }, c.term_title || c.matched_text ),
						el( 'span', { style: { fontSize: '10px', color: '#757575', whiteSpace: 'nowrap' } }, ( fmtLabel || '' ) + ' · ' + ( c.confidence || 0 ) + '%' )
					),
					el( 'div', { key: 'ctx', style: { fontSize: '12px', color: '#50575e', margin: '2px 0 6px', lineHeight: 1.5 } },
						'…' + ( c.context_before || '' ),
						el( 'mark', { style: { background: '#fff3cd', padding: '0 1px' } }, c.matched_text ),
						( c.context_after || '' ) + '…'
					),
					el( 'div', { key: 'btns', style: { display: 'flex', flexWrap: 'wrap', gap: '4px' } },
						el( Button, { variant: 'primary', disabled: busy, onClick: function () { applyMarks( [ c.term_id ] ); } }, __( 'Insert', 'plasaku-term-annotation-manager' ) ),
						el( Button, { variant: 'tertiary', onClick: function () { dismiss( c ); } }, __( 'Dismiss', 'plasaku-term-annotation-manager' ) ),
						el( Button, { variant: 'tertiary', onClick: function () { ignoreForever( c ); } }, __( 'Ignore from now on', 'plasaku-term-annotation-manager' ) ),
						el( Button, { variant: 'tertiary', onClick: function () { togglePreview( c ); } }, previews[ c.term_id ] ? __( 'Close preview', 'plasaku-term-annotation-manager' ) : __( 'Preview', 'plasaku-term-annotation-manager' ) ),
						ADMIN_URL ? el( Button, { variant: 'link', onClick: function () { goToTerm( c ); } }, __( 'Go to the term', 'plasaku-term-annotation-manager' ) ) : null
					)
				];

				const pv = previews[ c.term_id ];
				if ( pv ) {
					let body;
					if ( pv.loading ) {
						body = el( 'span', { style: { color: '#757575' } }, __( 'Loading…', 'plasaku-term-annotation-manager' ) );
					} else if ( pv.error ) {
						body = el( 'span', { style: { color: '#b32d2e' } }, __( 'Could not load the preview.', 'plasaku-term-annotation-manager' ) );
					} else {
						const pfmt = c.format_override ? c.format : ( pv.format || c.format );
						body = el( wp.element.Fragment, null,
							el( 'span', { style: { display: 'inline-block', fontSize: '10px', color: '#1d4ed8', background: '#eff6ff', border: '1px solid #bfdbfe', borderRadius: '999px', padding: '0 8px', marginBottom: '4px' } }, FORMAT_LABEL[ pfmt ] || pfmt ),
							el( 'div', { style: { color: '#1e1e1e' } }, pv.desc || __( '(No description is set. Add a short description to the term.)', 'plasaku-term-annotation-manager' ) ),
							pv.url ? el( 'a', { href: pv.url, target: '_blank', rel: 'noopener', style: { fontSize: '11px' } }, __( 'Learn more', 'plasaku-term-annotation-manager' ) ) : null
						);
					}
					rowKids.push( el( 'div', {
						key: 'pv',
						style: { marginTop: '6px', padding: '8px 10px', background: '#f6f7f7', border: '1px solid #e0e0e0', borderRadius: '4px', fontSize: '12px', lineHeight: 1.6 }
					}, body ) );
				}

				return el( 'li', { key: 'c' + idx, style: { padding: '8px 0', borderBottom: '1px solid #f0f0f1' } }, rowKids );
			} );
			if ( rows.length ) {
				children.push( el( 'ul', { key: 'list', style: { margin: 0, listStyle: 'none', maxHeight: '46vh', overflowY: 'auto' } }, rows ) );
			}

			if ( ignored.length ) {
				children.push( el( 'details', { key: 'ign', style: { marginTop: '10px' } },
					el( 'summary', { style: { fontSize: '12px', color: '#757575', cursor: 'pointer' } },
						/* translators: %d: number of currently ignored terms. */
						sprintf( __( 'Currently ignored (%d)', 'plasaku-term-annotation-manager' ), ignored.length ) ),
					el( 'ul', { style: { margin: '6px 0 0', listStyle: 'none' } }, ignored.map( function ( it, i ) {
						return el( 'li', { key: 'i' + i, style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: '12px', padding: '2px 0' } },
							el( 'span', null, it.title || ( '#' + it.term_id ) ),
							el( Button, { variant: 'link', onClick: function () { restore( it.term_id ); } }, __( 'Restore', 'plasaku-term-annotation-manager' ) )
						);
					} ) )
				) );
			}

			children.push( el( 'p', { key: 'hint', style: { marginTop: '10px', fontSize: '11px', color: '#757575' } },
				__( 'Inserted terms are added to the content as annotations. To undo one, select the word in the content and choose "Remove annotation".', 'plasaku-term-annotation-manager' ) ) );

			return el( PluginDocumentSettingPanel, {
				name: 'plg-cam-auto-extract',
				/* translators: %d: number of auto-detected candidate terms. */
				title: sprintf( __( 'Term detection candidates (%d)', 'plasaku-term-annotation-manager' ), visible.length )
			}, children );
		}

		registerPlugin( 'plg-cam-auto-extract-panel', { render: AutoExtractPanel, icon: null } );
	} )();
} )( window.wp );
