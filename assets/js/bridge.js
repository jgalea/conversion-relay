/**
 * WP Conversion Hub client bridge.
 *
 * Reads window.wpchData ({ destinations, events }) rendered by the server, loads
 * the pixel libraries that are not already present (GA4 gtag, Meta fbq, TikTok ttq), and
 * fires each queued conversion to every enabled client destination. Privacy
 * analytics (Fathom, Umami, Plausible, PostHog) are fired through the site's own
 * already-loaded global so we never double-load or leak an extra script.
 *
 * Also exposes window.wpch.track(type, params) for custom / client-origin events.
 */
( function () {
	'use strict';

	var data = window.wpchData || { destinations: {}, events: [] };
	var dest = data.destinations || {};
	var loaded = {};
	var EID_FIELD = '_wpch_eid';
	var EID_PATTERN = /^[A-Za-z0-9_-]{16,32}$/;

	function debugWarn( message ) {
		if ( data.debug && window.console && typeof window.console.warn === 'function' ) {
			window.console.warn( 'Conversion Relay: ' + message );
		}
	}

	function decode( value ) {
		try {
			return decodeURIComponent( value );
		} catch ( e ) {
			return value;
		}
	}

	// A script whose path ends with path and, when id is given, whose id query
	// value is exactly id (G-123 must not match a tag loaded for G-1234).
	function scriptOnPage( path, id ) {
		var scripts = document.querySelectorAll ? document.querySelectorAll( 'script[src]' ) : [];
		for ( var i = 0; i < scripts.length; i++ ) {
			var src = String( scripts[ i ].src || '' ).split( '#' )[ 0 ];
			var q = src.indexOf( '?' );
			var base = -1 === q ? src : src.slice( 0, q );
			if ( base.slice( -path.length ) !== path ) {
				continue;
			}
			if ( ! id ) {
				return true;
			}
			var pairs = -1 === q ? [] : src.slice( q + 1 ).split( '&' );
			for ( var j = 0; j < pairs.length; j++ ) {
				var eq = pairs[ j ].indexOf( '=' );
				if ( -1 !== eq && 'id' === pairs[ j ].slice( 0, eq ) && decode( pairs[ j ].slice( eq + 1 ) ) === id ) {
					return true;
				}
			}
		}
		return false;
	}

	function mintId() {
		var bytes = new Array( 12 );
		var c = window.crypto;
		if ( c && typeof c.getRandomValues === 'function' ) {
			bytes = c.getRandomValues( new Uint8Array( 12 ) );
		} else {
			for ( var i = 0; i < 12; i++ ) {
				bytes[ i ] = Math.floor( Math.random() * 256 );
			}
		}
		var hex = '';
		for ( var j = 0; j < 12; j++ ) {
			hex += ( '0' + bytes[ j ].toString( 16 ) ).slice( -2 );
		}
		return hex;
	}

	function loadScript( src, cb ) {
		if ( loaded[ src ] ) {
			cb && cb();
			return;
		}
		var s = document.createElement( 'script' );
		s.async = true;
		s.src = src;
		s.onload = function () {
			cb && cb();
		};
		document.head.appendChild( s );
		loaded[ src ] = true;
	}

	// Google Consent Mode v2 signals: the configured defaults, replaced by the
	// visitor's own choice when the WP Consent API has one.
	function consentSignals( changed ) {
		var c = data.consent;
		var ads = c.ads;
		var stats = c.analytics;
		if ( typeof window.wp_has_consent === 'function' ) {
			ads = window.wp_has_consent( 'marketing' );
			stats = window.wp_has_consent( 'statistics' );
		}
		if ( changed ) {
			if ( changed.marketing ) ads = changed.marketing === 'allow';
			if ( changed.statistics ) stats = changed.statistics === 'allow';
		}
		var adState = ads ? 'granted' : 'denied';
		return {
			ad_storage: adState,
			ad_user_data: adState,
			ad_personalization: adState,
			analytics_storage: stats ? 'granted' : 'denied'
		};
	}

	function defineGtag() {
		window.dataLayer = window.dataLayer || [];
		if ( ! window.gtag ) {
			window.gtag = function () {
				window.dataLayer.push( arguments );
			};
		}
	}

	// The server prints a denied default in the head. Replace it with the
	// visitor's actual state once, then follow their later choices.
	if ( data.consent ) {
		defineGtag();
		window.gtag( 'consent', 'update', consentSignals() );
		document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
			window.gtag( 'consent', 'update', consentSignals( e.detail ) );
		} );
	}

	function ensureGtag( id ) {
		var siteOwnsGtag = !! window.gtag && ! window.wpchGtagStub;
		defineGtag();
		if ( ! siteOwnsGtag && ! loaded.gtagJs ) {
			loaded.gtagJs = true;
			window.gtag( 'js', new Date() );
		}
		if ( ! id || loaded[ 'gtag-config-' + id ] ) {
			return;
		}
		var library = scriptOnPage( '/gtag/js' );
		var configured = gtagConfigured( id );
		try {
			if ( library && configured ) {
				debugWarn( 'the Google tag ' + id + ' is already set up on this page, so it is not loaded again.' );
			} else if ( library ) {
				// One gtag.js serves every tag id configured on the page.
				window.gtag( 'config', id );
			} else {
				loadScript( 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( id ), configured ? null : function () {
					window.gtag( 'config', id );
				} );
			}
			loaded[ 'gtag-config-' + id ] = true;
		} catch ( e ) {
			/* the event still waits in the dataLayer; the next one tries again */
		}
	}

	// A tag the site configured itself: gtag.js registers it in google_tag_manager
	// once loaded, and before that it sits in the dataLayer as a config command.
	function gtagConfigured( id ) {
		if ( window.google_tag_manager && window.google_tag_manager[ id ] ) {
			return true;
		}
		var dl = window.dataLayer || [];
		for ( var i = 0; i < dl.length; i++ ) {
			if ( dl[ i ] && dl[ i ][ 0 ] === 'config' && dl[ i ][ 1 ] === id ) {
				return true;
			}
		}
		return false;
	}

	function fbqHasPixel( id ) {
		var f = window.fbq;
		if ( ! f ) {
			return false;
		}
		try {
			var state = typeof f.getState === 'function' ? f.getState() : null;
			if ( state && state.pixels ) {
				for ( var i = 0; i < state.pixels.length; i++ ) {
					if ( String( state.pixels[ i ].id ) === id ) {
						return true;
					}
				}
			}
		} catch ( e ) {}
		var queue = f.queue || [];
		for ( var j = 0; j < queue.length; j++ ) {
			if ( queue[ j ] && queue[ j ][ 0 ] === 'init' && String( queue[ j ][ 1 ] ) === id ) {
				return true;
			}
		}
		return false;
	}

	function ensureTtq( code ) {
		if ( loaded[ 'ttq-' + code ] ) {
			return;
		}
		var ttq = window.ttq;
		if ( ttq && ttq._i && ttq._i[ code ] ) {
			debugWarn( 'the TikTok pixel ' + code + ' is already set up on this page, so it is not loaded again.' );
			loaded[ 'ttq-' + code ] = true;
			return;
		}
		if ( ! ttq || typeof ttq.load !== 'function' ) {
			/* Standard TikTok pixel bootstrap, onto a queue the site may have started. */
			window.TiktokAnalyticsObject = 'ttq';
			ttq = window.ttq = ttq && typeof ttq.push === 'function' ? ttq : [];
			ttq.methods = [ 'page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent' ];
			ttq.setAndDefer = function ( t, e ) {
				t[ e ] = function () {
					t.push( [ e ].concat( Array.prototype.slice.call( arguments, 0 ) ) );
				};
			};
			for ( var i = 0; i < ttq.methods.length; i++ ) {
				ttq.setAndDefer( ttq, ttq.methods[ i ] );
			}
			ttq.instance = function ( t ) {
				var e = ttq._i[ t ] || [];
				for ( var n = 0; n < ttq.methods.length; n++ ) {
					ttq.setAndDefer( e, ttq.methods[ n ] );
				}
				return e;
			};
			ttq.load = function ( e, n ) {
				var r = 'https://analytics.tiktok.com/i18n/pixel/events.js';
				ttq._i = ttq._i || {};
				ttq._i[ e ] = [];
				ttq._i[ e ]._u = r;
				ttq._t = ttq._t || {};
				ttq._t[ e ] = +new Date();
				ttq._o = ttq._o || {};
				ttq._o[ e ] = n || {};
				loadScript( r + '?sdkid=' + encodeURIComponent( e ) + '&lib=ttq' );
			};
		}
		ttq.load( code );
		ttq.instance( code ).page();
		loaded[ 'ttq-' + code ] = true;
	}

	function ensureFbq() {
		if ( window.fbq ) {
			return;
		}
		/* Standard Meta pixel bootstrap. */
		var n = ( window.fbq = function () {
			n.callMethod ? n.callMethod.apply( n, arguments ) : n.queue.push( arguments );
		} );
		if ( ! window._fbq ) {
			window._fbq = n;
		}
		n.push = n;
		n.loaded = true;
		n.version = '2.0';
		n.queue = [];
		loadScript( 'https://connect.facebook.net/en_US/fbevents.js' );
	}

	var EVENT_NAMES = {
		ga4: {
			purchase: 'purchase',
			add_to_cart: 'add_to_cart',
			begin_checkout: 'begin_checkout',
			view_item: 'view_item',
			search: 'search',
			login: 'login',
			register: 'sign_up',
			file_download: 'file_download',
			form_submission: 'generate_lead'
		},
		meta: {
			purchase: 'Purchase',
			add_to_cart: 'AddToCart',
			begin_checkout: 'InitiateCheckout',
			view_item: 'ViewContent',
			search: 'Search',
			register: 'CompleteRegistration',
			subscribe: 'Subscribe',
			form_submission: 'Lead',
			donation: 'Donate'
		},
		tiktok: {
			purchase: 'CompletePayment',
			add_to_cart: 'AddToCart',
			begin_checkout: 'InitiateCheckout',
			view_item: 'ViewContent',
			search: 'Search',
			register: 'CompleteRegistration',
			subscribe: 'Subscribe',
			form_submission: 'SubmitForm'
		}
	};

	var handlers = {
		ga4: function ( cfg, ev ) {
			ensureGtag( cfg.measurement_id );
			var params = { send_to: cfg.measurement_id, wpch_event_id: ev.event_id };
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			if ( ev.type === 'purchase' && ( ev.entity_id || ev.event_id ) ) params.transaction_id = ev.entity_id || ev.event_id;
			if ( ev.items && ev.items.length ) params.items = ev.items;
			var name = EVENT_NAMES.ga4[ ev.type ] || ev.type;
			if ( ev.type === 'form_submission' && data.ga4LeadEvent === 'form_submission' ) {
				name = 'form_submission';
			}
			window.gtag( 'event', name, params );
		},
		google_ads: function ( cfg, ev ) {
			ensureGtag( cfg.conversion_id );
			var label = ( cfg.labels && cfg.labels[ ev.type ] ) || ( ev.type === 'purchase' ? cfg.conversion_label : '' );
			if ( ! label && ev.type !== 'purchase' ) {
				return;
			}
			var sendTo = label ? cfg.conversion_id + '/' + label : cfg.conversion_id;
			var params = { send_to: sendTo };
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			if ( ev.event_id ) params.transaction_id = ev.event_id;
			window.gtag( 'event', 'conversion', params );
		},
		meta: function ( cfg, ev ) {
			ensureFbq();
			if ( ! handlers.meta._init && cfg.pixel_id ) {
				if ( fbqHasPixel( String( cfg.pixel_id ) ) ) {
					debugWarn( 'the Meta pixel ' + cfg.pixel_id + ' is already set up on this page, so it is not set up again.' );
				} else {
					window.fbq( 'init', cfg.pixel_id );
				}
				handlers.meta._init = true;
			}
			var params = {};
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			window.fbq( 'track', EVENT_NAMES.meta[ ev.type ] || 'CustomEvent', params, { eventID: ev.event_id } );
		},
		tiktok: function ( cfg, ev ) {
			var code = cfg.pixel_code || cfg.pixel_id;
			if ( ! code ) {
				return;
			}
			ensureTtq( String( code ) );
			var params = {};
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			window.ttq.instance( String( code ) ).track( EVENT_NAMES.tiktok[ ev.type ] || 'CustomEvent', params, { event_id: ev.event_id } );
		},
		fathom: function ( cfg, ev ) {
			if ( window.fathom && typeof window.fathom.trackEvent === 'function' ) {
				var opts = ev.value != null ? { _value: Math.round( ev.value * 100 ) } : {};
				window.fathom.trackEvent( ( cfg.label_prefix || '' ) + ev.type, opts );
			}
		},
		umami: function ( cfg, ev ) {
			if ( window.umami && typeof window.umami.track === 'function' ) {
				window.umami.track( ev.type, { value: ev.value, currency: ev.currency, event_id: ev.event_id } );
			}
		},
		plausible: function ( cfg, ev ) {
			if ( typeof window.plausible === 'function' ) {
				var opts = { props: { event_id: ev.event_id } };
				if ( ev.value != null ) opts.revenue = { amount: ev.value, currency: ev.currency || 'USD' };
				window.plausible( ev.type, opts );
			}
		},
		posthog: function ( cfg, ev ) {
			if ( window.posthog && typeof window.posthog.capture === 'function' ) {
				window.posthog.capture( ev.type, { value: ev.value, currency: ev.currency, event_id: ev.event_id } );
			}
		},
		clarity: function ( cfg, ev ) {
			if ( cfg.project_id && ! loaded[ 'clarity-' + cfg.project_id ] ) {
				loaded[ 'clarity-' + cfg.project_id ] = true;
				( function ( c, l, a, r, i ) {
					c[ a ] = c[ a ] || function () { ( c[ a ].q = c[ a ].q || [] ).push( arguments ); };
					var t = l.createElement( 'script' ); t.async = 1; t.src = 'https://www.clarity.ms/tag/' + i;
					var y = l.getElementsByTagName( 'script' )[ 0 ]; y.parentNode.insertBefore( t, y );
				}( window, document, 'clarity', 'script', cfg.project_id ) );
			}
			if ( typeof window.clarity === 'function' ) {
				window.clarity( 'event', ev.type );
			}
		},
		gtm: function ( cfg, ev ) {
			window.dataLayer = window.dataLayer || [];
			if ( cfg.container_id && ! loaded[ 'gtm-' + cfg.container_id ] ) {
				try {
					if ( ( window.google_tag_manager && window.google_tag_manager[ cfg.container_id ] ) || scriptOnPage( '/gtm.js', String( cfg.container_id ) ) ) {
						debugWarn( 'the Google Tag Manager container ' + cfg.container_id + ' is already set up on this page, so it is not loaded again.' );
					} else {
						loadScript( 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent( cfg.container_id ) );
						window.dataLayer.push( { 'gtm.start': new Date().getTime(), event: 'gtm.js' } );
					}
					loaded[ 'gtm-' + cfg.container_id ] = true;
				} catch ( e ) {
					/* the event still goes into the dataLayer; the next one tries again */
				}
			}
			var payload = { event: 'wpch_' + ev.type, wpch_event_id: ev.event_id };
			if ( ev.value != null ) payload.value = ev.value;
			if ( ev.currency ) payload.currency = ev.currency;
			if ( ev.items && ev.items.length ) payload.items = ev.items;
			window.dataLayer.push( payload );
		},
		hotjar: function ( cfg, ev ) {
			if ( cfg.site_id && ! loaded[ 'hotjar-' + cfg.site_id ] ) {
				loaded[ 'hotjar-' + cfg.site_id ] = true;
				window.hj = window.hj || function () { ( window.hj.q = window.hj.q || [] ).push( arguments ); };
				window._hjSettings = { hjid: cfg.site_id, hjsv: 6 };
				loadScript( 'https://static.hotjar.com/c/hotjar-' + encodeURIComponent( cfg.site_id ) + '.js?sv=6' );
			}
			if ( typeof window.hj === 'function' ) {
				window.hj( 'event', ev.type );
			}
		},
		simpleanalytics: function ( cfg, ev ) {
			if ( typeof window.sa_event === 'function' ) {
				window.sa_event( ev.type );
			}
		},
		pirsch: function ( cfg, ev ) {
			if ( typeof window.pirsch === 'function' ) {
				window.pirsch( ev.type );
			}
		},
		swetrix: function ( cfg, ev ) {
			if ( window.swetrix && typeof window.swetrix.track === 'function' ) {
				window.swetrix.track( { ev: ev.type } );
			}
		},
		gosquared: function ( cfg, ev ) {
			if ( typeof window._gs === 'function' ) {
				window._gs( 'event', ev.type );
			}
		},
		usermaven: function ( cfg, ev ) {
			if ( typeof window.usermaven === 'function' ) {
				window.usermaven( 'track', ev.type );
			}
		},
		rybbit: function ( cfg, ev ) {
			if ( window.rybbit && typeof window.rybbit.event === 'function' ) {
				window.rybbit.event( ev.type );
			}
		},
		beam: function ( cfg, ev ) {
			if ( typeof window.beam === 'function' ) {
				window.beam( '/' + ev.type );
			}
		},
		tinyanalytics: function ( cfg, ev ) {
			if ( window.tinyanalytics && typeof window.tinyanalytics.goal === 'function' ) {
				window.tinyanalytics.goal( ev.type );
			}
		},
		userbird: function ( cfg, ev ) {
			if ( window.userbirdq && typeof window.userbirdq.push === 'function' ) {
				window.userbirdq.push( [ 'event', ev.type ] );
			}
		},
		wideangle: function ( cfg, ev ) {
			if ( window.waa && typeof window.waa.dispatchEvent === 'function' ) {
				window.waa.dispatchEvent( ev.type );
			}
		},
		kokoanalytics: function ( cfg, ev ) {
			if ( window.koko_analytics && typeof window.koko_analytics.trackEvent === 'function' ) {
				window.koko_analytics.trackEvent( ev.type );
			}
		},
		microsoft: function ( cfg, ev ) {
			if ( ! cfg.tag_id ) {
				return;
			}
			if ( ! loaded[ 'uet-' + cfg.tag_id ] ) {
				loaded[ 'uet-' + cfg.tag_id ] = true;
				window.uetq = window.uetq || [];
				loadScript( 'https://bat.bing.com/bat.js', function () {
					if ( window.UET ) {
						window.uetq = new window.UET( { ti: cfg.tag_id, q: window.uetq } );
						window.uetq.push( 'pageLoad' );
					}
				} );
			}
			var params = {};
			if ( ev.value != null ) params.revenue_value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			window.uetq = window.uetq || [];
			window.uetq.push( 'event', ev.type, params );
		},
		x: function ( cfg, ev ) {
			if ( ! cfg.pixel_id ) {
				return;
			}
			if ( ! window.twq ) {
				var s = ( window.twq = function () {
					s.exe ? s.exe.apply( s, arguments ) : s.queue.push( arguments );
				} );
				s.version = '1.1';
				s.queue = [];
				loadScript( 'https://static.ads-twitter.com/uwt.js' );
			}
			if ( ! loaded[ 'twq-' + cfg.pixel_id ] ) {
				loaded[ 'twq-' + cfg.pixel_id ] = true;
				window.twq( 'config', cfg.pixel_id );
			}
			var params = {};
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			var eventId = ( cfg.event_ids && cfg.event_ids[ ev.type ] ) || 'tw-' + cfg.pixel_id + '-' + ev.type;
			window.twq( 'event', eventId, params );
		}
	};

	function fire( ev, destinations ) {
		( destinations || Object.keys( dest ) ).forEach( function ( id ) {
			if ( dest[ id ] && handlers[ id ] ) {
				try {
					handlers[ id ]( dest[ id ], ev );
				} catch ( e ) {
					/* one destination failing must not break the rest */
				}
			}
		} );
	}

	window.wpch = window.wpch || {};
	window.wpch.events = window.wpch.events || [];
	var exposed = {};

	// Hands each conversion to the site's own code: pushed to wpch.events for code
	// that loads later, and dispatched as wpch:conversion for code already listening.
	// Site code commonly feeds these to ad pixels, so they need marketing consent.
	function expose( ev ) {
		if ( ! marketingAllowed() ) {
			return;
		}
		if ( ev.event_id ) {
			if ( exposed[ ev.event_id ] ) {
				return;
			}
			exposed[ ev.event_id ] = true;
		}
		var detail = {
			event_id: ev.event_id || null,
			type: ev.type,
			value: ev.value != null ? ev.value : null,
			currency: ev.currency || null,
			entity_id: ev.entity_id || null
		};
		window.wpch.events.push( detail );
		try {
			document.dispatchEvent( new window.CustomEvent( 'wpch:conversion', { detail: detail } ) );
		} catch ( e ) {}
	}

	function handleEntry( entry ) {
		if ( ! entry || ! entry.event ) {
			return;
		}
		var ids = entry.destinations || ( entry.expose ? [] : Object.keys( dest ) );
		fire( entry.event, ids.filter( function ( id ) {
			return permitted( id, entry.event.type );
		} ) );
		expose( entry.event );
	}

	// Drain the server-queued (redirect-safe) events.
	( data.events || [] ).forEach( handleEntry );

	// The id a form's conversion will carry, kept in a hidden field so the server
	// sends its copy with the same id as the browser one.
	window.wpch.eventId = function ( form ) {
		if ( ! form || ! form.querySelector ) {
			return '';
		}
		var field = form.querySelector( 'input[name="' + EID_FIELD + '"]' );
		if ( ! field ) {
			field = document.createElement( 'input' );
			field.type = 'hidden';
			field.name = EID_FIELD;
			form.appendChild( field );
		}
		if ( ! EID_PATTERN.test( field.value || '' ) ) {
			setFieldId( field, mintId() );
		}
		return field.value;
	};

	function setFieldId( field, id ) {
		field.value = id;
		if ( field.setAttribute ) {
			field.setAttribute( 'value', id );
		}
	}

	function closest( node, selector ) {
		try {
			return node && node.closest ? node.closest( selector ) : null;
		} catch ( e ) {
			return null;
		}
	}

	function queryAll( root, selector ) {
		try {
			return root && root.querySelectorAll ? root.querySelectorAll( selector ) : [];
		} catch ( e ) {
			return [];
		}
	}

	// The <form> the node belongs to, when it sits inside one of the selectors.
	function eidForm( node ) {
		var form = closest( node, 'form' );
		var sels = data.eidSelectors || [];
		for ( var i = 0; form && i < sels.length; i++ ) {
			if ( closest( form, sels[ i ] ) ) {
				return form;
			}
		}
		return null;
	}

	if ( Array.isArray( data.eidSelectors ) && data.eidSelectors.length && document.querySelectorAll ) {
		data.eidSelectors.forEach( function ( selector ) {
			var nodes = queryAll( document, selector );
			for ( var i = 0; i < nodes.length; i++ ) {
				var own = closest( nodes[ i ], 'form' );
				var forms = own ? [ own ] : queryAll( nodes[ i ], 'form' );
				for ( var j = 0; j < forms.length; j++ ) {
					window.wpch.eventId( forms[ j ] );
				}
			}
		} );
		// Forms added after load, such as popups, get their id on submit.
		document.addEventListener( 'submit', function ( e ) {
			var form = eidForm( e.target );
			if ( form ) {
				window.wpch.eventId( form );
			}
		}, true );
	}

	// Contact Form 7 sends over AJAX: its response carries this submission's
	// queued events. Then the form gets a fresh id for the next submission.
	document.addEventListener( 'wpcf7mailsent', function ( e ) {
		var detail = e.detail || {};
		var api = detail.apiResponse || {};
		try {
			if ( api.wpch && Array.isArray( api.wpch.events ) ) {
				api.wpch.events.forEach( handleEntry );
			}
		} finally {
			var target = e.target;
			var form = target && target.tagName && target.tagName.toLowerCase() === 'form' ? target : ( target && target.querySelector ? target.querySelector( 'form' ) : null );
			var field = form && form.querySelector ? form.querySelector( 'input[name="' + EID_FIELD + '"]' ) : null;
			if ( field ) {
				setFieldId( field, mintId() );
			}
		}
	} );

	function postEvent( body, retry ) {
		try {
			fetch( data.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
				body: body,
				keepalive: true
			} ).then( function ( res ) {
				if ( res.status !== 403 || ! retry ) {
					return;
				}
				// Cached pages carry a stale nonce: fetch a fresh one and retry once.
				fetch( data.restUrl.replace( /\/event$/, '/nonce' ), { cache: 'no-store' } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( json ) {
						if ( json && json.nonce ) {
							data.nonce = json.nonce;
							postEvent( body, false );
						}
					} );
			} ).catch( function () {} );
		} catch ( e ) {}
	}

	// Same rules as the server: the destination's event list, then consent.
	function permitted( id, type ) {
		var rule = ( data.rules || {} )[ id ];
		if ( rule && ( rule.browser === 'off' || rule.browser === 'site' ) ) {
			return false;
		}
		if ( rule && rule.events && rule.events.indexOf( type ) === -1 ) {
			return false;
		}
		var gate = data.gate;
		if ( ! gate ) {
			return true;
		}
		if ( gate.dnt && ( navigator.doNotTrack === '1' || window.doNotTrack === '1' ) ) {
			return false;
		}
		if ( rule && rule.category === 'advertising' ) {
			return typeof window.wp_has_consent === 'function' ? !! window.wp_has_consent( 'marketing' ) : gate.ads;
		}
		return typeof window.wp_has_consent === 'function' ? !! window.wp_has_consent( 'statistics' ) : gate.analytics;
	}

	// Public API for custom + client-origin events.
	window.wpch.track = function ( type, params ) {
		params = params || {};
		var ev = {
			event_id: params.event_id || mintId(),
			type: type,
			value: params.value != null ? params.value : null,
			currency: params.currency || null,
			items: params.items || []
		};
		var ids = params.destinations || Object.keys( dest );
		fire( ev, ids.filter( function ( id ) {
			return permitted( id, type );
		} ) );
		// A destination whose browser copy is the site's own tag gets the event from wpch:conversion.
		if ( ids.some( function ( id ) {
			var rule = ( data.rules || {} )[ id ];
			return rule && rule.browser === 'site' && ( ! rule.events || rule.events.indexOf( type ) !== -1 );
		} ) ) {
			expose( ev );
		}

		if ( data.restUrl && params.server !== false ) {
			postEvent( JSON.stringify( { type: type, event_id: ev.event_id, value: ev.value, meta: params.meta || {}, url: location.href } ), true );
		}
	};

	// Custom-event tracking configured via CSS selectors: dest config { selectors: [ { selector, type } ] }.
	Object.keys( dest ).forEach( function ( id ) {
		var sels = dest[ id ] && dest[ id ].selectors;
		if ( ! sels || ! sels.length ) {
			return;
		}
		sels.forEach( function ( rule ) {
			document.addEventListener( 'click', function ( e ) {
				var t = e.target.closest && e.target.closest( rule.selector );
				if ( t ) {
					window.wpch.track( rule.type || 'click', { destinations: [ id ] } );
				}
			} );
		} );
	} );

	// Client-side form-submission tracking for page-builder and AJAX form plugins
	// that have no reliable server hook. Fires form_submission to client
	// destinations only (server destinations receive server-sourced events).
	// A destination in relay mode also takes these from the server, matched by event id.
	var relayIds = Object.keys( data.rules || {} ).filter( function ( id ) {
		return data.rules[ id ] && data.rules[ id ].browser === 'relay';
	} );
	var formSelectors = Array.isArray( data.forms ) ? data.forms : [];
	if ( formSelectors.length ) {
		document.addEventListener( 'submit', function ( e ) {
			var matched = formSelectors.some( function ( selector ) {
				return !! closest( e.target, selector );
			} );
			if ( ! matched ) {
				return;
			}
			window.wpch.track( 'form_submission', {
				server: relayIds.some( function ( id ) {
					return permitted( id, 'form_submission' );
				} )
			} );
		}, true );
	}

	// Ad click ids from the landing URL, kept in first-party cookies so a
	// conversion later in the visit can still be matched to the ad. Only with
	// the setting on and marketing consent given.
	var CLICK_IDS = { gclid: 90, gbraid: 90, wbraid: 90, ttclid: 30 };

	function marketingAllowed( changed ) {
		var gate = data.gate;
		if ( ! gate ) {
			return true;
		}
		if ( gate.dnt && ( navigator.doNotTrack === '1' || window.doNotTrack === '1' ) ) {
			return false;
		}
		if ( changed && changed.marketing ) {
			return changed.marketing === 'allow';
		}
		return typeof window.wp_has_consent === 'function' ? !! window.wp_has_consent( 'marketing' ) : !! gate.ads;
	}

	function hasCookie( name ) {
		return ( '; ' + ( document.cookie || '' ) ).indexOf( '; ' + name + '=' ) !== -1;
	}

	function setCookie( name, value, days ) {
		document.cookie = name + '=' + encodeURIComponent( value ) + '; path=/; max-age=' + ( days * 86400 ) + '; SameSite=Lax' + ( location.protocol === 'https:' ? '; Secure' : '' );
	}

	// Ids from a landing URL wait in sessionStorage (this tab only, no cookie)
	// until the visitor answers the consent banner, so accepting on a later
	// page still keeps them.
	var PENDING = 'wpch_click_ids';

	function pendingStore() {
		try {
			return window.sessionStorage || null;
		} catch ( e ) {
			return null;
		}
	}

	function readPending() {
		var store = pendingStore();
		try {
			var saved = store ? JSON.parse( store.getItem( PENDING ) || 'null' ) : null;
			return saved && 'object' === typeof saved ? saved : {};
		} catch ( e ) {
			return {};
		}
	}

	function writePending( ids ) {
		var store = pendingStore();
		try {
			if ( store ) {
				store.setItem( PENDING, JSON.stringify( ids ) );
			}
		} catch ( e ) {}
	}

	function clearPending() {
		var store = pendingStore();
		try {
			if ( store ) {
				store.removeItem( PENDING );
			}
		} catch ( e ) {}
	}

	function landingIds() {
		var ids = {};
		var params;
		try {
			params = new URLSearchParams( location.search || '' );
		} catch ( e ) {
			return ids;
		}
		Object.keys( CLICK_IDS ).concat( [ 'fbclid' ] ).forEach( function ( key ) {
			var value = params.get( key );
			if ( value && value.length <= 500 ) {
				ids[ key ] = value;
			}
		} );
		if ( ids.fbclid ) {
			ids.fbclid_at = Date.now();
		}
		return ids;
	}

	function validId( value ) {
		return 'string' === typeof value && value.length > 0 && value.length <= 500;
	}

	function rememberClickIds( changed ) {
		var gate = data.gate;
		if ( ! data.clickIds || ( gate && gate.dnt && ( navigator.doNotTrack === '1' || window.doNotTrack === '1' ) ) ) {
			return;
		}
		var ids = readPending();
		var landing = landingIds();
		Object.keys( landing ).forEach( function ( key ) {
			ids[ key ] = landing[ key ];
		} );
		if ( ! marketingAllowed( changed ) ) {
			if ( Object.keys( landing ).length ) {
				writePending( ids );
			}
			return;
		}
		clearPending();
		Object.keys( CLICK_IDS ).forEach( function ( key ) {
			if ( validId( ids[ key ] ) ) {
				setCookie( 'wpch_' + key, ids[ key ], CLICK_IDS[ key ] );
			}
		} );
		if ( validId( ids.fbclid ) && ! hasCookie( '_fbc' ) ) {
			setCookie( 'wpch_fbc', 'fb.1.' + ( parseInt( ids.fbclid_at, 10 ) || Date.now() ) + '.' + ids.fbclid, 90 );
		}
	}

	function forgetClickIds() {
		clearPending();
		Object.keys( CLICK_IDS ).concat( [ 'fbc' ] ).forEach( function ( key ) {
			if ( hasCookie( 'wpch_' + key ) ) {
				setCookie( 'wpch_' + key, '', 0 );
			}
		} );
	}

	rememberClickIds();
	document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
		if ( e.detail && e.detail.marketing && e.detail.marketing !== 'allow' ) {
			forgetClickIds();
			return;
		}
		rememberClickIds( e.detail );
	} );

	// First play of each <video>/<audio>. Media events don't bubble, so listen in
	// the capture phase, and fire once per element so resuming after a pause isn't
	// counted again. Third-party iframe embeds (YouTube, Vimeo) are out of reach
	// here and need their own player API.
	if ( data.media ) {
		document.addEventListener( 'play', function ( e ) {
			var el = e.target;
			if ( ! el || ! el.tagName || el.wpchPlayed ) {
				return;
			}
			var tag = el.tagName.toLowerCase();
			if ( 'video' !== tag && 'audio' !== tag ) {
				return;
			}
			el.wpchPlayed = true;
			window.wpch.track( 'play', {
				meta: {
					media_type: tag,
					media_id: el.id || '',
					media_src: ( el.currentSrc || el.src || '' ).split( '/' ).pop().slice( 0, 100 )
				}
			} );
		}, true );
	}
}() );
