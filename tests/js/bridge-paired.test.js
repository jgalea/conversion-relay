'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );
const assert = require( 'assert' );

const src = fs.readFileSync( process.env.WPCH_BRIDGE || path.join( __dirname, '../../assets/js/bridge.js' ), 'utf8' );

const HEX24 = /^[0-9a-f]{24}$/;

function makeInput() {
	return {
		tagName: 'INPUT',
		value: '',
		setAttribute( k, v ) {
			this[ 'attr_' + k ] = v;
		}
	};
}

function makeForm( cls ) {
	const children = [];
	const form = {
		tagName: 'FORM',
		children,
		appendChild( c ) {
			children.push( c );
		},
		querySelector( sel ) {
			const m = sel.match( /name="([^"]+)"/ );
			return m ? children.find( ( c ) => c.name === m[ 1 ] ) || null : null;
		},
		closest( sel ) {
			return sel === '.' + cls || sel === 'form' ? form : null;
		}
	};
	return form;
}

class FakeCustomEvent {
	constructor( type, init ) {
		this.type = type;
		this.detail = init && init.detail;
	}
}

function run( data, opts = {} ) {
	const listeners = {};
	const cookies = Object.assign( {}, opts.cookies || {} );
	const cookieWrites = [];
	const scripts = [];
	const warnings = [];
	const document = {
		head: {
			appendChild( s ) {
				if ( opts.appendFails && opts.appendFails-- > 0 ) {
					throw new Error( 'blocked' );
				}
				scripts.push( s.src );
			}
		},
		createElement( tag ) {
			return tag === 'input' ? makeInput() : { tagName: tag.toUpperCase() };
		},
		querySelectorAll( sel ) {
			if ( opts.invalid && opts.invalid.indexOf( sel ) !== -1 ) {
				throw new SyntaxError( sel );
			}
			return ( opts.nodes && opts.nodes[ sel ] ) || [];
		},
		addEventListener( type, fn ) {
			( listeners[ type ] = listeners[ type ] || [] ).push( fn );
		},
		dispatchEvent( ev ) {
			( listeners[ ev.type ] || [] ).forEach( ( fn ) => fn( ev ) );
			return true;
		},
		get cookie() {
			return Object.keys( cookies ).map( ( k ) => k + '=' + cookies[ k ] ).join( '; ' );
		},
		set cookie( str ) {
			cookieWrites.push( str );
			const pair = str.split( '; ' )[ 0 ];
			const i = pair.indexOf( '=' );
			cookies[ pair.slice( 0, i ) ] = pair.slice( i + 1 );
		}
	};
	const window = Object.assign(
		{
			wpchData: data,
			CustomEvent: FakeCustomEvent,
			console: { warn: ( m ) => warnings.push( m ) }
		},
		opts.window || {}
	);
	window.window = window;
	const sandbox = {
		window,
		document,
		navigator: {},
		location: { href: 'https://example.com/', search: opts.search || '', protocol: 'https:' },
		fetch: opts.fetch || ( () => ( { then: () => ( { catch() {} } ) } ) ),
		URLSearchParams,
		Uint8Array,
		Date,
		setTimeout,
		console
	};
	vm.runInNewContext( src, sandbox );
	const conversions = [];
	document.addEventListener( 'wpch:conversion', ( e ) => conversions.push( e.detail ) );
	return { window, document, cookies, cookieWrites, scripts, warnings, conversions, listeners };
}

function fbqRecorder( preset ) {
	const calls = [];
	const fbq = function () {
		calls.push( Array.prototype.slice.call( arguments ) );
	};
	fbq.queue = preset || [];
	fbq.calls = calls;
	return fbq;
}

const tests = [];
function test( name, fn ) {
	tests.push( [ name, fn ] );
}

test( 'adds an event id field to matching forms and keeps it stable', () => {
	const form = makeForm( 'wpcf7-form' );
	const env = run( { destinations: {}, events: [], eidSelectors: [ '.wpcf7-form' ] }, { nodes: { '.wpcf7-form': [ form ] } } );
	const field = form.children.find( ( c ) => c.name === '_wpch_eid' );
	assert.ok( field, 'hidden field injected on load' );
	assert.strictEqual( field.type, 'hidden' );
	assert.match( field.value, HEX24 );
	assert.strictEqual( env.window.wpch.eventId( form ), field.value, 'eventId returns the existing id' );

	const late = makeForm( 'wpcf7-form' );
	const id = env.window.wpch.eventId( late );
	assert.match( id, HEX24, 'eventId adds the field when absent' );
	assert.notStrictEqual( id, field.value );
} );

