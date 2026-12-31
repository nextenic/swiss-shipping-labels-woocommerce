'use strict';

/** Tests for the window itself, the dropdown, and how the order screens open the windows. */

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const { pathToFileURL } = require( 'node:url' );
const { JSDOM } = require( 'jsdom' );
const { asset, CONFIG, I18N, options, order, label, miniElement, setup, flush, text, isClosed, button, press, type, optionNodes, key, fire, addForm, submit, picked } = require( './helpers/dialog.js' );

test( 'the dropdown: arrow keys, Escape, focus leaving, and a search from eight options on', async () => {
	const services = Array.from( { length: 9 }, ( _, i ) => ( { value: 'S' + i, label: 'Service ' + i } ) );
	const { doc, windows } = setup( { shipping_options: [ options( { parcel: { services, defaultService: 'S1' } } ) ], orders: [ { orders: [ order( 1 ) ] } ] } );
	windows.openOrder( [ '1' ] );
	await flush();
	const trigger = () => doc.getElementById( 'swisslabels-service' );
	const items = () => optionNodes( doc );
	const isOpen = () => 'true' === trigger().getAttribute( 'aria-expanded' );
	assert.equal( key( trigger(), 'ArrowDown' ).defaultPrevented, false, 'closed: arrows do nothing' );
	trigger().click();
	assert.ok( isOpen() );
	assert.equal( doc.querySelector( '[aria-selected=true]' ).textContent, 'Service 1' );
	key( trigger(), 'ArrowUp' );
	assert.equal( doc.activeElement, items()[ 8 ], 'up from the button: the last option' );
	key( items()[ 8 ], 'ArrowDown' );
	assert.equal( doc.activeElement, items()[ 0 ] );
	key( items()[ 0 ], 'ArrowDown' );
	key( items()[ 1 ], 'ArrowUp' );
	assert.equal( doc.activeElement, items()[ 0 ] );
	key( items()[ 0 ], 'a' );
	assert.equal( fire( doc.querySelector( '[role=listbox]' ), 'mousedown' ), false, 'the list keeps the focus where it is' );
	type( doc, 'swisslabels-service-search', 'serv 7' );
	assert.deepEqual( items().map( ( o ) => o.textContent ), [ 'Service 7' ] );
	type( doc, 'swisslabels-service-search', 'zzz' );
	assert.match( text( doc ), /Nothing found\./ );
	key( doc.getElementById( 'swisslabels-service-search' ), 'ArrowDown' );
	key( trigger(), 'Escape' );
	assert.equal( isOpen(), false );
	assert.equal( isClosed( doc ), false, 'Escape closed only the dropdown' );
	assert.equal( doc.activeElement, trigger() );

	const field = () => trigger().closest( '.swisslabels-select' );
	fire( field(), 'focusout', { relatedTarget: null } );
	trigger().click();
	fire( field(), 'focusout', { relatedTarget: items()[ 0 ] } );
	assert.ok( isOpen(), 'focus moved inside' );
	fire( field(), 'focusout', { relatedTarget: null } );
	assert.equal( isOpen(), false );
} );

test( 'the window: focus, Tab trap, Escape and backdrop', async () => {
	const { doc, windows, state } = setup( { orders: [ { orders: [ order( 1, { labels: [ label( 'a' ) ] } ) ] } ] } );
	const opener = doc.body.appendChild( doc.createElement( 'button' ) );
	opener.focus();
	windows.openFulfill( [ '1' ] );
	const panel = () => doc.querySelector( '[role=dialog]' );
	const pageIsLocked = () => doc.documentElement.classList.contains( 'swisslabels-modal-open' );
	assert.equal( doc.activeElement, panel() );
	assert.ok( pageIsLocked() );
	await flush();
	const last = button( doc, 'Fulfill (1)' );
	const first = button( doc, 'Close' );
	last.focus();
	assert.equal( key( last, 'Tab' ).defaultPrevented, true );
	assert.equal( doc.activeElement, first );
	assert.equal( key( first, 'Tab', { shiftKey: true } ).defaultPrevented, true );
	assert.equal( doc.activeElement, last );
	assert.equal( key( last, 'Tab', { shiftKey: true } ).defaultPrevented, false );
	first.focus();
	assert.equal( key( first, 'Tab' ).defaultPrevented, false );
	fire( panel(), 'mousedown' );
	key( panel(), 'a' );
	assert.ok( panel(), 'a click inside and other keys do not close' );
	doc.querySelectorAll( '.swisslabels-modal button, .swisslabels-modal a' ).forEach( ( node ) => node.remove() );
	assert.equal( key( panel(), 'Tab' ).defaultPrevented, true, 'nothing to focus: Tab stays put' );
	key( panel(), 'Escape' );
	assert.ok( isClosed( doc ) );
	assert.equal( doc.activeElement, opener );
	assert.equal( state.reloads, 0 );
	assert.equal( pageIsLocked(), false );

	windows.openFulfill( [ '1' ] );
	fire( doc.querySelector( '.swisslabels-modal' ), 'mousedown' );
	assert.ok( isClosed( doc ), 'the backdrop closes it' );
	await flush();
	assert.ok( isClosed( doc ), 'an answer after closing opens nothing' );
} );

test( 'WordPress before 6.2: the windows use the older render()', () => {
	const { doc, windows, wp } = setup();
	const { createRoot } = wp.element;
	delete wp.element.createRoot;
	const rendered = [];
	wp.element.render = ( node, container ) => {
		rendered.push( node );
		createRoot( container ).render( node );
	};
	windows.openCreate( [] );
	assert.match( text( doc ), /Select at least one order first/ );
	button( doc, 'Close' ).click();
	assert.equal( rendered.at( -1 ), null );
	assert.ok( isClosed( doc ) );
} );

