'use strict';

/**
 * Tests for assets/dialog.js with jsdom. wp.element is a tiny synchronous
 * stand-in with useState and useEffect that renders plain DOM.
 */

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const { pathToFileURL } = require( 'node:url' );
const path = require( 'node:path' );
const { JSDOM } = require( 'jsdom' );

const SOURCE_FILE = path.join( __dirname, '..', 'assets', 'dialog.js' );
const { init } = require( SOURCE_FILE );

const CONFIG = { ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n1', icon: '/icon.png', appUrl: '/open-app', pageUrl: '/page', maxOrders: 100 };

const OPTIONS = {
	shopReady: true,
	parcel: {
		ready: true,
		services: [ { value: 'ECO', label: 'PostPac Economy' }, { value: 'PRI', label: 'PostPac Priority' } ],
		defaultService: 'PRI',
		internationalServices: [ { value: 'WB_PP_INT_PRI', label: 'PostPac International Priority' }, { value: 'WB_GOODS_URG', label: 'Urgent Goods International' } ],
		defaultInternationalService: 'WB_GOODS_URG',
		customsUpgrade: '',
		format: { fileType: 'PDF', printSize: 'A6' },
	},
	letter: {
		ready: true,
		products: [ { number: '1', label: 'Brief' }, { number: '2', label: 'Einschreiben' } ],
		defaultProduct: '2',
		formats: [ 'pdf', 'png' ],
		defaultFormat: 'png',
	},
	plan: { tier: 'free', unlimited: false, remaining: 3, limit: 5 },
};

const EVENTS = { onClick: 'click', onKeyDown: 'keydown', onMouseDown: 'mousedown', onBlur: 'focusout' };

/**
 * @param {Document} doc The document.
 * @return {Object} A minimal wp.element: createElement, useState, useEffect, createRoot.
 */
function miniElement( doc ) {
	const hooks = { states: [], index: 0, effects: [] };
	function createElement( type, props, ...children ) {
		return { type, props: Object.assign( {}, props, { children: children.flat() } ) };
	}
	function build( node ) {
		if ( null === node || undefined === node || false === node ) {
			return doc.createDocumentFragment();
		}
		if ( Array.isArray( node ) ) {
			const fragment = doc.createDocumentFragment();
			node.forEach( ( child ) => fragment.appendChild( build( child ) ) );
			return fragment;
		}
		if ( 'object' !== typeof node ) {
			return doc.createTextNode( String( node ) );
		}
		if ( 'function' === typeof node.type ) {
			return build( node.type( node.props ) );
		}
		const dom = doc.createElement( node.type );
		Object.entries( node.props ).forEach( ( [ key, value ] ) => {
			if ( 'children' === key || undefined === value ) {
				return;
			}
			if ( EVENTS[ key ] ) {
				dom.addEventListener( EVENTS[ key ], value );
			} else if ( 'className' === key ) {
				dom.setAttribute( 'class', value );
			} else if ( 'htmlFor' === key ) {
				dom.setAttribute( 'for', value );
			} else if ( 'tabIndex' === key ) {
				dom.setAttribute( 'tabindex', value );
			} else if ( 'disabled' === key ) {
				if ( value ) {
					dom.setAttribute( 'disabled', '' );
				}
			} else {
				dom.setAttribute( key, value );
			}
		} );
		dom.appendChild( build( node.props.children ) );
		return dom;
	}
	return {
		createElement,
		useState( initial ) {
			const i = hooks.index++;
			if ( ! ( i in hooks.states ) ) {
				hooks.states[ i ] = initial;
			}
			return [ hooks.states[ i ], ( value ) => {
				hooks.states[ i ] = value;
				hooks.rerender();
			} ];
		},
		useEffect( fn ) {
			hooks.effects.push( fn );
		},
		createRoot( container ) {
			let current;
			hooks.states = [];
			hooks.rerender = () => {
				hooks.index = 0;
				hooks.effects = [];
				container.replaceChildren( build( current ) );
				hooks.effects.splice( 0 ).forEach( ( fn ) => {
					if ( ! hooks.ran ) {
						fn();
					}
				} );
				hooks.ran = true;
			};
			return {
				render( node ) {
					current = node;
					hooks.ran = false;
					hooks.rerender();
				},
				unmount() {
					container.replaceChildren();
				},
			};
		},
	};
}

/**
 * Sets up a page, the mocked wp and the dialog.
 *
 * @param {Array<Function|Object>} answers What apiFetch answers, one per call: a function result or {reject}.
 * @return {Object} dom, doc, calls, reloads and the dialog.
 */
function setup( answers = [] ) {
	const dom = new JSDOM( '<!doctype html><body></body>' );
	const doc = dom.window.document;
	global.FormData = dom.window.FormData;
	const element = miniElement( doc );
	const calls = [];
	const reloads = [];
	const wp = {
		element,
		i18n: {
			__: ( text ) => text,
			_n: ( one, many, n ) => ( 1 === n ? one : many ),
			sprintf: ( text, ...args ) => text.replace( /%(\d\$)?d|%(\d\$)?s/g, () => args.shift() ),
		},
		apiFetch( request ) {
			calls.push( { url: request.url, method: request.method, fields: [ ...request.body.entries() ] } );
			const answer = answers.shift();
			return answer && answer.reject ? Promise.reject( answer.reject ) : Promise.resolve( { success: true, data: answer } );
		},
	};
	const dialog = init( wp, CONFIG, doc, { reload: () => reloads.push( 1 ) } );
	return { dom, doc, calls, reloads, dialog, wp };
}

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
const text = ( doc ) => doc.body.textContent;
const byText = ( doc, label, tag = 'button' ) => [ ...doc.querySelectorAll( tag ) ].find( ( b ) => label === b.textContent );
const fire = ( node, type, init = {} ) => node.dispatchEvent( new node.ownerDocument.defaultView.FocusEvent( type, { bubbles: true, cancelable: true, ...init } ) );
const key = ( node, name, init = {} ) => {
	const event = new node.ownerDocument.defaultView.KeyboardEvent( 'keydown', { key: name, bubbles: true, cancelable: true, ...init } );
	node.dispatchEvent( event );
	return event;
};
/** Opens the dropdown with this id and picks the option with this text. */
const choose = ( doc, id, label ) => {
	doc.getElementById( id ).click();
	[ ...doc.querySelectorAll( '.swisslabels-select__option' ) ].find( ( o ) => label === o.textContent ).click();
};
const field = ( call, key ) => call.fields.filter( ( [ name ] ) => name === key ).map( ( [ , value ] ) => value );

test( 'the dialog loads the options, shows the choices and the summary, and queues the labels', async () => {
	const blocked = [ { orderId: 13, number: '1013', reason: 'no_address' }, { orderId: 14, number: '1014', reason: 'something_new' }, { orderId: 15, number: '1015', reason: 'no_international_service' } ];
	const { doc, calls, reloads, dialog } = setup( [ { options: OPTIONS, blocked }, { queued: 1, skipped: [ { orderId: '15', reason: 'allowance' }, { orderId: '16', reason: 'queue_failed' } ] } ] );
	dialog.open( 'parcel', [ '12', '13', '14', '15' ] );
	assert.match( text( doc ), /Loading/, 'shows loading first' );
	await flush();

	const modal = doc.querySelector( '.swisslabels-modal' );
	assert.equal( modal.querySelector( 'h2' ).textContent, 'Create Swiss Post labels' );
	assert.equal( modal.querySelector( '[role=dialog]' ).getAttribute( 'aria-labelledby' ), modal.querySelector( 'h2' ).id );
	assert.ok( doc.documentElement.classList.contains( 'swisslabels-modal-open' ), 'the page does not scroll behind it' );
	assert.equal( modal.querySelector( 'img' ).getAttribute( 'src' ), '/icon.png', 'the brand icon is in the header' );
	assert.match( text( doc ), /4 orders selected/ );
	assert.equal( doc.getElementById( 'swisslabels-service' ).textContent, 'PostPac Priority', 'the shop default method is chosen' );
	doc.getElementById( 'swisslabels-service' ).click();
	assert.deepEqual( [ ...doc.querySelectorAll( '.swisslabels-select__option' ) ].map( ( o ) => o.textContent ), [ 'PostPac Economy', 'PostPac Priority' ] );
	doc.getElementById( 'swisslabels-service' ).click();
	assert.match( text( doc ), /Label format: PDF, A6/ );
	assert.match( text( doc ), /3 of 5 labels left this month/ );
	assert.match( text( doc ), /#1013: No shipping address/ );
	assert.match( text( doc ), /#1014: something_new/, 'an unknown reason shows its code' );
	assert.match( text( doc ), /#1015: No international delivery method is enabled/ );
	assert.deepEqual( [ calls[ 0 ].url, calls[ 0 ].method ], [ CONFIG.ajaxUrl, 'POST' ] );
	assert.deepEqual( [ field( calls[ 0 ], 'action' ), field( calls[ 0 ], 'nonce' ), field( calls[ 0 ], 'kind' ), field( calls[ 0 ], 'orderIds[]' ) ], [ [ 'swisslabels_shipping_options' ], [ 'n1' ], [ 'parcel' ], [ '12', '13', '14', '15' ] ] );

	choose( doc, 'swisslabels-service', 'PostPac Economy' );
	const create = [ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent );
	create.click();
	await flush();

	assert.deepEqual( [ field( calls[ 1 ], 'action' ), field( calls[ 1 ], 'service' ), field( calls[ 1 ], 'orderIds[]' ) ], [ [ 'swisslabels_create_labels' ], [ 'ECO' ], [ '12', '13', '14', '15' ] ] );
	assert.deepEqual( field( calls[ 1 ], 'internationalService' ), [ 'WB_GOODS_URG' ], 'the default international method is sent' );
	assert.match( text( doc ), /1 label is being created\./ );
	assert.match( text( doc ), /Skipped orders:/ );
	assert.match( text( doc ), /#15: Monthly label limit reached/ );
	assert.match( text( doc ), /#16: Could not be queued\. Try again\./ );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Close' === b.textContent ).click();
	assert.equal( reloads.length, 1, 'closing after a create reloads the list' );
	assert.equal( doc.body.querySelector( '.swisslabels-modal' ), null );
} );

test( 'a letter dialog offers the products and formats and sends the choice', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { queued: 2, skipped: [] } ] );
	dialog.open( 'letter', [ '1', '2' ] );
	await flush();
	assert.equal( doc.querySelector( 'h2' ).textContent, 'Create WebStamps' );
	assert.deepEqual( [ doc.getElementById( 'swisslabels-product' ).textContent, doc.getElementById( 'swisslabels-format' ).textContent ], [ 'Einschreiben', 'PNG' ] );
	choose( doc, 'swisslabels-product', 'Brief' );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.deepEqual( [ field( calls[ 1 ], 'kind' ), field( calls[ 1 ], 'product' ), field( calls[ 1 ], 'format' ) ], [ [ 'letter' ], [ '1' ], [ 'png' ] ] );
	assert.match( text( doc ), /2 labels are being created\./ );
} );

test( 'Create labels is off while sending, when nothing can be sent and when the shop is not set up', async () => {
	const { doc, dialog } = setup( [ { options: OPTIONS, blocked: [ { orderId: 1, number: '1', reason: 'cancelled' } ] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.ok( [ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).disabled, 'all orders blocked' );
	assert.match( text( doc ), /These orders cannot be sent and are skipped/ );
	assert.match( text( doc ), /The order is cancelled/ );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Cancel' === b.textContent ).click();
	assert.equal( doc.body.querySelector( '.swisslabels-modal' ), null, 'Cancel closes without a reload' );

	const unready = setup( [ { options: { ...OPTIONS, parcel: { ...OPTIONS.parcel, ready: false }, letter: { ...OPTIONS.letter, ready: false }, plan: { unlimited: true } }, blocked: [] }, { options: { ...OPTIONS, letter: { ...OPTIONS.letter, ready: false } }, blocked: [] } ] );
	unready.dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( unready.doc ), /Swiss Post labels are not set up yet/ );
	assert.match( text( unready.doc ), /Your plan has no monthly limit\./ );
	assert.ok( [ ...unready.doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).disabled );
	unready.dialog.open( 'letter', [ '1' ] );
	await flush();
	assert.match( text( unready.doc ), /WebStamps are not set up yet/ );
} );

test( 'a refusal shows the service text, with a plans link for an upgrade and a connect link for an unconnected store', async () => {
	const { doc, dialog } = setup( [
		{ reject: { data: { message: 'Customs declarations requires the Growth plan or higher.', upgrade: true, connected: true } } },
		{ reject: { data: { message: 'The store is not connected.', upgrade: false, connected: false } } },
		{ reject: new Error( 'Failed to fetch' ) },
		{ reject: {} },
		{ reject: { data: { status: 502 } } },
	] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( doc ), /Growth plan or higher/ );
	const plans = doc.querySelector( 'a' );
	assert.deepEqual( [ plans.getAttribute( 'href' ), plans.getAttribute( 'target' ) ], [ '/open-app', '_blank' ] );
	assert.equal( doc.querySelectorAll( 'a' ).length, 1 );

	dialog.open( 'parcel', [ '1' ] );
	await flush();
	const links = [ ...doc.querySelectorAll( 'a' ) ].map( ( a ) => a.getAttribute( 'href' ) );
	assert.ok( links.includes( '/page' ), 'connect link' );

	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( doc ), /Failed to fetch/ );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( doc ), /The request failed\. Please try again\./ );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( doc ), /The request failed\. Please try again\./ );
	[ ...doc.querySelectorAll( 'button' ) ].filter( ( b ) => 'Close' === b.textContent ).forEach( ( b ) => b.click() );
} );

test( 'a create that fails shows the error and the header close button closes without a reload', async () => {
	const { doc, reloads, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { reject: { data: { message: 'Monthly label limit reached', upgrade: true } } } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.match( text( doc ), /Monthly label limit reached/ );
	doc.querySelector( '.swisslabels-modal__close' ).click();
	assert.deepEqual( [ reloads.length, doc.body.querySelector( '.swisslabels-modal' ) ], [ 0, null ] );
} );

test( 'closing a finished dialog with the header button reloads the list; nothing queued shows a warning', async () => {
	const { doc, reloads, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { queued: 0, skipped: [ { orderId: '1', reason: 'already_created' } ] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.match( text( doc ), /0 labels are being created\./ );
	assert.ok( doc.querySelector( '.swisslabels-note--warning' ) );
	assert.doesNotMatch( text( doc ), /Reload the orders list/ );
	doc.querySelector( '.swisslabels-modal__close' ).click();
	assert.equal( reloads.length, 1 );
} );

test( 'without selected orders the dialog says so and sends nothing', async () => {
	const { doc, calls, dialog } = setup();
	dialog.open( 'parcel', [] );
	await flush();
	assert.match( text( doc ), /Select at least one order first\./ );
	assert.equal( calls.length, 0 );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Close' === b.textContent ).click();
	assert.equal( doc.body.querySelector( '.swisslabels-modal' ), null );
} );

/**
 * @param {Document} doc  The document.
 * @param {string}   html The form markup.
 * @return {HTMLFormElement} The form added to the page.
 */
function addForm( doc, html ) {
	const form = doc.createElement( 'form' );
	form.innerHTML = html;
	doc.body.appendChild( form );
	return form;
}

const submit = ( doc, form ) => {
	const event = new doc.defaultView.Event( 'submit', { bubbles: true, cancelable: true } );
	form.dispatchEvent( event );
	return event;
};

test( 'a bulk action on the orders list opens the dialog with the ticked orders, the top or the bottom selector', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { options: OPTIONS, blocked: [] }, { options: OPTIONS, blocked: [] } ] );
	dialog.attach();
	const list = addForm( doc, `
		<select name="action"><option value="-1"></option><option value="swisslabels_parcel_labels" selected></option></select>
		<select name="action2"><option value="-1" selected></option></select>
		<input type="checkbox" name="id[]" value="5" checked><input type="checkbox" name="id[]" value="6">
		<input type="checkbox" name="id[]" value="7" checked><input type="checkbox" name="post[]" value="8" checked><input type="checkbox" name="order[]" value="9" checked>` );
	assert.equal( submit( doc, list ).defaultPrevented, true );
	await flush();
	assert.deepEqual( field( calls[ 0 ], 'orderIds[]' ), [ '5', '7', '8', '9' ] );
	assert.equal( field( calls[ 0 ], 'kind' )[ 0 ], 'parcel' );

	list.querySelector( '[name="action"]' ).value = '-1';
	list.querySelector( '[name="action2"]' ).innerHTML = '<option value="swisslabels_webstamps" selected></option>';
	submit( doc, list );
	await flush();
	assert.equal( field( calls[ 1 ], 'kind' )[ 0 ], 'letter' );
} );

test( 'other bulk actions and other forms are left alone', () => {
	const { doc, dialog } = setup();
	dialog.attach();
	const trash = addForm( doc, '<select name="action"><option value="trash" selected></option></select><input type="checkbox" name="id[]" value="5" checked>' );
	assert.equal( submit( doc, trash ).defaultPrevented, false );
	const search = addForm( doc, '<input name="s">' );
	assert.equal( submit( doc, search ).defaultPrevented, false );
	const other = addForm( doc, '<select name="wc_order_action"><option value="send_order_details" selected></option></select>' );
	assert.equal( submit( doc, other ).defaultPrevented, false );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
} );

test( 'the order action Create Swiss Post label opens the dialog for that one order, legacy and HPOS', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { options: OPTIONS, blocked: [] } ] );
	dialog.attach();
	const legacy = addForm( doc, '<input type="hidden" name="post_ID" value="55"><select name="wc_order_action"><option value="swisslabels_create_label" selected></option></select>' );
	assert.equal( submit( doc, legacy ).defaultPrevented, true );
	await flush();
	assert.deepEqual( field( calls[ 0 ], 'orderIds[]' ), [ '55' ] );
	legacy.remove();
	const hpos = addForm( doc, '<input type="hidden" name="id" value="77"><select name="wc_order_action"><option value="swisslabels_create_label" selected></option></select>' );
	submit( doc, hpos );
	await flush();
	assert.deepEqual( field( calls[ 1 ], 'orderIds[]' ), [ '77' ] );
} );

