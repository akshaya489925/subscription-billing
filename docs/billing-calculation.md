# Billing calculation

`BillingCalculationService::calculate()` takes a trusted merchant ID, subscription ID, and the exact cycle start and exclusive end. Pass the merchant ID from authorized context. The service reads historical pricing snapshots and returns an INR breakdown. It does not create invoices or update usage summaries.

```php
$result = app(\App\Services\BillingCalculationService::class)->calculate(
    $merchantId,
    $subscriptionId,
    \Carbon\CarbonImmutable::parse('2026-06-01T00:00:00Z'),
    \Carbon\CarbonImmutable::parse('2026-07-01T00:00:00Z'),
);
```

The result includes merchant, customer and subscription IDs, cycle dates, one entry per pricing period, and totals for usage, base charges, overage and the overall amount. Dates are returned as UTC timestamps with microseconds. Unit counts, allowances, prices and calculated amounts are returned as decimal strings so consumers can preserve their precision. The service uses the existing Brick Math library for exact arithmetic. [Brick Math](https://github.com/brick/math)

## Periods and calculation

- Cycles and pricing periods are half-open UTC intervals. Billing begins at the later of the cycle start and subscription start. It ends at the earlier of the cycle end and cancellation instant. An event exactly at a plan change belongs to the successor period.
- Each period must belong to the requested cycle. The history must cover the billable interval exactly, with no gaps or overlaps. A legacy record without cycle metadata is accepted when its effective interval provides valid coverage of an ordinary calendar cycle. A shortened transition cycle requires recorded bounds.
- The proration denominator is the elapsed duration of the nominal UTC month or year, including February and leap years. A monthly-to-yearly transition on March 1 starts billing on March 1 and ends the following January 1. Its denominator is the full nominal January-to-January year. Partial days use elapsed microseconds.
- Each plan period uses only its own pricing snapshot and usage. Unused allowance expires at the end of the period. Current catalog prices have no effect on previously captured rates.

| Quantity | Formula |
| --- | --- |
| Prorated base | Snapshot base price × active microseconds ÷ nominal cycle microseconds |
| Prorated allowance | Snapshot included units × active microseconds ÷ nominal cycle microseconds |
| Overage units | Maximum of zero and actual period units minus rounded prorated allowance |
| Overage amount | Overage units × snapshot overage rate |
| Period total | Rounded prorated base plus rounded overage amount |
| Cycle total | Sum of rounded period base amounts plus sum of rounded period overage amounts |

The prorated allowance rounds half-up to six decimal places. Overage units keep that same six-place scale. Each period's base and overage charges independently round half-up to two decimal places before they are added. The final amount uses those rounded charges, so the period totals reconcile exactly. Negative inputs are invalid. There is no tax or credit calculation in this phase.

## Final calculation readiness

Calculation is available at the exclusive billable end plus the configured late-arrival window, currently 72 hours. A cancellation can therefore be billed before the original cycle end once its own late window closes. New ingestion rechecks the event's eligibility after acquiring its customer lock, so time spent waiting on that lock cannot extend the grace window.

The service takes the customer lock before reading pricing and usage. On MariaDB and MySQL the exclusive lock coordinates with ingestion and summary publication. For the requested subscription and UTC dates, the service verifies the count and unit sum in each daily summary against the matching raw events. It also confirms that those events fall inside their recorded pricing segment and UTC date. A verified summary provides the units charged. A missing summary with raw events, a mismatched summary, or a summary without retained source data raises `BillingUsageNotReady`. A bucket with neither raw events nor a summary represents zero usage.

If the service reports missing or stale data, run `php artisan usage:aggregate --merchant=ID --date=YYYY-MM-DD` for the affected date and wait for the job to finish before retrying. Verification scans the indexed raw usage for one subscription cycle. A future source-retention policy or billing job will need a durable way to verify freshness if it removes those raw events. A future invoice writer must also validate its column limits. The calculation can return exact values larger than the invoice table can store.

## Verified examples

| Scenario | Base amount | Overage | Total |
| --- | ---: | ---: | ---: |
| Full June cycle at INR 100.00 with 100 units included and 99 used | 100.00 | 0.00 | 100.00 |
| Leap-year February starts Feb 15 on an INR 290.00 plan. 15 of 29 days are active. | 150.00 | 0.00 | 150.00 |
| Ordinary February starts Feb 15 on the same plan. 14 of 28 days are active. | 145.00 | 0.00 | 145.00 |
| Yearly plan at INR 3,660.00 starts July 1 in a leap year. 184 of 366 days are active. | 1,840.00 | 0.00 | 1,840.00 |
| June subscription at INR 3,000.00 ends at June 2 noon, with 300 units included, 17 used and INR 0.50 per extra unit | 150.00 | 1.00 | 151.00 |

The same-day change test starts with an INR 3,000.00 plan on June 1, upgrades at midnight on June 16, and downgrades at noon using an INR 3,300.00 snapshot. Each segment gets its own prorated allowance.

| June segment | Prorated allowance | Usage | Rounded base | Rounded overage | Line total |
| --- | ---: | ---: | ---: | ---: | ---: |
| June 1 through June 16 at 00:00 | 150.000000 | 154 | 1,500.00 | 2.00 | 1,502.00 |
| June 16 from 00:00 through 12:00 | 10.000000 | 12 | 100.00 | 0.50 | 100.50 |
| June 16 at 12:00 through July 1 at 00:00 | 145.000000 | 140 | 1,595.00 | 0.00 | 1,595.00 |
| **Total** | | **306** | **3,195.00** | **2.50** | **3,197.50** |
