'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );
const assert = require( 'assert' );

const src = fs.readFileSync( path.join( __dirname, '../../assets/js/bridge.js' ), 'utf8' );

function run( data, consent ) {
	const calls = [];
	const window = {
		wpchData: data,
		plausible: function ( name ) {
			calls.push( name );
		},
		wp_has_consent: consent
	};
	window.window = window;
	const sandbox = {
		window,
		navigator: {},
		location: { href: 'https://example.com/' },
		document: { addEventListener() {}, createElement: () => ( {} ), head: { appendChild() {} } },
		fetch: () => ( { then: () => ( { catch() {} } ) } ),
		setTimeout,
		console
	};
	vm.runInNewContext( src, sandbox );
	return calls;
}

const base = {
	destinations: { plausible: { domain: 'example.com' } },
	rules: { plausible: { category: 'analytics', events: [ 'purchase' ] } },
	events: [
		{ event: { event_id: 'a', type: 'purchase' }, destinations: [ 'plausible' ] },
		{ event: { event_id: 'b', type: 'add_to_cart' }, destinations: [ 'plausible' ] }
	]
};

let calls = run( JSON.parse( JSON.stringify( base ) ) );
assert.deepStrictEqual( calls, [ 'purchase' ], 'events outside the destination list must not fire' );

const gated = JSON.parse( JSON.stringify( base ) );
gated.gate = { analytics: false, ads: false };
calls = run( gated );
assert.deepStrictEqual( calls, [], 'queued events must respect consent' );

console.log( 'bridge drain: ok' );
