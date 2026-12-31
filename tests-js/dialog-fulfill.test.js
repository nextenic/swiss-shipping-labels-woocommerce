'use strict';

/** Tests for the window that fulfills many orders. */

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { order, label, setup, flush, text, isClosed, button, press, optionsOf, choose } = require( './helpers/dialog.js' );

/** Opens the window with these orders and waits until it is filled. */
async function open( orders, fulfillAnswer ) {
	const page = setup( { orders: [ { orders } ], fulfill_orders: [ fulfillAnswer ] } );
	page.windows.openFulfill( orders.map( ( one ) => one.id ) );
	await flush();
	return page;
}

test( 'pick the label, see who is skipped, and the window closes when all worked', async () => {
	const page = await open( [
		order( 1, { labels: [ label( 's', { kind: 'letter', trackingNumber: '', trackingUrl: '', createdAt: '' } ), label( 'a' ), label( 'b', { trackingUrl: '' } ), label( 'used', { fulfilled: true } ) ] } ),
		order( 2, { labels: [ label( 'n', { trackingNumber: '' } ), label( 'n2', { trackingNumber: '' } ) ] } ),
		order( 3 ),
		order( 4, { fulfilled: true, labels: [ label( 'c' ) ] } ),
		order( 5, { cancelled: true, labels: [ label( 'd' ) ] } ),
	], { fulfilled: [], skipped: [] } );
	const { doc } = page;
	assert.match( text( doc ), /3 labels/ );
	assert.match( text( doc ), /No tracking number/ );
	assert.match( text( doc ), /3 orders are skipped.*#3 Anna 3#4 Anna 4#5 Anna 5/ );
	assert.equal( doc.getElementById( 'swisslabels-label-1' ).textContent, '99.a, 31.12.2026 08:05, PRI', 'the newest label with a number is chosen' );
	assert.equal( doc.getElementById( 'swisslabels-label-2' ).textContent, 'Parcel, 31.12.2026 08:05, PRI' );
	assert.deepEqual( optionsOf( doc, 'swisslabels-label-1' ), [ 'Letter, PRI', '99.a, 31.12.2026 08:05, PRI', '99.b, 31.12.2026 08:05, PRI' ] );
	choose( doc, 'swisslabels-label-1', '99.b, 31.12.2026 08:05, PRI' );
	await press( doc, 'Fulfill (2)' );
	assert.equal( page.sent( 'fulfill_orders' )[ 0 ].get( 'labels' ), '{"1":"b","2":"n"}' );
	assert.deepEqual( [ page.waits, page.state.reloads, isClosed( doc ) ], [ [ 2000 ], 1, true ] );
} );

test( 'errors stay on screen per order; closing by hand does not close twice', async () => {
	const orders = [ order( 1, { labels: [ label( 'a' ) ] } ), order( 2, { labels: [ label( 'b' ) ] } ) ];
	const page = await open( orders, { fulfilled: [], skipped: [ { orderId: 'woo-order:2', reason: 'no_label' } ] } );
	await press( page.doc, 'Fulfill (2)' );
	assert.match( text( page.doc ), /1 of 2 orders fulfilled\. 1 failed\.#2: The order has no label/ );
	assert.equal( page.waits.length, 0 );

	const fast = await open( orders, { fulfilled: [], skipped: [] } );
	let message = '';
	fast.state.onWait = () => {
		message = text( fast.doc );
		button( fast.doc, 'Close' ).click();
	};
	await press( fast.doc, 'Fulfill (2)' );
	assert.match( message, /All orders are fulfilled\./ );
	assert.equal( fast.state.reloads, 1 );
} );

test( 'no order with a label: nothing to press', async () => {
	const { doc } = await open( [ order( 1 ) ] );
	assert.match( text( doc ), /None of the selected orders has a label.*1 order is skipped/ );
	assert.equal( doc.querySelector( '.swisslabels-modal__foot' ), null );
} );

test( 'a window that cannot load shows why', async () => {
	const cases = [
		[ { data: { message: 'Not connected', connected: false } }, /Not connectedConnect your store/ ],
		[ new Error( 'Failed to fetch' ), /Failed to fetch/ ],
		[ undefined, /The request failed\. Please try again\./ ],
		[ { data: { status: 502 } }, /The request failed/ ],
	];
	for ( const [ value, expected ] of cases ) {
		const page = setup( { orders: [ { reject: { value } } ] } );
		page.windows.openFulfill( [ '1' ] );
		assert.match( text( page.doc ), /Loading/ );
		await flush();
		assert.match( text( page.doc ), expected );
	}
} );