test( 'at most maxOrders orders are sent to the dialog', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] );
	dialog.attach();
	const boxes = Array.from( { length: 120 }, ( _, i ) => `<input type="checkbox" name="id[]" value="${ i + 1 }" checked>` ).join( '' );
	submit( doc, addForm( doc, '<select name="action"><option value="swisslabels_parcel_labels" selected></option></select>' + boxes ) );
	await flush();
	assert.equal( field( calls[ 0 ], 'orderIds[]' ).length, 100 );
} );

test( 'loaded in a page that has wp and the config, the script starts itself; without them it does nothing', () => {
	// Run through vm with the file's name so the coverage report counts the start-up lines.
	const source = fs.readFileSync( SOURCE_FILE, 'utf8' );
	const run = ( globals ) => vm.runInNewContext( source, globals, { filename: pathToFileURL( SOURCE_FILE ).href } );
	const dom = new JSDOM( '<!doctype html><body><form><select name="action"><option value="swisslabels_webstamps" selected></option></select><input type="checkbox" name="id[]" value="9" checked></form></body>' );
	const { window } = dom;
	const globals = { document: window.document, FormData: window.FormData };
	run( globals );
	window.document.querySelector( 'form' ).dispatchEvent( new window.Event( 'submit', { bubbles: true, cancelable: true } ) );
	assert.equal( window.document.querySelector( '.swisslabels-modal' ), null, 'no wp, no config: nothing happens' );

	const seen = [];
	const stub = setup();
	const element = miniElement( window.document );
	run( Object.assign( globals, {
		wp: Object.assign( {}, stub.wp, { element, apiFetch: ( request ) => {
			seen.push( [ ...request.body.entries() ] );
			return new Promise( () => {} );
		} } ),
		swisslabelsDialogConfig: CONFIG,
	} ) );
	window.document.querySelector( 'form' ).dispatchEvent( new window.Event( 'submit', { bubbles: true, cancelable: true } ) );
	assert.ok( window.document.querySelector( '.swisslabels-modal' ), 'the dialog opened' );
	assert.deepEqual( seen[ 0 ].filter( ( [ k ] ) => 'orderIds[]' === k ), [ [ 'orderIds[]', '9' ] ] );
} );

