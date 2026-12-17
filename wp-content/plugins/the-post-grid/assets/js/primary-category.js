/**
 * The Post Grid – Primary Category picker for the block editor.
 *
 * Adds a "Primary Category" select under the Categories panel. The list is
 * limited to the categories ticked above it, and the value is stored in the
 * post meta registered by PrimaryCategoryController.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! config || ! wp.hooks || ! wp.data || ! wp.data.useSelect || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useEffect = wp.element.useEffect;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var SelectControl = wp.components.SelectControl;
	var __ = wp.i18n.__;

	var metaKey = config.metaKey;
	var taxonomy = config.taxonomy;

	function PrimaryCategorySelect() {
		var data = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			var ids = editor.getEditedPostAttribute( 'categories' ) || [];
			var meta = editor.getEditedPostAttribute( 'meta' ) || {};
			var terms = ids.length
				? select( 'core' ).getEntityRecords( 'taxonomy', taxonomy, {
						include: ids,
						per_page: 100,
						context: 'view',
				  } )
				: [];

			return {
				ids: ids,
				hasMeta: Object.prototype.hasOwnProperty.call( meta, metaKey ),
				primary: parseInt( meta[ metaKey ], 10 ) || 0,
				terms: terms || [],
			};
		}, [] );

		var editPost = useDispatch( 'core/editor' ).editPost;

		function setPrimary( value ) {
			var meta = {};
			meta[ metaKey ] = parseInt( value, 10 ) || 0;
			editPost( { meta: meta } );
		}

		// Reset when the primary category gets unticked.
		useEffect(
			function () {
				if ( data.primary && data.ids.indexOf( data.primary ) === -1 ) {
					setPrimary( 0 );
				}
			},
			[ data.primary, data.ids.join( ',' ) ]
		);

		// Meta not exposed to REST for this post type (e.g. no custom-fields support).
		if ( ! data.hasMeta ) {
			return null;
		}

		var options = [ { value: '0', label: __( '— None (show all categories) —', 'the-post-grid' ) } ];

		data.terms.forEach( function ( term ) {
			options.push( { value: String( term.id ), label: term.name } );
		} );

		return el(
			'div',
			{ className: 'rttpg-primary-category', style: { marginTop: '16px' } },
			el( SelectControl, {
				label: __( 'Primary Category', 'the-post-grid' ),
				value: String( data.ids.indexOf( data.primary ) === -1 ? 0 : data.primary ),
				options: options,
				onChange: setPrimary,
				disabled: ! data.ids.length,
				help: data.ids.length
					? __( 'The Post Grid can show only this category on post cards.', 'the-post-grid' )
					: __( 'Tick at least one category first.', 'the-post-grid' ),
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	wp.hooks.addFilter( 'editor.PostTaxonomyType', 'the-post-grid/primary-category', function ( OriginalComponent ) {
		return function ( props ) {
			if ( ! props || props.slug !== taxonomy ) {
				return el( OriginalComponent, props );
			}

			return el( Fragment, null, el( OriginalComponent, props ), el( PrimaryCategorySelect ) );
		};
	} );
} )( window.wp, window.rttpgPrimaryCategory );
