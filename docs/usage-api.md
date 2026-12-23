# Usage ingestion API

## Endpoint

Send `POST /api/usage` with a Sanctum bearer token issued to an active Merchant Admin for an active merchant. The token must have the `usage:write` ability. Use HTTPS for hosted requests. The server derives the merchant from the bound token and account. Client-supplied merchant, subscription, and period IDs never select the tenant or the billing record.

```sh
php artisan billing:token:create orchard-admin@example.test usage-client --ability=usage:write
```

Keep the secret outside source control, application recordings, and logs. Replace the example customer ID and timestamp with a customer and an occurrence time from the merchant's valid subscription period.

```sh
curl -X POST http://127.0.0.1:8000/api/usage \
  -H "Authorization: Bearer ${USAGE_TOKEN}" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"event_id":"request-00042","customer_id":12,"units":"250","occurred_at":"2026-12-22T14:25:32.123456Z"}'
```

| Field | Validation |
| --- | --- |
| `event_id` | Case-sensitive identifier of 1–100 visible ASCII characters, with no spaces. |
| `customer_id` | Positive integer for a currently active customer in the authenticated merchant. |
| `units` | Positive integer up to 9,223,372,036,854,775,807. JSON integers and digit strings are accepted. Use strings when the client cannot represent large integers exactly. |
| `occurred_at` | RFC 3339 timestamp with `Z` or a known numeric UTC offset and at most six fractional digits. Future instants are rejected. The server stores the timestamp and derives the usage date in UTC. |

New events return HTTP 201.

```json
{
  "data": {
    "id": 123,
    "event_id": "request-00042",
    "customer_id": 12,
    "subscription_id": 34,
    "subscription_period_id": 56,
    "units": "250",
    "occurred_at": "2026-12-22T14:25:32.123456Z",
    "usage_date": "2026-12-22"
  },
  "duplicate": false
}
```

## Idempotency and errors

Event IDs are scoped to a merchant. Replays compare the customer ID, integer units and normalized UTC occurrence instant, so equivalent timezone representations match. An identical replay returns HTTP 200, the same `data` and `"duplicate": true`. It does not add usage and remains successful after the cycle is finalized or the late window expires, as long as the token is still authorized.

The database's unique `(merchant_id, event_id)` key decides races. New writes use a normal insert and recognize a duplicate error by reading the committed row on the write connection. A conflicting replay returns HTTP 409.

```json
{
  "message": "This event ID is already associated with different usage data."
}
```

| Status | Meaning |
| --- | --- |
| 200 | Identical replay. |
| 201 | Event inserted. |
| 401 | Missing, invalid, revoked, or expired bearer token. |
| 403 | Token lacks access, or the customer is inactive, missing, or outside this merchant. The customer error intentionally does not distinguish these cases. |
| 409 | Event ID already has different usage data, or an invoice already exists for this cycle. |
| 422 | Invalid fields, future or too-old timestamp, or no unambiguous subscription period. Field failures include an `errors` object. |
| 429 | The token has reached its request limit. |

## Periods and late arrivals

New events up to **72 hours old** are accepted when their occurrence is inside exactly one valid half-open subscription period and no invoice exists for that billing cycle. Usage on the exact instant of a plan change belongs to the new pricing period. Historical closed periods, including those for cancelled subscriptions, may accept usage from before closure if the customer is still active and the other rules pass.

A new event is rejected if the occurrence falls within an issued, paid or void invoice's half-open interval. Voiding an invoice does not reopen ingestion. There is no adjustment workflow in this phase. A period whose UTC cycle end has passed cannot collect usage beyond that end before rollover creates the next period. Run `php artisan subscriptions:rollover` or allow the scheduler to process it, then retry. Existing records remain append-only.

The ingestion transaction acquires a shared lock on the customer record to coordinate with subscription changes and billing calculation. It rechecks the event's age after acquiring the lock. A future invoice finalizer must take an exclusive lock on that same customer before its final usage reconciliation and invoice insert, and hold it through commit. Direct invoice writes that skip this protocol can race with ingestion.

## Rate limiting

Set `USAGE_REQUESTS_PER_MINUTE` to configure the per-token limit. The default is **120 in a 60-second window**. All requests from an authorized usage token count, including replays and invalid payloads. The response includes `X-RateLimit-Limit` and `X-RateLimit-Remaining`. A 429 also includes `Retry-After` in seconds and `X-RateLimit-Reset` as a Unix timestamp. The middleware compares the incremented Laravel cache counter to the limit.

Set `CACHE_LIMITER=redis` and configure the existing Redis cache connection for a shared Redis-backed limiter. With that variable unset the limiter uses the default cache store. Use a shared cache across application instances if tokens are served by multiple nodes. [Laravel rate limiter configuration](https://laravel.com/docs/12.x/rate-limiting)

## Database and listing

The request uses the indexed merchant/event lookup, a scoped customer lock, an indexed subscription and period lookup, an indexed invoice interval check, and a single event insert. It loads no related Eloquent graph. Usage rows are never updated or deleted through the endpoint. [Daily aggregation](usage-aggregation.md) runs on the queue and reconciles eligible late arrivals outside this request.

Open **Usage Events** from an authorized merchant workspace. The default range is the last seven UTC dates, inclusive. Filters support customer ID or exact email and an exact event ID. The list fetches 25 rows at a time using cursor pagination and reads customer names only for that page. It uses the existing tenant/date/customer index, with the primary key as a stable final sort column. It avoids a total count and deep offsets. [Laravel cursor pagination](https://laravel.com/docs/12.x/pagination#cursor-pagination)

The design targets five million or more events. Selective date ranges, shared Redis throttling, and measured index usage matter at that size. No five-million-row load benchmark has been run. The automated race test uses two independent processes and a shared SQLite file. It forces both workers past the initial empty lookup and verifies that the unique key admits only one insert.
