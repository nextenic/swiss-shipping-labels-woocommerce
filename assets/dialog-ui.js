/**
 * The parts the plugin's windows are made of: the window itself, buttons, message boxes, fields and
 * the calls to admin-ajax. Plain JavaScript on wp.element, wp.apiFetch and wp.i18n, no build step.
 *
 * A window keeps its state in plain variables and draws itself again with modal.render(), so it needs
 * no React hooks and works from WordPress 5.0 on.
 */
( function ( exports ) {
	'use strict';

	// Longer lists get a search field.
	var SEARCH_FROM = 8;

	/**
	 * Builds the parts on top of the WordPress globals.
	 *
	 * @param {Object}   wp     The wp global: element, apiFetch, i18n.
	 * @param {Object}   config swisslabelsDialogConfig from PHP.
	 * @param {Document} doc    The document.
	 * @return {Object} The parts, see the end of this function.
	 */
	exports.create = function ( wp, config, doc ) {
		var el = wp.element.createElement;
		var __ = wp.i18n.__;

		/**
		 * Calls an admin-ajax action.
		 *
		 * @param {string} action Action name.
		 * @param {Object} fields Fields to send; a list is sent as field[].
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
		 * @param {string} className CSS class.
		 * @param {...*}   children  Content.
		 * @return {Object} A div.
		 */
		function box( className ) {
			return el.apply( null, [ 'div', { className: className } ].concat( [].slice.call( arguments, 1 ) ) );
		}

		/**
		 * @param {string} tone     warning, error, success or info.
		 * @param {...*}   children Content.
		 * @return {Object} A message box.
		 */
		function note( tone ) {
			return el.apply( null, [ 'div', { className: 'swisslabels-note swisslabels-note--' + tone, role: 'error' === tone ? 'alert' : 'status' } ].concat( [].slice.call( arguments, 1 ) ) );
		}

		/**
		 * @param {string}   tone    Tone of the message box.
		 * @param {string}   heading Text above the list.
		 * @param {string[]} lines   The list.
		 * @return {Object|null} A message box with a list, null without lines.
		 */
		function listNote( tone, heading, lines ) {
			return lines.length ? note( tone, el( 'p', null, heading ), el( 'ul', null, lines.map( function ( line, i ) {
				return el( 'li', { key: i }, line );
			} ) ) ) : null;
		}

		/**
		 * @param {Object} error message, and the flags upgrade and connected of the service.
		 * @return {Object} The error with a link to the plans or the setup.
		 */
		function errorNote( error ) {
			return note( 'error',
				el( 'p', null, error.message ),
				error.upgrade ? el( 'p', null, el( 'a', { href: config.appUrl, target: '_blank', rel: 'noopener' }, __( 'Open Swiss Shipping Labels to choose a plan', 'swiss-shipping-labels' ) ) ) : null,
				false === error.connected ? el( 'p', null, el( 'a', { href: config.pageUrl }, __( 'Connect your store', 'swiss-shipping-labels' ) ) ) : null );
		}

		/**
		 * @param {string} tone  created, queued or failed, the colors of the orders list.
		 * @param {string} label Text.
		 * @return {Object} A pill.
		 */
		function badge( tone, label ) {
			return el( 'span', { className: 'swisslabels-badge swisslabels-badge--' + tone }, label );
		}

		/** @return {Object} The turning circle. */
		function spinner() {
			return el( 'span', { className: 'swisslabels-spinner', 'aria-hidden': 'true' } );
		}

		/**
		 * @param {string}   kind    primary or secondary.
		 * @param {string}   label   Text.
		 * @param {Function} onClick Click handler.
		 * @param {Object}   flags   disabled, busy and small.
		 * @return {Object} The button.
		 */
		function button( kind, label, onClick, flags ) {
			return el( 'button', {
				type: 'button',
				className: 'swisslabels-btn swisslabels-btn--' + kind + ( flags.small ? ' swisslabels-btn--small' : '' ),
				onClick: onClick,
				disabled: !! ( flags.disabled || flags.busy ),
				'aria-busy': flags.busy ? 'true' : undefined
			}, flags.busy ? spinner() : null, label );
		}

		/**
		 * @param {string} label Text.
		 * @param {string} href  Address, opened in a new tab.
		 * @return {Object} A link that looks like a small button.
		 */
		function linkButton( label, href ) {
			return el( 'a', { className: 'swisslabels-btn swisslabels-btn--secondary swisslabels-btn--small', href: href, target: '_blank', rel: 'noopener noreferrer' }, label );
		}

		/**
		 * Two buttons side by side, the chosen one is dark.
		 *
		 * @param {Object} props label, value, options [{value, label}], disabled, onChange.
		 * @return {Object} The switch.
		 */
		function segments( props ) {
			return el( 'div', { className: 'swisslabels-segments', role: 'group', 'aria-label': props.label }, props.options.map( function ( option ) {
				var chosen = option.value === props.value;
				return el( 'button', { key: option.value, type: 'button', className: 'swisslabels-segments__option' + ( chosen ? ' is-selected' : '' ), 'aria-pressed': chosen ? 'true' : 'false', disabled: props.disabled, onClick: function () {
					props.onChange( option.value );
				} }, option.label );
			} ) );
		}

		/**
		 * A labelled text or number field.
		 *
		 * @param {Object} props id, label, value, onInput(value), error, and more attributes of the input as attributes.
		 * @return {Object} The field.
		 */
		function input( props ) {
			var errorId = props.id + '-error';
			return box( 'swisslabels-field',
				el( 'label', { className: 'swisslabels-field__label', htmlFor: props.id }, props.label ),
				el( 'input', Object.assign( { type: 'text' }, props.attributes, {
					id: props.id,
					className: 'swisslabels-input',
					value: props.value,
					'aria-invalid': props.error ? 'true' : undefined,
					'aria-describedby': props.error ? errorId : undefined,
					onChange: function ( event ) {
						props.onInput( event.target.value );
					}
				} ) ),
				props.error ? el( 'p', { id: errorId, className: 'swisslabels-field__error' }, props.error ) : null );
		}

		/** @return {Object} One icon path in a svg with this class and view box size. */
		function icon( className, size, path ) {
			return el( 'svg', { className: className, viewBox: '0 0 ' + size + ' ' + size, 'aria-hidden': 'true' }, path ? el( 'path', { d: path } ) : null );
		}

		/**
		 * @param {string}   label    What it does, for screen readers and as a tooltip.
		 * @param {string}   path     Icon path in a 24 box.
		 * @param {boolean}  disabled Off.
		 * @param {Function} onClick  Click handler.
		 * @return {Object} A small button with only an icon.
		 */
		function iconButton( label, path, disabled, onClick ) {
			return el( 'button', { type: 'button', className: 'swisslabels-btn swisslabels-btn--danger swisslabels-btn--small swisslabels-btn--icon', title: label, 'aria-label': label, disabled: disabled, onClick: onClick }, icon( 'swisslabels-icon', 24, path ) );
		}

		/**
		 * The app's dropdown: a button and a list below it, with a search when the list is long.
		 *
		 * @param {Object} modal The window it is in; it remembers which dropdown is open.
		 * @param {Object} props id, label, value, options [{value, label, group}] sorted by group, onChange.
		 * @return {Object} The field.
		 */
		function select( modal, props ) {
			var isOpen = modal.dropdown.id === props.id;
			var words = modal.dropdown.search.toLowerCase().split( /\s+/ );
			var listId = props.id + '-list';
			var group = '';
			var chosen = props.options.filter( function ( option ) {
				return option.value === props.value;
			} )[ 0 ];
			var shown = props.options.filter( function ( option ) {
				var text = ( ( option.group || '' ) + ' ' + option.label ).toLowerCase();
				return words.every( function ( word ) {
					return -1 !== text.indexOf( word );
				} );
			} );

			function toggle( open ) {
				modal.dropdown = { id: open ? props.id : '', search: '' };
				modal.render();
			}
			function onKeyDown( event ) {
				var key = event.key;
				if ( ! isOpen ) {
					return;
				}
				if ( 'Escape' === key ) {
					event.preventDefault();
					toggle( false );
					doc.getElementById( props.id ).focus();
				} else if ( 'ArrowDown' === key || 'ArrowUp' === key ) {
					event.preventDefault();
					var items = [].slice.call( event.currentTarget.querySelectorAll( '.swisslabels-select__option' ) );
					var at = items.indexOf( doc.activeElement );
					var next = 'ArrowDown' === key ? at + 1 : ( at < 1 ? items.length : at ) - 1;
					if ( items.length ) {
						items[ next % items.length ].focus();
					}
				}
			}

			var rows = [];
			shown.forEach( function ( option ) {
				var selected = option.value === props.value;
				if ( option.group && option.group !== group ) {
					group = option.group;
					rows.push( el( 'div', { key: 'group-' + group, className: 'swisslabels-select__group', role: 'presentation' }, group ) );
				}
				rows.push( el( 'button', { key: option.value, type: 'button', role: 'option', 'aria-selected': selected ? 'true' : 'false', className: 'swisslabels-select__option' + ( selected ? ' is-selected' : '' ), onClick: function () {
					toggle( false );
					props.onChange( option.value );
					doc.getElementById( props.id ).focus();
				} },
				icon( 'swisslabels-select__check', 24, selected ? 'M5 13l4 4L19 7' : '' ),
				el( 'span', null, option.label ) ) );
			} );

			return box( 'swisslabels-field',
				el( 'label', { className: 'swisslabels-field__label', htmlFor: props.id }, props.label ),
				el( 'div', {
					className: 'swisslabels-select' + ( isOpen ? ' is-open' : '' ),
					onKeyDown: onKeyDown,
					onBlur: function ( event ) {
						if ( isOpen && ! event.currentTarget.contains( event.relatedTarget ) ) {
							toggle( false );
						}
					}
				},
				el( 'button', { type: 'button', id: props.id, className: 'swisslabels-select__trigger', 'aria-haspopup': 'listbox', 'aria-expanded': isOpen ? 'true' : 'false', 'aria-controls': listId, onClick: function () {
					toggle( ! isOpen );
				} },
				el( 'span', { className: 'swisslabels-select__value' }, chosen ? chosen.label : __( 'Choose', 'swiss-shipping-labels' ) ),
				icon( 'swisslabels-select__chevron', 24, 'M19 9l-7 7-7-7' ) ),
				isOpen ? box( 'swisslabels-select__list',
					props.options.length >= SEARCH_FROM ? el( 'input', { id: props.id + '-search', type: 'search', className: 'swisslabels-input', autoFocus: true, value: modal.dropdown.search, placeholder: __( 'Search', 'swiss-shipping-labels' ), 'aria-label': __( 'Search', 'swiss-shipping-labels' ), onChange: function ( event ) {
						modal.dropdown = { id: props.id, search: event.target.value };
						modal.render();
					} } ) : null,
					el( 'div', { id: listId, className: 'swisslabels-select__options', role: 'listbox', 'aria-labelledby': props.id, onMouseDown: function ( event ) {
						event.preventDefault();
					} }, rows.length ? rows : el( 'p', { className: 'swisslabels-select__none' }, __( 'Nothing found.', 'swiss-shipping-labels' ) ) ) ) : null ) );
		}

		/**
		 * Keeps Tab inside the window.
		 *
		 * @param {Event} event A keydown of Tab.
		 * @return {void}
		 */
		function trapTab( event ) {
			var items = [].slice.call( event.currentTarget.querySelectorAll( 'button:not([disabled]), a[href], input' ) );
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
		 * @param {HTMLElement} container Where the window goes.
		 * @return {{render: Function, unmount: Function}} A React root. WordPress before 6.2 has no createRoot: the same on its older render().
		 */
		function mount( container ) {
			return wp.element.createRoot ? wp.element.createRoot( container ) : {
				render: function ( node ) {
					wp.element.render( node, container );
				},
				unmount: function () {
					wp.element.render( null, container );
				}
			};
		}

		/**
		 * Opens an empty window. Set `view` and call render() to fill it.
		 *
		 * @param {string}   title   Heading.
		 * @param {Function} onClose Called after closing with `changed`.
		 * @return {Object} view: function that returns {main, actions}; changed: whether the page behind is out of date; isOpen, render(), close().
		 */
		function openModal( title, onClose ) {
			var previous = doc.activeElement;
			var container = doc.createElement( 'div' );
			var rootNode = mount( container );
			var focused = false;
			var modal = { isOpen: true, changed: false, dropdown: { id: '', search: '' } };

			modal.close = function () {
				modal.isOpen = false;
				rootNode.unmount();
				container.remove();
				doc.documentElement.classList.remove( 'swisslabels-modal-open' );
				previous.focus();
				onClose( modal.changed );
			};
			modal.render = function () {
				if ( ! modal.isOpen ) {
					return;
				}
				var content = modal.view();
				rootNode.render( el( 'div', {
					className: 'swisslabels-modal',
					onMouseDown: function ( event ) {
						if ( event.target === event.currentTarget ) {
							modal.close();
						}
					},
					onKeyDown: function ( event ) {
						if ( 'Escape' === event.key && ! event.defaultPrevented ) {
							event.preventDefault();
							modal.close();
						} else if ( 'Tab' === event.key ) {
							trapTab( event );
						}
					}
				},
				el( 'div', { className: 'swisslabels-modal__panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'swisslabels-modal-title', tabIndex: -1, ref: function ( node ) {
					if ( node && ! focused ) {
						focused = true;
						node.focus();
					}
				} },
				box( 'swisslabels-modal__head',
					el( 'img', { src: config.icon, alt: '', width: 32, height: 32, className: 'swisslabels-dialog__icon' } ),
					el( 'h2', { id: 'swisslabels-modal-title', className: 'swisslabels-modal__title' }, title ),
					el( 'button', { type: 'button', className: 'swisslabels-modal__close', 'aria-label': __( 'Close', 'swiss-shipping-labels' ), onClick: modal.close }, icon( '', 20, 'M5 5l10 10M15 5L5 15' ) ) ),
				box( 'swisslabels-modal__body', content.main ),
				content.actions ? box( 'swisslabels-modal__foot', content.actions ) : null ) ) );
			};

			doc.body.appendChild( container );
			doc.documentElement.classList.add( 'swisslabels-modal-open' );
			return modal;
		}

		return { el: el, ajax: ajax, box: box, note: note, listNote: listNote, errorNote: errorNote, badge: badge, spinner: spinner, button: button, linkButton: linkButton, iconButton: iconButton, segments: segments, input: input, select: select, openModal: openModal };
	};
}( 'undefined' !== typeof module && module.exports ? module.exports : ( this.swisslabelsUi = {} ) ) );