test( 'adds the field on submit for forms that appear later', () => {
	const env = run( { destinations: {}, events: [], eidSelectors: [ '.wpcf7-form' ] } );
	const form = makeForm( 'wpcf7-form' );
	env.listeners.submit.forEach( ( fn ) => fn( { target: form } ) );
	assert.match( form.children[ 0 ].value, HEX24 );
} );

test( 'rotates the form id after wpcf7mailsent and fires the response events', () => {
	const form = makeForm( 'wpcf7-form' );
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [],
			eidSelectors: [ '.wpcf7-form' ]
		},
		{ nodes: { '.wpcf7-form': [ form ] }, window: { fbq } }
	);
	const before = env.window.wpch.eventId( form );
	env.document.dispatchEvent( {
		type: 'wpcf7mailsent',
		target: form,
		detail: {
			apiResponse: {
				status: 'mail_sent',
				wpch: { events: [ { event: { event_id: before, type: 'form_submission', entity_id: '' }, destinations: [ 'meta' ] } ] }
			}
		}
	} );
	const after = env.window.wpch.eventId( form );
	assert.match( after, HEX24 );
	assert.notStrictEqual( after, before, 'id rotated after mail sent' );

	const track = fbq.calls.find( ( c ) => c[ 0 ] === 'track' );
	assert.ok( track, 'Meta pixel fired for the CF7 entry' );
	assert.strictEqual( track[ 1 ], 'Lead' );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( track[ 3 ] ) ), { eventID: before } );

	assert.strictEqual( env.conversions.length, 1 );
	assert.strictEqual( env.conversions[ 0 ].event_id, before );
	assert.strictEqual( env.window.wpch.events[ 0 ].event_id, before );
} );

test( 'exposes drained entries, including expose-only ones, once per event id', () => {
	const seen = [];
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [
				{ event: { event_id: 'e1', type: 'purchase', value: 10, currency: 'EUR', entity_id: '42' }, destinations: [ 'meta' ] },
				{ event: { event_id: 'e1', type: 'purchase', value: 10, currency: 'EUR', entity_id: '42' }, destinations: [], expose: true },
				{ event: { event_id: 'e2', type: 'form_submission', value: null }, destinations: [], expose: true }
			]
		},
		{ window: { fbq, wpch: { events: seen } } }
	);
	assert.deepStrictEqual( JSON.parse( JSON.stringify( env.window.wpch.events ) ), [
		{ event_id: 'e1', type: 'purchase', value: 10, currency: 'EUR', entity_id: '42' },
		{ event_id: 'e2', type: 'form_submission', value: null, currency: null, entity_id: null }
	] );
	assert.strictEqual( env.window.wpch.events, seen, 'keeps an array the site created first' );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 1, 'expose-only entries fire no Relay pixel' );
} );

test( 'dispatches wpch:conversion to listeners registered before the bridge', () => {
	const got = [];
	const data = { destinations: {}, events: [ { event: { event_id: 'e9', type: 'purchase', entity_id: '7' }, destinations: [], expose: true } ] };
	const listeners = {};
	const document = {
		head: { appendChild() {} },
		createElement: () => ( {} ),
		addEventListener( t, fn ) {
			( listeners[ t ] = listeners[ t ] || [] ).push( fn );
		},
		dispatchEvent( ev ) {
			( listeners[ ev.type ] || [] ).forEach( ( fn ) => fn( ev ) );
		}
	};
	document.addEventListener( 'wpch:conversion', ( e ) => got.push( e.detail ) );
	const window = { wpchData: data, CustomEvent: FakeCustomEvent };
	window.window = window;
	vm.runInNewContext( src, { window, document, navigator: {}, location: { href: '', search: '' }, fetch() {}, Uint8Array, console } );
	assert.strictEqual( got.length, 1 );
	assert.strictEqual( got[ 0 ].entity_id, '7' );
	assert.strictEqual( window.wpch.events.length, 1 );
} );

