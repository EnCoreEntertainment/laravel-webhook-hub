#!/usr/bin/env bash
#
# End-to-end demo for the Laravel Webhook Hub.
#
# Starts the Docker Compose stack, drives real HTTP requests and real Redis
# queues through Horizon and checks the resulting PostgreSQL state.
#
# The demo intentionally uses a short outbound backoff (2, 4, 8, 16 seconds,
# zero jitter) so all five attempts finish in about half a minute. Production
# defaults stay 5, 30, 120, 600, 1800 seconds with +/-20% jitter.

set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE="${COMPOSE:-docker compose}"
APP_PORT="${APP_PORT:-18088}"
MOCK_PORT="${MOCK_PROVIDER_PORT:-18089}"
APP_URL="http://127.0.0.1:${APP_PORT}"
MOCK_URL="http://127.0.0.1:${MOCK_PORT}"

SOURCE_SLUG="${DEMO_SOURCE_SLUG:-demo}"
INBOUND_SECRET="${DEMO_INBOUND_SECRET:-demo-inbound-secret}"
TENANT_NAME="${DEMO_TENANT_NAME:-Demo Tenant}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.test}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-demo-admin-password}"

# Short, strictly growing schedule for a fast deterministic demo.
export WEBHOOK_HUB_OUTBOUND_BACKOFF="${WEBHOOK_HUB_OUTBOUND_BACKOFF:-2,4,8,16,32}"
export WEBHOOK_HUB_BACKOFF_JITTER_PERCENT="${WEBHOOK_HUB_BACKOFF_JITTER_PERCENT:-0}"

TMP_DIR="$(mktemp -d)"
cleanup() {
  rm -rf "$TMP_DIR"
}
trap cleanup EXIT

step() {
  printf '\n== %s ==\n' "$1"
}

ok() {
  printf 'OK: %s\n' "$1"
}

fail() {
  printf 'ERROR: %s\n' "$1" >&2
  exit 1
}

db_query() {
  $COMPOSE exec -T postgres psql -X -v ON_ERROR_STOP=1 -U webhook -d webhook_hub -Atc "$1"
}

json_field() {
  local key="$1" file="$2"
  $COMPOSE exec -T -e JSON_KEY="$key" app php -r '
    $data = json_decode(stream_get_contents(STDIN), true);
    $key = (string) getenv("JSON_KEY");
    if (! is_array($data) || ! array_key_exists($key, $data)) {
        exit(0);
    }
    $value = $data[$key];
    echo is_bool($value) ? ($value ? "true" : "false") : (string) $value;
  ' < "$file"
}

sign_inbound() {
  local timestamp="$1" body="$2" secret="$3"
  $COMPOSE exec -T app php -r 'echo hash_hmac("sha256", $argv[1], $argv[2]);' -- "${timestamp}.${body}" "$secret"
}

post_webhook() {
  local timestamp="$1" body="$2" signature="$3" output="$4"
  local -a signature_args=()
  if [[ -n "$signature" ]]; then
    signature_args=(-H "X-Signature: sha256=${signature}")
  fi

  curl -sS -o "$output" -w '%{http_code}' \
    -X POST "${APP_URL}/webhooks/${SOURCE_SLUG}" \
    -H 'Content-Type: application/json' \
    -H "X-Timestamp: ${timestamp}" \
    "${signature_args[@]}" \
    --data-binary "$body"
}

make_payload() {
  local external_id="$1"
  printf '{"external_id":"%s","type":"order.paid","data":{"amount_minor":1999,"paid_at":"%s"}}' \
    "$external_id" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
}

wait_sql_value() {
  local description="$1" expected="$2" timeout="$3" sql="$4"
  local deadline=$((SECONDS + timeout)) value=""
  while (( SECONDS < deadline )); do
    value="$(db_query "$sql" 2>/dev/null || true)"
    if [[ "$value" == "$expected" ]]; then
      return 0
    fi
    sleep 1
  done
  fail "timeout waiting for ${description} (expected '${expected}', got '${value}')"
}

