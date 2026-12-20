# Laravel Webhook Hub

**Русский** | [English](README.en.md)

Мультитенантный хаб вебхуков на Laravel: приём подписанных входящих вебхуков с идемпотентностью, асинхронная обработка через Redis-очереди и Horizon с ретраями, backoff и DLQ, подписанные исходящие доставки с SSRF-защитой и circuit breaker, админка Filament и API на Sanctum.

> Все пароли, ключи и секреты в репозитории — демонстрационные (`demo-inbound-secret`, `demo-outbound-secret`, `demo-admin-password`, тестовый `APP_KEY`). Реальные внешние сервисы не используются: весь обмен идёт с локальным `mock-provider`.

[Демо-лог](docs/demo.log) · [Скриншоты](#админка-filament) · [Лицензия MIT](LICENSE)

## Возможности

- **Входящие вебхуки:** HMAC-SHA256-подпись с timestamp и tolerance, идемпотентность по `UNIQUE(source_id, external_id)`, валидация тела и размера (256 КБ), throttle по источнику, ответ `202` до обработки.
- **Обработка событий:** `order.paid` идемпотентно создаёт/обновляет заказ и инициирует доставки; неизвестные типы → `ignored`; ошибки обработчика → ретраи с backoff и DLQ после 5 попыток.
- **Исходящие доставки:** подписанные `POST`-запросы, SSRF-гард при создании endpoint и перед каждой отправкой, таймауты connect/read 3/5 с, запрет редиректов, история попыток, DLQ и ручной redrive.
- **Circuit breaker:** 10 подряд ошибок endpoint → пауза 15 минут, затем half-open пробная доставка с атомарной арендой; успех сбрасывает счётчик.
- **Мультитенантность:** Sanctum bearer-токены (в БД только SHA-256 хэш), глобальный tenant scope, чужие ресурсы → `404`, аудит действий.
- **Админка Filament:** события, доставки, DLQ-фильтр, redrive, endpoints, журнал аудита; гость → редирект на логин, не-админ → `403`.
- **Эксплуатация:** Horizon-очереди `webhooks-in`/`webhooks-out`, планировщик очистки и восстановления зависших записей, `/up`, `/metrics` (Prometheus), `X-Request-Id`, JSON-логи с редактированием секретов.

## Стек и версии

| Компонент | Версия |
|---|---|
| PHP | 8.4 (Docker-образ; `composer.json`: `^8.3`; CI-матрица 8.3 и 8.4) |
| Laravel | 13.x (`laravel/framework` 13.48.0) |
| Filament / Horizon / Sanctum | 5.x (5.12.7) / 5.x (5.52.0) / 4.x (4.5.0) |
| Pest / PHPUnit | 4.x (4.7.8) / 12.x (12.5.33) |
| Larastan (PHPStan) / Pint | 3.x (3.16.0, уровень 6) / 1.x (1.33.0) |
| PostgreSQL / Redis | 16 (`postgres:16-alpine`) / 7 (`redis:7-alpine`, `phpredis`) |
| Docker | multi-stage `Dockerfile` на `alpine:3.25`, runtime-пользователь `app` (uid 10001) |

**PostgreSQL 16** выбран вместо MySQL 8.4: миграции написаны переносимым Schema Builder без MySQL-специфичного SQL, CI и локальные тесты используют PostgreSQL 16.

## Архитектура

```mermaid
flowchart LR
  SRC[Отправитель] -->|"POST /webhooks/{source}"| WH[WebhookController + Verify + Throttle]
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
  ADMIN[Filament /admin] -->|"redrive, endpoints, аудит"| DB
  SCHED[Scheduler: cleanup + reopen-stale] --> DB
```

- `POST /webhooks/{source}` проверяет подпись и timestamp, в одной транзакции создаёт `webhook_events` и ставит `ProcessWebhookEvent` в `webhooks-in` (ответ `202` до обработки). Повтор ловится по уникальному индексу и возвращает `200 {"status":"duplicate"}` без новой записи и job.
- `OrderPaidHandler` делает `updateOrCreate` заказа по `(tenant_id, external_id)` и `firstOrCreate` доставок по `(endpoint_id, webhook_event_id)`, затем ставит `SendOutboundWebhook`.
- `SendOutboundWebhook` проверяет SSRF-гард и circuit breaker, подписывает тело новым timestamp и сохраняет попытку в `delivery_attempts`. API, админка и CLI используют общие действия redrive и пишут в `audit_logs`.

## Схема БД

Внешние ключи — `ON DELETE CASCADE` (для `outbound_deliveries.webhook_event_id` — `nullOnDelete`).

| Таблица | Ключевые поля и ограничения | Назначение |
|---|---|---|
| `tenants` | `id`, `name` | Владелец ресурсов; субъект Sanctum-токена |
| `users` | `id`, `name`, `email` unique, `password`, `is_admin` | Пользователи админки (`is_admin` → `/admin`) |
| `webhook_sources` | `tenant_id`, `slug` unique, `secret_encrypted`, `signature_header`, `timestamp_header`, `tolerance_seconds`, `active` | Входящие источники; секрет зашифрован (`encrypted` cast) |
| `webhook_events` | `tenant_id`, `source_id`, `external_id`, `event_type`, `payload` json, `raw_size`, `signature_valid`, `status`, `attempts`, `last_error`, `request_id`, `received_at`, `processed_at`; `UNIQUE(source_id, external_id)` | Входящие события: `received/queued/processing/processed/failed/ignored/duplicate` |
| `orders` | `tenant_id`, `external_id`, `status`, `amount_minor`, `paid_at`; `UNIQUE(tenant_id, external_id)` | Результат `order.paid`; идемпотентность побочного эффекта |
| `outbound_endpoints` | `tenant_id`, `url`, `secret_encrypted`, `events` json, `active`, `consecutive_failures`, `circuit_open_until` | Подписанные получатели и состояние circuit breaker |
| `outbound_deliveries` | `tenant_id`, `endpoint_id`, `webhook_event_id` nullable, `event_type`, `webhook_id` uuid unique, `payload` json, `status`, `attempts`, `next_attempt_at`, `last_response_code`, `last_error`, `delivered_at`; `UNIQUE(endpoint_id, webhook_event_id)` | Исходящие доставки: `pending/delivering/delivered/failed/dead` |
| `delivery_attempts` | `delivery_id`, `attempt`, `status_code`, `response_ms`, `error`, `started_at`, `finished_at` | История каждой HTTP-попытки |
| `audit_logs` | `tenant_id` nullable, `actor_type`, `actor_id`, `action`, `subject_type`, `subject_id`, `meta` json, `created_at` | Аудит `endpoint.created/deleted`, `event.redrive`, `delivery.redrive` |
| `personal_access_tokens` | Sanctum: `tokenable`, `name`, `token` (SHA-256 хэш), `abilities`, `last_used_at`, `expires_at` | API-токены тенантов; plaintext показывается один раз |

## Быстрый старт

Требования: Docker Engine + Compose v2, `make`, `bash`, `curl`. PHP/Composer на хосте не нужны — всё выполняется в контейнерах.

```bash
cp .env.example .env       # опционально: значения по умолчанию подходят для демо
make up                    # postgres, redis, mock-provider, init, app, horizon, scheduler
curl -i http://localhost:18088/up          # 200
make demo                  # полный end-to-end сценарий (вывод см. в docs/demo.log)
make test                  # Pest в tools-профиле на реальных PostgreSQL + Redis
make lint                  # Pint --test
make analyse               # Larastan/PHPStan, уровень 6
make down                  # остановить
make clean                 # остановить и удалить volume'ы
```

`make up` запускает одноразовый `init` (`migrate --force && db:seed --force`), который создаёт демо-тенанта `Demo Tenant`, источник `demo` с секретом `demo-inbound-secret`, endpoint `http://mock-provider:8080/webhook` с секретом `demo-outbound-secret` и админа `admin@example.test` / `demo-admin-password`.

| Сервис | Порт хоста | Переменная |
|---|---|---|
| Application (HTTP) | 18088 | `APP_PORT` |
| mock-provider | 18089 | `MOCK_PROVIDER_PORT` |
| PostgreSQL | 15432 | `POSTGRES_PORT` |
| Redis | 16379 | `REDIS_PORT` |
| Adminer (`--profile adminer`) | 18090 | `ADMINER_PORT` |

```bash
docker compose --profile adminer up -d adminer   # http://localhost:18090 (server: postgres, webhook/webhook/webhook_hub)
```

Админка Filament: <http://localhost:18088/admin>, логин `admin@example.test`, пароль `demo-admin-password` (только демо). Гость перенаправляется на `/admin/login`, пользователь без `is_admin` получает `403`.

`scripts/demo.sh` поднимает стек, сбрасывает состояние `mock-provider`, подписывает и отправляет реальные HTTP-запросы, ждёт обработки через Horizon/Redis и проверяет состояние в PostgreSQL. На время запуска демо переопределяет только `WEBHOOK_HUB_OUTBOUND_BACKOFF=2,4,8,16,32` и `WEBHOOK_HUB_BACKOFF_JITTER_PERCENT=0`; production/dev-значения по умолчанию — `5,30,120,600,1800` с jitter ±20%. Демо использует уникальный `external_id` на каждый запуск и воспроизводимо без очистки volume'ов. Актуальный вывод — [`docs/demo.log`](docs/demo.log).

## Формат подписи

### Входящие вебхуки

Для источника `demo` (настраивается в `webhook_sources`):

- `X-Timestamp` — Unix-время в секундах. Допуск по умолчанию `tolerance_seconds = 300`: `abs(now - timestamp) <= tolerance`, иначе `401`.
- `X-Signature` — `sha256=<hex>` (префикс необязателен, допускается голый hex): `HMAC-SHA256(key = secret источника, message = "<timestamp>.<сырое тело>")`. Сравнение через `hash_equals`, тело подписывается до JSON-декодирования.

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

| Код | Ситуация | Тело |
|---|---|---|
| `202` | Новое событие принято и поставлено в очередь | `{"status":"accepted","event_id":"<id>"}` |
| `200` | Повтор того же `external_id` у этого источника | `{"status":"duplicate"}` |
| `400` | Тело не является валидным JSON | `{"message":"Invalid JSON body."}` |
| `401` | Нет/неверная подпись или timestamp вне tolerance | `{"message":"..."}` |
| `404` | Неизвестный или неактивный `source` | `{"message":"Webhook source not found."}` |
| `413` | Тело больше 256 КБ (`WEBHOOK_HUB_INBOUND_MAX_BYTES`) | `{"message":"Payload too large."}` |
| `422` | Нет `external_id`/`type`/`data`, `data` не объект и т.п. | `{"message":"...","errors":{...}}` |
| `429` | Превышен лимит источника (`WEBHOOK_HUB_INBOUND_RATE_LIMIT`, 120/мин) | `{"message":"Too many requests."}` + `Retry-After` |

`external_id` — строка до 128 символов, `type` — строка до 255, `data` — JSON-объект. Для `order.paid` ожидаются `amount_minor` (целое ≥ 0 или десятичная строка) и опционально `paid_at` (ISO-8601). Событие становится `processed` после создания/обновления заказа и постановки доставок; неизвестный `type` — `ignored` без ошибки.

### Исходящие вебхуки

Каждая доставка отправляет сохранённый на момент создания конверт:

```json
{
  "id": "49bb2780-b8a5-42bb-9d59-6b09ae4ed7f3",
  "type": "order.paid",
  "data": {"external_id": "order-1001", "status": "paid", "amount_minor": 1999, "paid_at": "2026-12-20T12:00:00+00:00"},
  "occurred_at": "2026-12-20T12:00:01+00:00"
}
```

Заголовки: `X-Webhook-Id` (UUID доставки, совпадает с `payload.id`), `X-Webhook-Timestamp` (Unix-время попытки, пересчитывается перед каждой попыткой), `X-Webhook-Signature` — `sha256=<hex>`, где `HMAC-SHA256(key = secret endpoint'а, message = "<timestamp>.<сырое тело>")`, а также `Content-Type: application/json` и `User-Agent: laravel-webhook-hub/1.0`. Тело не меняется между ретраями, подпись пересчитывается с новым timestamp. `mock-provider` проверяет её как внешний получатель и отдаёт результат в `GET /received` (`signature_valid`). Секрет endpoint'а (`whsec_<48 hex>`) хранится зашифрованным и возвращается только один раз — в `201` ответе `POST /api/endpoints` (`data.secret`) или в уведомлении админки при создании.

## API (Sanctum, multi-tenant)

Токен выпускается для тенанта и хранится Sanctum только как SHA-256 хэш; plaintext выводится один раз:

```bash
TOKEN=$(docker compose exec -T app php artisan webhook-hub:issue-token "Demo Tenant" --name=local | tail -n 1 | tr -d '\r\n')
```

Запросы `/api/*` требуют `Authorization: Bearer $TOKEN` и `Accept: application/json`, ограничены throttle `WEBHOOK_HUB_API_RATE_LIMIT` (60/мин на тенанта) и выполняются в tenant-контексте: чужие ресурсы → `404`.

| Метод | Путь | Успех | Описание |
|---|---|---|---|
| `GET` | `/api/events` | `200` | Пагинированный список событий; фильтры `status`, `type`, `from`, `to` |
| `GET` | `/api/events/{id}` | `200` | Событие с payload и статусом |
| `GET` | `/api/events/{id}/export` | `200` | JSON-экспорт события (`Content-Disposition: attachment`) |
| `POST` | `/api/events/{id}/redrive` | `202` | Сброс события в `queued`, `attempts=0`, job и аудит `event.redrive` |
| `GET` | `/api/deliveries` | `200` | Пагинированный список доставок; фильтры `status`, `endpoint_id` |
| `GET` | `/api/deliveries/{id}` | `200` | Доставка с историей попыток `attempt_history` |
| `POST` | `/api/deliveries/{id}/redrive` | `202` | Сброс доставки в `pending`, `attempts=0`, job и аудит `delivery.redrive` |
| `GET` | `/api/endpoints` | `200` | Список endpoint'ов тенанта (без секретов) |
| `POST` | `/api/endpoints` | `201` | Создать endpoint; `data.secret` только в этом ответе; SSRF-валидация; аудит |
| `DELETE` | `/api/endpoints/{id}` | `204` | Удалить endpoint; аудит `endpoint.deleted` |
| `GET` | `/api/audit` | `200` | Журнал аудита тенанта; фильтры `action`, `subject_type` |

Списки используют формат Laravel Resource Collection: `data`, `meta`, `links`; `per_page` по умолчанию 15, максимум 100. Ошибки — JSON; для `422` — `{"message":"...","errors":{...}}`. `POST /api/endpoints` принимает `{"url":"https://example.test/webhook","events":["order.paid"],"active":true}` (`active` опционален).

```bash
# список событий
curl -s -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  'http://localhost:18088/api/events?status=processed&per_page=10'

# redrive события
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/events/1/redrive

# создать endpoint (секрет виден только в этом ответе)
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"url":"http://mock-provider:8080/webhook","events":["order.paid"]}' \
  http://localhost:18088/api/endpoints

# удалить endpoint
curl -s -o /dev/null -w '%{http_code}\n' -X DELETE \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/endpoints/1

# redrive доставки из DLQ и её состояние
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/deliveries/3/redrive
curl -s -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  http://localhost:18088/api/deliveries/3
```

## Ретраи, backoff, DLQ и redrive

`attempts` — число начатых попыток (1..5), максимум задаётся `WEBHOOK_HUB_INBOUND_MAX_ATTEMPTS` / `WEBHOOK_HUB_OUTBOUND_MAX_ATTEMPTS`. После неудачной попытки `k < max_attempts` job освобождается с задержкой из массива backoff и случайным jitter ±`WEBHOOK_HUB_BACKOFF_JITTER_PERCENT` (20%). Пятая ступень массивов остаётся резервом при увеличении лимита попыток.

| Направление | Задержки после неудачных попыток 1→4 | 5-я попытка | DLQ-статус |
|---|---|---|---|
| Входящие | 10 с, 30 с, 60 с, 180 с | терминальная ошибка | `webhook_events.status = failed` |
| Исходящие | 5 с, 30 с, 120 с, 600 с | терминальная ошибка | `outbound_deliveries.status = dead` |

**Входящие.** Ошибка обработчика переводит событие в `failed`, увеличивает `attempts` и сохраняет `last_error`; пока `attempts < 5`, job освобождается с задержкой, после 5-й неудачи событие остаётся `failed` (DLQ). Redrive события сбрасывает `attempts=0`, `status=queued`, `last_error=null`, `processed_at=null`, пишет `event.redrive` в аудит и ставит `ProcessWebhookEvent`. Повторный redrive не создаёт дублей заказа (`orders` unique + `updateOrCreate`) и доставок (`UNIQUE(endpoint_id, webhook_event_id)` + `firstOrCreate`).

**Исходящие.** `2xx` → `delivered` (счётчик circuit breaker сбрасывается); `4xx` кроме `408`/`429`, `3xx` (редиректы запрещены), блокировка SSRF или неактивный endpoint → терминальный `failed` без ретраев; `408`/`429`, `5xx`, таймаут, сетевая ошибка → ретрай с backoff, после 5 попыток → `dead` (DLQ). Каждая попытка пишется в `delivery_attempts`. Redrive доставки сбрасывает `status=pending`, `attempts=0`, `next_attempt_at=null`, `last_response_code=null`, `last_error=null`, `delivered_at=null`, пишет `delivery.redrive` в аудит и ставит `SendOutboundWebhook`. Redrive доступен из API, админки и CLI: `php artisan webhook-hub:redrive-delivery {id}` / `webhook-hub:redrive-event {id}`.

**Планировщик** (`routes/console.php`, контейнер `scheduler`): `webhook-hub:cleanup` ежечасно удаляет терминальные `webhook_events` (кроме активных) и `delivery_attempts` старше `WEBHOOK_HUB_RETENTION_DAYS` (30 дней); `webhook-hub:reopen-stale` каждые 5 минут возвращает зависшие `processing`/`delivering` старше `WEBHOOK_HUB_STALE_AFTER_MINUTES` (10 минут) в очередь или DLQ; `queue:prune-failed --hours=168` ежедневно и `horizon:snapshot` каждые 5 минут.

## Circuit breaker

Состояние хранится на endpoint'е: `consecutive_failures` и `circuit_open_until`.

1. Каждая неудачная HTTP-попытка (не-2xx, таймаут, сетевая ошибка) увеличивает `consecutive_failures`; блокировка SSRF и неактивный endpoint не считаются.
2. После 10 подряд неудач (`WEBHOOK_HUB_CIRCUIT_FAILURE_THRESHOLD`) цепь открывается на 15 минут (`WEBHOOK_HUB_CIRCUIT_OPEN_MINUTES`).
3. Пока цепь открыта, `SendOutboundWebhook` не делает HTTP-запрос, а переносит доставку на `circuit_open_until`, не расходуя попытку.
4. После паузы ровно одна доставка захватывает пробный прогон через Redis-аренду (`Cache::add`, TTL 60 с, `WEBHOOK_HUB_CIRCUIT_PROBE_LEASE_SECONDS`); остальные откладываются на 5 с.
5. Успех пробной доставки сбрасывает `consecutive_failures=0` и `circuit_open_until=null`; неудача снова открывает цепь на 15 минут.

## SSRF-политика

Проверка выполняется дважды: при создании/редактировании endpoint'а (422 в API, ошибка валидации в Filament) и перед каждой исходящей доставкой. Разрешены только `http`/`https` без логина/пароля в URL; хост резолвится в IPv4/IPv6. Блокируются `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.168.0.0/16`, документационные и multicast/reserved диапазоны, `::1`, `fc00::/7`, `fe80::/10`, `ff00::/8` и IPv4-mapped адреса.

Dev-флаг `ALLOW_PRIVATE_ENDPOINTS=true` разрешает приватные адреса; если при этом `SSRF_ALLOWED_HOSTS` не пуст (хосты через запятую), пропускаются только перечисленные хосты. В `docker-compose.yml` включены флаг и `SSRF_ALLOWED_HOSTS=mock-provider`: `http://mock-provider:8080/webhook` работает, а `http://127.0.0.1:...`, `10.x`, `169.254.169.254` и `file://` отклоняются. В production по умолчанию `ALLOW_PRIVATE_ENDPOINTS=false` и пустой `SSRF_ALLOWED_HOSTS`. HTTP-клиент не следует редиректам, connect timeout 3 с, read timeout 5 с.

## Админка Filament

`/admin` (Filament 5, бренд Webhook Hub, цвет Sky):

- **Inbound events** (`/admin/events`) — события, фильтры по статусу, типу, дате и DLQ (`failed`); карточка с payload; Redrive для `failed`.
- **Outbound deliveries** (`/admin/deliveries`) — доставки, бейдж DLQ в навигации, фильтр статуса, карточка с payload, ошибкой и историей попыток; Redrive для `failed`/`dead` с подтверждением.
- **Endpoints** (`/admin/endpoints`) — создание/редактирование/удаление endpoint'ов: тенант, URL с SSRF-валидацией, подписки на события, активность; при создании секрет показывается один раз в persistent-уведомлении.
- **Audit log** (`/admin/audit-logs`) — журнал действий с фильтрами ([скриншот](docs/admin-audit.png)).

Гость получает `302` на `/admin/login`, пользователь без `is_admin` — `403`.

![Админка Filament: события → DLQ → redrive → delivered → аудит](docs/admin-demo.gif)

Анимация из 7 реальных скриншотов; отдельные PNG лежат в [`docs/`](docs/).

## Безопасность и наблюдаемость

- **Секреты:** шифруются `encrypted` cast (ключ `APP_KEY`), скрыты в `$hidden`, не возвращаются в API после создания и не попадают в `meta` аудита. Sanctum хранит только SHA-256 хэш токена.
- **Логи:** канал `stderr` использует `App\Logging\JsonFormatter`, который рекурсивно заменяет значения ключей `authorization`, `signature`, `secret`, `password`, `token`, `cookie`, `api_key` на `[REDACTED]`; контекст включает `request_id`, `tenant_id`, `event_id`, `delivery_id`, `attempt`.
- **`X-Request-Id`:** входящий заголовок (если соответствует `[A-Za-z0-9._-]{1,64}`) или UUID возвращается в ответе и сохраняется в `webhook_events.request_id`.
- **Throttle:** входящие — по источнику (`429` + `Retry-After`), API — по тенанту; CSRF отключён для `/webhooks/*`, `/api/*` — bearer-токен.
- **Метрики:** `GET /metrics` (Prometheus, `text/plain`): `webhook_in_total{status}`, `webhook_out_total{status}`, `delivery_attempts_total`, `dlq_size`, `queue_size{queue}`.
- **Healthcheck:** `GET /up`; в compose проверяются также `/health` mock-provider'а и `horizon:status`.

## Тесты и качество

```bash
make test      # docker compose --profile tools run --rm --build test
make lint      # Pint --test
make analyse   # phpstan analyse --memory-limit=1G --no-progress
```

- Pest: **161 тест, 1524 assertions** (Feature + Unit) на реальных PostgreSQL 16 и Redis 7 без моков БД/очередей: подписи и tolerance, идемпотентность и конкурентная вставка дубля, валидация, обработка `order.paid`/неизвестных типов/ошибок, ретраи и backoff, redrive, исходящие подписи и SSRF, circuit breaker с `travel`, throttle, таймауты, изоляция тенантов, API-контракт, Filament-админка, планировщик, метрики и сидер.
- Покрытие PCOV: **93.9%** суммарно, доменные сервисы/действия ≥ 80%.
- `vendor/bin/pint --test`: 132 файла без замечаний.
- `vendor/bin/phpstan analyse`: Larastan уровень 6, 0 ошибок.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4, PostgreSQL 16, Redis 7, `composer validate --strict`, миграции/сиды, Pint, Larastan, Pest (на PHP 8.4 — с покрытием и порогом `--min=80`), сборка runtime-образа с проверкой non-root `uid 10001` и `gitleaks`.
- `docker compose run --rm app id` → `uid=10001(app) gid=10001(app)`.

## Trade-offs и ограничения

- **HMAC-схема:** общий секрет прост в интеграции, но требует безопасной передачи и ротации; подпись покрывает timestamp и сырое тело, replay в пределах tolerance отсекается идемпотентностью по `external_id`.
- **At-least-once:** job и HTTP-доставка могут повториться после сбоя worker'а или таймаута; побочные эффекты защищены уникальными индексами и `updateOrCreate`/`firstOrCreate`. Exactly-once не обещается.
- **PostgreSQL 16 vs MySQL 8.4:** выбран PostgreSQL 16 из-за доступности образа и переносимых миграций; в коде нет MySQL-специфичных конструкций.
- **Redis-очереди vs RabbitMQ:** Redis + Horizon нативно интегрированы с Laravel и не требуют отдельного брокера; DLQ и история попыток хранятся в PostgreSQL, что удобно для redrive через API/админку.
- **Ручной redrive:** оператор сначала смотрит ошибку и историю попыток, чинит причину, затем запускает redrive из API, админки или CLI; все redrive пишутся в аудит. Массового redrive и авто-восстановления нет.
- **SSRF и DNS rebinding:** проверка резолвит хост и блокирует приватные IP, но между проверкой и соединением HTTP-клиент резолвит имя ещё раз; для строгой защиты в production стоит закрепить проверенный IP или использовать proxy с allowlist. Редиректы, логин/пароль в URL и не-HTTP схемы запрещены.
- **Функциональные ограничения:** реализован обработчик `order.paid`; другие типы событий игнорируются (`ignored`). Входящие источники управляются через сиды/БД, в админке редактируются только исходящие endpoints. Ротация секретов и revoke API-токенов через UI не реализованы (токены выпускаются CLI-командой, Sanctum-токены можно удалить штатно). Retention очищает терминальные входящие события и `delivery_attempts`, но не удаляет `outbound_deliveries` и `audit_logs`. Метрики базовые (счётчики в Redis и gauge из БД), без гистограмм/трейсинга; сброс Redis обнуляет счётчики. Circuit breaker хранит состояние в PostgreSQL, пробная аренда — в Redis.
