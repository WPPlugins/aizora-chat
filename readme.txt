=== Aizora Chat ===
Contributors: aizora
Tags: chat, ai chatbot, live chat, customer support, woocommerce
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Show your Aizora AI agent on your site in one click: connect, pick the agent, authorize. No key to copy.

== Description ==

Aizora Chat puts the chat widget of your [Aizora](https://aizora.cc) AI agent on your WordPress site. Aizora is a hosted service: you need an Aizora account (free trial available) and the agent itself is set up in your Aizora dashboard.

Click "Connect to Aizora", choose the agent on the Aizora page that opens and click "Authorize": the chat bubble appears on your public pages. There is no key to copy.

What the plugin does:

* Links this site to one Aizora agent. You authorize the connection from your Aizora account; the connection key is then exchanged directly between your server and Aizora (one-time code valid 5 minutes, protected by PKCE), never through the browser.
* Loads the chat widget (deferred script, in the footer) on public pages, except the WooCommerce checkout and customer account pages. The `aizora_chat_show_widget` filter changes this choice.
* Shows the bubble right after you connect and removes it right after you disconnect: it empties the page caches and the optimized (minified or combined) CSS and JS of the known cache plugins (LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Breeze, Cache Enabler, Autoptimize, Hummingbird, Nginx Helper) and the object cache. Other caches can hook the `aizora_chat_purge_caches` filter.
* With WooCommerce: lets the agent give the status of an order, only when the visitor provides the order number and the matching billing email.

What it stores in your WordPress database: the connection key (only after a successful connection, never shown again), the ids of the agent and of the Aizora account, the agent name and the connection status. Everything is deleted when you delete the plugin.


== Installation ==

1. Install the plugin from Plugins → Add New (search for "Aizora Chat"), or upload the `aizora-chat` folder to `/wp-content/plugins/`.
2. Activate it from the Plugins screen.
3. Open Aizora Chat in the admin menu and click "Connect to Aizora".
4. On the Aizora page that opens (sign in or create an account if needed), choose the agent to show and click "Authorize". You come back to WordPress, connected.

Your admin must use HTTPS for the connection (http is accepted on localhost only).

== Frequently Asked Questions ==

= Do I need an Aizora account? =

Yes. The plugin shows an agent you create and manage in your Aizora account. Plans and the free trial are described on [aizora.cc](https://aizora.cc).

= How do I change the agent shown on my site? =

In Aizora Chat, click "Change agent": you choose another agent on the Aizora page, and the previous one is detached from this site.

= The chat bubble does not show =

Check that the Aizora Chat page says "Connected". The plugin empties the known page caches when you connect; if you use a CDN or a cache it does not know, clear it too.

= What happens when I disconnect? =

The bubble is removed right away: Aizora revokes the connection key and refuses the widget on this site (even on a page still cached elsewhere or a tab already open), the plugin deletes its settings and empties the page caches.

= How does order tracking work? =

The plugin adds a REST endpoint, `aizora/v1/order-status`, that only Aizora can call (requests signed with your connection key, valid 5 minutes). It answers only when the order number and the billing email match, and returns only the status, dates, items, total, shipping method and tracking numbers: never the name, address, phone or payment method. Attempts are limited (5 failures per order, 60 lookups per hour). Order tracking can be turned off in your Aizora dashboard.

= Is the widget loaded on checkout pages? =

No. It is not loaded on the WooCommerce checkout (`is_checkout()`) nor on the customer account pages (`is_account_page()`). To show it there anyway: `add_filter( 'aizora_chat_show_widget', '__return_true' );`


== External services ==

This plugin connects your site to Aizora, a third-party AI chat service operated by Aizora (https://aizora.cc). The service is needed to show your agent: without it the plugin does nothing.

**Chat widget, on your public pages.** When the site is connected, visitors' browsers load the widget script from `https://agent.aizora.cc/widget.js`, with the ids of your agent and of your Aizora account. The widget then loads its settings and the chat window from agent.aizora.cc, with the address of the page it runs on. What a visitor types in the chat is sent to Aizora to write the agent's answers. The widget keeps a conversation id and whether the chat is open in the visitor's browser (local and session storage). It is not loaded on WooCommerce checkout and customer account pages.

**Connection, when an administrator clicks "Connect to Aizora" or "Change agent".** The browser is sent to `https://agent.aizora.cc/connect/wordpress` with the site URL, the site name, the address of this plugin's admin page (to come back), a random state, a PKCE challenge, the plugin version, whether WooCommerce is active and the admin language (French or English). After you authorize, your server sends Aizora (`/api/integrations/wordpress/token`) the one-time code, the PKCE verifier, the site URL, the plugin version and whether WooCommerce is active, and receives the connection key, the agent id, the account id and the agent name.

**Connection status.** Your server sends Aizora (`/api/integrations/wordpress/status`) the connection key, the plugin version and whether WooCommerce is active: when the Aizora Chat admin page is opened, and from the public site at most once every 10 minutes (by a single page view at a time). This is how a disconnection made from the Aizora dashboard reaches your site.

**Disconnection.** When you click "Disconnect", your server sends Aizora (`/api/integrations/wordpress/disconnect`) the connection key so that it is revoked.

**Order tracking (WooCommerce only).** When a visitor asks the agent about an order and types the order number and email, Aizora sends them to your site's `aizora/v1/order-status` endpoint (signed request). Your site answers only when both match, with the order status, dates, items (name and quantity), total, shipping method and tracking numbers.

Independently of this plugin, Aizora reads the public pages of your site to build your agent's knowledge, as set up in your Aizora account.


Aizora terms of service: https://aizora.cc/en/terms.html#tos
Aizora privacy policy: https://aizora.cc/en/terms.html#privacy

== Screenshots ==

1. The Aizora Chat page before connecting: one button, "Connect to Aizora".
2. The Aizora Chat page once connected: the agent shown on the site, "Open the dashboard", "Change agent" and "Disconnect".
3. On Aizora, the authorization page: the site asking, the agent to show, "Authorize" or "Cancel".

== Changelog ==

= 1.4.2 =
* A "Leave a review" link on the Plugins screen and on the Aizora Chat page. No pop-up and no reminder.

= 1.4.1 =
* The chat bubble shows right after "Connect to Aizora" and "Change agent", and disappears right after a disconnection (from the plugin or from the Aizora dashboard): one purge empties the page caches and the minified or combined CSS and JS of the known cache plugins, and the message names the caches emptied.
* Source strings in English.

= 1.4.0 =
* One-click connection: no key to copy. "Connect to Aizora" opens an Aizora page where you choose the agent and authorize the site; the key is exchanged server to server (one-time code, PKCE).
* "Disconnect" removes the bubble at once: Aizora refuses the widget on this site, even on cached pages.
* New admin page in the Aizora design.

= 1.3.1 =
* The plugin page has its own "Aizora Chat" entry in the admin menu.

= 1.3.0 =
* Security: the connection key is stored only after a connection accepted by Aizora and is never shown again.
* The widget is loaded with wp_enqueue_script (deferred, in the footer) and no longer on WooCommerce checkout and account pages (filter aizora_chat_show_widget).
* Order tracking: failures counted per order.

= 1.1.0 =
* WooCommerce order tracking: the agent gives the status of an order after checking its number and email.

= 1.0.0 =
* First version.

== Upgrade Notice ==

= 1.4.2 =
Adds a "Leave a review" link on the Plugins screen and on the Aizora Chat page.

= 1.4.1 =
The chat bubble shows right after connecting and disappears right after disconnecting: page caches and minified CSS/JS are emptied automatically.
