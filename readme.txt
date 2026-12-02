=== Conversion Relay ===
Contributors: jeangalea
Tags: conversion tracking, analytics, google analytics, meta pixel, woocommerce
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress conversions to the analytics and ad platforms you report on. No tag manager, no code.

== Description ==

Conversion Relay connects the plugins you already run to the analytics and
advertising platforms you report on, without a tag manager and without pasting
snippets into your theme.

Every tracked action becomes one normalized event that is routed to each platform
you enable. Server-side delivery is durable and retried in the background, so a
slow request never blocks checkout. Client-side pixels are fired reliably even
when a conversion finishes on a later page, such as a payment-gateway return.

Nothing is sent anywhere until you enable a destination and enter its credentials.

**Sources** (auto-detected when the plugin is active):

* Ecommerce: WooCommerce, Easy Digital Downloads, WP Simple Pay, Download Monitor
* Forms: Gravity Forms, WPForms, Fluent Forms, Ninja Forms, Contact Form 7, Formidable, Forminator, Elementor Forms, JetFormBuilder, Kadence, SureForms, Everest Forms, HappyForms, WeForms, WS Form, Kali Forms
* Memberships and courses: MemberPress, Paid Memberships Pro, Restrict Content Pro, Ultimate Member, Simple Membership, LearnDash, LifterLMS, Tutor LMS
* Email and CRM: FluentCRM, Groundhogg, MailPoet, Mailster, Mailchimp for WordPress, The Newsletter Plugin, FunnelKit Automations
* Donations and affiliates: GiveWP, Charitable, AffiliateWP, SliceWP, Solid Affiliate, FluentAffiliate
* Builders and booking: Elementor, Divi, Bricks, Breakdance, Oxygen, Beaver Builder, LatePoint, FluentBooking
* WordPress core: site search, login, registration

**Destinations:**

* Analytics: Google Analytics 4 (client and Measurement Protocol), Plausible, Fathom, Umami, PostHog, Matomo, Simple Analytics, Pirsch, Swetrix, Rybbit, Beam, TinyAnalytics, GoSquared, Usermaven, UserBird, Wide Angle, Koko Analytics, Vireo Analytics
* Behaviour: Microsoft Clarity, Hotjar
* Advertising: Meta (Pixel and Conversions API), Google Ads, Microsoft Ads, TikTok Ads, Pinterest Ads, Reddit Ads, LinkedIn Ads, X (Twitter) Ads
* Google Tag Manager, and any endpoint via a generic Webhook

New sources and destinations register through simple filters, so the list grows
without touching the core.

== Privacy ==

Advertising destinations default to denied until consent is granted. The plugin
honors Do Not Track and exposes a `wpch_consent` filter so a consent-management
platform can decide per event and category. Enhanced conversions (hashing and
sending first-party customer data) are opt-in and off by default.

== External services ==

This plugin sends conversion data to third-party analytics and advertising
platforms. A platform is contacted only after you enable that destination and
enter its credentials on Settings → Conversion Relay. No destination is enabled
by default, and disabling one stops all traffic to it.

For every enabled destination, each tracked conversion sends: the event name
(for example purchase, form submission, registration), the order or entity ID
used for deduplication, order value and currency, cart or line items where the
platform supports them, the page URL and referrer, a timestamp, the visitor's IP
address and user agent, and any first-party click or analytics identifiers
present in cookies, the URL or form fields (`_ga`, `_fbp`, `_fbc`, `gclid`, `wbraid`,
`gbraid`, `ttclid`, `_ttp`).

If you switch on enhanced conversions (off by default), customer email, phone and
name are SHA-256 hashed before sending. Plain-text customer details are never
transmitted.

**Google (Google Analytics 4, Google Ads, Google Tag Manager)**
Events are sent to the GA4 Measurement Protocol at google-analytics.com from your
server, and the `gtag.js` or `gtm.js` script is loaded from googletagmanager.com
in the visitor's browser to fire client-side conversions. Terms of service:
https://policies.google.com/terms Privacy policy: https://policies.google.com/privacy

**Meta (Facebook and Instagram Ads)**
Conversions are sent to the Meta Conversions API at graph.facebook.com from your
server, and the Meta Pixel is loaded from connect.facebook.net in the visitor's
browser. Terms of service: https://www.facebook.com/legal/terms Privacy policy:
https://www.facebook.com/privacy/policy/

**Microsoft (Microsoft Advertising and Clarity)**
Conversions are sent through the UET tag loaded from bat.bing.com, and Clarity
events through the tag loaded from clarity.ms, both in the visitor's browser.
Microsoft Advertising agreement:
https://about.ads.microsoft.com/en-us/resources/policies/microsoft-advertising-agreement
Clarity terms: https://clarity.microsoft.com/terms Privacy statement:
https://www.microsoft.com/en-us/privacy/privacystatement

**TikTok Ads**
Conversions are sent to the TikTok Events API at business-api.tiktok.com from
your server, and the TikTok Pixel is loaded from analytics.tiktok.com in the
visitor's browser when you choose the Relay browser copy. Business products terms:
https://ads.tiktok.com/i18n/official/policy/business-products-terms Privacy
policy: https://www.tiktok.com/legal/page/global/privacy-policy/en

