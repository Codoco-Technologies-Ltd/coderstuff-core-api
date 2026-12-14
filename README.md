# coderstuff-core-api

Core API of CoderStuff One (Laravel): identity, tenancy, access, approvals, ERP, Finance, HR, CRM and billing.
Payroll and attendance are separate services.

## Layout
`app/Modules/<Module>/` holds each module (`Core`, `Finance`, `Hrm`, `Crm`). A module's `routes.php` is loaded automatically.

## Run
Start the stack from `coderstuff-infra`, then, in PowerShell from this folder:

```
docker build --target dev -t coderstuff-core-api:dev .
docker run --rm -v "${PWD}:/app" coderstuff-core-api:dev composer install
docker run --rm -v "${PWD}:/app" coderstuff-core-api:dev sh -c "test -f .env || cp .env.example .env; php artisan key:generate"
docker run --rm -p 127.0.0.1:8000:8000 --network coderstuff_default -v "${PWD}:/app" -e DB_HOST=pgbouncer -e DB_PORT=5432 -e REDIS_HOST=redis -e REDIS_PORT=6379 coderstuff-core-api:dev php artisan serve --host=0.0.0.0 --no-reload
```

## Run behind Traefik, with telemetry
After the first two setup commands above (`.env` holds the key):

```
docker compose up -d --build
```

The API answers at http://api.localhost:8088. Traces, logs and request metrics are in Grafana at http://grafana.localhost:8088
(Explore: Tempo for traces, Loki for logs, Prometheus for metrics). Telemetry is off unless the `OTEL_*` variables are set.

- `GET /health`: the process answers.
- `GET /ready`: database and Redis answer; `503` if not.

## Database
Central migrations live in `database/migrations/central/`; run them with `php artisan migrate`.
Tenant migrations get their own folder.

