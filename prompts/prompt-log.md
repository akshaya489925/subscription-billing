# AI Prompt Log

Project: Subscription Billing & Usage Metering System
AI Tool: ChatGPT

## Prompt 001

Act as a Senior Laravel Software Architect and Backend Developer.

I am developing a take-home assignment for a Senior Laravel Developer interview.

Project: Subscription Billing & Usage-Metering System

Technology stack:
- Laravel 12
- PHP 8.4
- MySQL/MariaDB
- Laravel Sanctum
- Single-database multi-tenant architecture
- Redis for caching and queues in later phases
- PHPUnit for automated testing

The Laravel project is already initialized. Inspect the existing project structure, dependencies, configuration, models, and migrations before making changes. Do not recreate the Laravel project or overwrite unrelated existing files.

## Business Requirements

- Merchants are tenants, and each merchant can define multiple subscription plans.
- Customers belong to a merchant and can subscribe to its plans.
- Plans contain a name, base price, billing cycle, included usage units, and overage rate per unit.
- Customers generate high-volume usage events.
- Usage requests must support idempotency.
- Daily usage must be aggregated for efficient reporting and billing.
- At the end of each billing cycle, invoices must be generated with base charges, overage charges, and applicable proration.
- Customers can upgrade or downgrade their plans during an active billing cycle.
- Historical pricing must remain unchanged when a merchant modifies plan pricing.
- The database design must support 5 million or more usage-event records.

## Current Phase: Database Architecture and Eloquent Models Only

Implement the following nine business tables with properly ordered Laravel migrations.

### 1. merchants

Columns:
- id
- name
- email (unique)
- status (boolean, default true)
- timestamps

### 2. plans

Columns:
- id
- merchant_id
- name
- base_price (decimal 12,2)
- billing_cycle (monthly or yearly)
- included_units (unsigned big integer)
- overage_rate (decimal 12,6)
- is_active (boolean)
- timestamps

Constraints:
- Unique merchant_id and name
- Composite index on merchant_id and is_active

### 3. customers

Columns:
- id
- merchant_id
- name
- email
- status (boolean)
- timestamps

Constraints:
- Unique merchant_id and email

### 4. subscriptions

Columns:
- id
- merchant_id
- customer_id
- plan_id
- started_at
- cycle_start_at
- cycle_end_at
- cancelled_at (nullable)
- status
- timestamps

Constraints:
- Composite index on merchant_id and status
- Composite index on status and cycle_end_at
- Ensure the design supports only one active subscription per customer.
- Prevent cross-tenant customer and plan associations.

### 5. subscription_periods

Maintain historical plan changes and immutable pricing snapshots.

Columns:
- id
- subscription_id
- plan_id
- plan_name
- base_price (decimal 12,2)
- included_units (unsigned big integer)
- overage_rate (decimal 12,6)
- billing_cycle
- effective_from
- effective_to (nullable)
- timestamps

Constraints:
- Composite index on subscription_id, effective_from and effective_to
- Unique subscription_id and effective_from
- Support multiple plan changes within the same billing cycle.
- Design for non-overlapping subscription periods.

### 6. usage_events

This is the primary high-volume write table.

Columns:
- id (unsigned big integer)
- merchant_id
- customer_id
- subscription_id
- subscription_period_id
- event_id (string, maximum 100 characters)
- units (unsigned big integer)
- occurred_at (datetime with appropriate precision)
- usage_date (date)
- created_at

Constraints:
- Unique merchant_id and event_id for database-level idempotency
- Composite index on merchant_id, usage_date and customer_id
- Composite index on subscription_period_id and usage_date
- Consider indexes required for efficient date-based aggregation and chunkById processing.
- Avoid unnecessary indexes that negatively impact write throughput.
- Treat usage events as immutable records.
- Do not add updated_at unless there is a justified requirement.

### 7. daily_usage_summaries

Columns:
- id
- merchant_id
- customer_id
- subscription_id
- subscription_period_id
- usage_date
- total_units (unsigned big integer)
- event_count (unsigned big integer)
- timestamps

Constraints:
- Unique subscription_period_id and usage_date
- Composite index on merchant_id, usage_date and customer_id
- Support retry-safe aggregation using absolute totals and upsert operations.
- Support multiple plan periods on the same calendar day.

### 8. invoices

Columns:
- id
- merchant_id
- customer_id
- subscription_id
- invoice_number
- cycle_start_at
- cycle_end_at
- base_amount (decimal 14,2)
- overage_amount (decimal 14,2)
- total_amount (decimal 14,2)
- total_units (unsigned big integer)
- status
- generated_at
- timestamps

Constraints:
- Unique subscription_id, cycle_start_at and cycle_end_at
- Unique merchant_id and invoice_number
- Appropriate indexes for merchant and customer invoice history
- Prevent duplicate invoices during queue retries.

### 9. invoice_items