wait_for_http() {
  local description="$1" url="$2" expected="$3" timeout="$4"
  local deadline=$((SECONDS + timeout)) code="000"
  while (( SECONDS < deadline )); do
    code="$(curl -sS -o /dev/null -w '%{http_code}' "$url" 2>/dev/null || true)"
    if [[ "$code" == "$expected" ]]; then
      return 0
    fi
    sleep 1
  done
  fail "timeout waiting for ${description} at ${url} (expected HTTP ${expected}, got ${code})"
}

RUN_ID="$(date -u +%Y%m%d%H%M%S)-$$"
EXTERNAL_ID="order-${RUN_ID}"
DLQ_EXTERNAL_ID="order-${RUN_ID}-dlq"
BAD_SIG_EXTERNAL_ID="order-${RUN_ID}-bad-signature"
EXPIRED_EXTERNAL_ID="order-${RUN_ID}-expired"

step "1/7 Starting the stack (build, migrations, seeders, health checks)"
$COMPOSE up -d --build
wait_for_http "application /up" "${APP_URL}/up" 200 180
wait_for_http "mock-provider /health" "${MOCK_URL}/health" 200 120
wait_sql_value "PostgreSQL readiness" "1" 60 "select 1"

deadline=$((SECONDS + 120))
while (( SECONDS < deadline )); do
  if $COMPOSE exec -T horizon sh -c 'php artisan horizon:status 2>/dev/null | grep -q running' >/dev/null 2>&1; then
    break
  fi
  sleep 1
done
$COMPOSE exec -T horizon sh -c 'php artisan horizon:status | grep -q running' >/dev/null \
  || fail "Horizon is not running"
$COMPOSE ps --status running --services | grep -qx 'scheduler' || fail "scheduler container is not running"
deadline=$((SECONDS + 60))
while (( SECONDS < deadline )); do
  if $COMPOSE ps -a --format '{{.Service}} {{.State}} {{.ExitCode}}' | grep -q '^init exited 0$'; then
    break
  fi
  sleep 1
done
$COMPOSE ps -a --format '{{.Service}} {{.State}} {{.ExitCode}}' | grep -q '^init exited 0$' \
  || fail "init service (migrations + seeders) did not exit with code 0"

curl -fsS -X POST "${MOCK_URL}/reset" >/dev/null
ok "stack is up: app=${APP_URL}, mock-provider=${MOCK_URL}, Horizon and scheduler running"

step "2/7 Signed order.paid -> 202, event processed, order created, outbound delivered"
BODY="$(make_payload "$EXTERNAL_ID")"
TIMESTAMP="$(date +%s)"
SIGNATURE="$(sign_inbound "$TIMESTAMP" "$BODY" "$INBOUND_SECRET")"

CODE="$(post_webhook "$TIMESTAMP" "$BODY" "$SIGNATURE" "$TMP_DIR/accepted.json")"
[[ "$CODE" == "202" ]] || fail "expected 202 for valid webhook, got ${CODE}: $(cat "$TMP_DIR/accepted.json")"
STATUS="$(json_field status "$TMP_DIR/accepted.json")"
EVENT_ID="$(json_field event_id "$TMP_DIR/accepted.json")"
[[ "$STATUS" == "accepted" ]] || fail "expected accepted status, got '${STATUS}'"
[[ "$EVENT_ID" =~ ^[0-9]+$ ]] || fail "missing event_id in response: $(cat "$TMP_DIR/accepted.json")"
printf 'POST /webhooks/%s -> %s %s (event_id=%s)\n' "$SOURCE_SLUG" "$CODE" "$(cat "$TMP_DIR/accepted.json")" "$EVENT_ID"

wait_sql_value "event ${EVENT_ID} processed" "processed" 30 \
  "select status from webhook_events where id = ${EVENT_ID}"
ok "event ${EVENT_ID} is processed"