On deploy, `tenants:migrate` brings every company's database up to date after the central migrations; a failure is
reported and the rest continue (`coderstuff-infra`'s `deploy/deploy.sh` runs both). The new code is not serving yet
while this runs, and a failed company gets the new code with its old schema, so a migration must work with both the old
and the new code: add first, remove in a later release.

## Roles and permissions
Design: `coderstuff-docs/design/T017-access-control.md`. Each module declares its permissions and the built-in roles that
start with them in its own `permissions.php`; provisioning and `tenants:migrate` copy them into every company's database.
Endpoints: `/v1/permissions`, `/v1/roles`, `/v1/assignments`. They need the permission company-wide, and nobody can give
what they do not hold, wider or for longer.

For the screens (`core.assignment.view`): `/v1/users` (search, role, status, sort), `/v1/users/{id}` and
`/v1/access/explain?user_id&permission`, which says whether and why. `/v1/me/permissions` lists what the signed-in
person holds company-wide; it only decides what menus show.

Records and lists go through Cerbos with the rules in `policies/` (one file per resource). `Access\Policy::allows()` checks
one record, `allowsChange()` an edit, `filter()` narrows a query to the same records. A record sends `person_id`,
`department_id`, `branch_id`, `company_id` and what its rules read. Write what protects a record into the **allow**
condition. The `reports`, `team`, `department`, `branch` and `company` scopes reach nothing until HR exists.

**Audit:** `GET /v1/audit` (`core.audit.view`) reads changes inside the company, `?log=sign_ins` its members' sign-ins;
filters `actor`, `action`, `target`, `from`, `until`. Triggers refuse update, delete and truncate, also in replication
mode. They do not stop the database owner from altering the table: that needs a separate database user (T075).
`before` and `after` are shown to every reader, so never put a sensitive value in them.

**Separation of duties:** an approval imports `duties` and allows only `V.not_about_me && V.not_my_work`; the record sends
`person_id` and `prepared_by`.

**Sensitive fields:** a module names its groups (`['salary' => ['salary' => 'hide', 'bank_account' => 'mask']]`) and
declares `{resource}.view_{group}` and `update_{group}`. `Access\Fields::mask()` strips a response, `locked()` names the
changes to refuse. Keep those fields out of filters, sorting and exports for people who may not see them.

**Delegation:** `/v1/delegations` lends permissions for at most 90 days. Only what the lender holds directly about others;
never `core.*` or sensitive ones, never onward. What is lent works through `Policy` on records, not on company-wide
admin endpoints, and the borrower cannot approve the lender's own requests or entries.

## Company structure and settings
`/v1/companies`, `/v1/branches`, `/v1/departments`: list (`company_id`, `search`), add, change (the whole record) and
remove, under `core.organisation.*`. A branch or department stays in its company; a department may sit under another
of the same company. What something still belongs to, or a role assignment names, is refused with `in_use`; set
`is_active` to false instead.

`GET /v1/settings` (every member) and `PUT /v1/settings` (`core.settings.update`): language, time zone, default
currency, first day of the week (1 Monday to 7 Sunday) and first month of the fiscal year. Each company keeps its own
currency and each branch its own time zone.

## Files
`POST /v1/files` (field `file`) takes documents and pictures up to 20 MB (`config/files.php`), scans them with ClamAV and
stores them under the company's folder. Nothing is stored unscanned: with no scanner the answer is 503. Only the uploader
reaches a file here: `GET /v1/files/{id}/link` gives a 5-minute signed address that always downloads, and
`DELETE /v1/files/{id}` removes it. A module that attaches a file to a record checks who may see it and gives its own
link.

Set `FILES_DRIVER=s3` and the `AWS_*` values wherever the application runs in containers: the default folder is inside
the container. The key must be allowed to create the bucket, or create it first.

## Companies (tenants)
Routes with the `tenant` middleware pick the company from the address (`domains` table) and nothing else. Inside it the
default connection is that company's database, and cache keys, file paths, queued jobs, logs and traces carry its ID.
`App\Modules\Core\Tenancy\Tenancy::run()` does the same for commands and scheduled work.

- Central tables: name the connection (`protected $connection = 'pgsql';`).
- Do not use `Redis::` directly for company data, or keep a `Storage::disk()` object across companies.
- In `run()`, dispatch with braces: `function () { Job::dispatch(); }`.

## Sign-in
Company addresses serve `/v1` (for example `http://demo.localhost:8088/v1/auth/login`); the endpoints are in
`app/Modules/Core/routes.php`. Emails are caught by Mailpit at http://mail.localhost:8088.
Set `JWT_SIGNING_KEY` in `.env` once, from `docker exec core-api php artisan identity:key`.

- `auth:token` on a `tenant` route requires a signed-in member. Put new routes inside the `RequireMfa` group.
- `SignedIn::current()` gives the account, session and whether they own the company.
- Changing `JWT_SIGNING_KEY` signs everyone out of their current access token; refresh still works.

## Add a company
With the stack and this service running (`docker compose up -d --build`):

```
docker exec core-api php artisan migrate --force
docker exec core-api php artisan tenant:create demo "Demo Company" owner@example.test
```

`tenant:provision demo` repairs a company that stopped part way and shows each step. Companies get `{slug}.` plus
`TENANT_DOMAIN`.

## Checks
`composer run lint`, `composer run types`, `composer run test`.

Tests need PostgreSQL, Redis and a Cerbos of their own, started with `sh tests/services.sh` (it also runs the policy
tests; run it again after changing a policy). They wipe the `central_test` database and use `t_test_a` and `t_test_b`. Create the first
once, then run them on the stack's network:

```
docker exec coderstuff-postgres-1 createdb -U coderstuff central_test
NETWORK=coderstuff_default sh tests/services.sh
docker run --rm --network coderstuff_default -v "${PWD}:/app" -e CERBOS_URL=http://core-api-test-cerbos:3592 -e DB_HOST=postgres -e REDIS_HOST=redis -e REDIS_PORT=6379 coderstuff-core-api:dev composer run test
```
