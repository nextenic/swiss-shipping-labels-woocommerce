/**
 * The "create labels" dialog on the WooCommerce order screens (plan 5.10b).
 *
 * Plain JavaScript on wp.element, wp.apiFetch and wp.i18n, with its own markup in the look of the web app. No build step. It talks to the two admin-ajax actions of Swisslabels_Labels_Dialog.
 * Loaded in the browser it starts itself; loaded with require() (tests) it exports init().
 */
( function ( root ) {
	'use strict';

	var BULK_KINDS = { swisslabels_parcel_labels: 'parcel', swisslabels_webstamps: 'letter' };
	var ORDER_ACTIONS = { swisslabels_create_label: 'parcel', swisslabels_create_webstamp: 'letter' };
	var OPEN_ORDER_ACTION = 'swisslabels_open_order';
	var OPEN_BULK_ACTION = 'swisslabels_create_labels';

	/**
	 * Builds the dialog on top of the WordPress globals.
	 *
	 * @param {Object}   wp     The wp global: element, apiFetch, i18n.
	 * @param {Object}   config swisslabelsDialogConfig from PHP: ajaxUrl, nonce, icon, appUrl, pageUrl, maxOrders.
	 * @param {Document} doc    The document.
	 * @param {Object}   [deps] reload(): reloads the page after a successful create.
	 * @return {{open: Function, attach: Function}} open() shows the dialog, attach() hooks the order screens.
	 */
	function init( wp, config, doc, deps ) {
		var el = wp.element.createElement;
		var useState = wp.element.useState;
		var useEffect = wp.element.useEffect;
		var __ = wp.i18n.__;
		var _n = wp.i18n._n;
		var sprintf = wp.i18n.sprintf;
		var win = doc.defaultView;
		var reload = ( deps && deps.reload ) || function () {
			doc.location.reload();
		};

		/** @return {Object} Reason code to text, built when needed so the language is the page's. */
		function reasons() {
			return {
				not_found: __( 'Order not found', 'swiss-shipping-labels' ),
				cancelled: __( 'The order is cancelled', 'swiss-shipping-labels' ),
				no_address: __( 'No shipping address', 'swiss-shipping-labels' ),
				already_queued: __( 'A label is already queued', 'swiss-shipping-labels' ),
				already_created: __( 'Already has a label', 'swiss-shipping-labels' ),
				allowance: __( 'Monthly label limit reached', 'swiss-shipping-labels' ),
				customs_plan: __( 'International parcels need a higher plan', 'swiss-shipping-labels' ),
				no_international_service: __( 'No international delivery method is enabled', 'swiss-shipping-labels' ),
				queue_failed: __( 'Could not be queued. Try again.', 'swiss-shipping-labels' )
			};
		}

		/** @return {Object} Notification preset id to text, the same presets as the app. */
		function notificationLabels() {
			return {
				none: __( 'No notifications', 'swiss-shipping-labels' ),
				basic: __( 'Basic (proof of posting and delivery info)', 'swiss-shipping-labels' ),
				full: __( 'Full tracking (all status updates)', 'swiss-shipping-labels' )
			};
		}

		/**
		 * Calls an admin-ajax action.
		 *
		 * @param {string} action  Action name.
		 * @param {Object} fields  Fields to send; orderIds is a list.
		 * @return {Promise<Object>} The data of the answer. Rejects with {message, upgrade, connected}.
		 */
		function ajax( action, fields ) {
			var body = new FormData();
			body.append( 'action', action );
			body.append( 'nonce', config.nonce );
			Object.keys( fields ).forEach( function ( key ) {
				[].concat( fields[ key ] ).forEach( function ( value ) {
					body.append( Array.isArray( fields[ key ] ) ? key + '[]' : key, value );
				} );
			} );
			return wp.apiFetch( { url: config.ajaxUrl, method: 'POST', body: body } ).then(
				function ( answer ) {
					return answer.data;
				},
				function ( error ) {
					throw ( error && error.data && error.data.message && error.data ) || { message: ( error && error.message ) || __( 'The request failed. Please try again.', 'swiss-shipping-labels' ) };
				}
			);
		}

		/**
		 * @param {string} tone     warning, error, success or info.
		 * @param {Array}  children Content.
		 * @param {string} [extra]  Extra class.
		 * @return {Object} A message box in the app's look.
		 */
		function note( tone, children, extra ) {
			return el( 'div', { className: 'swisslabels-note swisslabels-note--' + tone + ( extra ? ' ' + extra : '' ), role: 'error' === tone ? 'alert' : 'status' }, children );
		}

		/**
		 * @param {Object[]} blocked Orders that cannot be sent: orderId, number and reason.
		 * @param {string}   heading Text above the list.
		 * @return {Object} A warning with the list, or null.
		 */
		function skippedNotice( blocked, heading ) {
			if ( ! blocked.length ) {
				return null;
			}
			var text = reasons();
			return note( 'warning', [
				el( 'p', { key: 'h' }, heading ),
				el( 'ul', { key: 'l' }, blocked.map( function ( item ) {
					return el( 'li', { key: item.orderId }, '#' + item.number + ': ' + ( item.message || text[ item.reason ] || item.reason ) );
				} ) )
			], 'swisslabels-dialog__skipped' );
		}

		/**
		 * @param {Object[]} existing Orders that already have a label: orderId and number.
		 * @return {Object} A note that a new label is created as well, or null.
		 */
		function existingNotice( existing ) {
			if ( ! existing || ! existing.length ) {
				return null;
			}
			return note( 'info', [
				el( 'p', { key: 'h' }, __( 'These orders already have a label. A new label is created as well:', 'swiss-shipping-labels' ) ),
				el( 'ul', { key: 'l' }, existing.map( function ( item ) {
					return el( 'li', { key: item.orderId }, '#' + item.number );
				} ) )
			], 'swisslabels-dialog__existing' );
		}

		/**
		 * @param {Object} plan The plan part of the shipping options.
		 * @return {string} The allowance sentence.
		 */
		function allowanceText( plan ) {
			if ( plan.unlimited || null === plan.remaining ) {
				return __( 'Your plan has no monthly limit.', 'swiss-shipping-labels' );
			}
			/* translators: 1: labels left this month, 2: labels included per month */
			return sprintf( __( '%1$d of %2$d labels left this month.', 'swiss-shipping-labels' ), plan.remaining, plan.limit );
		}

		/**
		 * A button in the app's look.
		 *
		 * @param {string}   kind    primary or secondary.
		 * @param {string}   label   Text.
		 * @param {Function} onClick Click handler.
		 * @param {Object}   [extra] disabled and busy flags.
		 * @return {Object} The button.
		 */
		function button( kind, label, onClick, extra ) {
			var busy = !! ( extra && extra.busy );
			return el( 'button', { type: 'button', className: 'swisslabels-btn swisslabels-btn--' + kind, onClick: onClick, disabled: !! ( extra && extra.disabled ) || busy, 'aria-busy': busy ? 'true' : undefined },
				busy ? el( 'span', { className: 'swisslabels-spinner', 'aria-hidden': 'true' } ) : null, label );
		}

		/**
		 * The app's dropdown: a trigger button and a list of options below it.
		 *
		 * @param {Object} props id, label, value, options [{label, value}], onChange.
		 * @return {Object} The field.
		 */
		function Select( props ) {
			var openState = useState( false );
			var isOpen = openState[ 0 ];
			var setOpen = openState[ 1 ];
			var chosen = props.options.filter( function ( option ) {
				return option.value === props.value;
			} )[ 0 ] || props.options[ 0 ];
			var listId = props.id + '-list';

			function onKeyDown( event ) {
				var key = event.key;
				if ( 'Escape' === key && isOpen ) {
					event.preventDefault();
					setOpen( false );
					doc.getElementById( props.id ).focus();
				} else if ( ( 'ArrowDown' === key || 'ArrowUp' === key ) && isOpen ) {
					event.preventDefault();
					var items = [].slice.call( event.currentTarget.querySelectorAll( '.swisslabels-select__option' ) );
					var next = items.indexOf( doc.activeElement ) + ( 'ArrowDown' === key ? 1 : -1 );
					items[ ( next + items.length ) % items.length ].focus();
				}
			}

			return el( 'div', { className: 'swisslabels-field' },
				el( 'label', { className: 'swisslabels-field__label', htmlFor: props.id }, props.label ),
				el( 'div', {
					className: 'swisslabels-select' + ( isOpen ? ' is-open' : '' ),
					onKeyDown: onKeyDown,
					onBlur: function ( event ) {
						if ( ! event.currentTarget.contains( event.relatedTarget ) ) {
							setOpen( false );
						}
					}
				},
				el( 'button', { type: 'button', id: props.id, className: 'swisslabels-select__trigger', 'aria-haspopup': 'listbox', 'aria-expanded': isOpen ? 'true' : 'false', 'aria-controls': listId, onClick: function () {
					setOpen( ! isOpen );
				} },
				el( 'span', { className: 'swisslabels-select__value' }, chosen ? chosen.label : '' ),
				el( 'svg', { className: 'swisslabels-select__chevron', viewBox: '0 0 24 24', 'aria-hidden': 'true' }, el( 'path', { d: 'M19 9l-7 7-7-7' } ) ) ),
				isOpen ? el( 'div', { id: listId, className: 'swisslabels-select__list', role: 'listbox', 'aria-labelledby': props.id, onMouseDown: function ( event ) {
					event.preventDefault();
				} }, props.options.map( function ( option ) {
					var selected = option.value === props.value;
					return el( 'button', { key: option.value, type: 'button', role: 'option', 'aria-selected': selected ? 'true' : 'false', className: 'swisslabels-select__option' + ( selected ? ' is-selected' : '' ), onClick: function () {
						setOpen( false );
						props.onChange( option.value );
						doc.getElementById( props.id ).focus();
					} },
					el( 'svg', { className: 'swisslabels-select__check', viewBox: '0 0 24 24', 'aria-hidden': 'true' }, selected ? el( 'path', { d: 'M5 13l4 4L19 7' } ) : null ),
					el( 'span', null, option.label ) );
				} ) ) : null )
			);
		}

		/**
		 * Keeps Tab inside the dialog.
		 *
		 * @param {Event} event A keydown of Tab.
		 * @return {void}
		 */
		function trapTab( event ) {
			var items = [].slice.call( event.currentTarget.querySelectorAll( 'button:not([disabled]), a[href]' ) );
			var first = items[ 0 ];
			var last = items[ items.length - 1 ];
			if ( ! items.length ) {
				event.preventDefault();
			} else if ( event.shiftKey && doc.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && doc.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		}

		/**
		 * @param {Object} props kind, orderIds and onClose.
		 * @return {Object} The modal.
		 */
		function Dialog( props ) {
			var letter = 'letter' === props.kind;
			var state = useState( { phase: 'loading' } );
			var view = state[ 0 ];
			var setView = state[ 1 ];
			var pickState = useState( {} );
			var pick = pickState[ 0 ];
			var setPick = pickState[ 1 ];

			useEffect( function () {
				doc.querySelector( '.swisslabels-modal__panel' ).focus();
				if ( ! props.orderIds.length ) {
					return;
				}
				ajax( 'swisslabels_shipping_options', { kind: props.kind, orderIds: props.orderIds } ).then(
					function ( data ) {
						var side = letter ? data.options.letter : data.options.parcel;
						var chosen;
						if ( letter ) {
							chosen = { product: side.defaultProduct || ( side.products[ 0 ] || {} ).number, format: side.defaultFormat };
						} else {
							chosen = { service: side.defaultService || ( side.services[ 0 ] || {} ).value };
							if ( side.internationalServices.length && ! side.customsUpgrade ) {
								chosen.internationalService = side.defaultInternationalService;
							}
							if ( side.notifications ) {
								chosen.notification = side.defaultNotification || 'none';
							}
						}
						setPick( chosen );
						setView( { phase: 'ready', data: data, side: side } );
					},
					function ( error ) {
						setView( { phase: 'error', error: error } );
					}
				);
			}, [] );

			function send() {
				setView( Object.assign( {}, view, { phase: 'sending' } ) );
				ajax( 'swisslabels_create_labels', Object.assign( { kind: props.kind, orderIds: props.orderIds }, pick ) ).then(
					function ( result ) {
						setView( { phase: 'done', result: result } );
					},
					function ( error ) {
						setView( { phase: 'error', error: error } );
					}
				);
			}

			var done = 'done' === view.phase;
			var close = function () {
				props.onClose( done );
			};
			var content = body( props, view, pick, setPick, send, letter );
			return el( 'div', {
				className: 'swisslabels-modal',
				onMouseDown: function ( event ) {
					if ( event.target === event.currentTarget ) {
						close();
					}
				},
				onKeyDown: function ( event ) {
					if ( 'Escape' === event.key && ! event.defaultPrevented ) {
						event.preventDefault();
						close();
					} else if ( 'Tab' === event.key ) {
						trapTab( event );
					}
				}
			},
			el( 'div', { className: 'swisslabels-modal__panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'swisslabels-modal-title', tabIndex: -1 },
				el( 'div', { className: 'swisslabels-modal__head' },
					el( 'img', { src: config.icon, alt: '', width: 32, height: 32, className: 'swisslabels-dialog__icon' } ),
					el( 'h2', { id: 'swisslabels-modal-title', className: 'swisslabels-modal__title' }, letter ? __( 'Create WebStamps', 'swiss-shipping-labels' ) : __( 'Create Swiss Post labels', 'swiss-shipping-labels' ) ),
					el( 'button', { type: 'button', className: 'swisslabels-modal__close', 'aria-label': __( 'Close', 'swiss-shipping-labels' ), onClick: close },
						el( 'svg', { viewBox: '0 0 20 20', 'aria-hidden': 'true' }, el( 'path', { d: 'M5 5l10 10M15 5L5 15' } ) ) ) ),
				el( 'div', { className: 'swisslabels-modal__body' }, content.main ),
				content.actions ? el( 'div', { className: 'swisslabels-modal__foot' }, content.actions ) : null ) );
		}

		/** @return {{main: Object, actions: Object}} The modal content and footer buttons for the current phase. */
		function body( props, view, pick, setPick, send, letter ) {
			var closeButton = function ( reloadPage ) {
				return button( 'primary', __( 'Close', 'swiss-shipping-labels' ), function () {
					props.onClose( reloadPage );
				} );
			};
			if ( ! props.orderIds.length ) {
				return { main: el( 'p', null, __( 'Select at least one order first.', 'swiss-shipping-labels' ) ), actions: closeButton( false ) };
			}
			if ( 'loading' === view.phase ) {
				return { main: el( 'div', { className: 'swisslabels-dialog__loading', role: 'status' }, el( 'span', { className: 'swisslabels-spinner', 'aria-hidden': 'true' } ), el( 'span', null, __( 'Loading', 'swiss-shipping-labels' ) ) ) };
			}
			if ( 'error' === view.phase ) {
				return {
					main: el( 'div', null,
						note( 'error', view.error.message ),
						view.error.upgrade ? el( 'p', null, el( 'a', { href: config.appUrl, target: '_blank', rel: 'noopener' }, __( 'Open Swiss Shipping Labels to choose a plan', 'swiss-shipping-labels' ) ) ) : null,
						false === view.error.connected ? el( 'p', null, el( 'a', { href: config.pageUrl }, __( 'Connect your store', 'swiss-shipping-labels' ) ) ) : null ),
					actions: closeButton( false )
				};
			}
			if ( 'done' === view.phase ) {
				var queued = view.result.queued;
				var skipped = view.result.skipped.map( function ( item ) {
					return { orderId: item.orderId, number: item.orderId, reason: item.reason };
				} );
				return {
					main: el( 'div', null,
						note( queued ? 'success' : 'warning',
							/* translators: %d: number of labels */
							sprintf( _n( '%d label is being created.', '%d labels are being created.', queued, 'swiss-shipping-labels' ), queued ) ),
						queued ? el( 'p', null, __( 'The Swiss Post column shows Queued first, then Label created with the tracking link. Reload the orders list to see the latest status.', 'swiss-shipping-labels' ) ) : null,
						skippedNotice( skipped, __( 'Skipped orders:', 'swiss-shipping-labels' ) ) ),
					actions: closeButton( true )
				};
			}
			return form( props, view, pick, setPick, send, letter );
		}

		/** @return {{main: Object, actions: Array}} The choices, summary and the buttons. */
		function form( props, view, pick, setPick, send, letter ) {
			var side = view.side;
			var plan = view.data.options.plan;
			var count = props.orderIds.length;
			var sendable = count - view.data.blocked.length;
			var sending = 'sending' === view.phase;
			var set = function ( key ) {
				return function ( value ) {
					var change = {};
					change[ key ] = value;
					setPick( Object.assign( {}, pick, change ) );
				};
			};
			var fields = letter
				? [
					el( Select, { key: 'product', id: 'swisslabels-product', label: __( 'WebStamp product', 'swiss-shipping-labels' ), value: pick.product, onChange: set( 'product' ),
						options: side.products.map( function ( p ) {
							return { label: p.label, value: p.number };
						} ) } ),
					el( Select, { key: 'format', id: 'swisslabels-format', label: __( 'File format', 'swiss-shipping-labels' ), value: pick.format, onChange: set( 'format' ),
						options: side.formats.map( function ( f ) {
							return { label: f.toUpperCase(), value: f };
						} ) } )
				]
				: [
					el( Select, { key: 'service', id: 'swisslabels-service', label: __( 'Delivery method', 'swiss-shipping-labels' ), value: pick.service, onChange: set( 'service' ),
						options: side.services.map( function ( s ) {
							return { label: s.label, value: s.value };
						} ) } ),
					side.internationalServices.length && ! side.customsUpgrade ? el( Select, { key: 'international', id: 'swisslabels-international', label: __( 'Delivery method for orders abroad', 'swiss-shipping-labels' ), value: pick.internationalService, onChange: set( 'internationalService' ),
						options: side.internationalServices.map( function ( s ) {
							return { label: s.label, value: s.value };
						} ) } ) : null,
					side.notifications ? el( Select, { key: 'notification', id: 'swisslabels-notification', label: __( 'Notifications', 'swiss-shipping-labels' ), value: pick.notification, onChange: set( 'notification' ),
						options: side.notifications.map( function ( id ) {
							return { label: notificationLabels()[ id ] || id, value: id };
						} ) } ) : null,
					/* translators: 1: file type such as PDF, 2: label size such as A6 */
					el( 'p', { key: 'format', className: 'swisslabels-dialog__format' }, sprintf( __( 'Label format: %1$s, %2$s. You change it in the app settings.', 'swiss-shipping-labels' ), side.format.fileType, side.format.printSize ) )
				];
			return {
				main: el( 'div', { className: 'swisslabels-dialog__form' },
					el( 'p', { className: 'swisslabels-dialog__count' },
						/* translators: %d: number of selected orders */
						sprintf( _n( '%d order selected', '%d orders selected', count, 'swiss-shipping-labels' ), count ) ),
					side.ready ? fields : note( 'warning',
						letter ? __( 'WebStamps are not set up yet. Add your WebStamp credentials in Swiss Shipping Labels first.', 'swiss-shipping-labels' ) : __( 'Swiss Post labels are not set up yet. Finish the setup in Swiss Shipping Labels first.', 'swiss-shipping-labels' ) ),
					note( 'info', allowanceText( plan ), 'swisslabels-dialog__plan' ),
					existingNotice( view.data.existing ),
					skippedNotice( view.data.blocked, __( 'These orders cannot be sent and are skipped:', 'swiss-shipping-labels' ) ) ),
				actions: [
					button( 'secondary', __( 'Cancel', 'swiss-shipping-labels' ), function () {
						props.onClose( false );
					} ),
					button( 'primary', __( 'Create labels', 'swiss-shipping-labels' ), send, { disabled: sending || ! side.ready || sendable < 1, busy: sending } )
				]
			};
		}

		/**
		 * @param {HTMLElement} container Where the dialog goes.
		 * @return {{render: Function, unmount: Function}} A React root. WordPress before 6.2 has no createRoot: the same on its older render().
		 */
		function mount( container ) {
			return wp.element.createRoot ? wp.element.createRoot( container ) : {
				render: function ( node ) {
					wp.element.render( node, container );
				},
				unmount: function () {
					wp.element.unmountComponentAtNode( container );
				}
			};
		}

		/**
		 * Shows the dialog.
		 *
		 * @param {string}   kind     parcel or letter.
		 * @param {number[]} orderIds Selected order ids.
		 * @return {void}
		 */
		function open( kind, orderIds ) {
			var previous = doc.activeElement;
			var container = doc.createElement( 'div' );
			doc.body.appendChild( container );
			doc.documentElement.classList.add( 'swisslabels-modal-open' );
			var rootNode = mount( container );
			rootNode.render( el( Dialog, {
				kind: kind,
				orderIds: orderIds,
				onClose: function ( reloadPage ) {
					rootNode.unmount();
					container.remove();
					doc.documentElement.classList.remove( 'swisslabels-modal-open' );
					previous.focus();
					if ( reloadPage ) {
						reload();
					}
				}
			} ) );
		}

		/**
		 * @param {HTMLFormElement} form A bulk form.
		 * @return {string} The dialog bulk action chosen in it, '' for any other.
		 */
		function chosenBulkAction( form ) {
			return [].map.call( form.querySelectorAll( 'select[name="action"], select[name="action2"]' ), function ( select ) {
				return select.value;
			} ).filter( function ( value ) {
				return BULK_KINDS[ value ];
			} )[ 0 ] || '';
		}

		/**
		 * @param {HTMLFormElement} form The order edit form.
		 * @return {string} The order id, legacy (post_ID) or HPOS (id). HPOS up to WooCommerce 8.0 has it only in the form's address.
		 */
		function orderIdOf( form ) {
			var input = form.querySelector( 'input[name="post_ID"], input[name="id"]' );
			var address = /[?&]id=(\d+)/.exec( form.getAttribute( 'action' ) || '' );
			return input ? input.value : ( address ? address[ 1 ] : '' );
		}

		/**
		 * Takes over the bulk actions and the order action from the page forms.
		 * WordPress before 5.2 has no React hooks, which the dialog needs: the forms then submit
		 * as without JavaScript and PHP opens the app with the orders.
		 *
		 * @return {void}
		 */
		function attach() {
			if ( ! useState ) {
				return;
			}
			doc.addEventListener( 'submit', function ( event ) {
				var form = event.target;
				var bulk = chosenBulkAction( form );
				var openBulk = [].some.call( form.querySelectorAll( 'select[name="action"], select[name="action2"]' ), function ( select ) {
					return OPEN_BULK_ACTION === select.value;
				} );
				var single = form.querySelector( 'select[name="wc_order_action"]' );
				var ids;
				var kind;
				// id[]: HPOS list, order[]: HPOS list up to WooCommerce 8.0, post[]: legacy list.
				var checked = function () {
					return [].map.call( form.querySelectorAll( 'input[name="id[]"]:checked, input[name="order[]"]:checked, input[name="post[]"]:checked' ), function ( box ) {
						return box.value;
					} );
				};
				if ( ! bulk && openBulk ) {
					// "Open in Swiss Shipping Labels" for the selected orders, in a new tab like on the order page.
					event.preventDefault();
					event.stopPropagation();
					win.open( config.appUrl + '&orders=' + checked().map( encodeURIComponent ).join( ',' ), '_blank', 'noopener' );
					return;
				}
				if ( bulk ) {
					kind = BULK_KINDS[ bulk ];
					ids = checked();
				} else if ( single && OPEN_ORDER_ACTION === single.value ) {
					// Opens the app in a new tab with this order, like the link in the Swiss Post box.
					event.preventDefault();
					event.stopPropagation();
					win.open( config.appUrl + '&order=' + encodeURIComponent( orderIdOf( form ) ), '_blank', 'noopener' );
					return;
				} else if ( single && ORDER_ACTIONS[ single.value ] ) {
					kind = ORDER_ACTIONS[ single.value ];
					ids = orderIdOf( form ) ? [ orderIdOf( form ) ] : [];
				} else {
					return;
				}
				event.preventDefault();
				event.stopPropagation();
				open( kind, ids.slice( 0, config.maxOrders ) );
			}, true );
		}

		return { open: open, attach: attach };
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { init: init };
	} else if ( root.wp && root.swisslabelsDialogConfig ) {
		init( root.wp, root.swisslabelsDialogConfig, root.document ).attach();
	}
}( this ) );