test( 'the bulk actions open the windows with the ticked orders of every kind of list', () => {
	const { doc, calls, windows } = setup();
	windows.attach();
	const boxes = '<input type="checkbox" name="id[]" value="5" checked><input type="checkbox" name="id[]" value="6"><input type="checkbox" name="post[]" value="8" checked><input type="checkbox" name="order[]" value="9" checked>';
	assert.equal( submit( addForm( doc, picked( 'action', 'swisslabels_create_label' ) + picked( 'action2', '-1' ) + boxes ) ), true );
	assert.equal( doc.querySelector( 'h2' ).textContent, 'Create Swiss Post labels' );
	assert.deepEqual( calls.at( -1 ).all( 'orderIds[]' ), [ '5', '8', '9' ] );
	button( doc, 'Close' ).click();
	assert.equal( submit( addForm( doc, picked( 'action', '-1' ) + picked( 'action2', 'swisslabels_fulfill' ) + boxes ) ), true );
	assert.equal( doc.querySelector( 'h2' ).textContent, 'Fulfill orders' );
	button( doc, 'Close' ).click();
	for ( const html of [ picked( 'action', 'trash' ) + boxes, '<input name="s">', picked( 'wc_order_action', 'send_order_details' ) ] ) {
		assert.equal( submit( addForm( doc, html ) ), false, 'other forms are left alone' );
	}
	assert.ok( isClosed( doc ) );
} );

test( 'the order action and the button in the box open the window of that order', () => {
	const { doc, calls, windows } = setup();
	windows.attach();
	const opened = ( id ) => {
		assert.equal( doc.querySelector( 'h2' ).textContent, 'Swiss Post label' );
		assert.deepEqual( calls.at( -1 ).all( 'orderIds[]' ), [ id ] );
		button( doc, 'Close' ).click();
	};
	const create = picked( 'wc_order_action', 'swisslabels_create_label' );
	submit( addForm( doc, '<input type="hidden" name="post_ID" value="55">' + create ) );
	opened( '55' );
	submit( addForm( doc, '<input type="hidden" name="id" value="77">' + create ) );
	opened( '77' );
	submit( addForm( doc, create, '/wp-admin/admin.php?page=wc-orders&action=edit&id=61' ) );
	opened( '61' );
	submit( addForm( doc, create ) );
	assert.match( text( doc ), /Select at least one order first/ );
	button( doc, 'Close' ).click();
	const box = addForm( doc, '<button type="button" data-swisslabels-order="88"><span>Create label</span></button><i></i>' );
	box.querySelector( 'span' ).click();
	opened( '88' );
	box.querySelector( 'i' ).click();
	assert.ok( isClosed( doc ) );
} );

test( 'Open in Swiss Shipping Labels opens the app in a new tab', () => {
	const { doc, dom, calls, windows } = setup();
	const opened = [];
	dom.window.open = ( ...args ) => opened.push( args );
	windows.attach();
	submit( addForm( doc, picked( 'action', 'swisslabels_create_labels' ) + '<input type="checkbox" name="id[]" value="94" checked><input type="checkbox" name="id[]" value="93" checked>' ) );
	submit( addForm( doc, '<input name="id" value="60">' + picked( 'wc_order_action', 'swisslabels_open_order' ) ) );
	assert.deepEqual( opened, [ [ '/open-app?x=1&orders=94,93', '_blank', 'noopener' ], [ '/open-app?x=1&order=60', '_blank', 'noopener' ] ] );
	assert.equal( calls.length, 0 );
} );

test( 'in the browser the scripts start themselves, reload the page and wait with a real timer', async () => {
	const { window } = new JSDOM( '<!doctype html><body></body>' );
	const doc = window.document;
	let reloads = 0;
	const page = new Proxy( doc, { get( target, name ) {
		if ( 'location' === name ) {
			return { reload: () => reloads++ };
		}
		if ( 'defaultView' === name ) {
			return { setTimeout: ( done ) => done() };
		}
		return 'function' === typeof target[ name ] ? target[ name ].bind( target ) : target[ name ];
	} } );
	const answers = { swisslabels_orders: { orders: [ order( 9, { labels: [ label( 'a' ) ] } ) ] }, swisslabels_fulfill_orders: { fulfilled: [], skipped: [] } };
	const globals = vm.createContext( { document: page, FormData: window.FormData } );
	const load = () => [ 'dialog-ui.js', 'dialog-customs.js', 'dialog.js' ].forEach( ( name ) => vm.runInContext( fs.readFileSync( asset( name ), 'utf8' ), globals, { filename: pathToFileURL( asset( name ) ).href } ) );
	load();
	const form = addForm( doc, picked( 'action', 'swisslabels_fulfill' ) + '<input type="checkbox" name="id[]" value="9" checked>' );
	assert.equal( submit( form ), false, 'no wp, no config: nothing happens' );
	Object.assign( globals, { wp: { element: miniElement( doc ), i18n: I18N, apiFetch: async ( request ) => ( { data: answers[ request.body.get( 'action' ) ] } ) }, swisslabelsDialogConfig: CONFIG } );
	load();
	assert.equal( submit( form ), true );
	await flush();
	await press( doc, 'Fulfill (1)' );
	assert.equal( reloads, 1 );
} );