ORDER_ROW="$(db_query "select status || '|' || amount_minor from orders where tenant_id = (select tenant_id from webhook_events where id = ${EVENT_ID}) and external_id = '${EXTERNAL_ID}'")"
[[ "$ORDER_ROW" == "paid|1999" ]] || fail "unexpected order row: '${ORDER_ROW}'"
ok "order ${EXTERNAL_ID} created exactly once (${ORDER_ROW})"

DELIVERY_ROW=""
deadline=$((SECONDS + 30))
while (( SECONDS < deadline )); do
  DELIVERY_ROW="$(db_query "select id || '|' || status || '|' || attempts from outbound_deliveries where webhook_event_id = ${EVENT_ID} order by id limit 1" 2>/dev/null || true)"
  if [[ "$DELIVERY_ROW" == *"|delivered|1" ]]; then
    break
  fi
  sleep 1
done
[[ "$DELIVERY_ROW" == *"|delivered|1" ]] || fail "delivery was not delivered on first attempt: '${DELIVERY_ROW}'"
DELIVERY_ID="${DELIVERY_ROW%%|*}"
ok "outbound delivery ${DELIVERY_ID} delivered on attempt 1"

deadline=$((SECONDS + 15))
MOCK_HEALTH=""
while (( SECONDS < deadline )); do
  MOCK_HEALTH="$(curl -fsS "${MOCK_URL}/health")"
  if [[ "$MOCK_HEALTH" == *'"received_count":1'* ]]; then
    break
  fi
  sleep 1
done
MOCK_RECEIVED="$(curl -fsS "${MOCK_URL}/received")"
[[ "$MOCK_RECEIVED" == *'"signature_valid":true'* ]] || fail "mock-provider did not receive a valid outbound signature: ${MOCK_RECEIVED}"
[[ "$MOCK_RECEIVED" == *'"type":"order.paid"'* ]] || fail "mock-provider payload has no order.paid type: ${MOCK_RECEIVED}"
[[ "$MOCK_RECEIVED" == *'"amount_minor":1999'* ]] || fail "mock-provider payload has no amount_minor: ${MOCK_RECEIVED}"
ok "mock-provider received the delivery with a valid X-Webhook-Signature (HTTP 200)"

step "3/7 Duplicate external_id -> 200 duplicate, no extra order, event, job or delivery"
CODE="$(post_webhook "$TIMESTAMP" "$BODY" "$SIGNATURE" "$TMP_DIR/duplicate.json")"
[[ "$CODE" == "200" ]] || fail "expected 200 for duplicate webhook, got ${CODE}: $(cat "$TMP_DIR/duplicate.json")"
[[ "$(cat "$TMP_DIR/duplicate.json")" == *'"status":"duplicate"'* ]] || fail "unexpected duplicate response: $(cat "$TMP_DIR/duplicate.json")"
sleep 2
ORDER_COUNT="$(db_query "select count(*) from orders where external_id = '${EXTERNAL_ID}'")"
EVENT_COUNT="$(db_query "select count(*) from webhook_events where external_id = '${EXTERNAL_ID}'")"
DELIVERY_COUNT="$(db_query "select count(*) from outbound_deliveries where webhook_event_id = ${EVENT_ID}")"
MOCK_COUNT="$(curl -fsS "${MOCK_URL}/health")"
[[ "$ORDER_COUNT" == "1" ]] || fail "duplicate created extra orders: ${ORDER_COUNT}"
[[ "$EVENT_COUNT" == "1" ]] || fail "duplicate stored extra events: ${EVENT_COUNT}"
[[ "$DELIVERY_COUNT" == "1" ]] || fail "duplicate created extra deliveries: ${DELIVERY_COUNT}"
[[ "$MOCK_COUNT" == *'"received_count":1'* ]] || fail "duplicate triggered another outbound delivery: ${MOCK_COUNT}"
printf 'Repeat -> %s %s; counts: events=%s orders=%s deliveries=%s mock_received=1\n' \
  "$CODE" "$(cat "$TMP_DIR/duplicate.json")" "$EVENT_COUNT" "$ORDER_COUNT" "$DELIVERY_COUNT"