test( 'GA4 purchases use the order id as transaction_id', () => {
	const calls = [];
	run(
		{
			destinations: { ga4: { measurement_id: 'G-TEST1' } },
			rules: { ga4: { category: 'analytics', events: null } },
			events: [ { event: { event_id: 'evt-1', type: 'purchase', value: 5, currency: 'EUR', entity_id: '1001' }, destinations: [ 'ga4' ] } ]
		},
		{ window: { gtag: function () { calls.push( Array.prototype.slice.call( arguments ) ); }, dataLayer: [] } }
	);
	const ev = calls.find( ( c ) => c[ 0 ] === 'event' );
	assert.strictEqual( ev[ 2 ].transaction_id, '1001' );
} );

function ga4LeadName( extra ) {
	const calls = [];
	run(
		Object.assign(
			{
				destinations: { ga4: { measurement_id: 'G-TEST1' } },
				rules: { ga4: { category: 'analytics', events: null } },
				events: [ { event: { event_id: 'f-1', type: 'form_submission' }, destinations: [ 'ga4' ] } ]
			},
			extra
		),
		{ window: { gtag: function () { calls.push( Array.prototype.slice.call( arguments ) ); }, dataLayer: [] } }
	);
	return calls.find( ( c ) => c[ 0 ] === 'event' )[ 1 ];
}

test( 'GA4 form submissions use the lead event name the server uses', () => {
	assert.strictEqual( ga4LeadName( { ga4LeadEvent: 'form_submission' } ), 'form_submission' );
	assert.strictEqual( ga4LeadName( { ga4LeadEvent: 'generate_lead' } ), 'generate_lead' );
	assert.strictEqual( ga4LeadName( {} ), 'generate_lead' );
	assert.strictEqual( ga4LeadName( { ga4LeadEvent: 'purchase' } ), 'generate_lead', 'only the two lead names are accepted' );
} );

test( 'TikTok loads the pixel and passes event_id', () => {
	const env = run( {
		destinations: { tiktok: { pixel_code: 'CABC123' } },
		rules: { tiktok: { category: 'advertising', events: null } },
		events: [ { event: { event_id: 'tt-1', type: 'purchase', value: 3, currency: 'USD' }, destinations: [ 'tiktok' ] } ]
	} );
	assert.ok( env.scripts.some( ( s ) => s.startsWith( 'https://analytics.tiktok.com/i18n/pixel/events.js?sdkid=CABC123' ) ), 'official pixel script loaded' );
	const queued = env.window.ttq._i.CABC123;
	const track = queued.find( ( c ) => c[ 0 ] === 'track' );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( track ) ), [ 'track', 'CompletePayment', { value: 3, currency: 'USD' }, { event_id: 'tt-1' } ] );
} );

test( 'an entry that is both exposed and relayed fires its listed destinations', () => {
	const calls = [];
	const gtag = function () {
		calls.push( Array.prototype.slice.call( arguments ) );
	};
	const env = run(
		{
			destinations: { google_ads: { conversion_id: 'AW-1', conversion_label: 'lbl' } },
			rules: { google_ads: { category: 'advertising', events: null }, meta: { category: 'advertising', events: null } },
			events: [ { event: { event_id: 'both-1', type: 'purchase', value: 9, currency: 'EUR', entity_id: '5' }, destinations: [ 'google_ads' ], expose: true } ]
		},
		{ window: { gtag, dataLayer: [] } }
	);
	const conversions = calls.filter( ( c ) => c[ 0 ] === 'event' && c[ 1 ] === 'conversion' );
	assert.strictEqual( conversions.length, 1, 'Google Ads fires for the drained entry' );
	assert.strictEqual( conversions[ 0 ][ 2 ].send_to, 'AW-1/lbl' );
	assert.strictEqual( env.window.wpch.events.length, 1, 'and the site still gets it' );
} );

test( 'a CF7 response entry that is both exposed and relayed fires its listed destinations', () => {
	const form = makeForm( 'wpcf7-form' );
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [],
			eidSelectors: [ '.wpcf7-form' ]
		},
		{ nodes: { '.wpcf7-form': [ form ] }, window: { fbq } }
	);
	const id = env.window.wpch.eventId( form );
	env.document.dispatchEvent( {
		type: 'wpcf7mailsent',
		target: form,
		detail: { apiResponse: { wpch: { events: [ { event: { event_id: id, type: 'form_submission' }, destinations: [ 'meta' ], expose: true } ] } } }
	} );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 1, 'Meta pixel fired' );
	assert.strictEqual( env.conversions.length, 1, 'and the site still gets it' );
} );

