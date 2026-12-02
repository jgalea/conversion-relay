/**
 * WP Conversion Hub client bridge.
 *
 * Reads window.wpchData ({ destinations, events }) rendered by the server, loads
 * the pixel libraries that are not already present (GA4 gtag, Meta fbq), and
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

	function loadScript( src, cb ) {
		if ( loaded[ src ] ) {
			cb && cb();
			return;
		}
		loaded[ src ] = true;
		var s = document.createElement( 'script' );
		s.async = true;
		s.src = src;
		s.onload = function () {
			cb && cb();
		};
		document.head.appendChild( s );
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
		if ( id && ! loaded[ 'gtag-config-' + id ] ) {
			loaded[ 'gtag-config-' + id ] = true;
			loadScript( 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( id ), function () {
				window.gtag( 'config', id );
			} );
		}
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
		}
	};

	var handlers = {
		ga4: function ( cfg, ev ) {
			ensureGtag( cfg.measurement_id );
			var params = { send_to: cfg.measurement_id, wpch_event_id: ev.event_id };
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			if ( ev.type === 'purchase' && ev.event_id ) params.transaction_id = ev.event_id;
			if ( ev.items && ev.items.length ) params.items = ev.items;
			window.gtag( 'event', EVENT_NAMES.ga4[ ev.type ] || ev.type, params );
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
				window.fbq( 'init', cfg.pixel_id );
				handlers.meta._init = true;
			}
			var params = {};
			if ( ev.value != null ) params.value = ev.value;
			if ( ev.currency ) params.currency = ev.currency;
			window.fbq( 'track', EVENT_NAMES.meta[ ev.type ] || 'CustomEvent', params, { eventID: ev.event_id } );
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
				loaded[ 'gtm-' + cfg.container_id ] = true;
				window.dataLayer.push( { 'gtm.start': new Date().getTime(), event: 'gtm.js' } );
				loadScript( 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent( cfg.container_id ) );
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

	// Drain the server-queued (redirect-safe) events.
	( data.events || [] ).forEach( function ( entry ) {
		if ( entry && entry.event ) {
			fire( entry.event, ( entry.destinations || Object.keys( dest ) ).filter( function ( id ) {
				return permitted( id, entry.event.type );
			} ) );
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
	window.wpch = window.wpch || {};
	window.wpch.track = function ( type, params ) {
		params = params || {};
		var ev = {
			event_id: params.event_id || 'c-' + Math.random().toString( 36 ).slice( 2, 12 ),
			type: type,
			value: params.value != null ? params.value : null,
			currency: params.currency || null,
			items: params.items || []
		};
		fire( ev, ( params.destinations || Object.keys( dest ) ).filter( function ( id ) {
			return permitted( id, type );
		} ) );

		if ( data.restUrl && params.server !== false ) {
			postEvent( JSON.stringify( { type: type, value: ev.value, meta: params.meta || {}, url: location.href } ), true );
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
	( data.forms || [] ).forEach( function ( selector ) {
		document.addEventListener( 'submit', function ( e ) {
			if ( e.target && e.target.closest && e.target.closest( selector ) ) {
				window.wpch.track( 'form_submission', { server: false } );
			}
		}, true );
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