test( 'the dialog offers the international methods for orders abroad and sends the choice', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { queued: 1, skipped: [] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.equal( doc.querySelectorAll( '.swisslabels-select' ).length, 2 );
	assert.equal( doc.getElementById( 'swisslabels-international' ).textContent, 'Urgent Goods International' );
	choose( doc, 'swisslabels-international', 'PostPac International Priority' );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.deepEqual( field( calls[ 1 ], 'internationalService' ), [ 'WB_PP_INT_PRI' ] );
} );

test( 'without international methods or without the customs plan there is no picker, and the plan text shows for orders abroad', async () => {
	const none = { ...OPTIONS, parcel: { ...OPTIONS.parcel, internationalServices: [], defaultInternationalService: '' } };
	const upgrade = { ...OPTIONS, parcel: { ...OPTIONS.parcel, customsUpgrade: 'Customs declarations requires the Growth plan or higher.' } };
	const blocked = [ { orderId: 5, number: '1005', reason: 'customs_plan', message: upgrade.parcel.customsUpgrade } ];
	const first = setup( [ { options: none, blocked: [] } ] );
	first.dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.equal( first.doc.querySelectorAll( '.swisslabels-select' ).length, 1 );
	const second = setup( [ { options: upgrade, blocked }, { queued: 1, skipped: [] } ] );
	second.dialog.open( 'parcel', [ '1', '5' ] );
	await flush();
	assert.equal( second.doc.querySelectorAll( '.swisslabels-select' ).length, 1 );
	assert.match( text( second.doc ), /#1005: Customs declarations requires the Growth plan or higher\./ );
	[ ...second.doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.deepEqual( field( second.calls[ 1 ], 'internationalService' ), [], 'no international method is sent' );
} );

test( 'Cancel is a secondary button, not a destructive one', async () => {
	const { doc, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( [ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Cancel' === b.textContent ).className, /secondary/ );
} );

test( 'a shop with no default and no services or products still opens the dialog', async () => {
	const empty = { ...OPTIONS, parcel: { ...OPTIONS.parcel, services: [], defaultService: '' }, letter: { ...OPTIONS.letter, products: [], defaultProduct: '' } };
	const { doc, dialog } = setup( [ { options: empty, blocked: [] }, { options: empty, blocked: [] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	assert.match( text( doc ), /1 order selected/ );
	dialog.open( 'letter', [ '1' ] );
	await flush();
	assert.match( text( doc ), /1 order selected/ );
} );

test( 'without a reload dependency the dialog reloads the page of the document', async () => {
	const dom = new JSDOM( '<!doctype html><body></body>' );
	const doc = dom.window.document;
	let reloaded = 0;
	const page = new Proxy( doc, { get: ( target, name ) => ( 'location' === name ? { reload: () => reloaded++ } : 'function' === typeof target[ name ] ? target[ name ].bind( target ) : target[ name ] ) } );
	global.FormData = dom.window.FormData;
	const element = miniElement( doc );
	const answers = [ { options: OPTIONS, blocked: [] }, { queued: 1, skipped: [] } ];
	const wp = {
		element,
		i18n: { __: ( t ) => t, _n: ( a, b, n ) => ( 1 === n ? a : b ), sprintf: ( t, ...a ) => t.replace( /%(\d\$)?[ds]/g, () => a.shift() ) },
		apiFetch: async () => ( { data: answers.shift() } ),
	};
	init( wp, CONFIG, page ).open( 'parcel', [ '1' ] );
	await flush();
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Close' === b.textContent ).click();
	assert.equal( reloaded, 1 );
} );

test( 'the dropdown opens and closes, moves with the arrow keys, closes with Escape and when focus leaves', async () => {
	const { doc, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] );
	dialog.open( 'parcel', [ '1' ] );
	await flush();
	const trigger = () => doc.getElementById( 'swisslabels-service' );
	assert.equal( trigger().getAttribute( 'aria-expanded' ), 'false' );
	assert.equal( key( trigger(), 'ArrowDown' ).defaultPrevented, false, 'closed: arrows do nothing' );
	trigger().click();
	assert.equal( trigger().getAttribute( 'aria-expanded' ), 'true' );
	assert.equal( doc.querySelector( '.swisslabels-select__option[aria-selected=true]' ).textContent, 'PostPac Priority' );
	const options = () => [ ...doc.querySelectorAll( '.swisslabels-select__option' ) ];
	assert.equal( fire( doc.querySelector( '.swisslabels-select__list' ), 'mousedown' ), false, 'the list keeps the focus where it is' );
	options()[ 0 ].focus();
	key( options()[ 0 ], 'ArrowUp' );
	assert.equal( doc.activeElement, options()[ 1 ], 'wraps to the last option' );
	key( options()[ 1 ], 'ArrowDown' );
	assert.equal( doc.activeElement, options()[ 0 ], 'wraps to the first option' );
	key( options()[ 0 ], 'Escape' );
	assert.equal( trigger().getAttribute( 'aria-expanded' ), 'false' );
	assert.ok( doc.querySelector( '.swisslabels-modal' ), 'Escape closed only the dropdown' );
	assert.equal( doc.activeElement, trigger() );
	trigger().click();
	fire( doc.querySelector( '.swisslabels-select' ), 'focusout', { relatedTarget: options()[ 0 ] } );
	assert.equal( trigger().getAttribute( 'aria-expanded' ), 'true', 'focus moved inside: stays open' );
	fire( doc.querySelector( '.swisslabels-select' ), 'focusout', { relatedTarget: null } );
	assert.equal( trigger().getAttribute( 'aria-expanded' ), 'false', 'focus left: closes' );
} );

test( 'Escape and a click on the backdrop close the dialog, the panel is focused, Tab stays inside and focus returns', async () => {
	const { doc, reloads, dialog } = setup( [ { options: OPTIONS, blocked: [] }, { options: OPTIONS, blocked: [] }, { options: OPTIONS, blocked: [] } ] );
	const opener = doc.createElement( 'button' );
	doc.body.appendChild( opener );
	opener.focus();
	dialog.open( 'parcel', [ '1' ] );
	const panel = doc.querySelector( '[role=dialog]' );
	assert.equal( doc.activeElement, panel, 'the panel takes the focus' );
	await flush();
	assert.equal( fire( doc.querySelector( '[role=dialog]' ), 'mousedown' ), true, 'a click inside does not close' );
	assert.ok( doc.querySelector( '.swisslabels-modal' ) );
	const buttons = () => [ ...doc.querySelectorAll( '.swisslabels-modal button:not([disabled])' ) ];
	buttons().at( -1 ).focus();
	assert.equal( key( buttons().at( -1 ), 'Tab' ).defaultPrevented, true, 'Tab on the last button wraps' );
	assert.equal( doc.activeElement, buttons()[ 0 ] );
	assert.equal( key( buttons()[ 0 ], 'Tab', { shiftKey: true } ).defaultPrevented, true, 'Shift+Tab on the first button wraps' );
	assert.equal( doc.activeElement, buttons().at( -1 ) );
	buttons()[ 1 ].focus();
	assert.equal( key( buttons()[ 1 ], 'Tab' ).defaultPrevented, false, 'Tab in the middle moves on' );
	assert.equal( key( buttons()[ 1 ], 'Tab', { shiftKey: true } ).defaultPrevented, false );
	key( doc.querySelector( '[role=dialog]' ), 'Escape' );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
	assert.equal( doc.activeElement, opener, 'the focus returns to the button that opened it' );
	assert.equal( doc.documentElement.classList.contains( 'swisslabels-modal-open' ), false );
	assert.equal( reloads.length, 0 );

	dialog.open( 'parcel', [ '1' ] );
	fire( doc.querySelector( '.swisslabels-modal' ), 'mousedown' );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null, 'the backdrop closes it' );

	dialog.open( 'parcel', [] );
	await flush();
	doc.querySelector( '.swisslabels-modal__foot button' ).setAttribute( 'disabled', '' );
	doc.querySelector( '.swisslabels-modal__close' ).setAttribute( 'disabled', '' );
	assert.equal( key( doc.querySelector( '[role=dialog]' ), 'Tab' ).defaultPrevented, true, 'nothing to focus: Tab stays put' );
	key( doc.querySelector( '[role=dialog]' ), 'a' );
	assert.ok( doc.querySelector( '.swisslabels-modal' ), 'other keys do nothing' );
} );

test( 'parcels: the notification preset starts at the shop default, can be changed and is sent', async () => {
	const options = Object.assign( {}, OPTIONS, { parcel: Object.assign( {}, OPTIONS.parcel, { notifications: [ 'none', 'basic', 'full', 'new' ], defaultNotification: 'basic' } ) } );
	const { doc, calls, dialog } = setup( [ { options, blocked: [] }, { queued: 1, skipped: [] } ] );
	dialog.open( 'parcel', [ 12 ] );
	await flush();
	doc.getElementById( 'swisslabels-notification' ).click();
	assert.deepEqual( [ ...doc.querySelectorAll( '.swisslabels-select__option' ) ].map( ( o ) => o.textContent ), [ 'No notifications', 'Basic (proof of posting and delivery info)', 'Full tracking (all status updates)', 'new' ] );
	doc.getElementById( 'swisslabels-notification' ).click();
	choose( doc, 'swisslabels-notification', 'Full tracking (all status updates)' );
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.deepEqual( field( calls[ 1 ], 'notification' ), [ 'full' ] );
} );

test( 'parcels: without a default the notification starts at none; an older service without presets shows no field', async () => {
	const options = Object.assign( {}, OPTIONS, { parcel: Object.assign( {}, OPTIONS.parcel, { notifications: [ 'none', 'basic' ] } ) } );
	let { doc, calls, dialog } = setup( [ { options, blocked: [] }, { queued: 1, skipped: [] } ] );
	dialog.open( 'parcel', [ 12 ] );
	await flush();
	[ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent ).click();
	await flush();
	assert.deepEqual( field( calls[ 1 ], 'notification' ), [ 'none' ] );
	( { doc, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] ) );
	dialog.open( 'parcel', [ 12 ] );
	await flush();
	assert.equal( doc.getElementById( 'swisslabels-notification' ), null );
} );

test( 'the order action Create WebStamp opens the WebStamp dialog for that order', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] );
	dialog.attach();
	const form = addForm( doc, '<input type="hidden" name="id" value="60"><select name="wc_order_action"><option value="swisslabels_create_webstamp" selected></option></select>' );
	assert.equal( submit( doc, form ).defaultPrevented, true );
	await flush();
	assert.deepEqual( [ field( calls[ 0 ], 'kind' ), field( calls[ 0 ], 'orderIds[]' ) ], [ [ 'letter' ], [ '60' ] ] );
} );

test( 'the order action Open in Swiss Shipping Labels opens the app with that order in a new tab, without the dialog', () => {
	const { doc, calls, dialog, dom } = setup();
	const opened = [];
	dom.window.open = ( ...args ) => opened.push( args );
	dialog.attach();
	const form = addForm( doc, '<input type="hidden" name="post_ID" value="60"><select name="wc_order_action"><option value="swisslabels_open_order" selected></option></select>' );
	assert.equal( submit( doc, form ).defaultPrevented, true );
	assert.deepEqual( opened, [ [ '/open-app&order=60', '_blank', 'noopener' ] ] );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
	assert.equal( calls.length, 0 );
	form.remove();
	submit( doc, addForm( doc, '<select name="wc_order_action"><option value="swisslabels_create_label" selected></option></select>' ) );
	assert.match( text( doc ), /Select at least one order first/, 'a form without an order id gets no order' );
} );

test( 'an order that already has a label is only noted: Create labels stays on and the order is sent', async () => {
	const existing = [ { orderId: 83, number: '83' } ];
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [], existing }, { queued: 1, skipped: [] } ] );
	dialog.open( 'parcel', [ '83' ] );
	await flush();
	assert.match( text( doc ), /These orders already have a label\. A new label is created as well:/ );
	assert.match( text( doc ), /#83/ );
	assert.doesNotMatch( text( doc ), /cannot be sent and are skipped/ );
	const create = [ ...doc.querySelectorAll( 'button' ) ].find( ( b ) => 'Create labels' === b.textContent );
	assert.equal( create.disabled, false );
	create.click();
	await flush();
	assert.deepEqual( field( calls[ 1 ], 'orderIds[]' ), [ '83' ] );
} );