test( 'replaces a form id longer than the log keeps', () => {
	const form = makeForm( 'wpcf7-form' );
	const field = makeInput();
	field.name = '_wpch_eid';
	field.value = 'a'.repeat( 33 );
	form.appendChild( field );
	const env = run( { destinations: {}, events: [] } );
	assert.match( env.window.wpch.eventId( form ), HEX24 );

	field.value = 'b'.repeat( 32 );
	assert.strictEqual( env.window.wpch.eventId( form ), 'b'.repeat( 32 ), 'a 32-character id is kept' );
} );

test( 'never fires a destination whose browser copy is off', () => {
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null, browser: 'off' } },
			events: [ { event: { event_id: 'off-1', type: 'purchase' }, destinations: [ 'meta' ] } ]
		},
		{ window: { fbq } }
	);
	env.window.wpch.track( 'form_submission', { server: false } );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 0 );
} );

const clickData = ( extra ) => Object.assign( { destinations: {}, events: [], clickIds: true, gate: { ads: false, analytics: true, dnt: false } }, extra || {} );
const SEARCH = '?gclid=g-123&fbclid=fb_456&ttclid=tt789&wbraid=wb1';

test( 'click ids wait for marketing consent', () => {
	const env = run( clickData(), { search: SEARCH, window: { wp_has_consent: () => false } } );
	assert.deepStrictEqual( env.cookieWrites, [], 'nothing written without consent' );

	env.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { marketing: 'allow' } } );
	assert.strictEqual( env.cookies.wpch_gclid, 'g-123' );
	assert.strictEqual( env.cookies.wpch_wbraid, 'wb1' );
	assert.strictEqual( env.cookies.wpch_ttclid, 'tt789' );
	assert.match( env.cookies.wpch_fbc, /^fb\.1\.\d{13}\.fb_456$/ );
	assert.ok( env.cookieWrites.find( ( c ) => c.indexOf( 'wpch_gclid=' ) === 0 ).indexOf( 'max-age=7776000' ) !== -1, 'gclid kept 90 days' );
	assert.ok( env.cookieWrites.find( ( c ) => c.indexOf( 'wpch_ttclid=' ) === 0 ).indexOf( 'max-age=2592000' ) !== -1, 'ttclid kept 30 days' );
} );

test( 'click ids are written straight away once consent exists', () => {
	const env = run( clickData(), { search: SEARCH, window: { wp_has_consent: ( c ) => c === 'marketing' } } );
	assert.strictEqual( env.cookies.wpch_gclid, 'g-123' );
} );

test( 'click ids are not written when the setting is off', () => {
	const env = run( clickData( { clickIds: false } ), { search: SEARCH, window: { wp_has_consent: () => true } } );
	env.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { marketing: 'allow' } } );
	assert.deepStrictEqual( env.cookieWrites, [] );
} );

test( 'wpch_fbc is skipped when Meta already set _fbc', () => {
	const env = run( clickData(), { search: SEARCH, cookies: { _fbc: 'fb.1.1.x' }, window: { wp_has_consent: () => true } } );
	assert.strictEqual( env.cookies.wpch_fbc, undefined );
	assert.strictEqual( env.cookies.wpch_gclid, 'g-123' );
} );

test( 'withdrawing marketing consent expires the stored click ids', () => {
	const env = run( clickData(), {
		cookies: { wpch_gclid: 'g-old', wpch_fbc: 'fb.1.1.x', wpch_ttclid: 'tt-old', other: 'keep' },
		window: { wp_has_consent: () => true }
	} );
	env.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { marketing: 'deny' } } );
	[ 'wpch_gclid', 'wpch_fbc', 'wpch_ttclid' ].forEach( ( name ) => {
		const write = env.cookieWrites.find( ( c ) => c.indexOf( name + '=;' ) === 0 );
		assert.ok( write, name + ' expired' );
		assert.ok( write.indexOf( 'max-age=0' ) !== -1 && write.indexOf( 'path=/' ) !== -1, name + ' expired on the path it was set' );
	} );
	assert.ok( ! env.cookieWrites.some( ( c ) => c.indexOf( 'wpch_gbraid=' ) === 0 ), 'absent cookies are left alone' );
	assert.strictEqual( env.cookies.other, 'keep' );

	const before = env.cookieWrites.length;
	env.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { statistics: 'deny' } } );
	assert.strictEqual( env.cookieWrites.length, before, 'a change to another category leaves them' );
} );

