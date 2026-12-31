'use strict';

/** Tests for the window that creates labels for many orders. */

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { CONFIG, options, order, abroad, label, setup, flush, text, alertText, isClosed, button, links, press, type, optionsOf, choose, asset } = require( './helpers/dialog.js' );
const customs = require( asset( 'dialog-customs.js' ) );

/** Opens the window with these answers and waits until it is filled. */
async function open( ids, answers, config ) {
	const page = setup( { shipping_options: [ options() ], ...answers }, config );
	page.windows.openCreate( ids.map( String ) );
	await flush();
	return page;
}

test( 'shows services, summary and orders, creates the labels and shows each result', async () => {
	const page = await open( [ 12, 13, 14, 15 ], {
		orders: [ { orders: [ order( 12, { labels: [ label( 'old' ) ] } ), abroad( 13 ), order( 14, { fulfilled: true } ), order( 15, { recipient: { street: '' } } ) ] } ],
		order_labels: [
			{ labels: { 12: [ label( 'old' ) ], 13: [], 14: [] } },
			{ labels: { 12: [ label( 'old' ) ], 13: [ label( 'x', { status: 'queued' } ) ] } },
			{ reject: { value: {} } },
			{ labels: { 12: [ label( 'new' ), label( 'old' ) ], 13: [ label( 'bad', { status: 'failed', error: 'Wrong zip' } ) ] } },
		],
		create_labels: [ { queued: 2, skipped: [ { orderId: '14', reason: 'allowance' } ] } ],
		fulfill_orders: [ { fulfilled: [ 'woo-order:12' ], skipped: [] } ],
	} );
	const { doc, state, waits } = page;
	assert.equal( doc.querySelector( 'h2' ).textContent, 'Create Swiss Post labels' );
	assert.deepEqual( page.sent( 'orders' )[ 0 ].all( 'orderIds[]' ), [ '12', '13', '14', '15' ] );
	assert.deepEqual( [ page.calls[ 0 ].request.url, page.calls[ 0 ].request.method, page.calls[ 0 ].get( 'nonce' ) ], [ CONFIG.ajaxUrl, 'POST', 'n1' ] );
	assert.equal( doc.getElementById( 'swisslabels-service' ).textContent, 'PostPac Priority' );
	assert.equal( doc.getElementById( 'swisslabels-internationalService' ).textContent, 'Urgent' );
	assert.match( text( doc ), /3 of 5 labels left this month/ );
	assert.match( text( doc ), /Already has a label\. A new one is created as well\./ );
	assert.match( text( doc ), /No shipping address/ );
	assert.match( text( doc ), /Already fulfilled and skipped when fulfilling: 1/ );
	assert.match( text( doc ), /Orders3Switzerland and Liechtenstein2Abroad1/ );
	assert.deepEqual( links( doc, 'Open in app' ), [ 12, 13, 14, 15 ].map( ( id ) => '/open-app?x=1&order=' + id ) );
	assert.ok( button( doc, 'Create labels and fulfill (2)' ) );
	choose( doc, 'swisslabels-service', 'PostPac Economy' );
	assert.deepEqual( optionsOf( doc, 'swisslabels-notification' ), [ 'No notifications', 'Basic (proof of posting and delivery info)', 'Full tracking (all status updates)', 'new' ] );

	const seen = [];
	state.onWait = () => seen.push( text( doc ) );
	await press( doc, 'Create labels (3)' );
	const [ create ] = page.sent( 'create_labels' );
	assert.deepEqual( [ 'kind', 'service', 'internationalService', 'notification', 'fulfill' ].map( create.get ), [ 'parcel', 'ECO', 'URG', 'basic', '0' ] );
	assert.deepEqual( create.all( 'orderIds[]' ), [ '12', '13', '14' ], 'the order without an address is not sent' );
	assert.deepEqual( Object.keys( JSON.parse( create.get( 'declarations' ) ) ), [ '13' ] );
	assert.match( seen[ 0 ], /Skipped: 1, In progress: 2.*Waiting for Swiss Post/ );
	assert.ok( ! seen[ 0 ].includes( 'Fulfill all' ), 'nothing to fulfill while labels are created' );
	assert.deepEqual( waits, [ 3000, 3000, 3000 ], 'asks until all are there; a lost answer does not stop it' );
	assert.match( text( doc ), /Created: 1, Failed: 1, Skipped: 1/ );
	assert.match( text( doc ), /Wrong zip/ );
	assert.match( text( doc ), /Monthly label limit reached/ );
	assert.deepEqual( links( doc, 'Print' ), [ 'https://app/label?token=new&print=1&lang=de' ], 'the new label, not the old one' );
	assert.deepEqual( links( doc, 'Open in new tab' ), [ 'https://app/label?token=new' ] );
	assert.deepEqual( links( doc, 'Share' ), [ 'https://app/label?token=new&menu=1&lang=de' ] );
	assert.deepEqual( links( doc, '99.new' ), [ 'https://post/new' ] );

	await press( doc, 'Fulfill' );
	const [ fulfill ] = page.sent( 'fulfill_orders' );
	assert.deepEqual( [ fulfill.all( 'orderIds[]' ), fulfill.get( 'labels' ) ], [ [ '12' ], '{"12":"new"}' ] );
	assert.equal( button( doc, 'Fulfill' ), undefined );
	assert.match( text( doc ), /Fulfilled/ );
	button( doc, 'Close' ).click();
	assert.equal( state.reloads, 1, 'the list behind is reloaded' );
	assert.ok( isClosed( doc ) );
} );

