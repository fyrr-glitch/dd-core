/* DailyDine blocks in the editor: a live preview of each section, plus two settings.
   "Preview food" picks which food to show while editing the template (blank = the first food);
   "Heading" replaces the section heading for every food. */
( function ( wp ) {
	var el = wp.element.createElement;
	var SSR = wp.serverSideRender;
	var Inspector = wp.blockEditor.InspectorControls;
	var Panel = wp.components.PanelBody;
	var Text = wp.components.TextControl;
	var useBlockProps = wp.blockEditor.useBlockProps;

	Object.keys( window.ddBlocks.blocks ).forEach( function ( slug ) {
		var title = window.ddBlocks.blocks[ slug ];
		wp.blocks.registerBlockType( 'dd/' + slug, {
			apiVersion: 2,
			title: title,
			category: 'dailydine',
			icon: 'carrot',
			attributes: {
				food: { type: 'string', default: '' },
				heading: { type: 'string', default: '' }
			},
			edit: function ( props ) {
				var a = props.attributes;
				return el( 'div', useBlockProps(),
					el( Inspector, null,
						el( Panel, { title: 'DailyDine' },
							el( Text, { label: 'Preview food (ID, e.g. FOOD-000003)', value: a.food, onChange: function ( v ) { props.setAttributes( { food: v } ); } } ),
							slug === 'page-menu' || slug === 'local-name' ? null :
								el( Text, { label: 'Heading (blank = automatic)', value: a.heading, onChange: function ( v ) { props.setAttributes( { heading: v } ); } } )
						)
					),
					el( SSR, {
						block: 'dd/' + slug,
						attributes: a,
						EmptyResponsePlaceholder: function () {
							return el( 'div', { className: 'ddfl-slot' }, el( 'b', null, title ), 'Nothing to show for this food; the section hides itself on the page.' );
						}
					} )
				);
			},
			save: function () { return null; }
		} );
	} );

	// "Buy it here" frame: your JetEngine listing goes inside it.
	var InnerBlocks = wp.blockEditor.InnerBlocks;
	wp.blocks.registerBlockType( 'dd/buy-it-here', {
		apiVersion: 2,
		title: 'Buy it here (frame for your listing)',
		category: 'dailydine',
		icon: 'cart',
		attributes: {
			food: { type: 'string', default: '' },
			heading: { type: 'string', default: '' },
			note: { type: 'string', default: 'Origin shown on every pack' }
		},
		edit: function ( props ) {
			var a = props.attributes;
			return el( 'section', useBlockProps( { className: 'ddfl-sec ddfl-sec--tint' } ),
				el( Inspector, null,
					el( Panel, { title: 'DailyDine' },
						el( Text, { label: 'Heading (blank = "[Food] in our shop")', value: a.heading, onChange: function ( v ) { props.setAttributes( { heading: v } ); } } ),
						el( Text, { label: 'Note on the right', value: a.note, onChange: function ( v ) { props.setAttributes( { note: v } ); } } )
					)
				),
				el( 'div', { className: 'ddfl-head ddfl-head--split' },
					el( 'div', null, el( 'p', { className: 'ddfl-eyebrow' }, 'Buy it here' ), el( 'h2', { className: 'ddfl-h2' }, a.heading || '[Food] in our shop' ) ),
					a.note ? el( 'p', { className: 'ddfl-small' }, a.note ) : null
				),
				el( 'div', { className: 'ddfl-buy-list' },
					el( InnerBlocks, { renderAppender: InnerBlocks.ButtonBlockAppender, template: [ [ 'core/paragraph', { placeholder: 'Replace this with your JetEngine Listing Grid of the Food products relation.' } ] ] } )
				)
			);
		},
		save: function () { return el( InnerBlocks.Content ); }
	} );
} )( window.wp );
