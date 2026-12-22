# Billing database design

## What this phase implements

A single InnoDB database stores all merchants. Laravel identifies each tenant by `merchant_id`. The nine business tables enforce tenant ownership, unique usage requests, unique invoice cycles, and retention of referenced billing history. Eloquent supplies typed relationships, explicit `forMerchant($merchantId)` scopes on tenant-owned child tables, immutable datetime casts, and fixed-scale decimal strings. Jobs and HTTP handlers will supply the tenant explicitly.

```mermaid
erDiagram
    MERCHANTS ||--o{ PLANS : defines
    MERCHANTS ||--o{ CUSTOMERS : owns
    MERCHANTS ||--o{ SUBSCRIPTIONS : owns
    CUSTOMERS ||--o{ SUBSCRIPTIONS : holds
    PLANS ||--o{ SUBSCRIPTIONS : current_plan
    SUBSCRIPTIONS ||--o{ SUBSCRIPTION_PERIODS : segments
    PLANS ||--o{ SUBSCRIPTION_PERIODS : snapshot_source
    SUBSCRIPTION_PERIODS ||--o{ USAGE_EVENTS : receives
    SUBSCRIPTION_PERIODS ||--o{ DAILY_USAGE_SUMMARIES : aggregates
    SUBSCRIPTIONS ||--o{ INVOICES : billed_for
    INVOICES ||--o{ INVOICE_ITEMS : contains
    SUBSCRIPTION_PERIODS ||--o{ INVOICE_ITEMS : priced_against
```

The catalog lives in `plans`. The current subscription points to its plan, while each period stores the plan name, price, cycle, included units and overage rate in effect for that interval. An invoice captures totals for a subscription and cycle. Each item captures the intersection of one period with that invoice's cycle and stores the allowance, usage, rate and charges used at issuance.

## Tenant isolation and history

- A subscription's composite foreign keys require its customer and plan to belong to the same merchant. A period uses its own `merchant_id` to tie both its subscription and plan to that tenant.
- Usage, daily summaries and invoices copy the tenant and customer IDs for direct filtering. Composite foreign keys match those IDs to the subscription. Usage and summaries also prove their period belongs to that subscription. Items carry `subscription_id` so both their invoice and period must belong to the same subscription. These fields are deliberate redundancies checked by the database.
- Foreign keys restrict deletion. Deactivate merchants, customers and plans when they have history. The usage model rejects instance updates and deletes. The period model permits closing an open period and rejects changes to its snapshot and deletion. Eloquent builder updates, raw SQL and database administrators can bypass these model guards. Writer services must use append-only operations for usage and preserve issued invoice amounts and closed periods.
- The generated `active_customer_id` is unique and is populated only for active subscriptions. Since customer IDs are globally unique, the database permits one active subscription per customer and retains any number of closed subscriptions.
- Period starts are unique per subscription. A nullable generated key also limits each subscription to one open period. These constraints still allow overlapping finite intervals. A future subscription writer must lock the subscription row in a transaction, check overlaps with `existing.start < proposed.end AND (existing.end IS NULL OR existing.end > proposed.start)` (omit the first comparison for an open proposal), validate positive interval duration, close the current period, and insert its successor. For creating or replacing an active subscription, lock the customer row first and keep a consistent lock order. The unique constraint still handles races.
- Future request handlers must authorize the tenant before applying its scope. They must derive tenant IDs and foreign IDs from trusted associations, validate nonnegative prices, positive usage, coherent states, and applicable timestamps. A composite foreign key checks ownership rather than whether usage occurred within the matched period.

## Indexes and idempotency

| Table | Keys and access paths |
| --- | --- |
| Merchants, customers, plans | Unique merchant email, customer email per merchant and plan name per merchant. Plans index `(merchant_id, is_active)` for the active catalog. The explicit parent keys on merchant and ID support composite foreign keys. |
| Subscriptions | `(merchant_id, status)` for tenant administration and `(status, cycle_end_at)` for due work. The active-customer key protects the active slot. |
| Periods | `(subscription_id, effective_from, effective_to)` supports overlap checks and timestamp lookups. Unique start and open keys enforce separate write invariants. |
| Usage events | `(merchant_id, event_id)` gives tenant-wide idempotency. `(merchant_id, usage_date, customer_id)` serves tenant-scoped date scans. `(subscription_period_id, usage_date)` serves a period's daily rollup. `(usage_date, id)` supports an all-tenant worker scanning one UTC day in ID order. The remaining two secondary indexes support composite foreign keys. |
| Daily summaries | Unique `(subscription_period_id, usage_date)` supports absolute-total upserts and separates two plan segments sharing a day. The tenant/date/customer index serves dashboard date ranges. |
| Invoices and items | Invoices have unique `(subscription_id, cycle_start_at, cycle_end_at)` and `(merchant_id, invoice_number)`. History indexes order tenant and tenant/customer invoices by generation time. Items have a unique invoice/period pair and indexes for their composite foreign keys. |

