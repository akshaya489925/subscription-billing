# Invoice generation and renewal

## Run the workflow

Run a worker and scheduler in separate terminals for local development.

```sh
php artisan queue:work --timeout=300
php artisan schedule:work
```

The scheduler runs invoice discovery every minute in UTC. Laravel's shared-cache scheduler locks suppress overlapping dispatch. Jobs use the configured queue connection. The default database queue uses the existing queue tables. `INVOICE_DISPATCH_CHUNK_SIZE` defaults to 100 subscriptions. Each subscription job processes up to 12 eligible cycles oldest first. Later scheduler runs continue longer backlogs. [Laravel queues](https://laravel.com/docs/12.x/queues) · [Laravel scheduler](https://laravel.com/docs/12.x/scheduling)

A trusted console operator can dispatch work for all due subscriptions, a merchant, or one subscription within a merchant.

```sh
php artisan invoices:generate
php artisan invoices:generate --merchant=1
php artisan invoices:generate --merchant=1 --subscription=42
```

The legacy `subscriptions:rollover` command also dispatches invoice jobs. An authorized Merchant Admin or Super Admin can use **Generate completed invoices** from the subscription details page. The web action verifies both the merchant and subscription and uses the same queue. Invoices are available through the tenant-scoped **Invoices** screen, with generated-date, customer and status filters and a printable view.

## Finalization and idempotency

1. A normal cycle becomes eligible at its exclusive UTC end plus the 72-hour late-arrival window. Cancellation closes the billable interval at its effective instant, so a partial cancellation cycle can become eligible before its nominal end. Cancelling an overdue subscription before its invoice prevents renewal and takes effect at the ended cycle boundary.
2. The worker calculates from the historical pricing periods and published daily summaries. If eligible dates have missing or stale summaries, it rolls back that attempt and runs the existing daily aggregation service for those dates. Aggregation acquires its merchant/date lock before customer locks. Invoice finalization never acquires those date locks while holding the customer lock.
3. Finalization takes the merchant, customer and subscription locks in that order. It rechecks the invoice key and verifies usage using the billing calculator under the customer lock. Ingestion and aggregation publication coordinate on that same customer row. An unverifiable or orphaned summary stops issuance.
4. The service writes the header, line items and billing party snapshots, seals the invoice, and advances an active current cycle in **one transaction**. A failure in any step rolls back the invoice and renewal. Aggregation that already completed is safe to retain and reuse on retry.
5. Invoice numbers are deterministic within a merchant. For example, `INV-42-20260601` identifies subscription 42 and its cycle starting June 1, 2026. The database enforces a unique invoice for the subscription and both cycle bounds and a unique invoice number per merchant. A replay returns the sealed invoice. The workspace exposes sealed invoices only. The model and database guards reject edits and deletes, and the database rejects extra line items once sealed.

The invoice stores INR amounts as decimals and retains the billing names and emails at issuance and each line's original and prorated terms. Legacy invoices are sealed by the migration. Where historic billing identities or original line terms were never stored, a legacy printout falls back to the available current party labels and omits unavailable original terms. Invoice storage limits are validated before committing. Currency conversion, tax, adjustments and settlement are outside this workflow.

## Renewal, missed cycles and failures

Renewal begins at the previous cycle end after its invoice is sealed. The successor uses the next UTC calendar boundary of its frequency. The scheduled frequency change applies at that boundary if its target plan is still active and has the confirmed frequency. Otherwise the current eligible plan renews. An inactive merchant or customer, or no eligible plan, ends the subscription after the prior cycle is billed. A cancelled subscription can receive its final invoice but never renews.

The worker can finish older uninvoiced cycles already recorded in pricing history, as well as cycles that accumulated while the subscription pointer waited for billing. It generates one invoice per cycle, with a separate transaction per cycle. Legacy historical periods that lack unambiguous cycle bounds require review. Renewal snapshots then-available catalog values. A missed historical catalog price cannot be reconstructed if someone edited it before a delayed rollover.

Because renewal waits for invoicing, the successor period remains unavailable to ingestion while the preceding cycle is in its late-arrival window or waiting on the queue. The existing API rejects events beyond an unprocessed cycle boundary. Clients may retry when the successor exists, but their events still have the existing 72-hour age limit. Queue delays can therefore make early events in the successor cycle too old. Continuous collection across this interval would require a separate provisional-period or buffering design.

A job has four attempts, backoffs of 60, 180 and 300 seconds, and a 300-second timeout. The queue reservation must exceed 300 seconds. Database and Redis defaults are 360 seconds. Queue uniqueness limits duplicate dispatches. Transaction locks and unique keys enforce correctness independently of the cache lock.

Inspect `php artisan queue:failed` and the application log for the affected merchant and subscription. Reconcile missing raw usage, corrupt pricing periods or invoice storage overflow before retrying with `php artisan queue:retry <uuid>` or dispatching the tenant/subscription again. An already sealed invoice remains unchanged. Application database accounts need trigger privileges for the migration. Schema administrators remain responsible for restricting DDL and bulk maintenance access.
