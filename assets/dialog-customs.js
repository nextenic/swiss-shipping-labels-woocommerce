/**
 * The customs declaration of a parcel abroad: prefill, checks and form.
 * The form keeps what was typed as text; numbers are read from it when they are needed.
 */
( function ( exports ) {
	'use strict';

	var CURRENCIES = [ 'CHF', 'EUR', 'USD', 'GBP' ];
	var EU_COUNTRIES = 'AT BE BG HR CY CZ DK EE FI FR DE GR HU IE IT LV LT LU MT NL PL PT RO SK SI ES SE'.split( ' ' );
	var XTARES_URL = 'https://xtares.admin.ch/tares/main/mainFormFiller.do';

	/** @return {number} The typed number, 0 when it is none or negative. */
	function number( value ) {
		return Math.max( 0, Number( value ) || 0 );
	}

	/** @return {number} The typed number without decimals. */
	function whole( value ) {
		return Math.floor( number( value ) );
	}

	/** @return {Function} Cleans an input to capitals, at most `max` characters. */
	function upper( max ) {
		return function ( value ) {
			return value.toUpperCase().slice( 0, max );
		};
	}

	/**
	 * A row for contents the order does not list.
	 *
	 * @param {Object} defaults The shop's customs defaults.
	 * @return {Object} The row.
	 */
	function emptyItem( defaults ) {
		return { description: '', quantity: 1, unitValue: 0, weight: defaults.defaultItemWeight || 0, hsCode: defaults.defaultHsTariffNumber || '', originCountry: defaults.defaultOriginCountry || 'CH', sku: '' };
	}

	/**
	 * The declaration of an order: its products first, then the shop's customs defaults.
	 *
	 * @param {Object} order    An order from the service: items and currency.
	 * @param {Object} defaults The shop's customs defaults.
	 * @return {Object} The declaration.
	 */
	exports.seed = function ( order, defaults ) {
		var items = order.items.map( function ( item ) {
			return Object.assign( emptyItem( defaults ), { description: item.description, quantity: item.quantity, unitValue: item.unitValue, sku: item.sku }, item.weight ? { weight: item.weight } : {} );
		} );
		return {
			items: items.length ? items : [ emptyItem( defaults ) ],
			reason: defaults.defaultExportReason || 'merchandise',
			currency: order.currency,
			iossNumber: defaults.defaultIossNumber || '',
			ukVatNumber: defaults.defaultUkVatNumber || '',
			eoriNumber: defaults.defaultEoriNumber || ''
		};
	};

	/** @return {Object[]} The rows that are really in the parcel, with numbers. */
	function declared( declaration ) {
		return declaration.items.map( function ( item ) {
			return Object.assign( {}, item, { quantity: whole( item.quantity ), unitValue: number( item.unitValue ), weight: whole( item.weight ) } );
		} ).filter( function ( item ) {
			return item.quantity > 0;
		} );
	}

	/**
	 * @param {Object} declaration The declaration.
	 * @return {Object} What the service gets.
	 */
	exports.payload = function ( declaration ) {
		return Object.assign( {}, declaration, { items: declared( declaration ) } );
	};

	/**
	 * @param {Object} declaration The declaration.
	 * @return {{weight: number, value: number}} Grams and value of the whole parcel.
	 */
	exports.totals = function ( declaration ) {
		return declared( declaration ).reduce( function ( sum, item ) {
			return { weight: sum.weight + item.weight * item.quantity, value: sum.value + item.unitValue * item.quantity };
		}, { weight: 0, value: 0 } );
	};

	/**
	 * Builds the texts and the form.
	 *
	 * @param {Object} wp The wp global.
	 * @param {Object} ui The parts of dialog-ui.js.
	 * @return {{problem: Function, summary: Function, header: Function, form: Function}} The parts.
	 */
	exports.create = function ( wp, ui ) {
		var __ = wp.i18n.__;
		var sprintf = wp.i18n.sprintf;
		var el = ui.el;

		/**
		 * @param {Object} declaration The declaration.
		 * @return {string} What is missing, '' when it can be sent.
		 */
		function problem( declaration ) {
			var items = declared( declaration );
			if ( ! items.length ) {
				return __( 'The customs declaration is empty. Add at least one item with a quantity.', 'swiss-shipping-labels' );
			}
			if ( items.some( function ( item ) {
				return ! item.description.trim();
			} ) ) {
				return __( 'Every declared item needs a description.', 'swiss-shipping-labels' );
			}
			if ( items.some( function ( item ) {
				return ! item.unitValue;
			} ) ) {
				return __( 'Every declared item needs a value greater than zero.', 'swiss-shipping-labels' );
			}
			return '';
		}

		/** @return {string} Weight and value of the parcel. */
		function summary( declaration ) {
			var totals = exports.totals( declaration );
			return totals.weight + ' g, ' + totals.value.toFixed( 2 ) + ' ' + declaration.currency;
		}

		/**
		 * @param {boolean} testMode The shop's waybill test mode is on.
		 * @return {Object} Title, explanation and the test mode warning, once above the forms.
		 */
		function header( testMode ) {
			return ui.box( 'swisslabels-section',
				el( 'h3', { className: 'swisslabels-section__title' }, __( 'Customs declaration', 'swiss-shipping-labels' ) ),
				el( 'p', { className: 'swisslabels-muted' }, __( 'Declare what is in this parcel. Swiss Post prints the export declaration and commercial invoice from these values.', 'swiss-shipping-labels' ) ),
				testMode ? ui.note( 'warning', __( 'Test mode is on. This waybill is created cancelled and with a watermark. Do not use it to ship.', 'swiss-shipping-labels' ) ) : null );
		}

		/** @return {Object[]} The reasons for an export as dropdown options. */
		function reasons() {
			return [
				{ value: 'merchandise', label: __( 'Sale of goods', 'swiss-shipping-labels' ) },
				{ value: 'gift', label: __( 'Gift', 'swiss-shipping-labels' ) },
				{ value: 'sample', label: __( 'Commercial sample', 'swiss-shipping-labels' ) },
				{ value: 'documents', label: __( 'Documents', 'swiss-shipping-labels' ) },
				{ value: 'return', label: __( 'Returned goods', 'swiss-shipping-labels' ) },
				{ value: 'other', label: __( 'Other', 'swiss-shipping-labels' ) }
			];
		}

		/**
		 * The form. It changes `declaration` in place and draws the window again.
		 *
		 * @param {Object} modal The window.
		 * @param {Object} props declaration, country (destination code), defaults (for new rows), showErrors.
		 * @return {Object} The form.
		 */
		function form( modal, props ) {
			var declaration = props.declaration;
			var currencies = CURRENCIES.concat( -1 === CURRENCIES.indexOf( declaration.currency ) ? [ declaration.currency ] : [] );

			/** An input or dropdown change: stores the value and draws the window again. */
			function store( target, key, clean ) {
				return function ( value ) {
					target[ key ] = clean ? clean( value ) : value;
					modal.render();
				};
			}
			function field( target, key, id, label, clean, extra ) {
				return ui.input( Object.assign( { id: 'swisslabels-customs-' + id, label: label, value: target[ key ], onInput: store( target, key, clean ) }, extra ) );
			}

			var rows = declaration.items.map( function ( item, index ) {
				var prefix = index + '-';
				var check = props.showErrors && whole( item.quantity ) > 0;
				var numeric = { type: 'number', min: 0, step: 1, inputMode: 'numeric' };
				return el( 'div', { key: index, className: 'swisslabels-customs__item' },
					/* translators: %d: position of the item in the customs declaration */
					field( item, 'description', prefix + 'description', sprintf( __( 'Item %d description', 'swiss-shipping-labels' ), index + 1 ), null, {
						attributes: { maxLength: 200 },
						error: check && ! item.description.trim() ? __( 'Every declared item needs a description.', 'swiss-shipping-labels' ) : ''
					} ),
					ui.box( 'swisslabels-columns swisslabels-columns--3',
						field( item, 'quantity', prefix + 'quantity', __( 'Quantity', 'swiss-shipping-labels' ), null, { attributes: numeric } ),
						/* translators: %s: currency code such as CHF */
						field( item, 'unitValue', prefix + 'value', sprintf( __( 'Unit value (%s)', 'swiss-shipping-labels' ), declaration.currency ), null, {
							attributes: { type: 'number', min: 0, step: 0.01, inputMode: 'decimal' },
							error: check && ! number( item.unitValue ) ? __( 'Every declared item needs a value greater than zero.', 'swiss-shipping-labels' ) : ''
						} ),
						field( item, 'weight', prefix + 'weight', __( 'Weight (g)', 'swiss-shipping-labels' ), null, { attributes: numeric } ) ),
					ui.box( 'swisslabels-columns',
						field( item, 'hsCode', prefix + 'hs', __( 'HS tariff code', 'swiss-shipping-labels' ), function ( value ) {
							return value.replace( /\D/g, '' ).slice( 0, 10 );
						} ),
						field( item, 'originCountry', prefix + 'origin', __( 'Made in (country code)', 'swiss-shipping-labels' ), upper( 2 ) ) ),
					ui.box( 'swisslabels-row',
						/* translators: %s: amount with currency */
						el( 'span', { className: 'swisslabels-muted' }, sprintf( __( 'Line total: %s', 'swiss-shipping-labels' ), ( number( item.unitValue ) * whole( item.quantity ) ).toFixed( 2 ) + ' ' + declaration.currency ) ),
						ui.button( 'secondary', __( 'Remove item', 'swiss-shipping-labels' ), function () {
							declaration.items.splice( index, 1 );
							modal.render();
						}, { small: true } ) ) );
			} );

			return ui.box( 'swisslabels-customs',
				ui.box( 'swisslabels-columns',
					ui.select( modal, { id: 'swisslabels-customs-reason', label: __( 'Reason for export', 'swiss-shipping-labels' ), value: declaration.reason, options: reasons(), onChange: store( declaration, 'reason' ) } ),
					ui.select( modal, { id: 'swisslabels-customs-currency', label: __( 'Currency', 'swiss-shipping-labels' ), value: declaration.currency, options: currencies.map( function ( code ) {
						return { value: code, label: code };
					} ), onChange: store( declaration, 'currency' ) } ) ),
				rows,
				el( 'div', null, ui.button( 'secondary', __( 'Add item', 'swiss-shipping-labels' ), function () {
					declaration.items.push( emptyItem( props.defaults ) );
					modal.render();
				}, { small: true } ) ),
				el( 'p', { className: 'swisslabels-muted' }, __( 'The HS code is optional. Without it, customs can hold the parcel. Look up codes at', 'swiss-shipping-labels' ), ' ', el( 'a', { href: XTARES_URL, target: '_blank', rel: 'noopener noreferrer' }, 'xtares.admin.ch' ) ),
				ui.box( 'swisslabels-row', el( 'span', null, __( 'Totals', 'swiss-shipping-labels' ) ), el( 'strong', null, summary( declaration ) ) ),
				-1 !== EU_COUNTRIES.indexOf( props.country ) ? field( declaration, 'iossNumber', 'ioss', __( 'IOSS number (EU shipments under €150)', 'swiss-shipping-labels' ), upper( 12 ) ) : null,
				'GB' === props.country ? field( declaration, 'ukVatNumber', 'ukvat', __( 'UK VAT number (UK shipments under £135)', 'swiss-shipping-labels' ), upper( 14 ) ) : null,
				field( declaration, 'eoriNumber', 'eori', __( 'EORI number (optional)', 'swiss-shipping-labels' ), upper( 17 ) ) );
		}

		return { problem: problem, summary: summary, header: header, form: form };
	};
}( 'undefined' !== typeof module && module.exports ? module.exports : ( this.swisslabelsCustoms = {} ) ) );
