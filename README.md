# aFinaBuymeacoffee

aFinaBuymeacoffee helps Evolution CMS site owners show Buy Me a Coffee support and membership activity to their site by turning the
service's signed webhooks into [aFina](https://github.com/elcreator/aFina) payment events and a consent-friendly button snippet.

## Features

- Donations, extra purchases, commissions and wishlist payments become aFina `PaymentCaptured` facts, and their refunds `PaymentRefunded`: [Events](docs/events.md).
- Membership and recurring-donation changes arrive as `SupportStatusChanged`: [Events](docs/events.md).
- Test connection for the dashboard's test button, never published as a payment.
- A button snippet that makes no request and sets no cookie before the click: [Button and CSP](docs/button.md).

## Requirements

aFina 0.1.68 or newer, with the payment event contract (`Events\Payments\PaymentEvents`) and the fact queries (`Facts\FactQueries`).
With an older aFina the package registers no webhook handler: the kernel refuses deliveries with 404 (Buy Me a Coffee
retries them for a few hours), the log gets one error naming the missing classes, and the connection health reports
aFina as too old. The button snippet keeps working.

The package itself needs PHP 8.3+ with `ext-json` and Evolution CMS 3.5.9+.

## Install

aFinaBuymeacoffee is a Composer package that you install into an Evolution CMS core next to aFina. Its service
provider registers itself through Laravel package discovery. Run the migrations for its tables:

```sh
cd core
php artisan package:installrequire elcreator/afinabuymeacoffee "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

## Quick start

1. In the EVO manager, open Modules > aFina > Connections > *Add connection* and pick Buy Me a Coffee
   (environment `live`, a short account name such as `main`). The signing secret comes later: the connection stays `pending_auth` until step 3.
   A live connection refuses the dashboard's test button; a `test` connection accepts only that button.
2. Paste the connection's webhook address into your Buy Me a Coffee dashboard under Integrations, Webhooks:
   `https://<your site>/afina/webhooks/<public id of the connection>` (the connection check reports it as
   `webhook_url`).
3. Copy the signing secret from that webhook page into the connection's *Signing secret* with *Edit*.
4. To try the flow, add a second connection with environment `test`. It has its own webhook address and needs its own
   signing secret. Point the dashboard's test button at that address: the event is recorded as a test fact and never
   published. A test that succeeds there does not prove the live connection is set up; the live connection is
   confirmed by its first real event.

## Turning the package off

Set `AFINABUYMEACOFFEE_ENABLED=false` (or `enabled` in the config override file). The package then registers no
connector, no webhook endpoint and no `bmcButton` snippet. Migrations, config and translations stay. The package stores
no personal data of its own, so there are no erasure or export listeners to keep.

Webhooks that arrive while the package is off are not processed and no events are published for them, so they do not
reach consumers after you turn it back on. The package has no event consumer of its own, so there is no lossless
temporary stop: to keep the events, leave it on and pause the consumers that use them. For a staging copy of the site, set `AFINABUYMEACOFFEE_ENABLED=false`.

## Documentation

- [Events for consumers](docs/events.md): event members, fees, memberships, table renames.
- [Button snippet and Content Security Policy](docs/button.md)
- [Configuration reference](docs/configuration.md): every option and where it is set.

## License

GPL-3.0-or-later.
