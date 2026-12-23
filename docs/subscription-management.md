# Subscription management

Open **Subscriptions** in a merchant workspace to list and view subscriptions. Merchant Admins can create, change, or cancel subscriptions for customers in their assigned merchant. Super Admins can view subscriptions for a selected active merchant. The customer-facing application has no login in this phase.

## Dates and snapshots

- Creation takes effect at the server's current UTC instant. Monthly cycles use the first day of the UTC month. Yearly cycles use January 1. A mid-cycle subscription starts at its actual creation time and records the nominal calendar cycle bounds separately.
- All intervals are half-open. The previous pricing period ends at the exact instant the new one starts. A change at the same instant as the last period start is rejected to avoid a zero-length interval. Period timestamps preserve microseconds.
- A change to a plan with the same frequency as the current **pricing snapshot** takes effect immediately. It closes the open period and captures a new snapshot while keeping the current cycle bounds. A change to another frequency is scheduled for the current cycle end.
- A renewed cycle starts at the previous cycle end. Its end is the next calendar boundary for the new frequency. For example, a monthly-to-yearly change on March 1 creates a transition cycle from March 1 through January 1. The nominal full yearly interval starts January 1 of the prior year. Future proration must use that nominal interval for the denominator and the transition cycle for the billable portion.
- Each new pricing period records the plan name, price, allowance, overage rate, billing frequency, effective timestamps, and the cycle it belongs to. Earlier periods are preserved. Older periods written before cycle bounds were added can have null bounds. The migration leaves those historical rows intact.

## Scheduled changes and cancellation

Frequency change requests are retained with their requested plan name, requested frequency, effective boundary and outcome. A request to change to the same pending target is idempotent. A different confirmed request supersedes the pending change. At renewal the service uses the current catalog price. If the target is inactive or its frequency changed after confirmation, the request is marked skipped and the active current plan can renew. A subscription expires at the boundary when the merchant or customer is inactive, or when neither the current plan nor the scheduled replacement is eligible.

Cancellation takes effect immediately and closes the active pricing period at the cancellation timestamp. It clears a pending change, retains pricing, usage and billing data, and frees the customer's active subscription slot. Cancellation exactly at a boundary stops renewal if the boundary has yet to be processed. A subscription whose elapsed cycle cannot renew expires at that cycle boundary. A later billing phase must settle usage accrued before cancellation or expiry.

## Running rollover

Run the local scheduler and a queue worker while demonstrating boundary changes.

```sh
php artisan schedule:work
php artisan queue:work --timeout=300
```

To process subscriptions that are already due, run:

```sh
php artisan invoices:generate
```

In deployment, configure Laravel's scheduler to run every minute. Invoice jobs process eligible cycles after the late-arrival window and renew only after the invoice is sealed. They record each successor at its effective boundary, including after delayed processing. List and detail reads leave subscription state alone. Once the prior cycle ends, plan changes wait for renewal. See [Invoice generation and renewal](invoice-generation.md) for the scheduling and queue workflow. [Laravel task scheduling](https://laravel.com/docs/12.x/scheduling)

The catalog currently retains the latest plan values. If a rollover runs late and a plan price or eligibility changed after the effective boundary, the worker can only use the values available at processing time. Versioned catalog terms would let a future implementation recover the exact prior values for a missed boundary. The [usage API](usage-api.md) rejects events beyond an unprocessed cycle boundary. Retry after invoice generation renews the cycle, subject to the existing event age limit.

## Integrity

Creation, plan changes, cancellation and renewal run in transactions. Operations lock the customer before acquiring an exclusive subscription lock, and the database's generated unique key independently limits each customer to one active subscription. The service locks the current period and checks for overlaps when opening or closing a period. The database also limits one open period and one scheduled frequency change per subscription. Composite foreign keys protect merchant, plan and subscription ownership. These checks work together with route scopes and policies. [Laravel pessimistic locking](https://laravel.com/docs/12.x/queries#pessimistic-locking)