test( 'create and fulfill leaves out fulfilled orders and waits for the fulfillment', async () => {
	const page = await open( [ 1, 2 ], {
		shipping_options: [ options( { plan: { unlimited: true } } ) ],
		orders: [ { orders: [ order( 1 ), order( 2, { fulfilled: true } ) ] } ],
		order_labels: [ { labels: { 1: [] } }, { labels: { 1: [ label( 'a' ) ] } }, { labels: { 1: [ label( 'a', { fulfilled: true } ) ] } } ],
		create_labels: [ { queued: 1, skipped: [] } ],
	} );
	assert.match( text( page.doc ), /Your plan has no monthly limit\./ );
	await press( page.doc, 'Create labels and fulfill (1)' );
	const [ create ] = page.sent( 'create_labels' );
	assert.deepEqual( [ create.all( 'orderIds[]' ), create.get( 'fulfill' ), create.has( 'internationalService' ), create.has( 'declarations' ) ], [ [ '1' ], '1', false, false ] );
	assert.equal( page.waits.length, 2 );
	assert.match( text( page.doc ), /1 label created\./ );
	assert.match( text( page.doc ), /Already fulfilled and skipped when fulfilling: 1/ );
	assert.equal( button( page.doc, 'Fulfill all (1)' ), undefined );
} );

test( 'with automatic fulfillment the window waits four more rounds, then offers Fulfill all in parts', async () => {
	const ids = [ 1, 2, 3, 4, 5, 6, 7 ];
	const page = await open( ids, {
		shipping_options: [ options( { parcel: { autoFulfill: true } } ) ],
		orders: [ { orders: ids.map( ( id ) => order( id ) ) } ],
		order_labels: [ { labels: {} }, { labels: Object.fromEntries( ids.map( ( id ) => [ id, [ label( 'l' + id ) ] ] ) ) } ],
		create_labels: [ { queued: 7, skipped: [] } ],
		fulfill_orders: [
			{ fulfilled: [], skipped: [ { orderId: 'woo-order:2', reason: 'failed' }, { orderId: 'woo-order:3', reason: 'strange' } ] },
			{ reject: { value: { message: 'Down' } } },
			{ fulfilled: [], skipped: [] },
		],
	} );
	await press( page.doc, 'Create labels (7)' );
	await flush();
	assert.equal( page.waits.length, 5 );
	assert.match( text( page.doc ), /7 labels created\./ );
	await press( page.doc, 'Fulfill all (7)' );
	assert.deepEqual( page.sent( 'fulfill_orders' ).map( ( call ) => call.all( 'orderIds[]' ).length ), [ 5, 2 ] );
	assert.match( text( page.doc ), /Could not fulfill the order\. Please try again\./ );
	assert.match( text( page.doc ), /strange/ );
	assert.match( text( page.doc ), /Down/ );
	await press( page.doc, 'Fulfill all (4)' );
	assert.doesNotMatch( text( page.doc ), /Down|strange/, 'a retry clears the errors' );
} );