test( 'does not init a Meta pixel the site already set up', () => {
	const fbq = fbqRecorder( [ [ 'init', '555' ] ] );
	const env = run(
		{
			debug: true,
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [ { event: { event_id: 'm1', type: 'purchase', value: 1, currency: 'EUR' }, destinations: [ 'meta' ] } ]
		},
		{ window: { fbq } }
	);
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'init' ).length, 0, 'no second init' );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 1, 'still tracks the event' );
	assert.strictEqual( env.warnings.length, 1, 'warns in debug mode' );
} );

test( 'inits a Meta pixel the site has not set up, and stays quiet without debug', () => {
	const fbq = fbqRecorder( [ [ 'init', '999' ] ] );
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [ { event: { event_id: 'm1', type: 'purchase' }, destinations: [ 'meta' ] } ]
		},
		{ window: { fbq } }
	);
	assert.deepStrictEqual( fbq.calls.find( ( c ) => c[ 0 ] === 'init' ), [ 'init', '555' ] );
	assert.strictEqual( env.warnings.length, 0 );
} );

test( 'does not load a gtag or GTM container the site already set up', () => {
	const dataLayer = [ [ 'js', new Date() ], [ 'config', 'G-SITE1' ] ];
	const env = run(
		{
			destinations: { ga4: { measurement_id: 'G-SITE1' }, gtm: { container_id: 'GTM-SITE' } },
			rules: { ga4: { category: 'analytics', events: null }, gtm: { category: 'analytics', events: null } },
			events: [ { event: { event_id: 'g1', type: 'purchase' }, destinations: [ 'ga4', 'gtm' ] } ]
		},
		{
			nodes: { 'script[src]': [ { src: 'https://www.googletagmanager.com/gtag/js?id=G-SITE1' } ] },
			window: { dataLayer, gtag: function () { dataLayer.push( Array.prototype.slice.call( arguments ) ); }, google_tag_manager: { 'GTM-SITE': {} } }
		}
	);
	assert.deepStrictEqual( env.scripts, [], 'no tag script loaded again' );
	assert.ok( dataLayer.some( ( e ) => e[ 0 ] === 'event' ), 'the conversion still reaches gtag' );
	assert.ok( dataLayer.some( ( e ) => e.event === 'wpch_purchase' ), 'the conversion still reaches the dataLayer' );
} );

test( 'a destination in site mode never gets Relay\'s pixel, even for browser-only events', () => {
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null, browser: 'site' } },
			events: [ { event: { event_id: 's-1', type: 'purchase' }, destinations: [ 'meta' ] } ]
		},
		{ window: { fbq } }
	);
	env.window.wpch.track( 'form_submission', { server: false } );
	assert.strictEqual( fbq.calls.length, 0, 'no init and no track' );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( env.window.wpch.events.map( ( e ) => e.type ) ) ), [ 'purchase', 'form_submission' ], 'the site still gets both' );
} );

function tagEnv( destinations, opts ) {
	const dataLayer = opts.dataLayer || [];
	const rules = {};
	Object.keys( destinations ).forEach( ( id ) => ( rules[ id ] = { category: 'analytics', events: null } ) );
	const env = run(
		{ destinations, rules, events: [ { event: { event_id: 't1', type: 'purchase' }, destinations: Object.keys( destinations ) } ] },
		Object.assign( {}, opts, {
			nodes: { 'script[src]': ( opts.scripts || [] ).map( ( src ) => ( { src } ) ) },
			window: Object.assign( { dataLayer, gtag: function () { dataLayer.push( Array.prototype.slice.call( arguments ) ); } }, opts.window || {} )
		} )
	);
	env.dataLayer = dataLayer;
	return env;
}

test( 'a gtag library loaded for another id gets a config call for ours, not a second script', () => {
	const env = tagEnv( { ga4: { measurement_id: 'G-123' } }, {
		scripts: [ 'https://www.googletagmanager.com/gtag/js?id=G-1234' ],
		dataLayer: [ [ 'config', 'G-1234' ] ]
	} );
	assert.deepStrictEqual( env.scripts, [], 'no second gtag.js' );
	assert.ok( env.dataLayer.some( ( e ) => e[ 0 ] === 'config' && e[ 1 ] === 'G-123' ), 'G-123 is configured' );
} );