ok "duplicate is idempotent"

step "4/7 Invalid signature, missing signature and expired timestamp -> 401"
BAD_BODY="$(make_payload "$BAD_SIG_EXTERNAL_ID")"
NOW="$(date +%s)"
BAD_SIGNATURE="$(sign_inbound "$NOW" "$BAD_BODY" "wrong-secret")"
CODE="$(post_webhook "$NOW" "$BAD_BODY" "$BAD_SIGNATURE" "$TMP_DIR/bad-signature.json")"
[[ "$CODE" == "401" ]] || fail "expected 401 for invalid signature, got ${CODE}"
printf 'Invalid signature -> %s %s\n' "$CODE" "$(cat "$TMP_DIR/bad-signature.json")"

CODE="$(post_webhook "$NOW" "$BAD_BODY" "" "$TMP_DIR/missing-signature.json")"
[[ "$CODE" == "401" ]] || fail "expected 401 for missing signature, got ${CODE}"
printf 'Missing signature -> %s %s\n' "$CODE" "$(cat "$TMP_DIR/missing-signature.json")"

EXPIRED_BODY="$(make_payload "$EXPIRED_EXTERNAL_ID")"
EXPIRED_TS=$((NOW - 600))
EXPIRED_SIGNATURE="$(sign_inbound "$EXPIRED_TS" "$EXPIRED_BODY" "$INBOUND_SECRET")"
CODE="$(post_webhook "$EXPIRED_TS" "$EXPIRED_BODY" "$EXPIRED_SIGNATURE" "$TMP_DIR/expired.json")"
[[ "$CODE" == "401" ]] || fail "expected 401 for expired timestamp, got ${CODE}"
printf 'Expired timestamp (now-600s, tolerance 300s) -> %s %s\n' "$CODE" "$(cat "$TMP_DIR/expired.json")"

REJECTED_COUNT="$(db_query "select count(*) from webhook_events where external_id in ('${BAD_SIG_EXTERNAL_ID}', '${EXPIRED_EXTERNAL_ID}')")"
[[ "$REJECTED_COUNT" == "0" ]] || fail "rejected requests created ${REJECTED_COUNT} events"
ok "all unauthenticated requests were rejected with 401 and stored nothing"

step "5/7 Failure mode 500 -> 5 attempts with growing intervals -> dead DLQ -> 200 + redrive -> delivered"
curl -fsS -X POST "${MOCK_URL}/control" -H 'Content-Type: application/json' -d '{"status":500}' >/dev/null
[[ "$(curl -fsS "${MOCK_URL}/health")" == *'"mode_status":500'* ]] || fail "mock-provider did not switch to 500"

DLQ_BODY="$(make_payload "$DLQ_EXTERNAL_ID")"
DLQ_TS="$(date +%s)"
DLQ_SIGNATURE="$(sign_inbound "$DLQ_TS" "$DLQ_BODY" "$INBOUND_SECRET")"
CODE="$(post_webhook "$DLQ_TS" "$DLQ_BODY" "$DLQ_SIGNATURE" "$TMP_DIR/dlq.json")"
[[ "$CODE" == "202" ]] || fail "expected 202 for DLQ test event, got ${CODE}: $(cat "$TMP_DIR/dlq.json")"
DLQ_EVENT_ID="$(json_field event_id "$TMP_DIR/dlq.json")"
[[ "$DLQ_EVENT_ID" =~ ^[0-9]+$ ]] || fail "missing event_id for DLQ test event"

wait_sql_value "DLQ event ${DLQ_EVENT_ID} processed" "processed" 30 \
  "select status from webhook_events where id = ${DLQ_EVENT_ID}"

