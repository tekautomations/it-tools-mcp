( function ( blocks, blockEditor, components, element, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;

	// Same rule as mspqe_plans() in the main file.
	function readPlans( text ) {
		return text
			.split( /[\r\n|]+/ )
			.map( function ( line ) {
				const cut = line.lastIndexOf( ':' );
				return cut < 0
					? null
					: { name: line.slice( 0, cut ).replace( /:/g, ' ' ).trim(), price: Number( line.slice( cut + 1 ).replace( /[^0-9.]/g, '' ) ) };
			} )
			.filter( function ( plan ) {
				return plan && plan.name && plan.price > 0;
			} )
			.slice( 0, 4 );
	}

	function Preview( props ) {
		const box = element.useRef( null );
		const a = props.attributes;
		const key = JSON.stringify( a );
		element.useEffect(
			function () {
				const holder = box.current.ownerDocument.createElement( 'div' );
				const data = Object.assign( {}, a, {
					plans: readPlans( a.plans ).map( ( plan ) => plan.name + ':' + plan.price ).join( '|' ),
					credit: a.credit ? 'on' : 'off',
				} );
				Object.keys( data ).forEach( function ( name ) {
					if ( typeof data[ name ] === 'string' ) {
						holder.setAttribute( 'data-' + name, data[ name ] );
					}
				} );
				box.current.replaceChildren( holder );
				window.mspQuoteEstimator( holder );
			},
			[ key ]
		);
		// The block is selected by clicking it, so the preview itself doesn't take clicks.
		return el( 'div', { ref: box, style: { pointerEvents: 'none' } } );
	}

	blocks.registerBlockType( 'tekautomations/msp-quote-estimator', {
		edit: function ( props ) {
			const a = props.attributes;
			const field = function ( name, label, extra ) {
				return el(
					components.TextControl,
					Object.assign(
						{
							label: label,
							value: a[ name ],
							onChange: ( value ) => props.setAttributes( { [ name ]: value } ),
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						},
						extra
					)
				);
			};
			const choice = function ( name, label, options ) {
				return el( components.SelectControl, {
					label: label,
					value: a[ name ],
					options: options,
					onChange: ( value ) => props.setAttributes( { [ name ]: value } ),
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} );
			};
			const settings = el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'Your prices', 'tekautomations-msp-quote-estimator' ) },
					el( components.TextareaControl, {
						label: __( 'Plans, price per user a month', 'tekautomations-msp-quote-estimator' ),
						help: __( 'One plan on each line, up to four. The starting ones are examples, so put in your own.', 'tekautomations-msp-quote-estimator' ),
						value: a.plans,
						rows: 4,
						onChange: ( value ) => props.setAttributes( { plans: value } ),
						__nextHasNoMarginBottom: true,
					} ),
					field( 'link', __( 'Contact page or email', 'tekautomations-msp-quote-estimator' ), {
						help: __( 'The button goes here, with the headcount, plan and estimate added. Empty means no button.', 'tekautomations-msp-quote-estimator' ),
					} ),
					field( 'server', __( 'Price per server a month', 'tekautomations-msp-quote-estimator' ), { type: 'number', min: 0 } ),
					field( 'minimum', __( 'Monthly minimum', 'tekautomations-msp-quote-estimator' ), { type: 'number', min: 0 } ),
					choice( 'range', __( 'Show as', 'tekautomations-msp-quote-estimator' ), [
						{ value: '0', label: __( 'One price', 'tekautomations-msp-quote-estimator' ) },
						{ value: '10', label: __( 'A range, 10% each way', 'tekautomations-msp-quote-estimator' ) },
						{ value: '20', label: __( 'A range, 20% each way', 'tekautomations-msp-quote-estimator' ) },
					] ),
					choice(
						'currency',
						__( 'Currency', 'tekautomations-msp-quote-estimator' ),
						[ 'USD', 'CAD', 'GBP', 'EUR', 'AUD', 'NZD' ].map( ( code ) => ( { value: code, label: code } ) )
					),
					field( 'max', __( 'Largest headcount', 'tekautomations-msp-quote-estimator' ), { type: 'number', min: 5, max: 5000 } )
				),
				el(
					components.PanelBody,
					{ title: __( 'Look and wording', 'tekautomations-msp-quote-estimator' ), initialOpen: false },
					field( 'title', __( 'Heading', 'tekautomations-msp-quote-estimator' ), { placeholder: 'What would managed IT cost you?' } ),
					field( 'button', __( 'Button', 'tekautomations-msp-quote-estimator' ), { placeholder: 'Get a firm quote' } ),
					field( 'note', __( 'Small print', 'tekautomations-msp-quote-estimator' ), { placeholder: 'An estimate, not a quote.' } ),
					choice( 'theme', __( 'Background', 'tekautomations-msp-quote-estimator' ), [
						{ value: 'light', label: __( 'Light', 'tekautomations-msp-quote-estimator' ) },
						{ value: 'dark', label: __( 'Dark', 'tekautomations-msp-quote-estimator' ) },
					] ),
					field( 'accent', __( 'Color, like #0b7056', 'tekautomations-msp-quote-estimator' ), {} ),
					el( components.ToggleControl, {
						label: __( 'Show "Estimator by TekAutomations"', 'tekautomations-msp-quote-estimator' ),
						checked: a.credit,
						onChange: ( value ) => props.setAttributes( { credit: value } ),
						__nextHasNoMarginBottom: true,
					} )
				)
			);
			return el(
				element.Fragment,
				null,
				settings,
				el(
					'div',
					blockEditor.useBlockProps(),
					readPlans( a.plans ).length
						? el( Preview, { attributes: a } )
						: el( 'p', null, __( 'Add at least one plan in the block settings, like "Complete: 150".', 'tekautomations-msp-quote-estimator' ) )
				)
			);
		},
		save: () => null,
	} );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element, window.wp.i18n );
