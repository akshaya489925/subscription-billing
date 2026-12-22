# Authentication and tenancy

## Roles and account storage

The application uses Laravel's existing `User` model. These two demonstration roles are a project decision.

| Role | Web access | API access |
| --- | --- | --- |
| Super Admin | Admin area, merchant administration, and explicitly selected active merchant workspaces | Session access for administration |
| Merchant Admin | Own active merchant workspace, catalog and customer permissions, and read access to its billing records | Bearer tokens for their assigned merchant and explicitly issued abilities |

The users migration adds a nullable `merchant_id` with a restrictive foreign key, a role, and an active flag. The model requires a merchant for a Merchant Admin and a null merchant for a Super Admin. Existing unprovisioned accounts have no role and are inactive. Roles, merchant IDs and active flags are protected from request mass assignment. Provisioning happens through the local demo seeder or trusted administrative code.

## Web sessions and routes

Laravel verifies the password hash and checks the account's eligibility before signing in. The login route limits attempts to five per minute per email/IP pair and thirty per minute per IP. Eligible accounts may use remember-me. The session ID rotates after login, and logout clears the session and regenerates the CSRF token. Both forms use Laravel's CSRF protection. All protected application pages recheck access, so a disabled account or merchant loses workspace access even with a previously issued session. Logout remains available to an already signed-in account.

| Method and path | Protection |
| --- | --- |
| `GET /login`, `POST /login` | Guest middleware. The POST also uses login throttling. |
| `POST /logout` | Web authentication and CSRF protection. |
| `GET /dashboard` | Active account and, for a Merchant Admin, an active merchant. |
| `GET /admin` | Active Super Admin. |
| `GET /merchants/{merchant}/workspace` | Active account and authorized active merchant selected by the route. |

The workspace and dashboard are sign-in verification pages. Bootstrap CSS is version-pinned on jsDelivr and checked with Subresource Integrity. [Laravel authentication](https://laravel.com/docs/12.x/authentication) · [Bootstrap distribution](https://getbootstrap.com/docs/5.3/getting-started/download/)

## Tenant resolution and policies

`TenantAccess` authorizes the principal against the selected merchant. An administrator's assigned merchant comes from the authenticated user record. The optional `{merchant}` route value is only a selection and must pass the same authorization check. Query and body `merchant_id` values have no effect on the context. Middleware attaches an immutable `TenantContext` to the current request.

Tenant handlers should obtain the ID through `TenantContext::fromRequest($request)`, query with the existing `forMerchant($merchantId)` scope, and authorize the resulting resource. Query invoice items through a tenant-scoped invoice. For nested reads, pass the merchant and applicable subscription to the policy as arguments, or scope the child query through that parent as well. For example, `Gate::authorize('view', [$period, $merchant, $subscription])` checks both parents, including two subscriptions within one merchant. For tenant-scoped lists, call `viewAny` with the merchant and use the explicit query scope.

Laravel discovers the policies in `app/Policies`. Merchants, plans, customers, subscriptions, periods, usage events, daily summaries, invoices and invoice items have policies. A Super Admin may administer inactive merchant records, such as restoring access, while tenant operations still require an active merchant. Usage events, pricing snapshots, summaries and financial records have read permissions only through these policies. A system job may later write those records through the dedicated billing workflow.

Workers and domain services should receive a trusted merchant ID as an explicit argument, revalidate the tenant and scope every query. There is no request tenant singleton or authentication-dependent global model scope. Jobs must establish the tenant from their payload and source records, since middleware is a request boundary.

## API tokens

Sanctum authenticates bearer tokens. API routes should use the `merchant-api` middleware group and the required `abilities` middleware. The group checks authentication, active account state, token ownership and its bound merchant, and resolves an active tenant. Use `abilities:usage:write` for usage ingestion and `abilities:dashboard:read` for dashboard reads. Future routes also need their resource policy checks. The group is exercised through test-only routes until those endpoints are implemented.

A trusted application console operator can issue tokens for an active Merchant Admin at an active merchant. Each token is bound to its issuing merchant, expires after 30 days, and grants only the selected abilities. Sanctum persists the hash. The secret is written to the terminal once at issuance. Copy it to a secret store and send it in the HTTP `Authorization: Bearer <token>` header when using a protected API. Keep secrets out of logs, recordings, source control and command-line arguments. [Laravel Sanctum](https://laravel.com/docs/12.x/sanctum)

```sh
php artisan billing:token:create orchard-admin@example.test dashboard-demo --ability=dashboard:read
php artisan billing:token:create orchard-admin@example.test ingestion-demo --ability=usage:write
```

To revoke, use the numeric ID shown during issuance. Replace `TOKEN_ID` with that ID.

```sh
php artisan billing:token:revoke TOKEN_ID
```

Expired, revoked and unknown credentials receive HTTP 401. A valid token with insufficient ability, a disabled principal, or an unauthorized merchant selection receives HTTP 403. Web cookies cannot authenticate to the bearer API. Changing a user's merchant blocks their previous tenant-bound token. Revoke tokens when offboarding an account or rotating an exposed credential. Disabling an account does not delete its tokens, so an otherwise valid token can work again if the original account and merchant are re-enabled. Sanctum's per-request last-used write is disabled to avoid touching the token row on every future usage event. Token creation and revocation have no public web or API endpoint.

## Run the local demo

1. Run `composer install`. Create a local `.env` from `.env.example` if needed, configure the local database, and generate an application key with `php artisan key:generate` if the key is missing.
2. With `APP_ENV=local`, set `DEMO_PASSWORD` in the local `.env` to a password you choose, between 12 and 72 bytes. The seeder creates these demo users with that password and stores only its hash.
3. Run `php artisan migrate` and `php artisan db:seed --class=DemoSeeder`. The seeder preserves existing demo passwords and privileges on reruns and refuses to run outside the local environment.
4. Run `php artisan serve` and open `http://127.0.0.1:8000/login`.

| Login email | Scope |
| --- | --- |
| `super-admin@example.test` | Super Admin |
| `orchard-admin@example.test` | Orchard Systems |
| `harbor-admin@example.test` | Harbor Labs |

Use the **Merchant workspace** link as either merchant administrator. For a Super Admin demo, open `/merchants/{merchant}/workspace` with the numeric ID of either demo merchant from your local database. Sign in as the other merchant and use the same URL to verify that the server denies access.

## Operational assumptions

Public registration, recovery, verification and MFA are outside this phase. Use HTTPS, secure session cookies and debug disabled for a hosted environment. Account and merchant lifecycle changes should remain restricted to trusted operators until the corresponding admin workflows exist. The tests use isolated SQLite databases and real Sanctum bearer authentication without publishing any business API route.