**Pinterest Ads**
Conversions are sent to the Pinterest Conversions API at api.pinterest.com from
your server. Terms of service: https://business.pinterest.com/business-terms-of-service/
Privacy policy: https://policy.pinterest.com/en/privacy-policy

**Reddit Ads**
Conversions are sent to the Reddit Conversions API at ads-api.reddit.com from
your server. Advertising services agreement:
https://business.reddithelp.com/s/article/Reddit-Advertising-Services-Agreement
Privacy policy: https://www.reddit.com/policies/privacy-policy

**LinkedIn Ads**
Conversions are sent to the LinkedIn Conversions API at api.linkedin.com from
your server. Ads agreement: https://www.linkedin.com/legal/sas-terms Privacy
policy: https://www.linkedin.com/legal/privacy-policy

**X (Twitter) Ads**
Conversions are fired through the X website tag loaded from
static.ads-twitter.com in the visitor's browser. Ads terms:
https://legal.x.com/ads-terms.html Privacy policy: https://x.com/en/privacy

**Hotjar**
Events are sent through the Hotjar script loaded from static.hotjar.com in the
visitor's browser. Terms of service:
https://www.hotjar.com/legal/policies/terms-of-service/ Privacy policy:
https://www.hotjar.com/legal/policies/privacy/

**Plausible Analytics**
Events are sent from your server to plausible.io, or to the self-hosted address
you enter. Terms: https://plausible.io/terms Privacy policy:
https://plausible.io/privacy

**PostHog**
Events are sent from your server to the PostHog host you enter, us.i.posthog.com
by default. Terms: https://posthog.com/terms Privacy policy:
https://posthog.com/privacy

**Umami**
Events are sent from your server to the Umami host you enter, cloud.umami.is by
default. Terms: https://umami.is/terms Privacy policy: https://umami.is/privacy

**Matomo**
Events are sent from your server to the Matomo address you enter, which is your
own instance or Matomo Cloud. Cloud terms:
https://matomo.org/matomo-cloud-terms-of-service/ Privacy policy:
https://matomo.org/privacy-policy/

**Webhook**
If you enable the Webhook destination, the full normalized event is POSTed as
JSON to the URL you enter. You control that endpoint and the terms that apply to
it.

Fathom, Simple Analytics, Pirsch, Swetrix, Rybbit, Beam, TinyAnalytics,
GoSquared, Usermaven, UserBird, Wide Angle and Koko Analytics are fired through
the tracking script those services already install on your site. Conversion Relay
calls the script that is present in the page and opens no connection of its own.
Vireo Analytics is written to locally, with no external request.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it from the Plugins
   screen in WordPress.
2. Activate it.
3. Go to Settings → Conversion Relay, connect the destinations you use, and toggle
   which sources to track.

== Frequently Asked Questions ==

= Does this need a tag manager? =

No. Events are wired directly from your plugins to each platform.

= Will server-side tracking slow down my checkout? =

No. Server-side delivery runs in the background with retries, so the request that
completes a sale is never held up waiting on an analytics or ad platform.

= Where do delivery errors show up? =

Settings → Conversion Relay → Status lists recent delivery attempts, including
failures and retries. `wp conversion-relay status` shows the same from WP-CLI.

= Can I add a platform that isn't listed? =

Yes. Register your own source or destination with `wpch_register_source` /
`wpch_register_destination` — no core changes needed.

= Using your own pixel code =

Set the destination's Browser copy to your site's own tag, then pass Conversion
Relay's event ID with each event so the platform counts the browser and server
copies as one conversion. For a Meta lead from a form:

    fbq('track', 'Lead', {}, {eventID: wpch.eventId(form)});

Every conversion is also listed in `wpch.events` and fires a `wpch:conversion`
event in the browser:

    var metaNames = {purchase: 'Purchase', form_submission: 'Lead'};
    document.addEventListener('wpch:conversion', function (e) {
        var name = metaNames[e.detail.type];
        if (!name) {
            return;
        }
        fbq('track', name, {value: e.detail.value, currency: e.detail.currency}, {eventID: e.detail.event_id});
    });

== Screenshots ==

1. Destinations — connect analytics and ad platforms with no code.
2. Sources — toggle which plugins to track and choose server, client, or both.
3. Status — a live log of every delivery attempt, with retries and failures.
4. Consent — analytics and advertising consent defaults, with Do Not Track.

== Changelog ==