DLQ_DELIVERY_ROW=""
deadline=$((SECONDS + 120))
while (( SECONDS < deadline )); do
  DLQ_DELIVERY_ROW="$(db_query "select id || '|' || status || '|' || attempts from outbound_deliveries where webhook_event_id = ${DLQ_EVENT_ID} order by id limit 1" 2>/dev/null || true)"
  if [[ "$DLQ_DELIVERY_ROW" == *"|dead|5" ]]; then
    break
  fi
  sleep 1
done
[[ "$DLQ_DELIVERY_ROW" == *"|dead|5" ]] || fail "delivery did not reach dead after 5 attempts: '${DLQ_DELIVERY_ROW}'"
DLQ_DELIVERY_ID="${DLQ_DELIVERY_ROW%%|*}"

ATTEMPTS="$(db_query "select attempt || '|' || coalesce(status_code::text, 'null') || '|' || to_char(started_at, 'HH24:MI:SS') from delivery_attempts where delivery_id = ${DLQ_DELIVERY_ID} order by id")"
ATTEMPT_COUNT="$(db_query "select count(*) from delivery_attempts where delivery_id = ${DLQ_DELIVERY_ID}")"
[[ "$ATTEMPT_COUNT" == "5" ]] || fail "expected 5 delivery attempts, got ${ATTEMPT_COUNT}"
printf 'Attempt history (attempt|status_code|started_at):\n%s\n' "$ATTEMPTS"

GAPS="$(db_query "select string_agg(gap::text, ',' order by first_id) from (select id as first_id, extract(epoch from (started_at - lag(started_at) over (order by id)))::int as gap from delivery_attempts where delivery_id = ${DLQ_DELIVERY_ID}) gaps where gap is not null")"
printf 'Observed delay intervals between attempts (seconds): %s\n' "$GAPS"
previous=0
IFS=',' read -r -a GAP_VALUES <<< "$GAPS"
[[ "${#GAP_VALUES[@]}" == "4" ]] || fail "expected 4 intervals between 5 attempts, got '${GAPS}'"
for gap in "${GAP_VALUES[@]}"; do
  [[ "$gap" =~ ^[0-9]+$ ]] || fail "non-numeric interval '${gap}'"
  (( gap > previous )) || fail "delay intervals are not growing: ${GAPS}"
  previous="$gap"
done
ok "delivery ${DLQ_DELIVERY_ID} exhausted 5 attempts with growing intervals and moved to dead (DLQ)"

curl -fsS -X POST "${MOCK_URL}/control" -H 'Content-Type: application/json' -d '{"status":200}' >/dev/null
[[ "$(curl -fsS "${MOCK_URL}/health")" == *'"mode_status":200'* ]] || fail "mock-provider did not switch back to 200"

$COMPOSE exec -T app php artisan webhook-hub:redrive-delivery "$DLQ_DELIVERY_ID"
wait_sql_value "redriven delivery ${DLQ_DELIVERY_ID} delivered" "delivered|1|200" 30 \
  "select status || '|' || attempts || '|' || coalesce(last_response_code::text, 'null') from outbound_deliveries where id = ${DLQ_DELIVERY_ID}"
AUDIT_COUNT="$(db_query "select count(*) from audit_logs where action = 'delivery.redrive' and subject_id = ${DLQ_DELIVERY_ID} and actor_type = 'system'")"
[[ "$AUDIT_COUNT" -ge 1 ]] || fail "redrive was not recorded in audit_logs"

deadline=$((SECONDS + 15))
MOCK_HEALTH=""
while (( SECONDS < deadline )); do
  MOCK_HEALTH="$(curl -fsS "${MOCK_URL}/health")"
  if [[ "$MOCK_HEALTH" == *'"received_count":7'* ]]; then
    break
  fi
  sleep 1
done
[[ "$MOCK_HEALTH" == *'"received_count":7'* ]] || fail "expected 7 mock deliveries after redrive, got: ${MOCK_HEALTH}"
[[ "$(curl -fsS "${MOCK_URL}/received")" == *'"signature_valid":true'* ]] || fail "redriven signature was not valid"
ok "delivery ${DLQ_DELIVERY_ID} redriven from CLI, delivered with HTTP 200, audited (actor=system), mock count=7"

