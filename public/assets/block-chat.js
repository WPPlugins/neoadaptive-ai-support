/**
 * Block "AI Assistant" (ecomai/chat): editor side. No build step: plain script
 * using the editor's globals. The front end is drawn by PHP (ECOMAI_Blocks::render).
 * Texts and the list of displays come from PHP (window.ecomaiBlock), so they are
 * translated with the rest of the plugin.
 */
( function ( wp ) {
	'use strict';
	if ( ! wp || ! wp.blocks || ! wp.element || ! window.ecomaiBlock ) {
		return;
	}
	var el = wp.element.createElement;
	var cfg = window.ecomaiBlock;
	var t = cfg.i18n || {};
	var types = Array.isArray( cfg.types ) ? cfg.types : [];
	var editor = wp.blockEditor || wp.editor || {};

	function typeOf( value ) {
		for ( var i = 0; i < types.length; i++ ) {
			if ( types[ i ].value === value ) {
				return types[ i ];
			}
		}
		return types[ 0 ] || { value: 'inline', label: '', help: '' };
	}

	wp.blocks.registerBlockType( 'ecomai/chat', {
		apiVersion: 2,
		title: t.title || 'AI Assistant',
		description: t.description || '',
		icon: 'format-chat',
		category: 'widgets',
		keywords: [ 'chat', 'chatbot', 'support', 'assistant' ],
		supports: { html: false, multiple: false, align: [ 'wide', 'full' ] },
		attributes: { display: { type: 'string', default: 'inline' } },

		edit: function ( props ) {
			var current = typeOf( props.attributes.display );
			var blockProps = editor.useBlockProps ? editor.useBlockProps() : {};
			return el(
				'div',
				blockProps,
				el(
					'div',
					{ style: { border: '1px dashed currentColor', borderRadius: '10px', padding: '20px 22px', opacity: 0.9 } },
					el( 'strong', { style: { display: 'block', marginBottom: '4px' } }, ( t.title || '' ) + ': ' + current.label ),
					el( 'span', { style: { display: 'block', fontSize: '13px', opacity: 0.75 } }, t.preview || '' )
				)
			);
		},

		// Drawn on the server.
		save: function () {
			return null;
		}
	} );
} )( window.wp );