The future usage endpoint will accept case-sensitive event IDs of 1–100 visible ASCII characters, excluding spaces, and derive the UTC usage date from `occurred_at`. Treat a duplicate key as a replay only after checking that the saved event represents the same payload. A reused key with different details is a conflict. In MySQL and MariaDB the binary collation distinguishes case. Rejecting whitespace also avoids relying on trailing-space comparisons. Bulk ingestion must supply UTC `created_at`.

A future invoice job will create the header and its items in one transaction. On a duplicate cycle key it should load the already issued invoice. Any collision on invoice number for a different cycle is a separate conflict. The number allocator must reserve numbers safely within a merchant.

## Operating at five million or more events

The number of raw rows alone does not predict throughput. Capacity depends on peak write rate, tenant skew, row and index sizes, storage latency, and what fits in the buffer pool. Use append-heavy inserts and compact bigint primary keys. Keep reporting on daily summaries and review the raw-table indexes against real access patterns. Composite foreign keys protect write integrity and add index maintenance, so measure their cost alongside latency, lock waits and buffer-pool hit rate. This phase includes no throughput benchmark.

Future aggregation should use bounded `chunkById` batches over a stable day or period/date range. Selecting small ranges and grouping `SUM(units)` and `COUNT(*)` in SQL avoids hydrating the raw event set into reports. A chunk that splits a period/day cannot upsert its subtotal as a full daily total. Recompute the full bucket per touched key or sum all chunk results for that bucket before publishing its absolute total. Upsert those totals by period/date under a per-bucket lock or use a freshness check that prevents an older overlapping job from replacing a newer result. Retry the same work safely. Reconcile recent days for late arrivals and transactions whose IDs became visible after a scan passed them. Close an invoice only after its usage cutoff and reconciliation policy are satisfied.

Future load testing should model large and small tenants, duplicate deliveries, late events and overlapping workers. Use `EXPLAIN` on actual date and period queries, and track ingest latency, summary lag, query time and index growth. Start with indexed hot data and move older finalized data to an auditable archive if retention costs warrant it. Archive in keyset batches, verify counts and totals before removing hot rows, and retain an idempotency ledger for the supported replay window.

Monthly range partitioning on `usage_date` would simplify time-based retention. MySQL and MariaDB require the partitioning column to be present in the primary key and the kind of unique indexes this schema uses. Adding the date to the usage idempotency key would allow the same merchant/event ID on separate dates. Partitioned InnoDB tables also cannot have or be referenced by foreign keys. Keep this table unpartitioned initially. Revisit partitioning only with a separate unpartitioned deduplication ledger and a deliberate plan for replacing and auditing FK checks on the partitioned event store. [MySQL partition key rules](https://dev.mysql.com/doc/refman/8.4/en/partitioning-overview.html) · [MySQL InnoDB limitations](https://dev.mysql.com/doc/refman/8.4/en/partitioning-limitations-storage-engines.html) · [MariaDB partitioning limitations](https://mariadb.com/docs/server/server-usage/partitioning-tables/partitioning-limitations)

## Billing assumptions for the next phase

- The Laravel MySQL and MariaDB connections set the session timezone to UTC. Future writers must also normalize incoming timestamps to UTC before storing them. Cycles are half-open intervals, from the first day of a month to the first day of the next month, or January 1 to January 1 of the next year. A mid-cycle subscription starts within the calendar cycle. Usage at a boundary belongs to the period starting at that instant.
- Same-frequency upgrades and downgrades take effect immediately without resetting the calendar cycle. At a cycle boundary, create a new snapshot from the then-current catalog for the continuing plan, or from the scheduled replacement plan. Updating the catalog does not rewrite already effective snapshots. Frequency changes take effect at the end of the current cycle and align the next cycle to the new frequency's calendar. The schema stores applied periods. A durable mechanism for pending changes still needs to be chosen.
- INR is the demonstration currency. Prorate base price and included units by the active duration of the segment divided by the full cycle duration, using UTC elapsed time and decimal arithmetic. Each segment uses its own snapshot and allowance. Unused allowance expires with the segment. Evening changes can split the same UTC date across two daily summaries.
- Quantize each segment's prorated allowance to six decimals using half-up rounding and floor overage at zero. Use fixed-scale decimal arithmetic for all charges. Round each segment's prorated base and overage charges separately to two decimals using half-up rounding, then sum those rounded charges into the invoice totals. Store the intermediates used on the invoice item. Integer casts require counts to fit signed 64-bit PHP integers. Future validation must also bound segment allowances and overage to the 14 integer digits available in `DECIMAL(20,6)` and amounts to their declared precision.
- The upcoming transaction workflow must consistently resolve the effective snapshot for events around plan and cycle boundaries. Invoice triggers, the late-arrival grace period, archive retention and scheduled-change storage are open decisions. If usage is accepted after invoice finalization, define an adjustment policy before allowing it to affect financial records. This phase leaves queue, API, caching and billing calculations to subsequent work.