step "6/7 SSRF guard rejects private/loopback URLs through the API"
TOKEN="$($COMPOSE exec -T app php artisan webhook-hub:issue-token "$TENANT_NAME" --name=demo-script | tail -n 1 | tr -d '[:space:]')"
[[ -n "$TOKEN" ]] || fail "failed to issue API token"

CODE="$(curl -sS -o "$TMP_DIR/ssrf-loopback.json" -w '%{http_code}' \
  -X POST "${APP_URL}/api/endpoints" \
  -H 'Accept: application/json' \
  -H "Authorization: Bearer ${TOKEN}" \
  -H 'Content-Type: application/json' \
  -d '{"url":"http://127.0.0.1:8080/webhook","events":["order.paid"]}')"
[[ "$CODE" == "422" ]] || fail "expected 422 for loopback endpoint, got ${CODE}: $(cat "$TMP_DIR/ssrf-loopback.json")"
printf 'POST /api/endpoints url=http://127.0.0.1:8080/webhook -> %s %s\n' "$CODE" "$(cat "$TMP_DIR/ssrf-loopback.json")"

CODE="$(curl -sS -o "$TMP_DIR/ssrf-file.json" -w '%{http_code}' \
  -X POST "${APP_URL}/api/endpoints" \
  -H 'Accept: application/json' \
  -H "Authorization: Bearer ${TOKEN}" \
  -H 'Content-Type: application/json' \
  -d '{"url":"file:///etc/passwd","events":["order.paid"]}')"
[[ "$CODE" == "422" ]] || fail "expected 422 for file:// endpoint, got ${CODE}: $(cat "$TMP_DIR/ssrf-file.json")"
printf 'POST /api/endpoints url=file:///etc/passwd -> %s %s\n' "$CODE" "$(cat "$TMP_DIR/ssrf-file.json")"

CODE="$(curl -sS -o "$TMP_DIR/api-events.json" -w '%{http_code}' \
  -H 'Accept: application/json' \
  -H "Authorization: Bearer ${TOKEN}" \
  "${APP_URL}/api/events?per_page=5")"
[[ "$CODE" == "200" ]] || fail "expected 200 from GET /api/events, got ${CODE}"
grep -q '"data"' "$TMP_DIR/api-events.json" || fail "GET /api/events returned no paginated data"
ok "SSRF guard rejected private endpoints with 422; authenticated API lists events (HTTP 200)"

step "7/7 Filament admin panel and observability endpoints"
LOGIN_CODE="$(curl -sS -o /dev/null -w '%{http_code}' "${APP_URL}/admin")"
[[ "$LOGIN_CODE" == "302" ]] || fail "expected 302 redirect from /admin for a guest, got ${LOGIN_CODE}"
LOGIN_PAGE_CODE="$(curl -sS -o "$TMP_DIR/login.html" -w '%{http_code}' "${APP_URL}/admin/login")"
[[ "$LOGIN_PAGE_CODE" == "200" ]] || fail "expected 200 from /admin/login, got ${LOGIN_PAGE_CODE}"
grep -q 'Webhook Hub' "$TMP_DIR/login.html" || fail "admin login page does not contain the Webhook Hub brand"
METRICS="$(curl -fsS "${APP_URL}/metrics")"
[[ "$METRICS" == *'webhook_in_total'* && "$METRICS" == *'webhook_out_total'* && "$METRICS" == *'dlq_size'* ]] || fail "/metrics is missing expected counters"
ok "admin panel responds (guest -> 302 /admin/login -> 200), /metrics exposes Prometheus counters"

printf '\nDemo completed successfully.\n'
printf 'Admin panel: %s/admin  (login: %s / %s)\n' "$APP_URL" "$ADMIN_EMAIL" "$ADMIN_PASSWORD"
printf 'Demo event: %s, outbound delivery (DLQ + redrive): %s\n' "$EVENT_ID" "$DLQ_DELIVERY_ID"