= 0.3.3 =
* New Browser copy setting for each destination: Server copy only, Conversion Relay's pixel with a matching event ID so the platform counts the conversion once, or the event ID passed to your site's own tag. With your own tag, Conversion Relay's pixel stays off for that platform, and your code reads conversions from `wpch.events` and the `wpch:conversion` browser event once the visitor allows marketing.
* A conversion reaches every ad platform it's meant for when one platform uses your site's own tag and another uses Conversion Relay's pixel.
* With the browser copy set to Server copy only, no browser pixel loads for that platform. TikTok sends from the server only unless you choose Conversion Relay's pixel, which fires with the same event ID as the server event.
* Browser pixels for conversions that finish on a later page follow each destination's event list and the visitor's consent, and fire once per destination. An order that's updated again, for example marked completed after payment, doesn't fire the browser pixel a second time.
* Queued events are checked against your current destination settings before they're sent, and show as Skipped in the event log when a destination was turned off or an event removed. Skipped deliveries can be re-queued from the event log once the destination's settings are fixed.
* Delivery status is clearer: a delivery that can't be scheduled shows as Failed and can be re-queued, and events refused by TikTok or Pinterest, or flagged by GA4 debug validation, show as Gave up with the platform's reason. Deliveries move to WP-Cron when Action Scheduler can't take them.
* GA4 refunds from WooCommerce and Easy Digital Downloads carry the original order number, so GA4 matches full and partial refunds to the purchase.
* WooCommerce counts every add-to-cart, including adding the same product again.
* Contact Form 7 conversions use one event ID in the browser and on the server, and fire as soon as the form is sent. Each form on a page keeps its own event ID, and each submission is counted once. Order event IDs are unique to each site, so they can't be worked out from an order number.
* New Remember ad click IDs setting for Google, Meta and TikTok, stored after marketing consent. It's on for new installs and off for existing sites until you turn it on. Click IDs from the landing page wait until the visitor answers your consent banner, even on a later page, a click ID from the current visit takes priority over an older one, and TikTok receives ttclid and ttp.
* Stored ad click IDs are removed as soon as a visitor withdraws marketing consent.
* The Destinations tab lists tags already on your site, with a Rescan button, and warns when a destination's tag is already on the page. Conversion Relay leaves an existing Meta pixel, Google tag or Google Tag Manager setup in place and matches tag IDs exactly. The tag scan only reads pages on your own site, including after redirects, and keeps your last results when it can't reach a page.
* New installs send form submissions to GA4 as generate_lead, in the browser and from the server. Existing sites keep their current event name and see a notice about the option.
* Destination settings fit on phone screens.

= 0.3.2 =
* Begin checkout is now reported once per real visitor checkout session instead of on every page load. Bots, crawlers, HEAD requests and empty carts are ignored, and the same visitor isn't counted again for 30 minutes. Applies to Easy Digital Downloads and WooCommerce.
* Order tracking data (IP, user agent and click ids saved with WooCommerce and Easy Digital Downloads orders) is included in the personal data export and erasure tools and removed on uninstall. The per-event copy is deleted once every destination has it.
* The browser bridge applies the same consent and event-list rules as the server, and Google Consent Mode starts denied in the page head.
* Anonymous add-to-cart, download and public events are rate limited and deduplicated.
* Google Ads counts purchases only by default. Other events need a label and need ticking under "Send these events". A site that already had a conversion label keeps its form, subscription, registration and donation events going to it, and gets a one-time notice about the lists.
* Each destination has its own event list, and Meta defaults to its standard events.
* Purchases and refunds use the buyer's identity and consent saved at checkout, not the request of whoever marks the order complete. Renewals use the initial order's. An order with no saved decision is sent to ad platforms only when consent gating is off, and then without browser identity.
* X uses a per-event ID when one is set and the previous tw-<pixel>-<event> name otherwise.
* The user agent is sent to Meta and other ad platforms again, and later submissions of the same form, product or course are no longer dropped.

= 0.3.1 =
* Customer data is no longer written to the delivery queue in the clear. It is
  hashed when enhanced conversions are on and omitted when they are off, so
  nothing readable is left behind in Action Scheduler's tables.
* The Webhook destination now honours the enhanced conversions setting like
  every other destination, and requires an https endpoint.
* The public event endpoint no longer forwards browser-side events to server
  destinations, and its rate limiting works correctly behind a proxy or CDN.
* Consent now follows the visitor's own choice wherever a WP Consent API
  compatible plugin provides one. The consent screen says which of the two
  regimes is in force instead of implying a per-visitor signal.
* Matomo's token is sent in the request body rather than the URL, so it stays
  out of server logs. API keys and tokens are masked on the settings screen.

= 0.3.0 =
* Warn in the admin when the plugin is active but has no destination or no
  sources enabled, instead of silently sending nothing.
* New Media source: tracks the first play of each video and audio element.
* Fathom destination takes an optional event label prefix, so its events stay on
  their own rows when another tool reports to the same site.

= 0.2.0 =
* Every destination is now available to every user, with no license checks.
* Documented all external services in the readme.

= 0.1.0 =
* Initial release: event hub with durable async delivery, ten sources, and twelve
  destinations across analytics and advertising.

== Upgrade Notice ==

= 0.3.3 =
Adds a Browser copy setting per destination, a TikTok browser pixel and ad click ID capture, with more accurate refunds, add-to-cart counts and delivery status.

= 0.3.2 =
Stops begin checkout events from being inflated by bots and repeat page loads.

= 0.3.1 =
Privacy and security fixes. Recommended for every site, particularly any using
WooCommerce with a server-side destination.

= 0.3.0 =
Adds a warning when nothing is configured, media play tracking, and an optional
Fathom label prefix.

= 0.2.0 =
All destinations unlocked and external services documented.
