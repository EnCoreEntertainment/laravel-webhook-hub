# Laravel Webhook Hub

[Русский](README.md) | **English**

A multi-tenant webhook hub on Laravel: signed inbound webhooks with idempotency, asynchronous processing via Redis queues and Horizon with retries, backoff and DLQ, signed outbound deliveries with SSRF protection and a circuit breaker, a Filament admin panel and a Sanctum API.

> All passwords, keys and secrets in this repository are demo values (`demo-inbound-secret`, `demo-outbound-secret`, `demo-admin-password`, the test `APP_KEY`). No real external services are used: all traffic goes to the local `mock-provider`.

[Demo log](docs/demo.log) · [Screenshots](#filament-admin) · [MIT License](LICENSE)

## Features

- **Inbound webhooks:** HMAC-SHA256 signature with timestamp and tolerance, idempotency via `UNIQUE(source_id, external_id)`, body and size validation (256 KB), per-source throttling, `202` returned before processing.
- **Event processing:** `order.paid` idempotently creates/updates an order and triggers deliveries; unknown types → `ignored`; handler errors → retries with backoff and DLQ after 5 attempts.
- **Outbound deliveries:** signed `POST` requests, SSRF guard on endpoint creation and before every attempt, connect/read timeouts 3/5 s, redirects disabled, attempt history, DLQ and manual redrive.
- **Circuit breaker:** 10 consecutive endpoint failures → 15-minute pause, then a half-open probe delivery with an atomic lease; success resets the counter.
- **Multi-tenancy:** Sanctum bearer tokens (only a SHA-256 hash stored in the DB), global tenant scope, foreign resources → `404`, action audit log.
- **Filament admin:** events, deliveries, DLQ filter, redrive, endpoints, audit log; guests → login redirect, non-admins → `403`.
- **Operations:** Horizon queues `webhooks-in`/`webhooks-out`, scheduler cleanup and stale recovery, `/up`, `/metrics` (Prometheus), `X-Request-Id`, JSON logs with secret redaction.

## Stack and versions

| Component | Version |
|---|---|
| PHP | 8.4 (Docker image; `composer.json`: `^8.3`; CI matrix 8.3 and 8.4) |
| Laravel | 13.x (`laravel/framework` 13.48.0) |
| Filament / Horizon / Sanctum | 5.x (5.12.7) / 5.x (5.52.0) / 4.x (4.5.0) |
| Pest / PHPUnit | 4.x (4.7.8) / 12.x (12.5.33) |
| Larastan (PHPStan) / Pint | 3.x (3.16.0, level 6) / 1.x (1.33.0) |
| PostgreSQL / Redis | 16 (`postgres:16-alpine`) / 7 (`redis:7-alpine`, `phpredis`) |
| Docker | multi-stage `Dockerfile` on `alpine:3.25`, runtime user `app` (uid 10001) |

**PostgreSQL 16** is used instead of MySQL 8.4: migrations use the portable Schema Builder with no MySQL-specific SQL, and both CI and local tests run on PostgreSQL 16.

## Architecture

```mermaid
flowchart LR
  SRC[Sender] -->|"POST /webhooks/{source}"| WH[WebhookController + Verify + Throttle]
  WH -->|"202 accepted / 200 duplicate"| SRC
  WH -->|"unique source_id+external_id"| DB[(PostgreSQL 16)]
  WH -->|"ProcessWebhookEvent"| QIN[(Redis / Horizon: webhooks-in)]
  QIN --> WIN[OrderPaidHandler: order + deliveries] --> DB
  WIN -->|"SendOutboundWebhook"| QOUT[(Redis / Horizon: webhooks-out)]
  QOUT --> WOUT[SendOutboundWebhook: SSRF + CB + HMAC]
  WOUT -->|"HTTP"| MOCK[mock-provider]
  MOCK -->|"2xx / 4xx / 5xx / timeout"| WOUT
  WOUT -->|"delivery_attempts, retry / dead"| DB
  API[Sanctum API /api/*] -->|"tenant scope, redrive"| DB
  ADMIN[Filament /admin] -->|"redrive, endpoints, audit"| DB
  SCHED[Scheduler: cleanup + reopen-stale] --> DB
```

- `POST /webhooks/{source}` verifies the signature and timestamp, creates a `webhook_events` row and enqueues `ProcessWebhookEvent` to `webhooks-in` in one transaction (`202` is returned before processing). Duplicates are caught by the unique index and return `200 {"status":"duplicate"}` with no new row or job.
- `OrderPaidHandler` calls `updateOrCreate` for the order by `(tenant_id, external_id)` and `firstOrCreate` for deliveries by `(endpoint_id, webhook_event_id)`, then enqueues `SendOutboundWebhook`.
- `SendOutboundWebhook` runs the SSRF guard and circuit breaker, signs the body with a fresh timestamp and stores each attempt in `delivery_attempts`. API, admin and CLI share the same redrive actions and write to `audit_logs`.

## Database schema

Foreign keys are `ON DELETE CASCADE` (except `outbound_deliveries.webhook_event_id` — `nullOnDelete`).

| Table | Key fields and constraints | Purpose |
|---|---|---|
| `tenants` | `id`, `name` | Owner of resources; subject of a Sanctum token |
| `users` | `id`, `name`, `email` unique, `password`, `is_admin` | Admin panel users (`is_admin` → `/admin`) |
| `webhook_sources` | `tenant_id`, `slug` unique, `secret_encrypted`, `signature_header`, `timestamp_header`, `tolerance_seconds`, `active` | Inbound sources; secret is encrypted (`encrypted` cast) |
| `webhook_events` | `tenant_id`, `source_id`, `external_id`, `event_type`, `payload` json, `raw_size`, `signature_valid`, `status`, `attempts`, `last_error`, `request_id`, `received_at`, `processed_at`; `UNIQUE(source_id, external_id)` | Inbound events: `received/queued/processing/processed/failed/ignored/duplicate` |
| `orders` | `tenant_id`, `external_id`, `status`, `amount_minor`, `paid_at`; `UNIQUE(tenant_id, external_id)` | Result of `order.paid`; idempotent side effect |
| `outbound_endpoints` | `tenant_id`, `url`, `secret_encrypted`, `events` json, `active`, `consecutive_failures`, `circuit_open_until` | Signed receivers and circuit breaker state |
| `outbound_deliveries` | `tenant_id`, `endpoint_id`, `webhook_event_id` nullable, `event_type`, `webhook_id` uuid unique, `payload` json, `status`, `attempts`, `next_attempt_at`, `last_response_code`, `last_error`, `delivered_at`; `UNIQUE(endpoint_id, webhook_event_id)` | Outbound deliveries: `pending/delivering/delivered/failed/dead` |
| `delivery_attempts` | `delivery_id`, `attempt`, `status_code`, `response_ms`, `error`, `started_at`, `finished_at` | History of every HTTP attempt |
| `audit_logs` | `tenant_id` nullable, `actor_type`, `actor_id`, `action`, `subject_type`, `subject_id`, `meta` json, `created_at` | Audit of `endpoint.created/deleted`, `event.redrive`, `delivery.redrive` |
| `personal_access_tokens` | Sanctum: `tokenable`, `name`, `token` (SHA-256 hash), `abilities`, `last_used_at`, `expires_at` | Tenant API tokens; plaintext is shown once |

## Quick start

Requirements: Docker Engine + Compose v2, `make`, `bash`, `curl`. No PHP/Composer on the host — everything runs in containers.

```bash
cp .env.example .env       # optional: defaults already work for the demo
make up                    # postgres, redis, mock-provider, init, app, horizon, scheduler
curl -i http://localhost:18088/up          # 200
make demo                  # full end-to-end scenario (output: docs/demo.log)
make test                  # Pest in the tools profile against real PostgreSQL + Redis
make lint                  # Pint --test
make analyse               # Larastan/PHPStan, level 6
make down                  # stop the stack
make clean                 # stop and remove volumes
```

`make up` runs a one-off `init` service (`migrate --force && db:seed --force`) that creates the demo tenant `Demo Tenant`, the `demo` source with secret `demo-inbound-secret`, the endpoint `http://mock-provider:8080/webhook` with secret `demo-outbound-secret`, and the admin `admin@example.test` / `demo-admin-password`.

| Service | Host port | Variable |
|---|---|---|
| Application (HTTP) | 18088 | `APP_PORT` |
| mock-provider | 18089 | `MOCK_PROVIDER_PORT` |
| PostgreSQL | 15432 | `POSTGRES_PORT` |
| Redis | 16379 | `REDIS_PORT` |
| Adminer (`--profile adminer`) | 18090 | `ADMINER_PORT` |

```bash
docker compose --profile adminer up -d adminer   # http://localhost:18090 (server: postgres, webhook/webhook/webhook_hub)
```

Filament admin: <http://localhost:18088/admin>, login `admin@example.test`, password `demo-admin-password` (demo only). Guests are redirected to `/admin/login`; users without `is_admin` get `403`.

`scripts/demo.sh` starts the stack, resets the `mock-provider` state, signs and sends real HTTP requests, waits for Horizon/Redis processing and verifies state in PostgreSQL. For the demo run only it overrides `WEBHOOK_HUB_OUTBOUND_BACKOFF=2,4,8,16,32` and `WEBHOOK_HUB_BACKOFF_JITTER_PERCENT=0`; production/dev defaults stay `5,30,120,600,1800` with ±20% jitter. The demo uses a unique `external_id` per run and is repeatable without clearing volumes. Latest output — [`docs/demo.log`](docs/demo.log).

## Signature format

### Inbound webhooks

For the `demo` source (configured in `webhook_sources`):

- `X-Timestamp` — Unix time in seconds. Default tolerance `tolerance_seconds = 300`: `abs(now - timestamp) <= tolerance`, otherwise `401`.
- `X-Signature` — `sha256=<hex>` (prefix optional, raw hex accepted): `HMAC-SHA256(key = source secret, message = "<timestamp>.<raw body>")`. Compared with `hash_equals`; the body is signed byte-for-byte before JSON decoding.

```bash
BODY='{"external_id":"order-1001","type":"order.paid","data":{"amount_minor":1999,"paid_at":"2026-12-20T12:00:00Z"}}'
TS=$(date +%s)
SIG=$(printf '%s' "$TS.$BODY" | openssl dgst -sha256 -hmac 'demo-inbound-secret' -hex | awk '{print $NF}')

curl -i -X POST http://localhost:18088/webhooks/demo \
  -H 'Content-Type: application/json' \
  -H "X-Timestamp: $TS" \
  -H "X-Signature: sha256=$SIG" \
  --data-binary "$BODY"
# HTTP/1.1 202 Accepted
# {"status":"accepted","event_id":"1"}
```

| Code | Situation | Body |
|---|---|---|
| `202` | New event accepted and queued | `{"status":"accepted","event_id":"<id>"}` |
| `200` | Duplicate `external_id` for this source | `{"status":"duplicate"}` |
| `400` | Body is not valid JSON | `{"message":"Invalid JSON body."}` |
| `401` | Missing/invalid signature or timestamp outside tolerance | `{"message":"..."}` |
| `404` | Unknown or inactive `source` | `{"message":"Webhook source not found."}` |
| `413` | Body larger than 256 KB (`WEBHOOK_HUB_INBOUND_MAX_BYTES`) | `{"message":"Payload too large."}` |
| `422` | Missing `external_id`/`type`/`data`, `data` not an object, etc. | `{"message":"...","errors":{...}}` |
| `429` | Source rate limit exceeded (`WEBHOOK_HUB_INBOUND_RATE_LIMIT`, 120/min) | `{"message":"Too many requests."}` + `Retry-After` |

`external_id` is a string up to 128 chars, `type` up to 255, `data` is a JSON object. For `order.paid`, `amount_minor` (integer ≥ 0 or decimal string) and optional `paid_at` (ISO-8601) are expected. The event becomes `processed` after the order is created/updated and deliveries are queued; an unknown `type` becomes `ignored` without error.

### Outbound webhooks

Each delivery sends the envelope stored at creation time:

```json
{
  "id": "49bb2780-b8a5-42bb-9d59-6b09ae4ed7f3",
  "type": "order.paid",
  "data": {"external_id": "order-1001", "status": "paid", "amount_minor": 1999, "paid_at": "2026-12-20T12:00:00+00:00"},
  "occurred_at": "2026-12-20T12:00:01+00:00"
}
```

Headers: `X-Webhook-Id` (delivery UUID, equals `payload.id`), `X-Webhook-Timestamp` (Unix time of the attempt, refreshed before every attempt), `X-Webhook-Signature` — `sha256=<hex>` where `HMAC-SHA256(key = endpoint secret, message = "<timestamp>.<raw body>")`, plus `Content-Type: application/json` and `User-Agent: laravel-webhook-hub/1.0`. The body does not change between retries; the signature is recomputed with a new timestamp. `mock-provider` verifies it like an external receiver and exposes the result at `GET /received` (`signature_valid`). The endpoint secret (`whsec_<48 hex>`) is stored encrypted and returned only once — in the `201` response of `POST /api/endpoints` (`data.secret`) or in an admin notification on creation.

## API (Sanctum, multi-tenant)

A token is issued for a tenant and stored by Sanctum only as a SHA-256 hash; plaintext is printed once:

```bash
TOKEN=$(docker compose exec -T app php artisan webhook-hub:issue-token "Demo Tenant" --name=local | tail -n 1 | tr -d '\r\n')
```

`/api/*` requests require `Authorization: Bearer $TOKEN` and `Accept: application/json`, are throttled by `WEBHOOK_HUB_API_RATE_LIMIT` (60/min per tenant) and run in tenant context: foreign resources → `404`.

| Method | Path | Success | Description |
|---|---|---|---|
| `GET` | `/api/events` | `200` | Paginated events; filters `status`, `type`, `from`, `to` |
| `GET` | `/api/events/{id}` | `200` | Event with payload and status |
| `GET` | `/api/events/{id}/export` | `200` | JSON event export (`Content-Disposition: attachment`) |
| `POST` | `/api/events/{id}/redrive` | `202` | Reset event to `queued`, `attempts=0`, enqueue job, audit `event.redrive` |
| `GET` | `/api/deliveries` | `200` | Paginated deliveries; filters `status`, `endpoint_id` |
| `GET` | `/api/deliveries/{id}` | `200` | Delivery with attempt history `attempt_history` |
| `POST` | `/api/deliveries/{id}/redrive` | `202` | Reset delivery to `pending`, `attempts=0`, enqueue job, audit `delivery.redrive` |
| `GET` | `/api/endpoints` | `200` | Tenant endpoints (secrets hidden) |
| `POST` | `/api/endpoints` | `201` | Create endpoint; `data.secret` only in this response; SSRF validation; audit |
| `DELETE` | `/api/endpoints/{id}` | `204` | Delete endpoint; audit `endpoint.deleted` |
| `GET` | `/api/audit` | `200` | Tenant audit log; filters `action`, `subject_type` |

Lists use the Laravel Resource Collection format: `data`, `meta`, `links`; `per_page` defaults to 15, max 100. Errors are JSON; `422` returns `{"message":"...","errors":{...}}`. `POST /api/endpoints` accepts `{"url":"https://example.test/webhook","events":["order.paid"],"active":true}` (`active` is optional).

```bash
# list events
curl -s -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  'http://localhost:18088/api/events?status=processed&per_page=10'

# redrive an event
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/events/1/redrive

# create an endpoint (secret is visible only in this response)
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"url":"http://mock-provider:8080/webhook","events":["order.paid"]}' \
  http://localhost:18088/api/endpoints

# delete an endpoint
curl -s -o /dev/null -w '%{http_code}\n' -X DELETE \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/endpoints/1

# redrive a DLQ delivery and inspect it
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/deliveries/3/redrive
curl -s -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/deliveries/3
```

## Retries, backoff, DLQ and redrive

`attempts` is the number of started attempts (1..5); the limit is set by `WEBHOOK_HUB_INBOUND_MAX_ATTEMPTS` / `WEBHOOK_HUB_OUTBOUND_MAX_ATTEMPTS`. After failed attempt `k < max_attempts`, the job is released with a delay from the backoff array and ±`WEBHOOK_HUB_BACKOFF_JITTER_PERCENT` (20%) random jitter. The fifth step remains a reserve for larger attempt limits.

| Direction | Delays after failed attempts 1→4 | 5th attempt | DLQ status |
|---|---|---|---|
| Inbound | 10 s, 30 s, 60 s, 180 s | terminal error | `webhook_events.status = failed` |
| Outbound | 5 s, 30 s, 120 s, 600 s | terminal error | `outbound_deliveries.status = dead` |

**Inbound.** A handler error sets the event to `failed`, increments `attempts` and stores `last_error`; while `attempts < 5` the job is released with a delay, after the 5th failure the event stays `failed` (DLQ). Event redrive resets `attempts=0`, `status=queued`, `last_error=null`, `processed_at=null`, writes `event.redrive` to the audit log and enqueues `ProcessWebhookEvent`. Repeated redrive creates no duplicate orders (`orders` unique + `updateOrCreate`) or deliveries (`UNIQUE(endpoint_id, webhook_event_id)` + `firstOrCreate`).

**Outbound.** `2xx` → `delivered` (circuit breaker counter reset); `4xx` except `408`/`429`, `3xx` (redirects disabled), SSRF block or inactive endpoint → terminal `failed` without retries; `408`/`429`, `5xx`, timeout, network error → retry with backoff, after 5 attempts → `dead` (DLQ). Every attempt is stored in `delivery_attempts`. Delivery redrive resets `status=pending`, `attempts=0`, `next_attempt_at=null`, `last_response_code=null`, `last_error=null`, `delivered_at=null`, writes `delivery.redrive` to the audit log and enqueues `SendOutboundWebhook`. Redrive is available from API, admin and CLI: `php artisan webhook-hub:redrive-delivery {id}` / `webhook-hub:redrive-event {id}`.

**Scheduler** (`routes/console.php`, `scheduler` container): `webhook-hub:cleanup` hourly deletes terminal `webhook_events` (except active ones) and `delivery_attempts` older than `WEBHOOK_HUB_RETENTION_DAYS` (30 days); `webhook-hub:reopen-stale` every 5 minutes returns stuck `processing`/`delivering` older than `WEBHOOK_HUB_STALE_AFTER_MINUTES` (10 minutes) to the queue or DLQ; `queue:prune-failed --hours=168` daily and `horizon:snapshot` every 5 minutes.

## Circuit breaker

State is stored on the endpoint: `consecutive_failures` and `circuit_open_until`.

1. Every failed HTTP attempt (non-2xx, timeout, network error) increments `consecutive_failures`; SSRF blocks and inactive endpoints are not counted.
2. After 10 consecutive failures (`WEBHOOK_HUB_CIRCUIT_FAILURE_THRESHOLD`) the circuit opens for 15 minutes (`WEBHOOK_HUB_CIRCUIT_OPEN_MINUTES`).
3. While open, `SendOutboundWebhook` makes no HTTP request and reschedules the delivery for `circuit_open_until` without consuming an attempt.
4. After the pause, exactly one delivery acquires a probe run via a Redis lease (`Cache::add`, TTL 60 s, `WEBHOOK_HUB_CIRCUIT_PROBE_LEASE_SECONDS`); the rest are deferred by 5 s.
5. A successful probe resets `consecutive_failures=0` and `circuit_open_until=null`; a failure reopens the circuit for 15 minutes.

## SSRF policy

The check runs twice: on endpoint creation/edit (422 in the API, validation error in Filament) and before every outbound delivery. Only `http`/`https` without credentials in the URL are allowed; the host is resolved to IPv4/IPv6. Blocked ranges include `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.168.0.0/16`, documentation, multicast and reserved ranges, `::1`, `fc00::/7`, `fe80::/10`, `ff00::/8` and IPv4-mapped addresses.

The dev flag `ALLOW_PRIVATE_ENDPOINTS=true` allows private addresses; if `SSRF_ALLOWED_HOSTS` is non-empty (comma-separated hosts), only the listed hosts pass. `docker-compose.yml` enables the flag and `SSRF_ALLOWED_HOSTS=mock-provider`: `http://mock-provider:8080/webhook` works while `http://127.0.0.1:...`, `10.x`, `169.254.169.254` and `file://` are rejected. Production defaults are `ALLOW_PRIVATE_ENDPOINTS=false` and an empty `SSRF_ALLOWED_HOSTS`. The HTTP client follows no redirects, connect timeout 3 s, read timeout 5 s.

## Filament admin

`/admin` (Filament 5, Webhook Hub brand, Sky color):

- **Inbound events** (`/admin/events`) — events, filters by status, type, date and DLQ (`failed`); payload view; Redrive for `failed`.
- **Outbound deliveries** (`/admin/deliveries`) — deliveries, DLQ badge in navigation, status filter, payload, error and attempt history; Redrive for `failed`/`dead` with confirmation.
- **Endpoints** (`/admin/endpoints`) — create/edit/delete endpoints: tenant, SSRF-validated URL, event subscriptions, active flag; the secret is shown once in a persistent notification on creation.
- **Audit log** (`/admin/audit-logs`) — action log with filters ([screenshot](docs/admin-audit.png)).

Guests get `302` to `/admin/login`; users without `is_admin` get `403`.

![Filament admin: events → DLQ → redrive → delivered → audit](docs/admin-demo.gif)

Animation built from 7 real screenshots; individual PNGs are in [`docs/`](docs/).

## Security and observability

- **Secrets:** encrypted with the `encrypted` cast (`APP_KEY`), hidden via `$hidden`, never returned by the API after creation and never written to audit `meta`. Sanctum stores only a SHA-256 token hash.
- **Logs:** the `stderr` channel uses `App\Logging\JsonFormatter`, which recursively replaces values of keys `authorization`, `signature`, `secret`, `password`, `token`, `cookie`, `api_key` with `[REDACTED]`; context includes `request_id`, `tenant_id`, `event_id`, `delivery_id`, `attempt`.
- **`X-Request-Id`:** an incoming header (if it matches `[A-Za-z0-9._-]{1,64}`) or a UUID is echoed in the response and stored in `webhook_events.request_id`.
- **Throttling:** inbound per source (`429` + `Retry-After`), API per tenant; CSRF is disabled for `/webhooks/*`; `/api/*` uses bearer tokens.
- **Metrics:** `GET /metrics` (Prometheus, `text/plain`): `webhook_in_total{status}`, `webhook_out_total{status}`, `delivery_attempts_total`, `dlq_size`, `queue_size{queue}`.
- **Health:** `GET /up`; compose also checks the mock-provider `/health` and `horizon:status`.

## Tests and quality

```bash
make test      # docker compose --profile tools run --rm --build test
make lint      # Pint --test
make analyse   # phpstan analyse --memory-limit=1G --no-progress
```

- Pest: **161 tests, 1524 assertions** (Feature + Unit) on real PostgreSQL 16 and Redis 7 with no DB/queue mocks: signatures and tolerance, idempotency and concurrent duplicate insert, validation, `order.paid`/unknown types/handler errors, retries and backoff, redrive, outbound signatures and SSRF, circuit breaker with `travel`, throttling, timeouts, tenant isolation, API contract, Filament admin, scheduler, metrics and seeder.
- PCOV coverage: **93.9%** overall, domain services/actions ≥ 80%.
- `vendor/bin/pint --test`: 132 files clean.
- `vendor/bin/phpstan analyse`: Larastan level 6, 0 errors.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4, PostgreSQL 16, Redis 7, `composer validate --strict`, migrations/seeders, Pint, Larastan, Pest (coverage with `--min=80` on PHP 8.4), runtime image build with non-root `uid 10001` check and `gitleaks`.
- `docker compose run --rm app id` → `uid=10001(app) gid=10001(app)`.

## Trade-offs and limitations

- **HMAC scheme:** a shared secret is simple to integrate but must be transferred and rotated securely; the signature covers timestamp and raw body, and replays within tolerance are rejected by `external_id` idempotency.
- **At-least-once:** jobs and HTTP deliveries may repeat after a worker crash or timeout; side effects are protected by unique indexes and `updateOrCreate`/`firstOrCreate`. Exactly-once is not promised.
- **PostgreSQL 16 vs MySQL 8.4:** PostgreSQL 16 was chosen for image availability and portable migrations; there is no MySQL-specific code.
- **Redis queues vs RabbitMQ:** Redis + Horizon integrate natively with Laravel and need no separate broker; DLQ and attempt history live in PostgreSQL, which makes API/admin redrive simple.
- **Manual redrive:** an operator inspects the error and attempt history, fixes the cause, then runs redrive from API, admin or CLI; every redrive is audited. There is no bulk redrive or auto-recovery.
- **SSRF and DNS rebinding:** the check resolves the host and blocks private IPs, but the HTTP client resolves the name again when connecting; for strict production protection pin the validated IP or use an allowlisting proxy. Redirects, credentials in URLs and non-HTTP schemes are rejected.
- **Functional limitations:** only the `order.paid` handler is implemented; other event types are `ignored`. Inbound sources are managed via seeders/DB, while only outbound endpoints are editable in the admin. Secret rotation and API token revocation via UI are not implemented (tokens are issued via CLI; Sanctum tokens can be deleted natively). Retention deletes terminal inbound events and `delivery_attempts`, but not `outbound_deliveries` or `audit_logs`. Metrics are basic (Redis counters and DB gauges) with no histograms/tracing; flushing Redis resets counters. The circuit breaker stores state in PostgreSQL and the probe lease in Redis.
