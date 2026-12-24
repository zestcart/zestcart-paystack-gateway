<p align="center"><a href="https://zestcart.io/product/paystack/?utm_source=github&utm_medium=logo&utm_campaign=paystack-gateway"><img src="https://zestcart.io/wp-content/uploads/2026/11/paystack-gateway-300x300.png" width="96" height="96" alt="ZestCart Paystack"></a></p>

<h1 align="center">ZestCart Paystack</h1>

<p align="center"><b>Take payments with Paystack: cards, bank transfer, USSD and mobile money.</b></p>

<p align="center"><img src="https://img.shields.io/badge/version-1.0.3-ffcc00" alt="Version 1.0.3"> <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4" alt="PHP 8.1+"> <img src="https://img.shields.io/badge/WordPress-6.7%2B-21759b" alt="WordPress 6.7+"> <img src="https://img.shields.io/badge/licence-GPL--2.0--or--later-blue" alt="GPL-2.0-or-later"> <img src="https://img.shields.io/badge/price-free-2ea44f" alt="Free"></p>

<p align="center"><a href="https://zestcart.io/product/paystack/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=paystack-gateway">Product page</a> · <a href="https://zestcart.io/docs/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=paystack-gateway">Docs</a> · <a href="https://zestcart.io/add-ons/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=paystack-gateway">All add-ons</a> · <a href="https://zestcart.io/support/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=paystack-gateway">Support</a></p>

