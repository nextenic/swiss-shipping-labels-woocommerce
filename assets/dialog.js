/**
 * The plugin's windows on the WooCommerce order screens: create labels for many orders, fulfill many
 * orders, and the labels of one order.
 *
 * Plain JavaScript on wp.element, wp.apiFetch and wp.i18n. No build step. The parts of a window are in
 * dialog-ui.js, the customs declaration is in dialog-customs.js. It talks to the admin-ajax actions of
 * Swisslabels_Labels_Dialog.
 * Loaded in the browser it starts itself; loaded with require() (tests) it exports init().
 */
( function ( root ) {
	'use strict';

	var inNode = 'undefined' !== typeof module && !! module.exports;
	var uiParts = inNode ? require( './dialog-ui.js' ) : root.swisslabelsUi;
	var customsParts = inNode ? require( './dialog-customs.js' ) : root.swisslabelsCustoms;

	var CREATE_ACTION = 'swisslabels_create_label';
	var FULFILL_ACTION = 'swisslabels_fulfill';
	var OPEN_BULK_ACTION = 'swisslabels_create_labels';
	var OPEN_ORDER_ACTION = 'swisslabels_open_order';
	var OUR_ACTIONS = [ CREATE_ACTION, FULFILL_ACTION, OPEN_BULK_ACTION, OPEN_ORDER_ACTION ];

	// How often the window asks for the new labels.
	var BULK_POLL = { every: 3000, rounds: 15 };
	var SINGLE_POLL = { every: 2000, rounds: 20 };
	// Extra rounds for the fulfillment once every label is there.
	var FULFILL_ROUNDS = 4;
	// Orders per fulfill request. Each order takes a few seconds, a request at most 15.
	var FULFILL_CHUNK = 5;
	// The service splits an order into at most this many letters.
	var MAX_LETTERS_PER_ORDER = 10;
	var CLOSE_AFTER_MS = 2000;

	var TRASH = 'M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3';

	/**
	 * @param {string[]} values What can be chosen.
	 * @param {string}   wanted The preferred value.
	 * @return {string} The preferred value when it is on offer, else the first, '' when there is none.
	 */
	function preferred( values, wanted ) {
		return -1 !== values.indexOf( wanted ) ? wanted : values[ 0 ] || '';
	}

	/** @return {string} An order name or number without everything but digits. */
	function digits( value ) {
		return String( value ).replace( /\D/g, '' );
	}

	/** @return {string} The date as 31.12.2026 14:05, '' when there is none. */
	function formatDate( iso ) {
		var date = new Date( iso );
		function two( value ) {
			return ( '0' + value ).slice( -2 );
		}
		return isNaN( date ) ? '' : two( date.getDate() ) + '.' + two( date.getMonth() + 1 ) + '.' + date.getFullYear() + ' ' + two( date.getHours() ) + ':' + two( date.getMinutes() );
	}

	/**
	 * Builds the windows on top of the WordPress globals.
	 *
	 * @param {Object}   wp     The wp global: element, apiFetch, i18n.
	 * @param {Object}   config swisslabelsDialogConfig from PHP: ajaxUrl, nonce, icon, appUrl, pageUrl, maxOrders, lang.
	 * @param {Document} doc    The document.
	 * @param {Object}   [deps] For tests: reload() reloads the page, wait( ms ) returns a promise.
	 * @return {{openCreate: Function, openFulfill: Function, openOrder: Function, attach: Function}} The windows, and attach() that hooks the order screens.
	 */
	function init( wp, config, doc, deps ) {
		var ui = uiParts.create( wp, config, doc );
		var customs = customsParts.create( wp, ui );
		var el = ui.el;
		var __ = wp.i18n.__;
		var _n = wp.i18n._n;
		var sprintf = wp.i18n.sprintf;
		var win = doc.defaultView;
		var reload = ( deps && deps.reload ) || function () {
			doc.location.reload();
		};
		var wait = ( deps && deps.wait ) || function ( ms ) {
			return new Promise( function ( resolve ) {
				win.setTimeout( resolve, ms );
			} );
		};

		/** Reloads the page behind a closed window when it shows old data. */
		function onClose( changed ) {
			if ( changed ) {
				reload();
			}
		}

		/** @return {Object} Reason code to text, built when needed so the language is the page's. */
		function reasons() {
			return {
				not_found: __( 'Order not found', 'swiss-shipping-labels' ),
				cancelled: __( 'The order is cancelled', 'swiss-shipping-labels' ),
				no_address: __( 'No shipping address', 'swiss-shipping-labels' ),
				already_queued: __( 'A label is already queued', 'swiss-shipping-labels' ),
				allowance: __( 'Monthly label limit reached', 'swiss-shipping-labels' ),
				customs_plan: __( 'International parcels need a higher plan', 'swiss-shipping-labels' ),
				no_international_service: __( 'No international delivery method is enabled', 'swiss-shipping-labels' ),
				no_service: __( 'No delivery method for Switzerland is enabled', 'swiss-shipping-labels' ),
				queue_failed: __( 'Could not be queued. Try again.', 'swiss-shipping-labels' ),
				no_label: __( 'The order has no label', 'swiss-shipping-labels' ),
				failed: __( 'Could not fulfill the order. Please try again.', 'swiss-shipping-labels' )
			};
		}

		/** @return {string} The text of a skipped order: the service's own, the text of the reason, or its code. */
		function reasonText( item ) {
			return item.message || reasons()[ item.reason ] || item.reason;
		}

		/** @return {string} The address of one order in the app. */
		function appLink( id ) {
			return config.appUrl + '&order=' + encodeURIComponent( id );
		}

		/** @return {string} "#12 Anna Muster". */
		function orderTitle( order ) {
			return ( order.name + ' ' + order.recipient.name ).trim();
		}

		/** @return {Object} A line with the order name in bold and more next to it. */
		function orderHead( order ) {
			return ui.box.apply( null, [ 'swisslabels-order', el( 'strong', null, order.name ), el( 'span', null, order.recipient.name ) ].concat( [].slice.call( arguments, 1 ) ) );
		}

		/** @return {Object} What the window shows while it loads. */
		function loading() {
			return { main: el( 'div', { className: 'swisslabels-dialog__loading', role: 'status' }, ui.spinner(), el( 'span', null, __( 'Loading', 'swiss-shipping-labels' ) ) ) };
		}

		/** @return {Object[]} Print, open and share for a label, each in a new tab: a window inside the admin cannot print. */
		function labelLinks( label ) {
			var lang = '&lang=' + config.lang;
			return label.url ? [
				ui.linkButton( __( 'Print', 'swiss-shipping-labels' ), label.url + '&print=1' + lang ),
				ui.linkButton( __( 'Open in new tab', 'swiss-shipping-labels' ), label.url ),
				ui.linkButton( __( 'Share', 'swiss-shipping-labels' ), label.url + '&menu=1' + lang )
			] : [];
		}

		/** @return {Object} The number of a label as a link to the tracking page, or as text. */
		function tracking( label ) {
			return label.trackingUrl
				? el( 'a', { href: label.trackingUrl, target: '_blank', rel: 'noopener noreferrer' }, label.trackingNumber )
				: el( 'span', null, label.trackingNumber );
		}

		/** @return {Object} A label as an option of a dropdown. */
		function labelOption( label ) {
			var name = label.trackingNumber || ( 'letter' === label.kind ? __( 'Letter', 'swiss-shipping-labels' ) : __( 'Parcel', 'swiss-shipping-labels' ) );
			return { value: label.labelId, label: [ name, formatDate( label.createdAt ), label.service ].filter( Boolean ).join( ', ' ) };
		}

		/** @return {Object[]} The labels an order can be fulfilled with, newest first. */
		function usableLabels( order ) {
			return order.labels.filter( function ( label ) {
				return 'generated' === label.status && ! label.fulfilled;
			} );
		}

		/** @return {Object} The entry with this value under `key`. */
		function find( list, key, value ) {
			return list.filter( function ( entry ) {
				return entry[ key ] === value;
			} )[ 0 ];
		}

		// ---------- What to create: shared by the bulk window and the window of one order ----------

		/**
		 * @param {Object} options Shipping options of the service.
		 * @return {Object} The preselected choice: kind, service, internationalService, notification, product.
		 */
		function firstChoice( options ) {
			var parcel = options.parcel;
			var letter = options.letter;
			function values( list, key ) {
				return list.map( function ( entry ) {
					return entry[ key ];
				} );
			}
			return {
				// Letters are preselected only for a shop without parcel credentials.
				kind: letter.enabled && ! parcel.ready ? 'letter' : 'parcel',
				service: preferred( values( parcel.services, 'value' ), parcel.defaultService ),
				internationalService: preferred( values( parcel.internationalServices, 'value' ), parcel.defaultInternationalService ),
				notification: parcel.defaultNotification,
				product: preferred( values( letter.products, 'number' ), letter.defaultProduct )
			};
		}

		/**
		 * Why an order cannot get a label with this choice. The service decides again.
		 *
		 * @param {Object} order  Order.
		 * @param {Object} choice The choice.
		 * @param {Object} parcel The parcel part of the options.
		 * @return {Object|null} {reason, message} or null.
		 */
		function blockedBy( order, choice, parcel ) {
			var isParcel = 'parcel' === choice.kind;
			if ( order.cancelled ) {
				return { reason: 'cancelled' };
			}
			if ( ! order.recipient.street || ! order.recipient.zip || ! order.recipient.city ) {
				return { reason: 'no_address' };
			}
			if ( isParcel && order.abroad && parcel.customsUpgrade ) {
				return { reason: 'customs_plan', message: parcel.customsUpgrade };
			}
			if ( isParcel && order.abroad && ! choice.internationalService ) {
				return { reason: 'no_international_service' };
			}
			return isParcel && ! order.abroad && ! choice.service ? { reason: 'no_service' } : null;
		}

		/** @return {Object[]} The orders that need a customs declaration with this choice. */
		function declaredOrders( orders, choice ) {
			return 'parcel' === choice.kind ? orders.filter( function ( order ) {
				return order.abroad;
			} ) : [];
		}

		/** @return {Object[]} Letter products as dropdown options: by category, the cheapest first. */
		function productOptions( letter ) {
			var groups = [];
			letter.products.forEach( function ( product ) {
				if ( -1 === groups.indexOf( product.category ) ) {
					groups.push( product.category );
				}
			} );
			return letter.products.slice().sort( function ( a, b ) {
				return groups.indexOf( a.category ) - groups.indexOf( b.category ) || a.price - b.price;
			} ).map( function ( product ) {
				return { value: product.number, group: product.category, label: product.label + ( product.price ? ', CHF ' + product.price.toFixed( 2 ) : '' ) };
			} );
		}

		/** @return {Object[]} The notification presets as dropdown options, the same presets as in the app. */
		function notificationOptions( ids ) {
			var labels = {
				none: __( 'No notifications', 'swiss-shipping-labels' ),
				basic: __( 'Basic (proof of posting and delivery info)', 'swiss-shipping-labels' ),
				full: __( 'Full tracking (all status updates)', 'swiss-shipping-labels' )
			};
			return ids.map( function ( id ) {
				return { value: id, label: labels[ id ] || id };
			} );
		}

		/**
		 * The parcel or letter switch and the dropdowns that belong to it.
		 *
		 * @param {Object}   modal  The window.
		 * @param {Object}   state  State of the window: options, choice, busy.
		 * @param {Object[]} orders The orders in the window.
		 * @return {Object} The fields.
		 */
		function shipmentFields( modal, state, orders ) {
			var choice = state.choice;
			var parcel = state.options.parcel;
			var letter = state.options.letter;
			var isLetter = 'letter' === choice.kind;
			var hasAbroad = declaredOrders( orders, choice ).length > 0;
			var hasDomestic = ! isLetter && orders.some( function ( order ) {
				return ! order.abroad;
			} );
			function set( key ) {
				return function ( value ) {
					choice[ key ] = value;
					state.error = null;
					modal.render();
				};
			}
			function picker( key, label, options ) {
				return options.length
					? ui.select( modal, { id: 'swisslabels-' + key, label: label, value: choice[ key ], options: options, onChange: set( key ) } )
					: el( 'p', null, el( 'strong', null, label + ': ' ), __( 'No visible service for this destination. Show one in the app settings.', 'swiss-shipping-labels' ) );
			}
			return ui.box( 'swisslabels-section',
				letter.enabled ? ui.segments( { label: __( 'Type', 'swiss-shipping-labels' ), value: choice.kind, disabled: !! state.busy, onChange: set( 'kind' ), options: [
					{ value: 'parcel', label: __( 'Parcel', 'swiss-shipping-labels' ) },
					{ value: 'letter', label: __( 'Letter', 'swiss-shipping-labels' ) }
				] } ) : null,
				isLetter && ! letter.ready ? ui.note( 'warning', __( 'WebStamps are not set up yet. Add your WebStamp credentials in Swiss Shipping Labels first.', 'swiss-shipping-labels' ) ) : null,
				! isLetter && ! parcel.ready ? ui.note( 'warning', __( 'Swiss Post labels are not set up yet. Finish the setup in Swiss Shipping Labels first.', 'swiss-shipping-labels' ) ) : null,
				isLetter && letter.ready ? picker( 'product', __( 'Letter product', 'swiss-shipping-labels' ), productOptions( letter ) ) : null,
				hasDomestic ? picker( 'service', __( 'Service Switzerland', 'swiss-shipping-labels' ), parcel.services ) : null,
				hasAbroad && ! parcel.customsUpgrade ? picker( 'internationalService', __( 'Service abroad', 'swiss-shipping-labels' ), parcel.internationalServices ) : null,
				// Swiss Post sends notifications for domestic parcels only.
				hasDomestic ? picker( 'notification', __( 'Notifications', 'swiss-shipping-labels' ), notificationOptions( parcel.notifications ) ) : null );
		}

		/** @return {boolean} The shop is set up for the chosen kind. */
		function isReady( state ) {
			return state.options[ state.choice.kind ].ready;
		}

		/** @return {string} How many labels the plan still allows this month. */
		function allowanceText( plan ) {
			if ( plan.unlimited || null === plan.remaining ) {
				return __( 'Your plan has no monthly limit.', 'swiss-shipping-labels' );
			}
			/* translators: 1: labels left this month, 2: labels included per month */
			return sprintf( __( '%1$d of %2$d labels left this month.', 'swiss-shipping-labels' ), plan.remaining, plan.limit );
		}

		/** @return {Promise<Object>} The labels of these orders, by order number. */
		function loadLabels( ids ) {
			return ui.ajax( 'swisslabels_order_labels', { orderIds: ids } ).then( function ( data ) {
				return data.labels;
			} );
		}

		/** @return {string[]} The ids of these orders. */
		function idsOf( orders ) {
			return orders.map( function ( order ) {
				return order.id;
			} );
		}

		/** @return {Promise<Object>} The first answer to a new window: options of the shop and the orders. */
		function loadAll( ids ) {
			return Promise.all( [ ui.ajax( 'swisslabels_shipping_options', {} ), ui.ajax( 'swisslabels_orders', { orderIds: ids } ) ] ).then( function ( answers ) {
				return { options: answers[ 0 ], orders: answers[ 1 ].orders };
			} );
		}

		/** @return {Object} Customs declarations by order id, filled in from the products and the shop's defaults. */
		function seedDeclarations( orders, options ) {
			var declarations = {};
			orders.forEach( function ( order ) {
				if ( order.abroad ) {
					declarations[ order.id ] = customsParts.seed( order, options.parcel.customsDefaults );
				}
			} );
			return declarations;
		}

		/**
		 * Queues the labels.
		 *
		 * @param {Object}   state   options, choice, declarations.
		 * @param {Object[]} orders  The orders.
		 * @param {boolean}  fulfill Fulfill each order once its label is there.
		 * @return {Promise<{results: Object[], seen: Object}>} One result per order, and the labels from before.
		 */
		function queue( state, orders, fulfill ) {
			var choice = state.choice;
			var abroad = declaredOrders( orders, choice );
			var fields = { kind: choice.kind, orderIds: idsOf( orders ), fulfill: fulfill ? '1' : '0' };
			var seen = {};
			if ( 'letter' === choice.kind ) {
				fields.product = choice.product;
			}
			if ( abroad.length ) {
				var declarations = {};
				abroad.forEach( function ( order ) {
					declarations[ order.id ] = customsParts.payload( state.declarations[ order.id ] );
				} );
				fields.internationalService = choice.internationalService;
				fields.declarations = JSON.stringify( declarations );
			}
			if ( 'parcel' === choice.kind && abroad.length < orders.length ) {
				fields.service = choice.service;
				fields.notification = choice.notification;
			}
			// Labels from before must not be shown as the new ones.
			return loadLabels( fields.orderIds ).then( function ( before ) {
				Object.keys( before ).forEach( function ( id ) {
					before[ id ].forEach( function ( label ) {
						seen[ label.labelId ] = true;
					} );
				} );
				return ui.ajax( 'swisslabels_create_labels', fields );
			} ).then( function ( answer ) {
				return { seen: seen, results: orders.map( function ( order ) {
					var skipped = find( answer.skipped, 'orderId', order.id );
					return { order: order, status: skipped ? 'skipped' : 'pending', error: skipped ? reasonText( skipped ) : '', label: null, fulfilled: order.fulfilled };
				} ) };
			} );
		}

		/**
		 * Asks for the new labels until all are there or the time is up. Orders without one stay "pending".
		 *
		 * @param {Object} modal The window; closing it ends the questions.
		 * @param {Object} job   results and seen from queue(), kind, fulfill (also wait for the fulfillment), poll {every, rounds}.
		 * @return {Promise<void>} Resolves at the end; changes the results in place.
		 */
		function follow( modal, job ) {
			var fulfillRounds = 0;
			function withStatus( status ) {
				return job.results.filter( function ( result ) {
					return status === result.status && ( 'pending' === status || ( job.fulfill && ! result.fulfilled ) );
				} );
			}
			function update( labels ) {
				withStatus( 'pending' ).concat( withStatus( 'created' ) ).forEach( function ( result ) {
					var fresh = ( labels[ result.order.id ] || [] ).filter( function ( label ) {
						return ! job.seen[ label.labelId ] && label.kind === job.kind;
					} );
					var created = find( fresh, 'status', 'generated' );
					var failed = find( fresh, 'status', 'failed' );
					if ( created ) {
						result.status = 'created';
						result.label = created;
						result.fulfilled = result.fulfilled || created.fulfilled;
					} else if ( failed ) {
						result.status = 'failed';
						result.error = failed.error || __( 'Could not create the label. Please try again.', 'swiss-shipping-labels' );
					}
				} );
			}
			function round( left ) {
				var pending = withStatus( 'pending' );
				var open = pending.concat( withStatus( 'created' ) );
				if ( ! modal.isOpen || ! left || ! open.length || ( ! pending.length && fulfillRounds++ >= FULFILL_ROUNDS ) ) {
					return Promise.resolve();
				}
				return wait( job.poll.every ).then( function () {
					return loadLabels( open.map( function ( result ) {
						return result.order.id;
					} ) );
				} ).then( update, function () {
					// One lost answer is no news, the next round asks again.
				} ).then( function () {
					modal.render();
					return round( left - 1 );
				} );
			}
			return round( job.poll.rounds );
		}

		/** @return {boolean} Orders get fulfilled after the create: by the button, or by the shop setting. */
		function willFulfill( state, fulfill ) {
			return fulfill || state.options[ state.choice.kind ].autoFulfill;
		}

		/**
		 * Fulfills orders with chosen labels, a few per request.
		 *
		 * @param {Object[]} pairs {id, labelId} per order.
		 * @return {Promise<Object>} Error text by order id; an order that is done has none.
		 */
		function fulfillOrders( pairs ) {
			var errors = {};
			function next( from ) {
				var part = pairs.slice( from, from + FULFILL_CHUNK );
				var labels = {};
				if ( ! part.length ) {
					return Promise.resolve( errors );
				}
				part.forEach( function ( pair ) {
					labels[ pair.id ] = pair.labelId;
				} );
				return ui.ajax( 'swisslabels_fulfill_orders', { orderIds: idsOf( part ), labels: JSON.stringify( labels ) } ).then(
					function ( answer ) {
						answer.skipped.forEach( function ( item ) {
							errors[ digits( item.orderId ) ] = reasonText( item );
						} );
					},
					function ( error ) {
						part.forEach( function ( pair ) {
							errors[ pair.id ] = error.message;
						} );
					}
				).then( function () {
					return next( from + FULFILL_CHUNK );
				} );
			}
			return next( 0 );
		}

		/**
		 * Opens a window and loads what it shows. An error of the load is shown in it.
		 *
		 * @param {string}   title Heading.
		 * @param {string[]} ids   Selected order ids.
		 * @param {Function} load  Returns the promise of the data.
		 * @param {Function} build Gets the modal and the data, returns the view.
		 * @return {void}
		 */
		function openWindow( title, ids, load, build ) {
			var modal = ui.openModal( title, onClose );
			if ( ! ids.length ) {
				modal.view = function () {
					return { main: el( 'p', null, __( 'Select at least one order first.', 'swiss-shipping-labels' ) ) };
				};
				modal.render();
				return;
			}
			modal.view = loading;
			modal.render();
			load( ids.slice( 0, config.maxOrders ) ).then( function ( data ) {
				modal.view = build( modal, data );
			} ).catch( function ( error ) {
				modal.view = function () {
					return { main: ui.errorNote( error ) };
				};
			} ).then( modal.render );
		}

		/** @return {Object|null} A warning when more orders are selected than one window takes. */
		function tooManyNote( ids ) {
			/* translators: %d: number of orders */
			return ids.length > config.maxOrders ? ui.note( 'warning', sprintf( __( 'Only the first %d selected orders are used. Select the others afterwards.', 'swiss-shipping-labels' ), config.maxOrders ) ) : null;
		}

		// ---------- Window: create labels for many orders ----------

		/**
		 * @param {string[]} ids Selected order ids.
		 * @return {void}
		 */
		function openCreate( ids ) {
			openWindow( __( 'Create Swiss Post labels', 'swiss-shipping-labels' ), ids, loadAll, function ( modal, data ) {
				var state = {
					options: data.options,
					orders: data.orders,
					choice: firstChoice( data.options ),
					declarations: seedDeclarations( data.orders, data.options ),
					openForm: '',
					showErrors: false,
					error: null,
					busy: '',
					results: null,
					leftOut: 0,
					following: false,
					fulfillErrors: {}
				};

				/** @return {Object[]} The orders that can get a label with the current choice. */
				function sendable() {
					return isReady( state ) ? state.orders.filter( function ( order ) {
						return ! blockedBy( order, state.choice, state.options.parcel );
					} ) : [];
				}
				function notFulfilled( orders ) {
					return orders.filter( function ( order ) {
						return ! order.fulfilled;
					} );
				}

				function create( action ) {
					var fulfill = 'fulfill' === action;
					var orders = fulfill ? notFulfilled( sendable() ) : sendable();
					var incomplete = declaredOrders( orders, state.choice ).filter( function ( order ) {
						return customs.problem( state.declarations[ order.id ] );
					} )[ 0 ];
					if ( incomplete ) {
						state.error = { message: incomplete.name + ': ' + customs.problem( state.declarations[ incomplete.id ] ) };
						state.openForm = incomplete.id;
						state.showErrors = true;
						modal.render();
						return;
					}
					state.busy = action;
					state.error = null;
					modal.render();
					queue( state, orders, fulfill ).then( function ( job ) {
						state.results = job.results;
						state.leftOut = fulfill ? sendable().length - orders.length : 0;
						state.following = true;
						modal.changed = true;
						modal.render();
						return follow( modal, { results: job.results, seen: job.seen, kind: state.choice.kind, fulfill: willFulfill( state, fulfill ), poll: BULK_POLL } );
					} ).catch( function ( error ) {
						state.error = error;
					} ).then( function () {
						state.busy = '';
						state.following = false;
						modal.render();
					} );
				}

				function declarationCards() {
					var orders = declaredOrders( sendable(), state.choice );
					return orders.length ? ui.box( 'swisslabels-section',
						customs.header( state.options.parcel.customsTestMode ),
						orders.map( function ( order ) {
							var declaration = state.declarations[ order.id ];
							var isOpen = state.openForm === order.id;
							var toggle = function () {
								state.openForm = isOpen ? '' : order.id;
								modal.render();
							};
							return el( 'div', { key: order.id, className: 'swisslabels-panel' }, isOpen ? [
								el( 'div', { key: 'head' }, orderHead( order ) ),
								el( 'div', { key: 'form' }, customs.form( modal, { declaration: declaration, country: order.recipient.countryCode, defaults: state.options.parcel.customsDefaults, showErrors: state.showErrors } ) ),
								// Below the form, where the merchant ends up after filling it in.
								el( 'div', { key: 'done', className: 'swisslabels-end' }, ui.button( 'primary', __( 'Done', 'swiss-shipping-labels' ), toggle, { small: true } ) )
							] : el( 'div', { className: 'swisslabels-row' },
								ui.box( '', orderHead( order ), ui.box( 'swisslabels-order swisslabels-muted',
									el( 'span', null, customs.summary( declaration ) ),
									customs.problem( declaration ) ? ui.badge( 'queued', __( 'Incomplete', 'swiss-shipping-labels' ) ) : null ) ),
								ui.button( 'secondary', __( 'Edit', 'swiss-shipping-labels' ), toggle, { small: true } ) ) );
						} ) ) : null;
				}

				function summary() {
					var isLetter = 'letter' === state.choice.kind;
					var orders = sendable();
					var abroad = orders.filter( function ( order ) {
						return order.abroad;
					} ).length;
					var letters = orders.reduce( function ( sum, order ) {
						return sum + ( state.options.letter.perItem ? Math.min( MAX_LETTERS_PER_ORDER, Math.max( 1, order.itemCount ) ) : 1 );
					}, 0 );
					var price = isLetter ? ( find( state.options.letter.products, 'number', state.choice.product ) || {} ).price : 0;
					function line( label, value ) {
						return ui.box( 'swisslabels-row', el( 'span', null, label ), el( 'strong', null, value ) );
					}
					return ui.box( 'swisslabels-section',
						el( 'h3', { className: 'swisslabels-section__title' }, __( 'Summary', 'swiss-shipping-labels' ) ),
						line( __( 'Orders', 'swiss-shipping-labels' ), orders.length ),
						orders.length > abroad ? line( __( 'Switzerland and Liechtenstein', 'swiss-shipping-labels' ), orders.length - abroad ) : null,
						abroad ? line( __( 'Abroad', 'swiss-shipping-labels' ), abroad ) : null,
						isLetter ? line( __( 'Letters', 'swiss-shipping-labels' ), letters ) : null,
						price ? line( __( 'Total cost', 'swiss-shipping-labels' ), 'CHF ' + ( price * letters ).toFixed( 2 ) ) : null,
						el( 'p', { className: 'swisslabels-muted' }, allowanceText( state.options.plan ) ) );
				}

				function orderList() {
					return ui.box( 'swisslabels-section',
						el( 'h3', { className: 'swisslabels-section__title' }, __( 'Orders', 'swiss-shipping-labels' ) ),
						ui.box( 'swisslabels-list', state.orders.map( function ( order ) {
							var blocked = isReady( state ) && blockedBy( order, state.choice, state.options.parcel );
							var hasLabel = order.labels.some( function ( label ) {
								return 'generated' === label.status && label.kind === state.choice.kind;
							} );
							return el( 'div', { key: order.id, className: 'swisslabels-row' },
								ui.box( '',
									orderHead( order, el( 'span', { className: 'swisslabels-muted' }, order.recipient.country ),
										order.fulfilled ? ui.badge( 'done', __( 'Fulfilled', 'swiss-shipping-labels' ) ) : null ),
									blocked ? el( 'p', { className: 'swisslabels-field__error' }, reasonText( blocked ) ) : null,
									! blocked && hasLabel ? el( 'p', { className: 'swisslabels-muted' }, __( 'Already has a label. A new one is created as well.', 'swiss-shipping-labels' ) ) : null ),
								ui.box( 'swisslabels-buttons',
									ui.linkButton( __( 'Open in app', 'swiss-shipping-labels' ), appLink( order.id ) ),
									/* translators: %s: order number such as #12 */
									ui.iconButton( sprintf( __( 'Remove %s from this list', 'swiss-shipping-labels' ), order.name ), TRASH, !! state.busy, function () {
										state.orders = state.orders.filter( function ( other ) {
											return other !== order;
										} );
										state.error = null;
										modal.render();
									} ) ) );
						} ) ) );
				}

				/** @return {string} How many fulfilled orders "Create and fulfill" leaves out. */
				function leftOutText( count ) {
					/* translators: %d: number of orders */
					return sprintf( __( 'Already fulfilled and skipped when fulfilling: %d', 'swiss-shipping-labels' ), count );
				}

				function form() {
					var isLetter = 'letter' === state.choice.kind;
					var all = sendable();
					var open = notFulfilled( all );
					function action( kind, name, label, count ) {
						return ui.button( kind, label + ' (' + count + ')', function () {
							create( name );
						}, { busy: name === state.busy, disabled: !! state.busy || ! count } );
					}
					return {
						main: ui.box( 'swisslabels-dialog__form',
							state.error ? ui.errorNote( state.error ) : null,
							tooManyNote( ids ),
							shipmentFields( modal, state, state.orders ),
							declarationCards(),
							summary(),
							orderList(),
							all.length > open.length ? el( 'p', { className: 'swisslabels-muted' }, leftOutText( all.length - open.length ) ) : null,
							isLetter ? el( 'p', null, el( 'strong', null, __( 'Creating letters is billed to your WebStamp account right away.', 'swiss-shipping-labels' ) ) ) : null ),
						actions: [
							el( wp.element.Fragment, { key: 'create' }, action( 'secondary', 'create', isLetter ? __( 'Create letters', 'swiss-shipping-labels' ) : __( 'Create labels', 'swiss-shipping-labels' ), all.length ) ),
							el( wp.element.Fragment, { key: 'fulfill' }, action( 'primary', 'fulfill', isLetter ? __( 'Create letters and fulfill', 'swiss-shipping-labels' ) : __( 'Create labels and fulfill', 'swiss-shipping-labels' ), open.length ) )
						]
					};
				}

				/** Fulfills these results with their new labels. */
				function fulfill( results, name ) {
					state.busy = name;
					modal.render();
					fulfillOrders( results.map( function ( result ) {
						return { id: result.order.id, labelId: result.label.labelId };
					} ) ).then( function ( errors ) {
						results.forEach( function ( result ) {
							state.fulfillErrors[ result.order.id ] = errors[ result.order.id ];
							result.fulfilled = ! errors[ result.order.id ];
						} );
						state.busy = '';
						modal.render();
					} );
				}

				function resultsView() {
					var results = state.results;
					var badges = {
						created: [ 'done', __( 'Created', 'swiss-shipping-labels' ) ],
						failed: [ 'failed', __( 'Failed', 'swiss-shipping-labels' ) ],
						skipped: [ 'off', __( 'Skipped', 'swiss-shipping-labels' ) ],
						pending: [ 'queued', __( 'In progress', 'swiss-shipping-labels' ) ]
					};
					var count = function ( status ) {
						return results.filter( function ( result ) {
							return status === result.status;
						} ).length;
					};
					var open = state.following ? [] : results.filter( function ( result ) {
						return 'created' === result.status && ! result.fulfilled;
					} );
					var parts = [ 'created', 'failed', 'skipped', 'pending' ].filter( count ).map( function ( status ) {
						return badges[ status ][ 1 ] + ': ' + count( status );
					} );
					return {
						main: ui.box( 'swisslabels-dialog__form',
							/* translators: %d: number of labels */
							ui.note( count( 'created' ) === results.length ? 'success' : 'warning', count( 'created' ) === results.length ? sprintf( _n( '%d label created.', '%d labels created.', results.length, 'swiss-shipping-labels' ), results.length ) : parts.join( ', ' ) ),
							state.following ? el( 'div', { className: 'swisslabels-dialog__loading', role: 'status' }, ui.spinner(), el( 'span', null, __( 'Waiting for Swiss Post', 'swiss-shipping-labels' ) ) ) : null,
							! state.following && count( 'pending' ) ? el( 'p', null, __( 'Some labels are still being created. They show up in the Swiss Post column. Do not create them twice.', 'swiss-shipping-labels' ) ) : null,
							state.leftOut ? el( 'p', { className: 'swisslabels-muted' }, leftOutText( state.leftOut ) ) : null,
							ui.box( 'swisslabels-list', results.map( function ( result ) {
								var order = result.order;
								var badge = result.fulfilled && 'created' === result.status ? [ 'done', __( 'Fulfilled', 'swiss-shipping-labels' ) ] : badges[ result.status ];
								var error = result.error || state.fulfillErrors[ order.id ];
								return el( 'div', { key: order.id, className: 'swisslabels-result' },
									ui.box( 'swisslabels-row', orderHead( order ), ui.badge( badge[ 0 ], badge[ 1 ] ) ),
									result.label && result.label.trackingNumber ? el( 'div', null, tracking( result.label ) ) : null,
									error ? el( 'p', { className: 'swisslabels-field__error' }, error ) : null,
									ui.box.apply( null, [ 'swisslabels-buttons' ].concat(
										result.label ? labelLinks( result.label ) : [],
										ui.linkButton( __( 'Open in app', 'swiss-shipping-labels' ), appLink( order.id ) ),
										-1 !== open.indexOf( result ) ? ui.button( 'primary', __( 'Fulfill', 'swiss-shipping-labels' ), function () {
											fulfill( [ result ], order.id );
										}, { small: true, busy: state.busy === order.id, disabled: !! state.busy } ) : null
									) ) );
							} ) ) ),
						actions: open.length ? ui.button( 'primary', __( 'Fulfill all', 'swiss-shipping-labels' ) + ' (' + open.length + ')', function () {
							fulfill( open, 'all' );
						}, { busy: 'all' === state.busy, disabled: !! state.busy } ) : null
					};
				}

				return function () {
					return state.results ? resultsView() : form();
				};
			} );
		}

		// ---------- Window: fulfill many orders ----------

		/**
		 * @param {string[]} ids Selected order ids.
		 * @return {void}
		 */
		function openFulfill( ids ) {
			openWindow( __( 'Fulfill orders', 'swiss-shipping-labels' ), ids, function ( some ) {
				return ui.ajax( 'swisslabels_orders', { orderIds: some } );
			}, function ( modal, data ) {
				var chosen = {};
				var ready = data.orders.filter( function ( order ) {
					return ! order.fulfilled && ! order.cancelled && usableLabels( order ).length;
				} );
				var skipped = data.orders.filter( function ( order ) {
					return -1 === ready.indexOf( order );
				} );
				var busy = false;
				var errors = null;
				ready.forEach( function ( order ) {
					var labels = usableLabels( order );
					// The newest label with a tracking number, as the service picks it.
					chosen[ order.id ] = ( labels.filter( function ( label ) {
						return label.trackingNumber;
					} )[ 0 ] || labels[ 0 ] ).labelId;
				} );

				function send() {
					busy = true;
					modal.render();
					fulfillOrders( ready.map( function ( order ) {
						return { id: order.id, labelId: chosen[ order.id ] };
					} ) ).then( function ( result ) {
						errors = result;
						modal.changed = true;
						modal.render();
						return Object.keys( errors ).length ? null : wait( CLOSE_AFTER_MS ).then( function () {
							if ( modal.isOpen ) {
								modal.close();
							}
						} );
					} );
				}

				function row( order ) {
					var labels = usableLabels( order );
					var label = find( labels, 'labelId', chosen[ order.id ] );
					return el( 'div', { key: order.id, className: 'swisslabels-result' },
						ui.box( 'swisslabels-row', orderHead( order ),
							/* translators: %d: number of labels */
							ui.badge( 'done', sprintf( _n( '%d label', '%d labels', labels.length, 'swiss-shipping-labels' ), labels.length ) ) ),
						labels.length > 1 ? ui.select( modal, { id: 'swisslabels-label-' + order.id, label: __( 'Select label', 'swiss-shipping-labels' ), value: label.labelId, options: labels.map( labelOption ), onChange: function ( value ) {
							chosen[ order.id ] = value;
							modal.render();
						} } ) : null,
						ui.box( 'swisslabels-row swisslabels-muted',
							el( 'span', null, [ label.service, formatDate( label.createdAt ) ].filter( Boolean ).join( ', ' ) ),
							label.trackingNumber ? tracking( label ) : el( 'span', null, __( 'No tracking number', 'swiss-shipping-labels' ) ) ) );
				}

				return function () {
					if ( errors ) {
						var failed = ready.filter( function ( order ) {
							return errors[ order.id ];
						} );
						return { main: failed.length
							/* translators: 1: orders fulfilled, 2: orders in total, 3: orders that failed */
							? ui.listNote( 'warning', sprintf( __( '%1$d of %2$d orders fulfilled. %3$d failed.', 'swiss-shipping-labels' ), ready.length - failed.length, ready.length, failed.length ), failed.map( function ( order ) {
								return order.name + ': ' + errors[ order.id ];
							} ) )
							: ui.note( 'success', __( 'All orders are fulfilled.', 'swiss-shipping-labels' ) ) };
					}
					return {
						main: ui.box( 'swisslabels-dialog__form',
							tooManyNote( ids ),
							ready.length
								? ui.box( 'swisslabels-section', el( 'p', null, __( 'These orders are fulfilled with the tracking number of their label:', 'swiss-shipping-labels' ) ), ui.box( 'swisslabels-list', ready.map( row ) ) )
								: ui.note( 'warning', __( 'None of the selected orders has a label to fulfill it with.', 'swiss-shipping-labels' ) ),
							/* translators: %d: number of orders */
							ui.listNote( 'info', sprintf( _n( '%d order is skipped. It is fulfilled or cancelled, or has no unused label:', '%d orders are skipped. They are fulfilled or cancelled, or have no unused label:', skipped.length, 'swiss-shipping-labels' ), skipped.length ), skipped.map( orderTitle ) ) ),
						actions: ready.length ? ui.button( 'primary', __( 'Fulfill', 'swiss-shipping-labels' ) + ' (' + ready.length + ')', send, { busy: busy } ) : null
					};
				};
			} );
		}

		// ---------- Window: labels of one order ----------

		/**
		 * @param {string[]} ids The order id.
		 * @return {void}
		 */
		function openOrder( ids ) {
			openWindow( __( 'Swiss Post label', 'swiss-shipping-labels' ), ids, loadAll, function ( modal, data ) {
				var order = data.orders[ 0 ];
				if ( ! order ) {
					throw { message: __( 'Order not found', 'swiss-shipping-labels' ) };
				}
				var state = { options: data.options, choice: firstChoice( data.options ), declarations: seedDeclarations( data.orders, data.options ), showErrors: false, error: null, busy: '' };
				var labels = order.labels.filter( function ( label ) {
					return 'generated' === label.status;
				} );
				var selected = labels.length ? labels[ 0 ].labelId : '';

				/** Runs an action with its busy state; an error is shown above the form, so nothing typed is lost. */
				function run( name, action ) {
					state.busy = name;
					state.error = null;
					modal.render();
					action().catch( function ( error ) {
						state.error = error;
					} ).then( function () {
						state.busy = '';
						modal.render();
					} );
				}

				function create( fulfill ) {
					var problem = declaredOrders( [ order ], state.choice ).length ? customs.problem( state.declarations[ order.id ] ) : '';
					if ( problem ) {
						state.error = { message: problem };
						state.showErrors = true;
						modal.render();
						return;
					}
					run( fulfill ? 'createFulfill' : 'create', function () {
						return queue( state, [ order ], fulfill ).then( function ( job ) {
							var result = job.results[ 0 ];
							if ( 'skipped' === result.status ) {
								throw { message: result.error };
							}
							modal.changed = true;
							if ( fulfill ) {
								modal.close();
								return null;
							}
							return follow( modal, { results: job.results, seen: job.seen, kind: state.choice.kind, fulfill: false, poll: SINGLE_POLL } ).then( function () {
								if ( ! result.label ) {
									throw { message: result.error || __( 'The label is still being created. Open this window again in a moment, and do not create it twice.', 'swiss-shipping-labels' ) };
								}
								labels = [ result.label ].concat( labels );
								selected = result.label.labelId;
							} );
						} );
					} );
				}

				function fulfillWithSelected() {
					run( 'fulfill', function () {
						return fulfillOrders( [ { id: order.id, labelId: selected } ] ).then( function ( errors ) {
							if ( errors[ order.id ] ) {
								throw { message: errors[ order.id ] };
							}
							modal.changed = true;
							modal.close();
						} );
					} );
				}

				function recipient() {
					var to = order.recipient;
					return ui.box( 'swisslabels-section',
						ui.box( 'swisslabels-row', el( 'h3', { className: 'swisslabels-section__title' }, __( 'Recipient', 'swiss-shipping-labels' ) ), el( 'strong', null, order.name ) ),
						el( 'address', { className: 'swisslabels-address' }, [ to.name, to.company, to.street, [ [ to.zip, to.city ].filter( Boolean ).join( ' ' ), to.country ].filter( Boolean ).join( ', ' ) ].filter( Boolean ).map( function ( line, i ) {
							return el( 'span', { key: i }, line );
						} ) ),
						ui.box( 'swisslabels-buttons', ui.linkButton( __( 'Open in Swiss Shipping Labels', 'swiss-shipping-labels' ), appLink( order.id ) ) ) );
				}

				function existing() {
					var label = find( labels, 'labelId', selected );
					return label ? ui.box( 'swisslabels-section',
						ui.box( 'swisslabels-row', el( 'h3', { className: 'swisslabels-section__title' }, __( 'Existing labels', 'swiss-shipping-labels' ) ),
							label.fulfilled ? ui.badge( 'done', __( 'Used for fulfillment', 'swiss-shipping-labels' ) ) : ui.badge( 'queued', __( 'Ready', 'swiss-shipping-labels' ) ) ),
						ui.select( modal, { id: 'swisslabels-label', label: __( 'Select label', 'swiss-shipping-labels' ), value: selected, options: labels.map( labelOption ), onChange: function ( value ) {
							selected = value;
							modal.render();
						} } ),
						ui.box.apply( null, [ 'swisslabels-buttons' ].concat( labelLinks( label ) ) ),
						! label.fulfilled && ! order.fulfilled && ! order.cancelled ? el( 'div', null, ui.button( 'primary', __( 'Fulfill order with this label', 'swiss-shipping-labels' ), fulfillWithSelected, { small: true, busy: 'fulfill' === state.busy, disabled: !! state.busy } ) ) : null ) : null;
				}

				return function () {
					var isLetter = 'letter' === state.choice.kind;
					var blocked = blockedBy( order, state.choice, state.options.parcel );
					var product = find( state.options.letter.products, 'number', state.choice.product );
					var off = !! state.busy || !! blocked || ! isReady( state );
					return {
						main: ui.box( 'swisslabels-dialog__form',
							state.error ? ui.errorNote( state.error ) : null,
							recipient(),
							existing(),
							ui.box( 'swisslabels-section',
								el( 'h3', { className: 'swisslabels-section__title' }, __( 'Create new label', 'swiss-shipping-labels' ) ),
								shipmentFields( modal, state, [ order ] ),
								blocked && isReady( state ) ? ui.note( 'warning', reasonText( blocked ) ) : null,
								! blocked && declaredOrders( [ order ], state.choice ).length ? ui.box( 'swisslabels-section',
									customs.header( state.options.parcel.customsTestMode ),
									ui.box( 'swisslabels-panel', customs.form( modal, { declaration: state.declarations[ order.id ], country: order.recipient.countryCode, defaults: state.options.parcel.customsDefaults, showErrors: state.showErrors } ) ) ) : null,
								isLetter ? el( 'p', null, el( 'strong', null, ( product && product.price ? 'CHF ' + product.price.toFixed( 2 ) + ': ' : '' ) + __( 'Creating letters is billed to your WebStamp account right away.', 'swiss-shipping-labels' ) ) ) : null,
								el( 'p', { className: 'swisslabels-muted' }, allowanceText( state.options.plan ) ),
								order.fulfilled ? el( 'p', { className: 'swisslabels-muted' }, __( 'This order is already fulfilled. You can only create another label.', 'swiss-shipping-labels' ) ) : null ) ),
						actions: [
							el( wp.element.Fragment, { key: 'create' }, ui.button( order.fulfilled ? 'primary' : 'secondary', __( 'Create label only', 'swiss-shipping-labels' ), function () {
								create( false );
							}, { busy: 'create' === state.busy, disabled: off } ) ),
							order.fulfilled ? null : el( wp.element.Fragment, { key: 'fulfill' }, ui.button( 'primary', __( 'Create label and fulfill', 'swiss-shipping-labels' ), function () {
								create( true );
							}, { busy: 'createFulfill' === state.busy, disabled: off } ) )
						]
					};
				};
			} );
		}

		// ---------- The order screens ----------

		/**
		 * @param {HTMLFormElement} form A form of the page.
		 * @return {string} Our action chosen in one of its dropdowns, '' for any other.
		 */
		function chosenAction( form ) {
			return [].map.call( form.querySelectorAll( 'select[name="action"], select[name="action2"], select[name="wc_order_action"]' ), function ( select ) {
				return select.value;
			} ).filter( function ( value ) {
				return -1 !== OUR_ACTIONS.indexOf( value );
			} )[ 0 ] || '';
		}

		/**
		 * The order ids of a form. On the list the checked rows: id[] (HPOS), order[] (HPOS up to
		 * WooCommerce 8.0), post[] (legacy). On an order its own id: post_ID (legacy) or id (HPOS);
		 * HPOS up to WooCommerce 8.0 has it only in the form's address.
		 *
		 * @param {HTMLFormElement} form The form.
		 * @return {string[]} The ids.
		 */
		function orderIdsOf( form ) {
			var isOrder = form.querySelector( 'select[name="wc_order_action"]' );
			var input = form.querySelector( 'input[name="post_ID"], input[name="id"]' );
			var address = /[?&]id=(\d+)/.exec( form.getAttribute( 'action' ) || '' );
			if ( ! isOrder ) {
				return [].map.call( form.querySelectorAll( 'input[name="id[]"]:checked, input[name="order[]"]:checked, input[name="post[]"]:checked' ), function ( box ) {
					return box.value;
				} );
			}
			return input ? [ input.value ] : ( address ? [ address[ 1 ] ] : [] );
		}

		/**
		 * Takes over our actions from the page forms, and the button in the Swiss Post box.
		 *
		 * @return {void}
		 */
		function attach() {
			doc.addEventListener( 'submit', function ( event ) {
				var action = chosenAction( event.target );
				if ( ! action ) {
					return;
				}
				var ids = orderIdsOf( event.target );
				event.preventDefault();
				event.stopPropagation();
				if ( FULFILL_ACTION === action ) {
					openFulfill( ids );
				} else if ( OPEN_BULK_ACTION === action ) {
					win.open( config.appUrl + '&orders=' + ids.map( encodeURIComponent ).join( ',' ), '_blank', 'noopener' );
				} else if ( OPEN_ORDER_ACTION === action ) {
					win.open( appLink( ids.join() ), '_blank', 'noopener' );
				} else if ( event.target.querySelector( 'select[name="wc_order_action"]' ) ) {
					openOrder( ids );
				} else {
					openCreate( ids );
				}
			}, true );
			doc.addEventListener( 'click', function ( event ) {
				var trigger = event.target.closest( '[data-swisslabels-order]' );
				if ( trigger ) {
					openOrder( [ trigger.getAttribute( 'data-swisslabels-order' ) ] );
				}
			} );
		}

		return { openCreate: openCreate, openFulfill: openFulfill, openOrder: openOrder, attach: attach };
	}

	if ( inNode ) {
		module.exports = { init: init };
	} else if ( root.wp && root.swisslabelsDialogConfig ) {
		init( root.wp, root.swisslabelsDialogConfig, root.document ).attach();
	}
}( this ) );
