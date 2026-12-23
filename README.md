# Subscription Billing and Usage Metering

The Laravel application has a merchant-scoped billing schema, session sign-in, a Sanctum-protected usage API, queued daily usage summaries, and automated invoices with renewal. Its admin workspace supports merchants, plans, customers, subscriptions with mid-cycle plan changes, usage history, and printable invoices. A merchant dashboard endpoint provides usage and revenue analytics as JSON.

After signing in at `/login`, a Super Admin can open **Merchants** and select a merchant to manage its plans, customers, and subscriptions. A Merchant Admin can view their merchant and manage its records from the sidebar. Deactivation preserves existing records and plan edits preserve previously captured subscription prices.

- [Authentication and tenancy](docs/authentication-and-tenancy.md) covers local demo accounts, routes, policy checks, and token commands.
- [Billing database design](docs/database-design.md) covers the schema, indexes, and billing assumptions.
- [Subscription management](docs/subscription-management.md) covers UTC cycles, plan changes, cancellation, and how to run rollover.
- [Usage ingestion API](docs/usage-api.md) covers authentication, the request format, idempotency, late arrivals, and rate limits.
- [Daily usage aggregation](docs/usage-aggregation.md) covers the worker, scheduler, manual reprocessing, and summary consistency.
- [Billing calculation](docs/billing-calculation.md) covers historical rates, proration, rounding, and usage readiness.
- [Invoice generation and renewal](docs/invoice-generation.md) covers the scheduler, worker, manual dispatch, and failure recovery.

## Plan and pricing cache

The new-subscription and change-plan forms share a cached list of active plans for each merchant. The list includes the billing cycle, base price, included units, and overage rate. Laravel stores it under `merchant:{merchantId}:plans:active` with the application's configured cache prefix. Set `PLAN_CACHE_TTL` in seconds to change the default expiry of 600 seconds (10 minutes).

The catalog uses Laravel's `CACHE_STORE`. Use `CACHE_STORE=array` for in-memory caching during tests or local development. The array store lives in the application instance, so ordinary PHP web requests do not share its entries. The existing database store supports caching across requests without Redis. To opt into Redis, set `CACHE_STORE=redis` and configure `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PORT`, and credentials as needed. The default `phpredis` client requires the PHP Redis extension.

Saving a plan through Eloquent invalidates only that merchant's catalog after the outermost database transaction commits. An autocommitted save invalidates immediately after the write. Catalog reads inside a transaction bypass the cache, so rolled-back data cannot populate it. A per-merchant cache lock coordinates cache fills and invalidation. Bulk SQL updates bypass Eloquent events and must trigger catalog invalidation after commit if used for plan maintenance.

Subscription creation, plan changes, and renewals read current active plans directly from the database when selecting terms for new periods. Billing for existing periods uses their pricing snapshots, and finalized invoices retain their recorded amounts.

## Merchant dashboard

Merchant admins see the dashboard at `/dashboard`. Super admins can choose an active merchant and open its dashboard at `/merchants/{id}/workspace`. The page and `GET /merchants/{id}/dashboard` JSON endpoint use the same tenant-scoped analytics service. Calendar windows use UTC and exclusive end dates. Usage totals, percentages, and money are decimal strings for precision.

- **Top customers** sums published daily usage through yesterday across each customer's subscriptions. It includes positive totals in descending order and breaks ties by ascending customer ID.
- **Churn risk** compares the first equally many completed days of this month and last month, capped by the previous month's length. Missing usage counts as zero. A customer is flagged only when previous usage is positive and twice current usage is strictly less than previous usage. The displayed decrease is `(previous − current) × 100 / previous`, rounded to two decimals. The first day of a month has no comparison and produces no flags.
- **Projected overage** totals the estimated overage on subscription cycles that contain the request time. For each pricing segment, observed usage comes from published summaries through yesterday. Projected units equal `observed units × segment duration / observed segment duration`, rounded half up to whole units. Durations use the actual segment overlap with the cycle and cancellation, including partial days. A segment with no elapsed time before today's cutoff contributes zero. Completed segments use their observed usage once the cutoff passes their end.
- **Proration and pricing** use the same per-period calculation as invoicing. The prorated allowance is `snapshot included units × segment duration / nominal calendar cycle duration`. Each segment contributes `max(0, projected units − prorated allowance) × snapshot overage rate`, rounded to cents before summing. Mid-cycle plans keep their own rates and allowances. Scheduled changes outside the current cycle do not enter the forecast.
- **Current cycle usage** shows actual published usage through the last completed UTC day and the prorated included units across the same current cycles used for the forecast. Active plan names and frequencies come from the open pricing snapshots of active subscriptions. The trend shows the last 30 completed UTC days, filling missing summary dates with zero. System status shows the effective cache TTL, aggregation batch size, and per-token API rate limit from application configuration.

The dashboard reads indexed daily summaries and subscription periods. It assumes observed usage pace continues for the rest of each segment and treats unpublished days as zero. Delayed aggregation and late events can change the results. Invoices still apply their separate usage verification and finalization checks.

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
