/**
 * Editor script for the Employee Directory block.
 *
 * Written against the wp.* globals rather than ES modules so the plugin needs
 * no npm build step. The block is server-rendered: ServerSideRender calls the
 * same PHP renderer the front end uses, so the editor preview is always the
 * real output rather than an approximation that can drift.
 */
( function ( blocks, element, blockEditor, components, serverSideRender, i18n ) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;

	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;

	var PanelBody = components.PanelBody;
	var TextControl = components.TextControl;
	var RangeControl = components.RangeControl;
	var ToggleControl = components.ToggleControl;
	var SelectControl = components.SelectControl;

	blocks.registerBlockType( 'entra-sso/employee-directory', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps();

			var controls = el(
				InspectorControls,
				{ key: 'inspector' },
				el(
					PanelBody,
					{ title: __( 'Directory settings', 'entra-id-sso' ), initialOpen: true },
					el( TextControl, {
						label: __( 'Limit to department', 'entra-id-sso' ),
						help: __( 'Leave blank to show everyone. Must match the department name in Entra ID exactly.', 'entra-id-sso' ),
						value: attributes.department,
						onChange: function ( value ) {
							setAttributes( { department: value } );
						},
					} ),
					el( RangeControl, {
						label: __( 'People per page', 'entra-id-sso' ),
						value: attributes.perPage,
						min: 1,
						max: 100,
						onChange: function ( value ) {
							setAttributes( { perPage: value } );
						},
					} ),
					el( SelectControl, {
						label: __( 'Sort by', 'entra-id-sso' ),
						value: attributes.orderby,
						options: [
							{ label: __( 'Name', 'entra-id-sso' ), value: 'display_name' },
							{ label: __( 'Department', 'entra-id-sso' ), value: 'department' },
							{ label: __( 'Job title', 'entra-id-sso' ), value: 'job_title' },
						],
						onChange: function ( value ) {
							setAttributes( { orderby: value } );
						},
					} ),
					el( SelectControl, {
						label: __( 'Direction', 'entra-id-sso' ),
						value: attributes.order,
						options: [
							{ label: __( 'Ascending', 'entra-id-sso' ), value: 'ASC' },
							{ label: __( 'Descending', 'entra-id-sso' ), value: 'DESC' },
						],
						onChange: function ( value ) {
							setAttributes( { order: value } );
						},
					} ),
					el( ToggleControl, {
						label: __( 'Show search box', 'entra-id-sso' ),
						checked: !! attributes.showSearch,
						onChange: function ( value ) {
							setAttributes( { showSearch: value } );
						},
					} ),
					el( ToggleControl, {
						label: __( 'Show department filter', 'entra-id-sso' ),
						checked: !! attributes.showFilter,
						onChange: function ( value ) {
							setAttributes( { showFilter: value } );
						},
					} )
				)
			);

			var preview = el(
				'div',
				blockProps,
				el( serverSideRender, {
					block: 'entra-sso/employee-directory',
					attributes: attributes,
				} )
			);

			return [ controls, preview ];
		},

		// Dynamic block: markup comes from the PHP render_callback on every
		// request, so nothing is persisted into post content.
		save: function () {
			return null;
		},
	} );
}(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.serverSideRender,
	window.wp.i18n
) );