test( 'a dataLayer config entry without the gtag library still loads the library', () => {
	const env = tagEnv( { ga4: { measurement_id: 'G-SITE2' } }, { dataLayer: [ [ 'config', 'G-SITE2' ] ] } );
	assert.deepStrictEqual( env.scripts, [ 'https://www.googletagmanager.com/gtag/js?id=G-SITE2' ] );
	assert.strictEqual( env.dataLayer.filter( ( e ) => e[ 0 ] === 'config' ).length, 1, 'the site config is not repeated' );
} );

test( 'a GTM container id only matches its exact id', () => {
	const env = tagEnv( { gtm: { container_id: 'GTM-ABC' } }, { scripts: [ 'https://www.googletagmanager.com/gtm.js?id=GTM-ABCDEF' ] } );
	assert.deepStrictEqual( env.scripts, [ 'https://www.googletagmanager.com/gtm.js?id=GTM-ABC' ] );
} );

test( 'a tag script that fails to inject is tried again on the next event', () => {
	const env = tagEnv( { gtm: { container_id: 'GTM-RETRY' } }, { appendFails: 1 } );
	assert.deepStrictEqual( env.scripts, [], 'first attempt blocked' );
	assert.ok( env.dataLayer.some( ( e ) => e.event === 'wpch_purchase' ), 'the event still reaches the dataLayer' );
	env.window.wpch.track( 'purchase', { server: false } );
	assert.deepStrictEqual( env.scripts, [ 'https://www.googletagmanager.com/gtm.js?id=GTM-RETRY' ] );
} );

const ttData = () => ( {
	destinations: { tiktok: { pixel_code: 'CTT1' } },
	rules: { tiktok: { category: 'advertising', events: null } },
	events: [ { event: { event_id: 'tt-a', type: 'purchase' }, destinations: [ 'tiktok' ] } ]
} );

test( 'TikTok bootstraps onto a bare ttq array the site left behind', () => {
	const stub = [];
	const env = run( ttData(), { window: { ttq: stub } } );
	assert.strictEqual( env.window.ttq, stub, 'the site queue is kept' );
	assert.ok( env.window.ttq._i.CTT1.some( ( c ) => c[ 0 ] === 'track' ), 'the purchase is queued for the pixel' );
} );

test( 'a TikTok load that throws is tried again on the next event', () => {
	let loads = 0;
	const tracks = [];
	const ttq = {
		_i: {},
		load( c ) {
			loads++;
			if ( 1 === loads ) {
				throw new Error( 'blocked' );
			}
			this._i[ c ] = [];
		},
		instance() {
			return { page() {}, track( name ) { tracks.push( name ); } };
		}
	};
	const env = run( ttData(), { window: { ttq } } );
	env.window.wpch.track( 'purchase', { server: false } );
	assert.strictEqual( loads, 2 );
	assert.deepStrictEqual( tracks, [ 'CompletePayment' ] );
} );

test( 'a Meta init that throws is tried again on the next event', () => {
	let inits = 0;
	const fbq = fbqRecorder();
	const wrapped = function ( cmd ) {
		if ( 'init' === cmd && 1 === ++inits ) {
			throw new Error( 'blocked' );
		}
		return fbq.apply( null, arguments );
	};
	wrapped.queue = [];
	const env = run(
		{
			destinations: { meta: { pixel_id: '777' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [ { event: { event_id: 'mi-1', type: 'purchase' }, destinations: [ 'meta' ] } ]
		},
		{ window: { fbq: wrapped } }
	);
	env.window.wpch.track( 'purchase', { server: false } );
	assert.strictEqual( inits, 2 );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 1 );
} );

function el( tag, cls, parent ) {
	const node = {
		tagName: tag.toUpperCase(),
		cls,
		parent: parent || null,
		children: [],
		matches( sel ) {
			if ( ! /^(form|\.[\w-]+)$/.test( sel ) ) {
				throw new SyntaxError( sel );
			}
			return 'form' === sel ? 'FORM' === this.tagName : '.' + this.cls === sel;
		},
		closest( sel ) {
			for ( let n = this; n; n = n.parent ) {
				if ( n.matches( sel ) ) {
					return n;
				}
			}
			return null;
		},
		querySelectorAll( sel ) {
			const out = [];
			const walk = ( n ) => n.children.forEach( ( c ) => {
				if ( c.matches && c.matches( sel ) ) {
					out.push( c );
				}
				if ( c.children ) {
					walk( c );
				}
			} );
			walk( this );
			return out;
		},
		querySelector( sel ) {
			const m = sel.match( /name="([^"]+)"/ );
			if ( m ) {
				return this.children.find( ( c ) => c.name === m[ 1 ] ) || null;
			}
			return this.querySelectorAll( sel )[ 0 ] || null;
		},
		appendChild( c ) {
			c.parent = this;
			this.children.push( c );
		}
	};
	if ( parent ) {
		parent.children.push( node );
	}
	return node;
}
const eidOf = ( form ) => ( form.children.find( ( c ) => c.name === '_wpch_eid' ) || {} ).value;