> A free add-on for **[ZestCart](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway)**, the free e-commerce plugin for WordPress with 0% transaction fees. Needs the [ZestCart plugin](https://github.com/zestcart/zestcart) (0.1 or newer) to be installed and active.

Take payments with Paystack across Africa: cards, bank transfer, USSD, mobile money and more, on Paystack’s own payment page. Every payment is verified against the order’s amount and currency before it counts.

## What you get

- **Local ways to pay.** Cards, bank transfer, USSD, mobile money, QR and more. Offer all of them or choose your own list.
- **Hosted payment page.** Card details never touch your store, and no Paystack scripts load on your storefront.
- **Tamper-proof confirmation.** Each payment is verified with Paystack’s API, and its amount and currency are compared with the order.
- **Both signature styles.** Paystack’s new signed webhooks and the legacy style are both supported, with replay protection.
- **Refunds.** Full or partial, from the order screen.
- **Subscriptions.** Reusable card authorisations are saved, and renewals are charged automatically.
- **Test badge.** Shown while a test key is saved.

## Screenshots

![Settings → Payments → Paystack: secret key, webhook signing secret and payment channels.](https://zestcart.io/wp-content/themes/zestcart-io/assets/product-shots/gw-paystack.webp?v=6b13853a)

*Settings → Payments → Paystack: secret key, webhook signing secret and payment channels.*

## How it works

1. Copy your secret key from Paystack (Settings → API Keys & Webhooks).
1. Paste it into Settings → Payments → Paystack and switch the gateway on.
1. Add the webhook URL to Paystack and paste its signing secret.

## Good to know

- Paystack queues refunds rather than settling them instantly.

[Read the guide in the docs →](https://zestcart.io/docs/payments/more-providers/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway)

## Install

1. Install and activate the [ZestCart](https://github.com/zestcart/zestcart) plugin.
2. Download **zestcart-paystack-gateway.zip** from the [latest release](../../releases/latest) or from the [product page](https://zestcart.io/product/paystack/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway).
3. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.

Or install it in one click from **ZestCart → Add-ons** inside your store.

**Requires:** WordPress 6.7+, PHP 8.1+, ZestCart 0.1+.

## Setup and technical details

A free ZestCart add-on: take payments with [Paystack](https://paystack.com). Settings live in **Settings → Payments → Paystack**; no screen of its own.

### What shoppers can pay with

Cards, bank transfer, USSD, mobile money and more, on Paystack's own payment page. Card details never touch the store and the storefront loads no Paystack scripts.

### Setup

1. In Paystack: **Settings → API Keys & Webhooks**. Copy the **Test secret key** (`sk_test_…`) while you set things up; swap in the live key (`sk_live_…`) when you go live.
2. In ZestCart: **Settings → Payments → Paystack**. Paste the key and switch the gateway on.
3. In Paystack: **Settings → API Keys & Webhooks → Webhook URL**. Add:

   ```
   https://your-store.com/wp-json/zestcart/v1/webhooks/paystack
   ```

   Then copy the **webhook signing secret** (`whsec_…`) into the add-on's *Webhook signing secret*.

   Note this is **not** your API secret key — they are two different values.

4. Optional: list the channels to offer under **Payment channels**, e.g. `card,bank_transfer,ussd,mobile_money`. Blank shows everything your account has enabled.

Test and live use the **same API address** at Paystack, so the key alone decides which environment you are on. The payments list shows a *Test* badge while an `sk_test_` key is saved.

### How payment is confirmed

Paystack's own rule is that `data.status === "success"` from the verify call is the source of truth — an HTTP 200 means nothing on its own. So:

- the shopper's return re-verifies the transaction with Paystack's API;
- the webhook re-verifies it too, rather than trusting the event body;
- the **amount and currency are compared against the order** before it is marked paid, so a mismatched or tampered reference cannot settle an order;
- a reference that isn't the one this add-on created for the order is refused.

**Webhook signatures.** Paystack is migrating its signature scheme, so both are accepted:

| Style | Header | Signed string | Secret |
|---|---|---|---|
| New | `Paystack-Signature: t=…,v1=whk_id:sig` | `t` + `.` + body, HMAC-SHA512 | `whsec_…` |
| Legacy | `x-paystack-signature` | body, HMAC-SHA512 | API secret key (`sk_…`) |

The new style allows a 5-minute clock tolerance to limit replay. If a webhook carries the new header, only the new scheme is checked — it never falls back to the weaker legacy check.

### Refunds and subscriptions

- **Refunds** go through Paystack's refund API, partial or full, from the order screen. Paystack queues refunds for processing rather than settling them instantly.
- **Subscriptions**: a card can only be charged again when Paystack marks the authorization `reusable`, and a stored authorization is **bound to the email that created it**. This add-on therefore saves both the authorization code and that original email, and sends the saved email on every renewal. If Paystack doesn't mark the payment reusable, the order gets a note and renewals fall back to ZestCart's payment-link email.

### Files

- `src/class-paystack-gateway.php`: the gateway — initialise, return, webhook, refund, renewals.
- `src/bootstrap.php`: registers it with `zestcart_payment_gateways`.
- `zestcart.json`: the add-on manifest (version checks, permissions, crash protection).

Requires ZestCart 0.1, PHP 8.1 and WordPress 6.7.

## Changelog

### 1.0.3

- Works with ZestCart 0.1.16, which renames its database tables to {prefix}zestcart_…; table names now come from ZestCart (older ZestCart versions still work).

### 1.0.2

- Paystack is now offered only when the store currency is one Paystack charges in (NGN, GHS, ZAR, KES, USD), instead of failing after the order is placed.

### 1.0.1

- French, Spanish, Russian and Arabic translations.

### 1.0.0

- First release.

## Support

Questions or a bug? Open an [issue](../../issues) or ask on [zestcart.io/support](https://zestcart.io/support/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway). Guides for every feature are in the [ZestCart docs](https://zestcart.io/docs/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway).

## More from ZestCart

- [ZestCart](https://github.com/zestcart/zestcart): the free e-commerce plugin for WordPress
- [Free and paid add-ons](https://zestcart.io/add-ons/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway): payments, shipping, marketing, bookings, subscriptions and more
- [Themes](https://zestcart.io/themes/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway): store themes built for ZestCart
- [ZestCart One](https://zestcart.io/one/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway): a complete store and website on your own hosting, no WordPress needed

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE). © ZestCart, [zestcart.io](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=paystack-gateway).
