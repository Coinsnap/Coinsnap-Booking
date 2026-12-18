# Coinsnap Booking for WordPress

**Bitcoin booking plugin for WordPress — take bookings and get paid with Bitcoin and Lightning using Coinsnap or your own BTCPay Server.**

Coinsnap Booking adds booking forms to a WordPress website. You define the products or services that can be booked and their prices, place the form on any page with a shortcode, and the customer books and pays in one step.

Customers pick a product, enter their details and pay in the Coinsnap checkout that opens on the same page. Payments can be made via **Lightning or Bitcoin on-chain**.

The plugin is useful for anyone who sells appointments, seats, rentals, courses or services and wants to offer Bitcoin as a payment option.

Coinsnap is **Bitcoin payment software for merchants** and a brand of **Onlineshop24 d.o.o., Serbia**.

## Key features

- Accept **Bitcoin and Lightning payments for bookings**
- Create multiple booking forms, each with its own products and prices
- Price each product in EUR, USD, GBP, CAD, JPY, CHF, BTC or SATS
- Place forms anywhere in WordPress with a shortcode
- Checkout opens on your page; the customer is not sent away
- Support for **Coinsnap** and **BTCPay Server**
- BTCPay Server setup wizard
- Optional **Bitcoin discount** as a fixed amount or percentage
- All Bookings page with status, date, customer details and amount, with filters
- Booking status (Pending, Settled, Expired, Cancelled) updated automatically by webhook
- Email notification to the merchant when a booking is paid
- Payment transaction overview in WordPress
- Log page for webhook and payment troubleshooting
- Light and dark form themes
- **Non-custodial / self-custody** payment model

## Current release

The current version is **1.0.1**.

- WordPress **6.2 or newer**
- PHP **7.4 or newer**
- Tested up to **WordPress 7.2**

The plugin is not in the WordPress Plugin Directory yet. Install it from this repository.

## How it works

1. Install and activate the plugin.
2. Connect **Coinsnap** or your own **BTCPay Server**.
3. Create a booking form and add its products with prices.
4. Add the generated shortcode to a WordPress page.
5. The customer picks a product, enters their details and pays via Lightning or on-chain Bitcoin.
6. The booking is marked as settled and you receive an email.

## Shortcode

`[coinsnap_booking_form id="123"]`

Replace `123` with the ID of your booking form.

## Coinsnap or BTCPay Server

The plugin supports two payment-provider setups:

- **Coinsnap** — for users who want to accept Bitcoin and Lightning without operating their own payment infrastructure.
- **BTCPay Server** — for users who want to connect their own self-hosted BTCPay Server.

## Bitcoin discount

You can optionally offer a discount to customers who pay with Bitcoin, either as a **fixed amount** or as a **percentage**. The discount is applied before the Bitcoin invoice is created.

## Settlement

With Coinsnap, payments can be settled to a compatible Bitcoin or Lightning wallet. One option is the [Coinsnap Wallet](https://coinsnap.io/wallet/).

Depending on the merchant setup and supported partner integrations, Bitcoin payments can also be converted and settled to a bank account.

Coinsnap follows a non-custodial approach and does not hold merchant Bitcoin.

## Installation

1. Download this repository as a ZIP archive.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, select the ZIP and click **Install Now**.
3. Activate the plugin.
4. Go to **Coinsnap Booking → Settings** and connect Coinsnap (Store ID and API Key from your [Coinsnap account](https://app.coinsnap.io/login)) or BTCPay Server (enter the server URL and click **Generate API Key**).
5. Go to **Coinsnap Booking → Booking Forms → Add New**, add your products and publish the form.
6. Add the form's shortcode to a WordPress page.
7. Make a test booking before sharing the page with customers.

## Resources

- [Coinsnap website](https://coinsnap.io/)
- [Coinsnap Wallet](https://coinsnap.io/wallet/)
- [Coinsnap API documentation](https://docs.coinsnap.io/)
- [Coinsnap merchant account](https://app.coinsnap.io/register)
- [Telegram community and support](https://t.me/coinsnap)

> **Brand note:** Coinsnap is Bitcoin payment software for merchants and is not the provider of the similarly named coin identifier app "CoinSnap".

## Frequently Asked Questions

### Do I need a Coinsnap account?

You need either a [Coinsnap account](https://app.coinsnap.io/register) or your own BTCPay Server.

### Can customers pay with both Lightning and Bitcoin on-chain?

Yes. The payment flow supports both Lightning and Bitcoin on-chain.

### Can I have multiple booking forms?

Yes. Each form is a separate WordPress post with its own products and shortcode.

### Which currencies can I price in?

EUR, USD, GBP, CAD, JPY and CHF, plus BTC and SATS. The currency is set per product.

### Where can I see all bookings?

Go to **Coinsnap Booking → All Bookings** for a table of every booking with status, customer details and amount.

### Do I need my own Lightning node?

No. When using Coinsnap, you do not need to operate your own Lightning node or Bitcoin payment server.

### Does Coinsnap hold my Bitcoin?

No. Coinsnap follows a non-custodial / self-custody approach and does not hold merchant Bitcoin.

### How do I debug payment or webhook issues?

In **Settings**, set **Log Level** to **Debug**, then look at **Coinsnap Booking → Logs**.

### Is the plugin open source?

Yes. The plugin is open source under GPL-2.0.

## Development

The payment layer (Coinsnap and BTCPay Server API, webhook signatures and registration, the BTCPay connect flow, and the settings, transactions and logs screens) comes from the shared library [coinsnap-core](https://github.com/Coinsnap/coinsnap-core), installed with Composer and committed in `vendor/`, so the plugin works as downloaded. The main plugin file includes `vendor/coinsnap/coinsnap-core/coinsnap-core.php` directly (never `vendor/autoload.php`): when several Coinsnap plugins are active, the newest bundled copy runs.

To update the library: change the version in `composer.json`, run `composer update coinsnap/coinsnap-core`, commit `composer.json`, `composer.lock` and `vendor/`, then run the tests.

Tests are plain PHP, no WordPress needed:

- `php tests/unit-test.php`
- `php tests/core-bundle-test.php` (`--verify` reinstalls from the lock file and compares)

## Changelog

### 1.0.1 — 2026-12-17
- The plugin is now called "Coinsnap Booking" and has a new icon in the WordPress menu. All Coinsnap plugins are listed together in the menu.
- Payments, settings and the webhook now run on the shared Coinsnap payment library that all Coinsnap plugins use.
- Invoices carry the plugin name and version, so payments show their source in Coinsnap.
- Issues reported by the WordPress Plugin Check are resolved.

### 1.0.0 — 2026-04-24
- Initial release.
