=== Coinsnap Booking ===

Contributors: coinsnap
Tags: bitcoin, lightning, booking, btcpay, coinsnap
Tested up to: 7.2
Stable tag: 1.0.1
Requires at least: 6.2
Requires PHP: 7.4
License: GPL2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate and embed customizable Bitcoin Booking Forms on your WordPress site. Accept Bitcoin payments via Coinsnap or BTCPay Server.

== Description ==

= Accept Bitcoin Payments for Bookings with Coinsnap Booking! =

Create fully customizable booking forms and embed them anywhere on your WordPress website using a simple shortcode. Customers can browse your products or services, fill in their booking details, and pay directly in Bitcoin — all without leaving your site.

Payment processing is handled securely via **Coinsnap** or your own **BTCPay Server**.

= Requirements: =

* A WordPress website (version 6.2 or higher)
* The Coinsnap Booking plugin
* A [Coinsnap account](https://app.coinsnap.io/register) **or** your own BTCPay Server

= Key Features: =

* **Custom Booking Forms** — Create unlimited booking forms as WordPress custom post types, each with their own products, prices, and configuration.
* **Product Management** — Define multiple products or services per form with individual prices and currencies.
* **Shortcode Embedding** — Place any booking form anywhere on your site with `[coinsnap_booking_form id="123"]`.
* **Bitcoin & Lightning Payments** — Customers pay via the Coinsnap checkout iframe — no redirect, no friction.
* **Two Payment Providers** — Use Coinsnap (no server required) or self-hosted BTCPay Server.
* **Booking Management** — Dedicated admin page listing all bookings with status, date, customer info, and amount. Filterable and paginated.
* **Real-time Status Updates** — Booking statuses (Pending, Settled, Expired, Cancelled) update automatically via webhooks and frontend polling.
* **Merchant Email Notifications** — Receive an email notification the moment a booking payment is settled.
* **Transactions Page** — Unified payment history across all booking forms.
* **Logs Page** — Built-in logging for debugging webhook events and payment issues.
* **Modern Admin UI** — Card-based settings page with connection status badge, provider toggle, and BTCPay setup wizard.
* **Theme Support** — Light and Dark form themes configurable from the settings page.

= Two Operating Modes: =

* **Coinsnap** — Sign up at [app.coinsnap.io](https://app.coinsnap.io/register), get your Store ID and API Key, and you're ready. No server required.
* **BTCPay Server** — Connect to your own BTCPay Server using the one-click API Key generation wizard.

= Why Coinsnap Booking? =

* Open source and free
* No programming knowledge required
* Payments go directly to your Bitcoin wallet
* GDPR-friendly — no unnecessary data storage
* Webhook signature verification for security
* Continuous development and support

= More Information =

* Product page: [https://coinsnap.io/modules/bitcoin-booking/](https://coinsnap.io/modules/bitcoin-booking/)
* Documentation: [https://docs.coinsnap.io/](https://docs.coinsnap.io/)
* GitHub: [https://github.com/Coinsnap/coinsnap-bitcoin-booking-form](https://github.com/Coinsnap/coinsnap-bitcoin-booking-form)


== Installation ==

= 1. Install from the WordPress Plugin Directory =

Search for **Coinsnap Booking** under **Plugins → Add New Plugin** in your WordPress admin. Click **Install Now**, then **Activate**.

= 2. Install via ZIP Upload =

Download the plugin ZIP from the [GitHub releases page](https://github.com/Coinsnap/coinsnap-bitcoin-booking-form) and upload it via **Plugins → Add New Plugin → Upload Plugin**.

= 3. Configure the Plugin =

After activation, go to **Coinsnap Booking → Settings** in the WordPress admin sidebar.

**Using Coinsnap:**

1. Select **Coinsnap** as your payment provider.
2. Enter your **Store ID** and **API Key** from your [Coinsnap dashboard](https://app.coinsnap.io/login) under **Store Settings**.
3. Click **Save Changes**. The connection badge will turn green if credentials are correct and the webhook is registered.

**Using BTCPay Server:**

1. Select **BTCPay Server** as your payment provider.
2. Enter your **BTCPay Server URL**.
3. Click **Generate API Key** — you will be redirected to your BTCPay Server to authorize the plugin automatically.
4. After authorization you are returned to the settings page with the API Key and Store ID pre-filled.
5. Click **Save Changes**.

= 4. Create a Booking Form =

Go to **Coinsnap Booking → Booking Forms → Add New**. Give the form a title and add your products (name, price, currency) using the Products metabox. Publish the form.

= 5. Embed on a Page =

Copy the shortcode shown in the admin (e.g. `[coinsnap_booking_form id="42"]`) and paste it into any page, post, or widget area.

= 6. Test a Booking =

Open the page with your booking form, fill in the details, and click the payment button. The Coinsnap checkout will appear. Complete a test payment to verify the full flow.


=== Frequently Asked Questions ===

= Do I need a Coinsnap account? =

You can use either a free [Coinsnap account](https://app.coinsnap.io/register) or your own BTCPay Server. At least one is required.

= Where do I find my Store ID and API Key? =

Log in to [app.coinsnap.io](https://app.coinsnap.io/login), navigate to **Store Settings** — your Store ID and API Key are listed there.

= What currencies are supported? =

Supported fiat currencies include EUR, USD, GBP, CAD, JPY, CHF, RUB. Crypto units BTC and SATS are also available. The currency is set per-product when creating a booking form.

= Can I have multiple booking forms? =

Yes. Create as many booking forms as you need — each is a separate WordPress post with its own products and shortcode.

= Where can I see all bookings? =

Go to **Coinsnap Booking → All Bookings** for a filterable, paginated table of every booking with status, customer details, and payment amount.

= What booking statuses exist? =

* **Pending** — Payment invoice created, awaiting payment.
* **Settled** — Payment confirmed, booking complete.
* **Expired** — Invoice expired before payment was made.
* **Cancelled** — Booking was cancelled.

= Webhooks are not working on my local development site. =

Coinsnap's server must be able to reach your webhook URL to register it. On localhost, use a tunnel such as [ngrok](https://ngrok.com/) and configure the public URL. See the Debug Tools section in the Settings page for the ngrok URL field (visible when Log Level is set to Debug).

= How do I debug payment or webhook issues? =

In **Settings**, change **Log Level** to **Debug**. The **Debug Tools** card will appear with options to re-register the webhook and view detailed logs under **Coinsnap Booking → Logs**.


=== Screenshots ===

1. Coinsnap Booking embedded on a page
2. Coinsnap checkout iframe during payment
3. Admin settings page — Coinsnap provider
4. Admin settings page — BTCPay Server provider
5. Booking Forms list (Custom Post Type)
6. Products metabox on the Booking Form edit screen
7. All Bookings admin page with status badges
8. Transactions page


=== Changelog ===

= 1.0.0 :: 2026-04-24 =
* Initial release.
* Create and manage booking forms as WordPress custom post types.
* Add unlimited products per form with individual prices and currencies.
* Embed forms via `[coinsnap_booking_form id="X"]` shortcode.
* Bitcoin & Lightning payments via Coinsnap or BTCPay Server.
* Coinsnap checkout iframe — no page redirect required.
* Real-time booking status via webhooks (Coinsnap & BTCPay) and frontend polling.
* Webhook signature verification for security.
* All Bookings admin page with filtering by status, date, and booking form.
* Merchant email notification on payment settlement.
* Transactions page for unified payment history.
* Logs page for debugging.
* Modern card-based settings page with connection status badge.
* BTCPay Server one-click API Key generation wizard.
* Light and Dark theme support for embedded forms.
* Debug Tools: re-register webhook button, disable webhook verification toggle, ngrok URL field for local development.

= 1.0.1 :: 2026-12-17 =
* Update: The plugin is now called "Coinsnap Booking" and has a new icon in the WordPress menu. All Coinsnap plugins are listed together in the menu.
* Update: Payments, settings and the webhook now run on the shared Coinsnap payment library that all Coinsnap plugins use.
* Update: Invoices carry the plugin name and version, so payments show their source in Coinsnap.
* Fix: Issues reported by the WordPress Plugin Check are resolved.


=== Upgrade Notice ===

= 1.0.0 =
Initial release.
