/**
 * Plasaku Term Annotation Manager - glossary block (editor side).
 *
 * 用語集ブロック plg-cam/glossary をエディタ側に登録する。描画はサーバ
 * （Render\Glossary::render）に集約するダイナミックブロックで、編集側は
 * InspectorControls で属性を編集し wp.serverSideRender で実出力をプレビューする。
 * ビルド不要にするため JSX を使わず wp.* グローバル + createElement で実装している。
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.blockEditor || ! wp.element || ! wp.components ) {
		return;
	}

	const __ = wp.i18n.__;
	const el = wp.element.createElement;
	const registerBlockType = wp.blocks.registerBlockType;
	const InspectorControls = wp.blockEditor.InspectorControls;
	const useBlockProps = wp.blockEditor.useBlockProps;
	const PanelBody = wp.components.PanelBody;
	const SelectControl = wp.components.SelectControl;
	const RangeControl = wp.components.RangeControl;
	const TextControl = wp.components.TextControl;
	const ServerSideRender = wp.serverSideRender;

	const BLOCK_NAME = 'plg-cam/glossary';

	const SORT_OPTIONS = [
		{ label: __( 'Reading (kana)', 'plasaku-term-annotation-manager' ), value: 'kana' },
		{ label: __( 'Category', 'plasaku-term-annotation-manager' ), value: 'category' },
		{ label: __( 'Term name', 'plasaku-term-annotation-manager' ), value: 'title' }
	];

	const FORMAT_OPTIONS = [
		{ label: __( 'Short description', 'plasaku-term-annotation-manager' ), value: 'short' },
		{ label: __( 'Full description', 'plasaku-term-annotation-manager' ), value: 'detail' },
		{ label: __( 'Short and full description', 'plasaku-term-annotation-manager' ), value: 'both' }
	];

	// 「対象（確認ステータス）」の絞り込み UI は撤去（bulk-and-status-retire ADR 2026-06-29）。
	// status 属性とサーバ/ショートコードの絞り込み能力は後方互換のため温存する
	// （[plg_cam_glossary status="published"] は引き続き有効）。

	registerBlockType( BLOCK_NAME, {
		edit: function ( props ) {
			const a = props.attributes;
			const set = props.setAttributes;
			const blockProps = useBlockProps ? useBlockProps() : {};

			const inspector = el(
				InspectorControls,
				{},
				el(
					PanelBody,
					{ title: __( 'Glossary settings', 'plasaku-term-annotation-manager' ), initialOpen: true },
					el( SelectControl, {
						label: __( 'Sort order', 'plasaku-term-annotation-manager' ),
						value: a.sort,
						options: SORT_OPTIONS,
						onChange: function ( v ) { set( { sort: v } ); }
					} ),
					el( SelectControl, {
						label: __( 'Description to display', 'plasaku-term-annotation-manager' ),
						value: a.format,
						options: FORMAT_OPTIONS,
						onChange: function ( v ) { set( { format: v } ); }
					} ),
					el( RangeControl, {
						label: __( 'Columns', 'plasaku-term-annotation-manager' ),
						value: a.columns,
						min: 1,
						max: 4,
						onChange: function ( v ) { set( { columns: v ? v : 1 } ); }
					} ),
					el( TextControl, {
						label: __( 'Category (ID or slug, optional)', 'plasaku-term-annotation-manager' ),
						value: a.category,
						onChange: function ( v ) { set( { category: v } ); }
					} )
				)
			);

			const preview = ServerSideRender
				? el( ServerSideRender, { block: BLOCK_NAME, attributes: a } )
				: el( 'p', {}, __( 'The preview cannot be displayed.', 'plasaku-term-annotation-manager' ) );

			return el( 'div', blockProps, inspector, preview );
		},
		// サーバ描画に集約するため保存はしない（save()=>null）。
		save: function () {
			return null;
		}
	} );
} )( window.wp );
