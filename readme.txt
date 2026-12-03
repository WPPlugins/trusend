=== TruSend Live Chat ===
Contributors: trusend
Tags: live chat, chat, customer support, help desk
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The TruSend chat on your WordPress site. Visitor conversations arrive in your TruSend Inbox.

== Description ==

TruSend is a customer support help desk. This plugin puts the TruSend chat on your WordPress site, and your team answers visitors from the TruSend Inbox.

* Connect with a one-time pairing code. No code to edit.
* The chat's look and texts are set in TruSend, in the Widgets section.
* Signed-in WordPress users chat under their own account: your team sees their name and role next to the conversation.

You need a TruSend account: [trusend.ai](https://trusend.ai).

== Installation ==

1. Install and activate the plugin.
2. In TruSend, open Integrations → WordPress and click Generate pairing code.
3. In WordPress, open Settings → TruSend, paste the code and click Connect.

== Frequently Asked Questions ==

= How do I put a question line in a page? =

Add the «TruSend question line» block, or the shortcode `[trusend_ask]`, where the page should offer help. Visitors type their question right there, and the conversation opens under it. Both take a placeholder and a maximum width: `[trusend_ask placeholder="Ask about delivery" max_width="480"]`. With no placeholder, the line uses the text set in TruSend. The line shows wherever the chat does.

= How do I hide the chat on some pages? =

Return false from the `trusend_show_widget` filter, in your theme or a small plugin:

`add_filter( 'trusend_show_widget', function () { return ! is_page( 'checkout' ); } );`

= I rotated the API key in TruSend. What now? =

Paste the new key into Settings → TruSend and click Connect. Until then the chat is off your site.

= Does Disconnect revoke the key? =

No. Disconnect removes the key from this site only. To revoke it, disconnect WordPress in TruSend as well.

== Screenshots ==

1. Settings → TruSend: paste the pairing code from TruSend and click Connect.
2. Connected: the chat is on your site.

== External services ==

This plugin connects your site to TruSend, a customer support service. It does nothing until you connect it with a pairing code from your TruSend account.

TruSend chat widget, `https://cdn.trusend.ai/widget.js`. Loaded on the pages of your site while the site is connected. It shows the chat; what a visitor writes in the chat, and the page they write from, is sent to TruSend.

Sentry error reports, `https://o4511914851762176.ingest.de.sentry.io` (Functional Software, Inc., EU region). When the chat widget logs a warning or an error of its own, it sends that message and its technical context to Sentry, with personal data redacted. Nothing is sent if the visitor declines consent, or if you turn error reporting off in your TruSend account. Sentry [Terms of Service](https://sentry.io/terms/) and [Privacy Policy](https://sentry.io/privacy/).

TruSend API, `https://api.trusend.ai`. The plugin sends:

* when you click Connect: the pairing code or API key, and your site's address;
* once an hour, and when you open Settings → TruSend: the site's API key, to check the connection is still active;
* when a signed-in WordPress user opens a page with the chat: their user ID, display name and role, so your team knows who is writing;
* on the first page after a user signs out of WordPress: a request to end the chat session in that browser, so the chat stops recognising them on your site;
* with WooCommerce active: that this site can answer order questions, together with the hourly check.

When a visitor asks the chat about an order, TruSend asks this site for it with a signed request. The site answers only a request signed with its API key, and only about the visitor's own orders: a signed-in customer's latest orders, or the order a guest names together with its billing email. The answer is the order number, date, whether it is paid, cancelled or shipped, and tracking numbers and links. Names, emails, addresses, phone numbers, items and totals are never sent.

TruSend [Terms of Service](https://trusend.ai/terms) and [Privacy Policy](https://trusend.ai/privacy).

== Changelog ==

= 0.3.2 =
* A Settings link on the Plugins screen, next to Deactivate.

= 0.3.1 =
* WooCommerce: declares compatibility with High-Performance Order Storage and the Cart and Checkout blocks.

= 0.3.0 =
* WooCommerce: the chat answers «where is my order?» — order status and tracking for a signed-in customer, or for a guest who gives the order number and billing email. Tracking comes from WooCommerce Shipment Tracking or Advanced Shipment Tracking.
* The question line in a page: the `[trusend_ask]` shortcode and the «TruSend question line» block.

= 0.2.0 =
* The chat knows what kind of page the visitor is on: home, shop, product (with its name), cart, checkout, orders, account, post, page, archive. Change it with the `trusend_page` filter.

= 0.1.0 =
* First release: pairing code, the chat on your site, signed-in users. Signing out of WordPress ends the user's chat session.