test( 'slow labels stay in progress, and closing the window stops the questions', async () => {
	const answers = () => ( { orders: [ { orders: [ order( 1 ) ] } ], order_labels: [ { labels: {} } ], create_labels: [ { queued: 1, skipped: [] } ] } );
	const slow = await open( [ 1 ], answers() );
	await press( slow.doc, 'Create labels (1)' );
	await flush();
	assert.equal( slow.waits.length, 15 );
	assert.match( text( slow.doc ), /Some labels are still being created/ );

	const closed = await open( [ 1 ], answers() );
	closed.state.onWait = () => button( closed.doc, 'Close' ).click();
	await press( closed.doc, 'Create labels (1)' );
	assert.equal( closed.waits.length, 1 );
	assert.equal( closed.state.reloads, 1 );
} );

test( 'letters: products by category with price, cost per item and the billing note', async () => {
	const page = await open( [ 1, 2, 3 ], {
		shipping_options: [ options( { parcel: { ready: false }, letter: { perItem: true } } ) ],
		orders: [ { orders: [ order( 1, { itemCount: 3 } ), abroad( 2, 'US', { itemCount: 25 } ), order( 3, { itemCount: 0 } ) ] } ],
		order_labels: [ { labels: {} }, { labels: { 1: [ label( 's', { kind: 'letter', trackingNumber: '', trackingUrl: '', url: '' } ) ], 2: [ label( 'p' ) ], 3: [ label( 'f', { kind: 'letter', status: 'failed' } ) ] } } ],
		create_labels: [ { queued: 3, skipped: [] } ],
	} );
	const { doc } = page;
	assert.equal( button( doc, 'Letter' ).getAttribute( 'aria-pressed' ), 'true', 'a shop without parcel credentials starts with letters' );
	assert.equal( doc.getElementById( 'swisslabels-service' ), null );
	assert.deepEqual( optionsOf( doc, 'swisslabels-product' ), [ 'B-Post, CHF 1.00', 'A-Post, CHF 1.20', 'Gratis', 'Welt, CHF 2.50' ] );
	doc.getElementById( 'swisslabels-product' ).click();
	assert.deepEqual( [ ...doc.querySelectorAll( '.swisslabels-select__group' ) ].map( ( g ) => g.textContent ), [ 'Schweiz', 'Ausland' ] );
	doc.getElementById( 'swisslabels-product' ).click();
	assert.match( text( doc ), /Letters14Total costCHF 16\.80/, '3 + at most 10 + 1 letters' );
	assert.match( text( doc ), /billed to your WebStamp account right away/ );
	choose( doc, 'swisslabels-product', 'Gratis' );
	assert.doesNotMatch( text( doc ), /Total cost/ );
	await press( doc, 'Create letters (3)' );
	await flush();
	const [ create ] = page.sent( 'create_labels' );
	assert.deepEqual( [ create.get( 'kind' ), create.get( 'product' ), create.has( 'service' ), create.has( 'declarations' ) ], [ 'letter', '4', false, false ] );
	assert.match( text( doc ), /Created: 1, Failed: 1, In progress: 1/, 'a parcel label is not the new letter' );
	assert.match( text( doc ), /Could not create the label/ );
	assert.deepEqual( links( doc, 'Print' ), [], 'no label page, no buttons' );
} );

test( 'a shop that is not set up, and a shop without letters', async () => {
	const orders = [ { orders: [ order( 1 ) ] } ];
	const page = await open( [ 1 ], { shipping_options: [ options( { parcel: { ready: false }, letter: { ready: false, products: [], defaultProduct: '' } } ) ], orders } );
	assert.match( text( page.doc ), /WebStamps are not set up yet/ );
	assert.ok( button( page.doc, 'Create letters (0)' ).disabled );
	await press( page.doc, 'Parcel' );
	assert.match( text( page.doc ), /Swiss Post labels are not set up yet/ );
	assert.ok( button( page.doc, 'Create labels (0)' ).disabled );

	const parcels = await open( [ 1 ], { shipping_options: [ options( { letter: { enabled: false } } ) ], orders } );
	assert.equal( parcels.doc.querySelector( '.swisslabels-segments' ), null, 'parcels only: no switch' );
} );

