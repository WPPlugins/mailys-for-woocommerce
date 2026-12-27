=== Mailys for WooCommerce ===
Contributors: mailysapp
Tags: email marketing, abandoned cart, popups, woocommerce, newsletter
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects WooCommerce to Mailys: popups, onsite tracking, abandoned carts, product views, privacy requests and Mailys designs for order emails.

== Description ==

Mailys for WooCommerce connects your store to your Mailys account in one click.

* **Popups and onsite tracking on every page.** The Mailys script is added for you, with your account's site key. Nothing to paste into your theme.
* **Abandoned carts and checkouts.** Once a shopper's email is known (at checkout, or signed in), Mailys hears about their cart, so your abandoned-cart automations can start. A link in the email brings the cart back, in any browser.
* **Product views.** Product pages tell Mailys which product is being viewed, so "most viewed" product feeds and browse-abandonment automations work.
* **Customers, products and coupons.** Your customers, your product catalogue and the coupons you create in Mailys stay in step with your store.
* **Your Mailys designs for WooCommerce's order emails.** Send a design from Mailys with Use in WooCommerce, switch on "Use Mailys designs for WooCommerce emails", and WooCommerce sends your order emails with it.
* **Privacy.** WordPress's Export and Erase Personal Data tools include what Mailys holds about the person.

== External services ==

This plugin connects your store to Mailys (https://mailys.app), an email, text message and popup service run by Mailys. It needs a Mailys account and does nothing until you press Connect.

* **Mailys onsite script.** Once connected, every page of your store loads a script from marketing.mailys.app. It shows your Mailys popups and sign-up forms, and records page views, product views and carts for your Mailys account.
* **Mailys API (marketing.mailys.app).** The plugin sends Mailys: a shopper's cart and checkout (their email, name, the products and totals) once their email is known; WordPress privacy export and erase requests; a daily count of the order emails sent with a Mailys design (a number per email per day, no order and no person); and a note when the plugin is deactivated or uninstalled. When you press Connect, your browser goes to marketing.mailys.app to sign in.
* **WooCommerce REST API key.** When you connect, WooCommerce asks you to approve a Read/Write REST API key for Mailys. Mailys uses it to read your orders, customers, products and coupons, to create the coupons you ask it to create, and to register its webhooks. The key goes to Mailys only; this plugin never sees it.

Mailys terms of service: https://mailys.app/terms
Mailys privacy policy: https://mailys.app/privacy

== Installation ==

1. Install and activate the plugin.
2. Go to WooCommerce ▸ Mailys and press Connect.
3. Sign in to Mailys if asked, then approve the key on your store's page.

You are back on WooCommerce ▸ Mailys, connected.

== Frequently Asked Questions ==

= Do I still need to paste the Mailys snippet into my theme? =

No. Remove it if you pasted it before, or popups show twice.

= What happens when I deactivate the plugin? =

Mailys ends the connection and removes its webhooks from your store. Reactivate and press Connect to connect again.

== Changelog ==

= 1.0.0 =
* First release.
