# Daily usage aggregation

## Run it locally

Use a database queue worker and a scheduler in separate terminals.

```sh
php artisan queue:work --timeout=300
php artisan schedule:work
```

The default `QUEUE_CONNECTION=database` uses the existing `jobs` and `failed_jobs` tables. For deployment, run Laravel's scheduler once per minute and keep a supervised queue worker running. Set `QUEUE_CONNECTION=redis` and configure the existing Redis queue connection to move the same jobs to Redis. The default database and Redis retry reservations are 360 seconds. Keep any override greater than the job's 300-second timeout. Laravel process timeouts require PCNTL, which is typically unavailable in Windows PHP. Keep a worker supervisor or equivalent process monitoring in production. [Laravel queues](https://laravel.com/docs/12.x/queues)

### Dispatch and retry

```sh
php artisan usage:aggregate
php artisan usage:aggregate --date=2026-12-17
php artisan usage:aggregate --merchant=1 --date=2026-12-17
php artisan usage:aggregate --reconcile
php artisan usage:aggregate --reconcile --merchant=1 --date=2026-12-17
```

Without a date, a regular dispatch uses yesterday in UTC. Without a merchant, it finds only merchants that have events for that date. An explicit merchant/date can be reprocessed even when its raw event set is empty. The command schedules work on the configured queue. Inspect failed jobs with `php artisan queue:failed` and retry a specific failed job with `php artisan queue:retry <uuid>`.

The scheduler dispatches yesterday's scopes at 00:10 UTC and reconciles closed dates at minute 40 of every hour. Reconciliation compares the published source count to the current committed raw count for the closed UTC dates covered by the 72-hour acceptance window, including one preceding day to catch input accepted just before its cutoff. It requeues scopes with changed counts, including late commits with IDs below an earlier scan's upper bound. To recover beyond this window, dispatch the affected date manually. Today's data can also be aggregated manually. Both scheduled commands use Laravel scheduler locks. Use a shared cache across scheduler instances and queue dispatchers. [Laravel task scheduling](https://laravel.com/docs/12.x/scheduling)

The job has four attempts and delays of 30, 120 and 300 seconds. The cache-backed unique job key reduces redundant dispatches for the same merchant and date. An exclusive database lock provides correctness even if the cache is unavailable to another worker or a duplicate job is already in the queue. A terminal failure records the merchant/date in the application log and is handled by Laravel's failed-job store.

## Aggregation and publication

- One job owns one merchant and UTC usage date. It takes a lock on that scope before reading the source. That lock serializes fresh calculations for the same scope while allowing other scopes to be processed separately.
- The job captures the largest visible event ID and scans only that range using `chunkById`. The configurable default is 5,000 events per read, via `USAGE_AGGREGATION_CHUNK_SIZE`. The query projects IDs and units and uses the tenant/date/ID seek path.
- Each chunk contributes to a staging row per subscription period. The source keys and existing composite foreign keys fix the period's merchant, customer and subscription. A period shared across chunks accumulates its totals in staging, including both unit sum and event count. Two periods on the same date have separate keys.
- The publisher verifies the captured event range when the scan completes. It upserts absolute totals by subscription period and date and skips unchanged summary rows. The scan, staging, publishing and scope count update all use one transaction. A rollback restores the previous publication and clears the attempt's partial data. A moved scope is always recalculated before a retry can publish.
- A finalized invoice in any status, including void, freezes that subscription's summary buckets on dates intersecting its invoice interval. Other subscriptions can still publish for the same date. The check takes a shared customer lock and a current invoice read before writing. A future finalizer must use the same customer lock exclusively and coordinate with aggregation freshness before issuing the invoice. It must acquire a scope lock before customer locks if it participates in both. Daily aggregation leaves invoice and raw usage rows intact.

A published result represents its captured event range. Usage accepted after that snapshot is included on a later reconciliation. Direct ingestion performs no aggregation dispatch and remains independent of the worker.

## Indexes, cost, and consumers

The raw `(usage_date, merchant_id, id)` index replaces the earlier date/ID index. It covers the per-date counts used by the dispatcher, and lets each merchant/date scan seek by ID without scanning other tenants. The existing dashboard-oriented `(merchant_id, usage_date, customer_id)` summary index and the unique period/date summary key are retained.

Application memory is bounded by the configured read chunk and publication batch size. Staging grows with the number of distinct period buckets in the merchant/day and is cleared at commit. The long-running transaction keeps its snapshot and locks until publication. Large merchant/day scopes can therefore increase database undo usage, lock wait time, and retry cost. Profile representative tenant skew and scheduler discovery before choosing larger chunks or timeouts. The service reports integer overflow and retains the previous publication if a total would exceed the signed 64-bit representation used by the existing model. Raw usage should remain immutable and available for dates eligible for reprocessing. A falling raw count is treated as an incomplete source once a scope has been published.

A future billing job can sum the period/date summaries across its cycle and reconcile cutoff-day usage before finalizing. A future dashboard can group by merchant, date, and customer without scanning the raw event volume. Freshness is available in `usage_aggregation_scopes.completed_at` and `source_event_count`. No five-million-row benchmark has been run.
