'use strict';

/**
 * Shared by the window tests: a jsdom page, answers of the service, and small helpers to use the windows.
 * wp.element is a tiny synchronous stand-in that renders plain DOM.
 */

const assert = require( 'node:assert/strict' );
const path = require( 'node:path' );
const { JSDOM } = require( 'jsdom' );

const asset = ( name ) => path.join( __dirname, '..', '..', 'assets', name );
const { init } = require( asset( 'dialog.js' ) );

const CONFIG = { ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n1', icon: '/icon.png', appUrl: '/open-app?x=1', pageUrl: '/page', maxOrders: 100, lang: 'de' };

/** Shipping options as the service sends them. */
const options = ( { parcel, letter, plan } = {} ) => ( {
	parcel: {
		ready: true,
		services: [ { value: 'ECO', label: 'PostPac Economy' }, { value: 'PRI', label: 'PostPac Priority' } ],
		defaultService: 'PRI',
		internationalServices: [ { value: 'INT_PRI', label: 'International Priority' }, { value: 'URG', label: 'Urgent' } ],
		defaultInternationalService: 'URG',
		customsUpgrade: '',
		notifications: [ 'none', 'basic', 'full', 'new' ],
		defaultNotification: 'basic',
		autoFulfill: false,
		customsTestMode: false,
		customsDefaults: {},
		...parcel,
	},
	letter: {
		enabled: true,
		ready: true,
		products: [
			{ number: '1', label: 'A-Post', category: 'Schweiz', price: 1.2 },
			{ number: '3', label: 'Welt', category: 'Ausland', price: 2.5 },
			{ number: '2', label: 'B-Post', category: 'Schweiz', price: 1 },
			{ number: '4', label: 'Gratis', category: 'Ausland', price: 0 },
		],
		defaultProduct: '1',
		autoFulfill: false,
		perItem: false,
		...letter,
	},
	plan: { unlimited: false, remaining: 3, limit: 5, ...plan },
} );

/** An order as the service sends it. */
const order = ( id, { recipient, ...over } = {} ) => ( {
	id: String( id ),
	name: '#' + id,
	recipient: { name: 'Anna ' + id, company: '', street: 'Kramgasse 7', zip: '3011', city: 'Bern', country: 'Switzerland', countryCode: 'CH', ...recipient },
	abroad: false,
	cancelled: false,
	fulfilled: false,
	currency: 'CHF',
	itemCount: 1,
	items: [ { description: 'Mug', quantity: 2, unitValue: 10, weight: 300, sku: 'M1' } ],
	labels: [],
	...over,
} );
const abroad = ( id, countryCode = 'DE', over = {} ) => order( id, { abroad: true, ...over, recipient: { countryCode, country: countryCode } } );

/** A label as the service sends it. */
const label = ( labelId, over = {} ) => ( { labelId, kind: 'parcel', status: 'generated', trackingNumber: '99.' + labelId, trackingUrl: 'https://post/' + labelId, service: 'PRI', createdAt: '2026-12-31T08:05:00', fulfilled: false, error: '', url: 'https://app/label?token=' + labelId, ...over } );

const EVENTS = { onClick: 'click', onKeyDown: 'keydown', onMouseDown: 'mousedown', onBlur: 'focusout', onChange: 'input' };
const RENAMED = { className: 'class', htmlFor: 'for', tabIndex: 'tabindex' };
const FRAGMENT = Symbol( 'fragment' );

/**
 * @param {Document} doc The document.
 * @return {Object} A minimal wp.element: createElement, Fragment, createRoot.
 */
function miniElement( doc ) {
	function build( node ) {
		if ( null === node || undefined === node || 'boolean' === typeof node ) {
			return doc.createDocumentFragment();
		}
		if ( Array.isArray( node ) || FRAGMENT === node.type ) {
			const fragment = doc.createDocumentFragment();
			( Array.isArray( node ) ? node : node.props.children ).forEach( ( child ) => fragment.appendChild( build( child ) ) );
			return fragment;
		}
		if ( 'object' !== typeof node ) {
			return doc.createTextNode( String( node ) );
		}
		const dom = doc.createElement( node.type );
		Object.entries( node.props ).forEach( ( [ name, value ] ) => {
			if ( EVENTS[ name ] ) {
				dom.addEventListener( EVENTS[ name ], value );
			} else if ( 'disabled' === name ) {
				dom.disabled = !! value;
			} else if ( ! [ 'children', 'key', 'ref', 'autoFocus' ].includes( name ) && undefined !== value ) {
				dom.setAttribute( RENAMED[ name ] || name, value );
			}
		} );
		dom.appendChild( build( node.props.children ) );
		return dom;
	}
	/** React calls a ref with the node, and with null when it goes away. */
	function callRefs( node ) {
		if ( node && node.props ) {
			if ( node.props.ref ) {
				node.props.ref( doc.querySelector( '.' + node.props.className ) );
				node.props.ref( null );
			}
			node.props.children.flat().forEach( callRefs );
		}
	}
	return {
		Fragment: FRAGMENT,
		createElement: ( type, props, ...children ) => ( { type, props: { ...props, children } } ),
		createRoot: ( container ) => ( {
			render( node ) {
				container.replaceChildren( build( node ) );
				callRefs( node );
			},
			unmount: () => container.replaceChildren(),
		} ),
	};
}

const I18N = {
	__: ( text ) => text,
	_n: ( one, many, n ) => ( 1 === n ? one : many ),
	sprintf: ( text, ...args ) => text.replace( /%(\d\$)?[ds]/g, () => args.shift() ),
};

/**
 * Sets up a page, the mocked wp and the windows.
 *
 * @param {Object} answers Per action a list of answers, the last one repeats: data, or {reject: {value}}.
 * @param {Object} config  Changes to the config.
 * @return {Object} The page and what happened on it.
 */
function setup( answers = {}, config = {} ) {
	const dom = new JSDOM( '<!doctype html><body></body>' );
	const doc = dom.window.document;
	global.FormData = dom.window.FormData;
	const calls = [];
	const waits = [];
	const state = { reloads: 0, onWait: () => {} };
	const wp = {
		element: miniElement( doc ),
		i18n: I18N,
		apiFetch( request ) {
			const { body } = request;
			const call = { action: body.get( 'action' ), request, get: ( name ) => body.get( name ), all: ( name ) => body.getAll( name ), has: ( name ) => body.has( name ) };
			calls.push( call );
			const list = answers[ call.action.replace( 'swisslabels_', '' ) ] || [ {} ];
			const answer = list.length > 1 ? list.shift() : list[ 0 ];
			return answer.reject ? Promise.reject( answer.reject.value ) : Promise.resolve( { success: true, data: answer } );
		},
	};
	const windows = init( wp, { ...CONFIG, ...config }, doc, {
		reload: () => state.reloads++,
		wait: async ( ms ) => {
			waits.push( ms );
			state.onWait();
		},
	} );
	return { dom, doc, wp, calls, waits, state, windows, sent: ( action ) => calls.filter( ( call ) => 'swisslabels_' + action === call.action ) };
}

/** Lets all answered requests finish. */
const flush = async () => {
	for ( let i = 0; i < 5; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};
const text = ( doc ) => doc.body.textContent;
const alertText = ( doc ) => doc.querySelector( '[role=alert]' ).textContent;
const isClosed = ( doc ) => null === doc.querySelector( '.swisslabels-modal' );
const button = ( doc, name ) => [ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => name === b.textContent || name === b.getAttribute( 'aria-label' ) );
/** The addresses of all links with this text. */
const links = ( doc, name ) => [ ...doc.querySelectorAll( 'a' ) ].filter( ( a ) => name === a.textContent ).map( ( a ) => a.getAttribute( 'href' ) );
const press = async ( doc, name ) => {
	const found = button( doc, name );
	assert.ok( found, 'button ' + name );
	assert.equal( found.disabled, false, name + ' is on' );
	found.click();
	await flush();
};
const type = ( doc, id, value ) => {
	const input = doc.getElementById( id );
	input.value = value;
	input.dispatchEvent( new doc.defaultView.Event( 'input', { bubbles: true } ) );
};
const optionNodes = ( doc ) => [ ...doc.querySelectorAll( '.swisslabels-select__option' ) ];
/** The options of a dropdown; it is closed again afterwards. */
const optionsOf = ( doc, id ) => {
	doc.getElementById( id ).click();
	const names = optionNodes( doc ).map( ( o ) => o.textContent );
	doc.getElementById( id ).click();
	return names;
};
/** Opens the dropdown with this id and picks the option with this text. */
const choose = ( doc, id, name ) => {
	doc.getElementById( id ).click();
	optionNodes( doc ).find( ( o ) => name === o.textContent ).click();
};
const key = ( node, name, more = {} ) => {
	const event = new node.ownerDocument.defaultView.KeyboardEvent( 'keydown', { key: name, bubbles: true, cancelable: true, ...more } );
	node.dispatchEvent( event );
	return event;
};
const fire = ( node, name, more = {} ) => node.dispatchEvent( new node.ownerDocument.defaultView.FocusEvent( name, { bubbles: true, cancelable: true, ...more } ) );

/** Adds a form to the page. */
const addForm = ( doc, html, action ) => {
	const form = doc.body.appendChild( doc.createElement( 'form' ) );
	form.innerHTML = html;
	if ( action ) {
		form.setAttribute( 'action', action );
	}
	return form;
};
/** Submits a form; true when a window took it over. */
const submit = ( form ) => {
	const event = new form.ownerDocument.defaultView.Event( 'submit', { bubbles: true, cancelable: true } );
	form.dispatchEvent( event );
	return event.defaultPrevented;
};
const picked = ( name, value ) => `<select name="${ name }"><option value="${ value }" selected></option></select>`;

module.exports = { asset, CONFIG, I18N, options, order, abroad, label, miniElement, setup, flush, text, alertText, isClosed, button, links, press, type, optionNodes, optionsOf, choose, key, fire, addForm, submit, picked };
