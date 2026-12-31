'use strict';

/** Tests for the window with the labels of one order. */

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { options, order, abroad, label, setup, flush, text, alertText, isClosed, button, links, press, choose } = require( './helpers/dialog.js' );

/** Opens the window of this order and waits until it is filled. */
async function open( one, answers = {} ) {
	const page = setup( { shipping_options: [ options() ], orders: [ { orders: one ? [ one ] : [] } ], ...answers } );
	page.windows.openOrder( [ '7' ] );
	await flush();
	return page;
}

test( 'address, existing labels, and fulfilling with the chosen one', async () => {
	const page = await open( order( 7, { recipient: { company: 'Muster AG' }, labels: [ label( 'a', { fulfilled: true } ), label( 'b' ), label( 'q', { status: 'queued' } ) ] } ), {
		fulfill_orders: [ { fulfilled: [], skipped: [ { orderId: 'woo-order:7', reason: 'failed' } ] }, { fulfilled: [ 'woo-order:7' ], skipped: [] } ],
	} );
	const { doc } = page;
	assert.deepEqual( [ ...doc.querySelectorAll( 'address span' ) ].map( ( s ) => s.textContent ), [ 'Anna 7', 'Muster AG', 'Kramgasse 7', '3011 Bern, Switzerland' ] );
	assert.deepEqual( links( doc, 'Open in Swiss Shipping Labels' ), [ '/open-app?x=1&order=7' ] );
	assert.match( text( doc ), /Used for fulfillment/ );
	assert.equal( button( doc, 'Fulfill order with this label' ), undefined );
	choose( doc, 'swisslabels-label', '99.b, 31.12.2026 08:05, PRI' );
	assert.match( text( doc ), /Ready/ );
	assert.deepEqual( links( doc, 'Print' ), [ 'https://app/label?token=b&print=1&lang=de' ] );
	await press( doc, 'Fulfill order with this label' );
	assert.match( alertText( doc ), /Could not fulfill the order/ );
	await press( doc, 'Fulfill order with this label' );
	assert.equal( page.sent( 'fulfill_orders' )[ 1 ].get( 'labels' ), '{"7":"b"}' );
	assert.deepEqual( [ page.state.reloads, isClosed( doc ) ], [ 1, true ] );
} );

test( 'Create label only shows the new label in the window', async () => {
	const page = await open( order( 7 ), {
		order_labels: [ { labels: { 7: [] } }, { labels: { 7: [] } }, { labels: { 7: [ label( 'n' ) ] } } ],
		create_labels: [ { queued: 1, skipped: [] } ],
	} );
	assert.doesNotMatch( text( page.doc ), /Existing labels/ );
	await press( page.doc, 'Create label only' );
	assert.deepEqual( page.waits, [ 2000, 2000 ] );
	assert.equal( page.doc.getElementById( 'swisslabels-label' ).textContent, '99.n, 31.12.2026 08:05, PRI' );
	button( page.doc, 'Close' ).click();
	assert.equal( page.state.reloads, 1 );
} );

test( 'create and fulfill closes; a skipped, failed or slow label is said', async () => {
	const run = async ( answer, labels, name = 'Create label only' ) => {
		const page = await open( order( 7 ), { order_labels: [ { labels: {} }, { labels } ], create_labels: [ answer ] } );
		await press( page.doc, name );
		await flush();
		return page;
	};
	const queued = { queued: 1, skipped: [] };
	const done = await run( queued, {}, 'Create label and fulfill' );
	assert.equal( done.sent( 'create_labels' )[ 0 ].get( 'fulfill' ), '1' );
	assert.deepEqual( [ done.state.reloads, isClosed( done.doc ) ], [ 1, true ] );
	const skipped = await run( { queued: 0, skipped: [ { orderId: '7', reason: 'already_queued' } ] }, {} );
	assert.match( alertText( skipped.doc ), /A label is already queued/ );
	const failed = await run( queued, { 7: [ label( 'x', { status: 'failed', error: 'Bad address' } ) ] } );
	assert.match( alertText( failed.doc ), /Bad address/ );
	const slow = await run( queued, {} );
	assert.equal( slow.waits.length, 20 );
	assert.match( alertText( slow.doc ), /The label is still being created/ );
} );

test( 'abroad: the customs form is open and checked; letters need none', async () => {
	const page = await open( abroad( 7, 'US', { items: [] } ) );
	const { doc } = page;
	assert.equal( doc.querySelectorAll( '[aria-invalid]' ).length, 0 );
	assert.equal( doc.getElementById( 'swisslabels-customs-ioss' ), null );
	await press( doc, 'Create label only' );
	assert.match( alertText( doc ), /needs a description/ );
	assert.equal( doc.querySelectorAll( '[aria-invalid]' ).length, 2 );
	assert.equal( page.sent( 'create_labels' ).length, 0 );
	await press( doc, 'Letter' );
	assert.match( text( doc ), /CHF 1\.20: Creating letters is billed/ );
	assert.equal( doc.getElementById( 'swisslabels-customs-reason' ), null );
	choose( doc, 'swisslabels-product', 'Gratis' );
	assert.doesNotMatch( text( doc ), /CHF 0/ );
} );

test( 'fulfilled, cancelled, not set up or unknown orders', async () => {
	const { doc: fulfilled } = await open( order( 7, { fulfilled: true, labels: [ label( 'a' ) ] } ) );
	assert.match( text( fulfilled ), /already fulfilled\. You can only create another label/ );
	assert.equal( button( fulfilled, 'Create label and fulfill' ), undefined );
	assert.equal( button( fulfilled, 'Fulfill order with this label' ), undefined );

	const { doc: cancelled } = await open( order( 7, { cancelled: true, labels: [ label( 'a' ) ] } ) );
	assert.match( text( cancelled ), /The order is cancelled/ );
	assert.ok( button( cancelled, 'Create label only' ).disabled );
	assert.equal( button( cancelled, 'Fulfill order with this label' ), undefined );

	const { doc: unready } = await open( order( 7, { recipient: { city: '' } } ), { shipping_options: [ options( { parcel: { ready: false }, letter: { enabled: false, products: [], defaultProduct: '' }, plan: { remaining: null } } ) ] } );
	assert.match( text( unready ), /Swiss Post labels are not set up yet/ );
	assert.doesNotMatch( text( unready ), /No shipping address/, 'the setup comes first' );
	assert.ok( button( unready, 'Create label only' ).disabled );

	const { doc: oldPreset } = await open( order( 7 ), { shipping_options: [ options( { parcel: { defaultNotification: 'gone' } } ) ] } );
	assert.equal( oldPreset.getElementById( 'swisslabels-notification' ).textContent, 'Choose', 'a saved value that is no longer on offer' );

	const { doc: noStamps } = await open( order( 7, { recipient: { country: '' } } ), { shipping_options: [ options( { parcel: { ready: false }, letter: { products: [], defaultProduct: '' } } ) ] } );
	assert.match( text( noStamps ), /No visible service for this destination/ );

	assert.match( text( ( await open( null ) ).doc ), /Order not found/ );
} );