Columns:
- id
- invoice_id
- subscription_period_id
- description
- period_start_at
- period_end_at
- base_amount (decimal 14,2)
- included_units (decimal 20,6)
- used_units (unsigned big integer)
- overage_units (decimal 20,6)
- overage_rate (decimal 12,6)
- overage_amount (decimal 14,2)
- total_amount (decimal 14,2)
- timestamps

Each invoice item must represent the applicable billing segment and preserve its historical billing breakdown.

## Eloquent Model Requirements

Create or update the following models:

- Merchant
- Plan
- Customer
- Subscription
- SubscriptionPeriod
- UsageEvent
- DailyUsageSummary
- Invoice
- InvoiceItem

Implement:
- Correct hasMany, belongsTo, and other necessary relationships.
- Explicit fillable properties or an appropriately secure mass-assignment strategy.
- Boolean, datetime, date, integer, and decimal casts.
- PHP return types for relationship methods.
- Reusable, explicit tenant query scopes where appropriate.
- PHP backed enums for subscription status, billing cycle, and invoice status where appropriate.
- Correct timestamp configuration for immutable usage events.

Do not implement a tenant global scope that silently depends on an authenticated HTTP user, because scheduled jobs and queue workers must also operate safely.

## Database Integrity and Security

- Use proper foreign keys and database constraints.
- Prevent cross-tenant associations at the database level where practical.
- Where database constraints alone cannot enforce a business invariant, document the transactional enforcement required in the service layer.
- Avoid destructive cascade deletes for historical usage events, subscription periods, and invoices.
- Preserve financial and historical records.
- Use transactions where appropriate.
- Never use float or double columns for monetary amounts.
- Avoid converting monetary values to PHP floating-point numbers.
- Do not introduce unnecessary dependencies or overengineered architecture.
- Ensure migrations are compatible with the configured MySQL or MariaDB database.
- Ensure migration filenames execute in dependency order.

## Proposed Billing Assumptions

Document these assumptions for later implementation:

- Calendar-based monthly and yearly billing cycles.
- All timestamps are stored in UTC.
- Billing periods use half-open intervals: inclusive start and exclusive end.
- INR is the demonstration currency.
- Base price and included usage allowance are prorated for the active subscription period.
- Mid-cycle upgrades and downgrades are immediately effective.
- Each plan segment uses its own pricing snapshot, prorated allowance, and overage rate.
- Unused allowance is not carried forward between plan segments.
- Same-frequency plan changes do not reset the billing cycle.
- Billing frequency changes take effect at the next cycle boundary.
- Invoice monetary amounts are rounded to two decimal places using a documented rounding policy.
- One active subscription per customer.
- Duplicate usage events must never increase total usage.
- Duplicate invoice generation must be prevented.

Identify any ambiguity or schema issue and resolve it using a reasonable, documented assumption. Do not silently introduce conflicting billing rules.

## Scalability Documentation

Create docs/database-design.md containing:

- Database architecture overview.
- Mermaid ER diagram.
- Table relationships.
- Indexing strategy and justification.
- Tenant isolation strategy.
- Database-level idempotency strategy.
- Historical pricing snapshot strategy.
- Expected performance considerations for 5 million or more usage-event rows.
- Chunk-based processing strategy.
- Daily summary table strategy.
- Potential monthly partitioning and archival strategies.
- MySQL/MariaDB partitioning limitations involving unique indexes and foreign keys.
- Future scalability improvements.
- Billing assumptions and unresolved decisions.

Clearly distinguish implemented features from future recommendations. Do not claim that 5 million rows have been benchmarked unless an actual benchmark has been performed.

## Verification

- Inspect the existing migrations before generating new ones.
- Avoid duplicate models and migrations.
- Run PHP syntax checks.
- Run Laravel Pint on the modified PHP files.
- Run php artisan migrate:status.
- Run migrations against the configured local development database if it is safe to do so.
- Never run migrate:fresh, migrate:reset, db:wipe, or destructive SQL commands.
- Add focused automated tests for model relationships, tenant isolation constraints, usage-event uniqueness, and invoice uniqueness.
- Run the relevant automated tests.
- Report actual command outputs and any failures honestly.

## Mandatory AI Prompt Log

The interview assignment requires every exact AI prompt to be stored in chronological order inside the /prompts directory.

Append this complete prompt verbatim to prompts/prompt-log.md without modifying or deleting previous entries. Do not summarize or paraphrase the prompt. If you cannot reproduce the exact prompt, tell me so I can append it manually.

## Scope Restrictions

Do not implement controllers, CRUD screens, dashboard APIs, usage APIs, queue jobs, Redis configuration, or billing calculation services in this phase.

Do not commit or push to GitHub automatically.

After implementation, provide:
1. Summary of completed work.
2. List of created and modified files.
3. Database design decisions and their rationale.
4. Migration and test execution results.
5. Any assumptions, limitations, or unresolved issues.
6. Recommended next development phase.

Implement the database architecture and Eloquent models now.