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

## Companies (tenants)
Routes with the `tenant` middleware pick the company from the address (`domains` table) and nothing else. Inside it the
default connection is that company's database, and cache keys, file paths, queued jobs, logs and traces carry its ID.
`App\Modules\Core\Tenancy\Tenancy::run()` does the same for commands and scheduled work.

- Central tables: name the connection (`protected $connection = 'pgsql';`).
- Do not use `Redis::` directly for company data, or keep a `Storage::disk()` object across companies.
- In `run()`, dispatch with braces: `function () { Job::dispatch(); }`.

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

Tests need PostgreSQL and Redis. They wipe the `central_test` database and use `t_test_a` and `t_test_b`. Create the first
once, then run them on the stack's network:

```
docker exec coderstuff-postgres-1 createdb -U coderstuff central_test
docker run --rm --network coderstuff_default -v "${PWD}:/app" -e DB_HOST=postgres -e REDIS_HOST=redis -e REDIS_PORT=6379 coderstuff-core-api:dev composer run test
```