test( 'each form inside a shared wrapper gets and keeps its own event id', () => {
	const wrap = el( 'div', 'wrap' );
	const a = el( 'form', 'a', wrap );
	const b = el( 'form', 'b', wrap );
	const env = run( { destinations: {}, events: [], eidSelectors: [ '.wrap' ] }, { nodes: { '.wrap': [ wrap ] } } );
	assert.match( eidOf( a ), HEX24 );
	assert.match( eidOf( b ), HEX24 );
	assert.notStrictEqual( eidOf( a ), eidOf( b ) );

	const late = el( 'form', 'c', wrap );
	env.listeners.submit.forEach( ( fn ) => fn( { target: late } ) );
	assert.match( eidOf( late ), HEX24, 'the submitted form is stamped, not the first in the wrapper' );
} );

test( 'an invalid event id selector is ignored', () => {
	const wrap = el( 'div', 'wrap' );
	const form = el( 'form', 'f', wrap );
	const env = run( { destinations: {}, events: [], eidSelectors: [ '[[bad', '.wrap' ] }, { nodes: { '.wrap': [ wrap ] }, invalid: [ '[[bad' ] } );
	assert.match( eidOf( form ), HEX24 );
	assert.strictEqual( typeof env.window.wpch.track, 'function' );
} );

test( 'a CF7 response without an events list still rotates the form id', () => {
	const form = makeForm( 'wpcf7-form' );
	const env = run( { destinations: {}, events: [], eidSelectors: [ '.wpcf7-form' ] }, { nodes: { '.wpcf7-form': [ form ] } } );
	const before = env.window.wpch.eventId( form );
	env.document.dispatchEvent( { type: 'wpcf7mailsent', target: form, detail: { apiResponse: { wpch: { events: { 0: 'x' } } } } } );
	assert.notStrictEqual( env.window.wpch.eventId( form ), before );
} );

test( 'a form matched by two selectors is tracked once', () => {
	const fbq = fbqRecorder();
	const env = run(
		{
			destinations: { meta: { pixel_id: '555' } },
			rules: { meta: { category: 'advertising', events: null } },
			events: [],
			forms: [ 'form', '.wpcf7-form' ]
		},
		{ window: { fbq } }
	);
	const form = el( 'form', 'wpcf7-form' );
	env.listeners.submit.forEach( ( fn ) => fn( { target: form } ) );
	assert.strictEqual( fbq.calls.filter( ( c ) => c[ 0 ] === 'track' ).length, 1 );
} );

test( 'a relayed form submission posts no server copy without marketing consent', () => {
	const posts = [];
	const fetch = ( url, init ) => {
		posts.push( init );
		return { then: () => ( { catch() {} } ) };
	};
	const data = () => ( {
		destinations: { meta: { pixel_id: '555' } },
		rules: { meta: { category: 'advertising', events: null, browser: 'relay' } },
		gate: { ads: false, analytics: true, dnt: false },
		restUrl: 'https://example.com/wp-json/wpch/v1/event',
		events: [],
		forms: [ 'form' ]
	} );
	let env = run( data(), { fetch } );
	env.listeners.submit.forEach( ( fn ) => fn( { target: el( 'form', 'x' ) } ) );
	assert.strictEqual( posts.length, 0, 'nothing posted before consent' );

	env = run( data(), { fetch, window: { wp_has_consent: ( c ) => 'marketing' === c } } );
	env.listeners.submit.forEach( ( fn ) => fn( { target: el( 'form', 'x' ) } ) );
	assert.strictEqual( posts.length, 1, 'posted once consent is given' );
} );

