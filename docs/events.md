# Events for consumers

Each one-time payment (donation, extra purchase, commission order, wishlist payment) becomes a canonical fact and a
`PaymentCaptured`; its refund becomes a separate fact and a `PaymentRefunded`. Both follow aFina's payment event
contract v1 (see aFina's payment events documentation), so read them with `PaymentFact::fromEvent()` like any other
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
