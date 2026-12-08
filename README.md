# aFinaBuymeacoffee

Buy Me a Coffee support and membership notifications for Evolution CMS, built on the aFina integration kernel.

## Requirements

aFina with the payment event contract (`Events\Payments\PaymentEvents`) and the fact queries (`Facts\FactQueries`).
With an older aFina the package registers no webhook handler: the kernel refuses deliveries with 404 (Buy Me a Coffee
retries them for a few hours), the log gets one error naming the missing classes, and the connection health reports
aFina as too old. The button snippet keeps working.

The package itself needs PHP 8.3+ with `ext-json` and Evolution CMS 3.5.9+.

## Install

aFinaBuymeacoffee is a Composer package that you install into an Evolution CMS core next to aFina. Its service
provider registers itself through Laravel package discovery. Run the migrations for its tables:

```sh
cd core
composer require elcreator/afinabuymeacoffee
php artisan migrate
```

## Quick start

1. In the EVO manager, open Modules > aFina > Connections > *Add connection* and pick Buy Me a Coffee
   (environment `live`). Leave the signing secret empty for now: the connection stays `pending_auth` until step 3.
   A live connection refuses the dashboard's test button; a `test` connection accepts only that button.
2. Paste the connection's webhook address into your Buy Me a Coffee dashboard under Integrations, Webhooks:
   `https://<your site>/afina/webhooks/<public id of the connection>` (the connection check reports it as
   `webhook_url`).
3. Copy the signing secret from that webhook page into the connection's *Signing secret* with *Edit*.
4. To try the flow, add a second connection with environment `test`. It has its own webhook address and needs its own
   signing secret. Point the dashboard's test button at that address: the event is recorded as a test fact and never
   published. A test that succeeds there does not prove the live connection is set up; the live connection is
   confirmed by its first real event.

## Events for consumers

Each one-time payment (donation, extra purchase, commission order, wishlist payment) becomes a canonical fact and a
`PaymentCaptured`; its refund becomes a separate fact and a `PaymentRefunded`. Both follow aFina's payment event
contract v1 (see aFina's README, "Payment events"), so read them with `PaymentFact::fromEvent()` like any other
source's payments.

| Member | Value |
| --- | --- |
| `source`, `provider` | `buymeacoffee` |
| entity, `provider_ref` | `payment`, `<family>:<id>:captured` or `<family>:<id>:refunded`, e.g. `donation:98765:captured` |
| `amount_minor`, `currency` | Exactly as Buy Me a Coffee sent them, never converted. |
| `ledger_kind` | `final`, for the refund too (the kind of its capture). |
| `environment` | `live`. Events from the dashboard's test button are recorded as test facts and never published. |
| `allocations` | Always empty: the money pays no shop order. |
| `fees` | `PaymentCaptured`: Buy Me a Coffee's `application_fee` as one `platform` fee, only when the payment is in USD and the fee is readable and not above the amount; otherwise empty, because the fee currency is not stated for other currencies. `PaymentRefunded`: always empty, since Buy Me a Coffee reports no fee for the refund itself. |
| `fact_id` | The canonical fact of this money movement. |
| `refund_of` | `PaymentRefunded` only: `provider_ref` of the capture, and its `fact_id` when the capture was recorded first. |
| `extras` | `family` (`donation`, `extra_purchase`, `commission_order` or `wishlist_payment`), the opaque `supporter_id` when sent, and for an extra purchase `items`: a list of `{id, quantity}`. |

No supporter name, email, note or answer is ever part of an event. Memberships and recurring donations publish no
payment event (Buy Me a Coffee sends none for a renewal): their state changes come as `SupportStatusChanged` with
`subscription_id`, `kind`, `status`, `previous_status`, `level_id`, `level_name`, `duration_type`,
`current_period_end` and a `revision`, live only as well.

The package keeps its own state in `bmc_subscriptions` and `bmc_activity` (named `afina_bmc_*` before; a migration
renames them with their rows). If a table exists under both names, the empty one is dropped; if both hold rows, the
migration stops without changing anything and names both tables, so you can keep the right rows and run it again.

## Button snippet

```
[[bmcButton? &slug=`your-page` &text=`Support me` &color=`#FFDD00`]]
```

Defaults come from `cms.settings.aFinaBuymeacoffee.button` (`slug`, `text`, `color`); snippet parameters override them.
Optional `&nonce=` is copied onto the inline loader script for a CSP that uses nonces.
The snippet needs no aFina connection.

- Without JavaScript the button is a plain link to `https://www.buymeacoffee.com/<slug>`. An invalid slug renders nothing.
- Before the visitor clicks, the page makes no request to any `*.buymeacoffee.com` host and sets no cookie.
- A click loads the Buy Me a Coffee widget script once. Dispatching a `bmc:consent` event on `document` (for example from
  a consent banner) loads it as well. If the script cannot be loaded, the link opens in a new tab.
- The loader is a few lines of inline script; no third-party code is bundled.

## Content Security Policy

The page itself needs only the inline loader: allow it with a nonce (`&nonce=`) or a hash of the script. Before a click
nothing else is required. Once the widget is loaded it needs, at least:

```
script-src  https://cdnjs.buymeacoffee.com
frame-src   https://www.buymeacoffee.com
connect-src https://*.buymeacoffee.com
img-src     https://*.buymeacoffee.com
style-src   'unsafe-inline'
```

The widget is third-party code and may change; check your browser console for further violations and allow only what it reports.

## License

GPL-3.0-or-later.