function fakeSession() {
	const items = {};
	return {
		items,
		getItem: ( k ) => ( k in items ? items[ k ] : null ),
		setItem: ( k, v ) => ( items[ k ] = String( v ) ),
		removeItem: ( k ) => delete items[ k ]
	};
}

test( 'click ids from the landing page are kept when consent comes on a later page', () => {
	const sessionStorage = fakeSession();
	const landing = run( clickData(), { search: SEARCH, window: { sessionStorage, wp_has_consent: () => false } } );
	assert.deepStrictEqual( landing.cookieWrites, [], 'no cookie before consent' );

	const later = run( clickData(), { search: '', window: { sessionStorage, wp_has_consent: () => false } } );
	later.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { marketing: 'allow' } } );
	assert.strictEqual( later.cookies.wpch_gclid, 'g-123' );
	assert.strictEqual( later.cookies.wpch_ttclid, 'tt789' );
	assert.match( later.cookies.wpch_fbc, /^fb\.1\.\d{13}\.fb_456$/ );
	assert.deepStrictEqual( Object.keys( sessionStorage.items ), [], 'the pending ids are cleared once written' );
} );

test( 'denying marketing consent drops the pending click ids', () => {
	const sessionStorage = fakeSession();
	const env = run( clickData(), { search: SEARCH, window: { sessionStorage, wp_has_consent: () => false } } );
	assert.ok( Object.keys( sessionStorage.items ).length, 'held while undecided' );
	env.document.dispatchEvent( { type: 'wp_listen_for_consent_change', detail: { marketing: 'deny' } } );
	assert.deepStrictEqual( Object.keys( sessionStorage.items ), [] );
} );

test( 'conversions reach the site\'s own code only with marketing consent', () => {
	const data = () => ( {
		destinations: {},
		gate: { ads: false, analytics: true, dnt: false },
		events: [ { event: { event_id: 'x-1', type: 'purchase', entity_id: '9' }, destinations: [], expose: true } ]
	} );
	let env = run( data() );
	assert.strictEqual( env.window.wpch.events.length, 0, 'no wpch.events entry when consent is denied' );

	env = run( data(), { window: { wp_has_consent: ( c ) => 'marketing' === c } } );
	assert.strictEqual( env.window.wpch.events.length, 1, 'listed once consent is given' );
} );

test( 'wpch:conversion is not dispatched without marketing consent', () => {
	const fired = [];
	const data = { destinations: {}, gate: { ads: false, analytics: true, dnt: false }, events: [] };
	const env = run( data );
	env.document.addEventListener( 'wpch:conversion', ( e ) => fired.push( e.detail ) );
	env.document.dispatchEvent( { type: 'wpcf7mailsent', target: makeForm( 'wpcf7-form' ), detail: { apiResponse: { wpch: { events: [ { event: { event_id: 'cf-1', type: 'form_submission' }, destinations: [], expose: true } ] } } } } );
	assert.strictEqual( fired.length, 0, 'denied: nothing dispatched' );

	const ok = run( { destinations: {}, gate: { ads: false, analytics: true, dnt: false }, events: [] }, { window: { wp_has_consent: () => true } } );
	const got = [];
	ok.document.addEventListener( 'wpch:conversion', ( e ) => got.push( e.detail ) );
	ok.document.dispatchEvent( { type: 'wpcf7mailsent', target: makeForm( 'wpcf7-form' ), detail: { apiResponse: { wpch: { events: [ { event: { event_id: 'cf-2', type: 'form_submission' }, destinations: [], expose: true } ] } } } } );
	assert.strictEqual( got.length, 1, 'allowed: dispatched' );
	assert.strictEqual( ok.window.wpch.events.length, 1 );
} );

let failed = 0;
for ( const [ name, fn ] of tests ) {
	try {
		fn();
	} catch ( e ) {
		failed++;
		console.log( 'not ok - ' + name + '\n  ' + e.message.split( '\n' )[ 0 ] );
		continue;
	}
	console.log( 'ok - ' + name );
}
if ( failed ) {
	console.log( failed + ' failed' );
	process.exit( 1 );
}
console.log( 'bridge paired: ok' );