test( 'the bulk action Open in Swiss Shipping Labels opens the app with the selected orders in a new tab', () => {
	const { doc, calls, dialog, dom } = setup();
	const opened = [];
	dom.window.open = ( ...args ) => opened.push( args );
	dialog.attach();
	const form = addForm( doc, '<select name="action"><option value="swisslabels_create_labels" selected></option></select><input type="checkbox" name="id[]" value="94" checked><input type="checkbox" name="id[]" value="93" checked><input type="checkbox" name="id[]" value="92">' );
	assert.equal( submit( doc, form ).defaultPrevented, true );
	assert.deepEqual( opened, [ [ '/open-app&orders=94,93', '_blank', 'noopener' ] ] );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
	assert.equal( calls.length, 0 );
	form.remove();
	const other = addForm( doc, '<select name="action"><option value="trash" selected></option></select><input type="checkbox" name="id[]" value="94" checked>' );
	assert.equal( submit( doc, other ).defaultPrevented, false, 'other bulk actions submit as usual' );
	assert.equal( opened.length, 1 );
} );

test( 'WordPress before 6.2: the dialog mounts and closes with the older render()', async () => {
	const { doc, dialog, wp } = setup( [ { options: OPTIONS, blocked: [] } ] );
	const { createRoot } = wp.element;
	delete wp.element.createRoot;
	const roots = new Map();
	wp.element.render = ( node, container ) => {
		if ( null === node ) {
			roots.get( container ).unmount();
			roots.delete( container );
			return;
		}
		roots.set( container, createRoot( container ) );
		roots.get( container ).render( node );
	};
	dialog.open( 'parcel', [ '12' ] );
	await flush();
	assert.match( text( doc ), /1 order selected/ );
	byText( doc, 'Cancel' ).click();
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
	assert.equal( roots.size, 0, 'the dialog is unmounted, not only removed' );
} );

test( 'WordPress before 5.2 has no React hooks: the forms submit as without the script', () => {
	const { doc, wp } = setup();
	delete wp.element.useState;
	init( wp, CONFIG, doc ).attach();
	const list = addForm( doc, '<select name="action"><option value="swisslabels_parcel_labels" selected></option></select><input type="checkbox" name="id[]" value="5" checked>' );
	assert.equal( submit( doc, list ).defaultPrevented, false );
	assert.equal( doc.querySelector( '.swisslabels-modal' ), null );
} );

test( 'HPOS up to WooCommerce 8.0: the order id comes from the address of the order form', async () => {
	const { doc, calls, dialog } = setup( [ { options: OPTIONS, blocked: [] } ] );
	dialog.attach();
	const form = addForm( doc, '<select name="wc_order_action"><option value="swisslabels_create_label" selected></option></select>' );
	form.setAttribute( 'action', '/wp-admin/admin.php?page=wc-orders&action=edit&id=61' );
	assert.equal( submit( doc, form ).defaultPrevented, true );
	await flush();
	assert.deepEqual( field( calls[ 0 ], 'orderIds[]' ), [ '61' ] );
} );