test( 'orders that cannot be sent say why, and can be removed from the window', async () => {
	const page = await open( [ 1, 2, 3 ], {
		shipping_options: [ options( { parcel: { services: [], defaultService: '', customsUpgrade: 'Needs Growth' } } ) ],
		orders: [ { orders: [ order( 1 ), abroad( 2 ), order( 3, { cancelled: true } ) ] } ],
	} );
	assert.match( text( page.doc ), /No delivery method for Switzerland is enabled/ );
	assert.match( text( page.doc ), /No visible service for this destination/ );
	assert.match( text( page.doc ), /Needs Growth/ );
	assert.match( text( page.doc ), /The order is cancelled/ );
	assert.equal( page.doc.getElementById( 'swisslabels-internationalService' ), null );
	await press( page.doc, 'Remove #3 from this list' );
	assert.doesNotMatch( text( page.doc ), /#3/ );

	const none = await open( [ 2 ], { shipping_options: [ options( { parcel: { internationalServices: [], defaultInternationalService: '' } } ) ], orders: [ { orders: [ abroad( 2 ) ] } ] } );
	assert.match( text( none.doc ), /No international delivery method is enabled/ );
} );

test( 'customs: prefilled per order, checked before sending, one form open at a time', async () => {
	const page = await open( [ 1, 2 ], {
		shipping_options: [ options( { parcel: { customsTestMode: true, customsDefaults: { defaultItemWeight: 50, defaultHsTariffNumber: '6912', defaultOriginCountry: 'IT', defaultExportReason: 'gift', defaultIossNumber: 'IM1', defaultUkVatNumber: 'GB1', defaultEoriNumber: 'CH1' } } } ) ],
		orders: [ { orders: [ abroad( 1 ), abroad( 2, 'GB', { currency: 'SEK', items: [] } ) ] } ],
		order_labels: [ { labels: {} }, { labels: { 1: [ label( 'a' ) ], 2: [ label( 'b' ) ] } } ],
		create_labels: [ { queued: 2, skipped: [] } ],
	} );
	const { doc } = page;
	const attribute = ( id, name = 'value' ) => doc.getElementById( id ).getAttribute( name );
	assert.equal( doc.getElementById( 'swisslabels-notification' ), null, 'no notifications abroad' );
	assert.match( text( doc ), /Test mode is on/ );
	assert.match( text( doc ), /600 g, 20\.00 CHF/ );
	assert.match( text( doc ), /50 g, 0\.00 SEKIncomplete/ );

	await press( doc, 'Create labels (2)' );
	assert.equal( page.sent( 'create_labels' ).length, 0 );
	assert.match( alertText( doc ), /#2: Every declared item needs a description\./ );
	assert.equal( doc.querySelectorAll( '[aria-invalid]' ).length, 2, 'the form of order 2 is open and marks what is missing' );
	assert.ok( doc.getElementById( 'swisslabels-customs-ukvat' ) );
	assert.equal( doc.getElementById( 'swisslabels-customs-ioss' ), null );
	type( doc, 'swisslabels-customs-0-description', 'Book' );
	await press( doc, 'Create labels (2)' );
	assert.match( alertText( doc ), /value greater than zero/ );
	type( doc, 'swisslabels-customs-0-value', '12.5' );
	type( doc, 'swisslabels-customs-0-hs', '49.01 99ab' );
	type( doc, 'swisslabels-customs-0-origin', 'che' );
	assert.deepEqual( [ attribute( 'swisslabels-customs-0-hs' ), attribute( 'swisslabels-customs-0-origin' ) ], [ '490199', 'CH' ] );
	assert.match( text( doc ), /Line total: 12\.50 SEK/ );
	assert.deepEqual( optionsOf( doc, 'swisslabels-customs-currency' ), [ 'CHF', 'EUR', 'USD', 'GBP', 'SEK' ] );
	choose( doc, 'swisslabels-customs-reason', 'Sale of goods' );
	await press( doc, 'Add item' );
	assert.equal( attribute( 'swisslabels-customs-1-weight' ), '50' );
	await press( doc, 'Remove item' );
	assert.equal( attribute( 'swisslabels-customs-0-description' ), '', 'the first item was removed' );
	type( doc, 'swisslabels-customs-0-quantity', '0' );
	await press( doc, 'Create labels (2)' );
	assert.match( alertText( doc ), /declaration is empty/ );
	type( doc, 'swisslabels-customs-0-quantity', '2.9' );
	type( doc, 'swisslabels-customs-0-description', 'Pen' );
	type( doc, 'swisslabels-customs-0-value', '3' );
	await press( doc, 'Done' );
	await press( doc, 'Edit' );
	assert.equal( attribute( 'swisslabels-customs-ioss' ), 'IM1', 'an EU order asks for the IOSS number' );
	await press( doc, 'Create labels (2)' );
	const declarations = JSON.parse( page.sent( 'create_labels' )[ 0 ].get( 'declarations' ) );
	assert.deepEqual( declarations[ 1 ], { items: [ { description: 'Mug', quantity: 2, unitValue: 10, weight: 300, hsCode: '6912', originCountry: 'IT', sku: 'M1' } ], reason: 'gift', currency: 'CHF', iossNumber: 'IM1', ukVatNumber: 'GB1', eoriNumber: 'CH1' } );
	assert.deepEqual( declarations[ 2 ].items, [ { description: 'Pen', quantity: 2, unitValue: 3, weight: 50, hsCode: '6912', originCountry: 'IT', sku: '' } ] );
	assert.equal( declarations[ 2 ].reason, 'merchandise' );
} );

test( 'customs: shop defaults are optional, and only real amounts count', () => {
	const seeded = customs.seed( { currency: 'EUR', items: [ { description: 'A', quantity: 1, unitValue: 5, weight: 0, sku: '' } ] }, {} );
	assert.deepEqual( seeded, { items: [ { description: 'A', quantity: 1, unitValue: 5, weight: 0, hsCode: '', originCountry: 'CH', sku: '' } ], reason: 'merchandise', currency: 'EUR', iossNumber: '', ukVatNumber: '', eoriNumber: '' } );
	assert.deepEqual( customs.totals( { items: [ { quantity: '2', unitValue: '1.5', weight: '10' }, { quantity: 'x', unitValue: -4, weight: 5 } ] } ), { weight: 20, value: 3 } );
} );

test( 'a failed create goes back to the form with the plan link; nothing was changed', async () => {
	const page = await open( [ 1 ], {
		orders: [ { orders: [ order( 1 ) ] } ],
		order_labels: [ { labels: {} } ],
		create_labels: [ { reject: { value: { data: { message: 'Limit reached', upgrade: true } } } } ],
	} );
	await press( page.doc, 'Create labels (1)' );
	assert.match( alertText( page.doc ), /Limit reached/ );
	assert.deepEqual( links( page.doc, 'Open Swiss Shipping Labels to choose a plan' ), [ '/open-app?x=1' ] );
	choose( page.doc, 'swisslabels-service', 'PostPac Economy' );
	assert.doesNotMatch( text( page.doc ), /Limit reached/, 'a new choice clears the error' );
	button( page.doc, 'Close' ).click();
	assert.equal( page.state.reloads, 0 );
} );

test( 'without orders nothing is sent; more than the limit is cut and said', async () => {
	const none = await open( [], {} );
	assert.match( text( none.doc ), /Select at least one order first\./ );
	assert.equal( none.calls.length, 0 );

	const many = await open( [ 1, 2, 3 ], { orders: [ { orders: [ order( 1 ) ] } ] }, { maxOrders: 2 } );
	assert.deepEqual( many.sent( 'orders' )[ 0 ].all( 'orderIds[]' ), [ '1', '2' ] );
	assert.match( text( many.doc ), /Only the first 2 selected orders are used/ );
} );
