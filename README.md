![Coinsnap Bitcoin Booking Form](https://coinsnap.io/wp-content/uploads/2026/04/Wordpress-Bitcoin-Booking-Form.svg)

# Coinsnap Bitcoin Booking Form

* Contributors: coinsnap
* Tags: bitcoin, lightning, booking, btcpay, coinsnap, payment gateway, accept bitcoin, bitcoin plugin, bitcoin payment processor, cryptocurrency
* Requires at least: 6.2
* Tested up to: 7.0
* Requires PHP: 7.4
* Stable tag: 1.0.0
* License: GPL2
* License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate and embed customizable Bitcoin Booking Forms on your WordPress site. Accept Bitcoin payments via Coinsnap or BTCPay Server.

## Description

### Accept Bitcoin Payments for Bookings with Coinsnap Bitcoin Booking Form!

Create fully customizable booking forms and embed them anywhere on your WordPress website using a simple shortcode. Customers can browse your products or services, fill in their booking details, and pay directly in Bitcoin — all without leaving your site.

Payment processing is handled securely via **Coinsnap** or your own **BTCPay Server**.

### Requirements:

* A WordPress website (version 6.2 or higher)
* The Coinsnap Bitcoin Booking Form plugin
* A [Coinsnap account](https://app.coinsnap.io/register) **or** your own BTCPay Server

### Key Features:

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
* **Bitcoin Discount** — Offer a percentage or fixed discount to customers who pay in Bitcoin.

### Two Operating Modes:

* **Coinsnap** — Sign up at [app.coinsnap.io](https://app.coinsnap.io/register), get your Store ID and API Key, and you're ready. No server required.
* **BTCPay Server** — Connect to your own BTCPay Server using the one-click API Key generation wizard.

### Why Coinsnap Bitcoin Booking Form?

* Open source and free
* No programming knowledge required
* Payments go directly to your Bitcoin wallet
* GDPR-friendly — no unnecessary data storage
* Webhook signature verification for security
* Continuous development and support

### More Information

* Product page: [https://coinsnap.io/modules/bitcoin-booking/](https://coinsnap.io/modules/bitcoin-booking/)
* Documentation: [https://docs.coinsnap.io/](https://docs.coinsnap.io/)
* GitHub: [https://github.com/Coinsnap/coinsnap-bitcoin-booking-form](https://github.com/Coinsnap/coinsnap-bitcoin-booking-form)

### Documentation:

* [Coinsnap API (1.0) documentation](https://docs.coinsnap.io/)
* [Frequently Asked Questions](https://coinsnap.io/help/coinsnap-faq/)
* [Terms and Conditions](https://coinsnap.io/info/general-terms-and-conditions/)
* [Privacy Policy](https://coinsnap.io/info/privacy-policy/)

# Installation #

## 1. Install from the GitHub page ##

Download the Coinsnap Bitcoin Booking Form plugin from the [Coinsnap GitHub page](https://github.com/Coinsnap/coinsnap-bitcoin-booking-form).

Find the green button labeled **Code**. When you click on it, the menu opens and **Download ZIP** appears. Download the latest version to your computer.

Then use the **Upload plugin** function in WordPress: go to **Plugins → Add New Plugin → Upload Plugin**, select the ZIP and click **Install Now**. Activate the plugin when prompted.

### 1.1. Configure the Plugin ###

After activation, go to **Bitcoin Bookings → Settings** in the WordPress admin sidebar.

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

### 1.2. Create a Booking Form ###

Go to **Bitcoin Bookings → Booking Forms → Add New**. Give the form a title and add your products (name, price, currency) using the Products metabox. Publish the form.

Copy the shortcode shown in the admin (e.g. `[coinsnap_booking_form id="42"]`) and paste it into any page, post, or widget area.

## YOU ARE SET TO ACCEPT BITCOIN BOOKINGS NOW! To be sure all works fine, you should now... ##

### 1.3. Test a Booking ###

Open the page with your booking form, select a product, fill in the customer details, and click the payment button. The Coinsnap checkout iframe will appear. Complete a test payment to verify the full flow.

## 2. Install from the WordPress Plugin Directory ##

Search for **Bitcoin Booking Form** under **Plugins → Add New Plugin** in your WordPress admin. Click **Install Now**, then **Activate**.

From here on you can follow steps 1.1 to 1.3 and you will be ready to accept Bitcoin bookings in no time!

# Upgrade Notice #

Follow updates on the plugin's GitHub page:

[https://github.com/Coinsnap/coinsnap-bitcoin-booking-form](https://github.com/Coinsnap/coinsnap-bitcoin-booking-form)

# Frequently Asked Questions #

Plugin's page on Coinsnap website: [https://coinsnap.io/modules/bitcoin-booking/](https://coinsnap.io/modules/bitcoin-booking/)

# Changelog #

#### 1.0.0 :: 2026-04-24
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
* Bitcoin Discount feature (percentage or fixed amount).
* Light and Dark theme support for embedded forms.
* Debug Tools: re-register webhook button, disable webhook verification toggle, ngrok URL field for local development.
