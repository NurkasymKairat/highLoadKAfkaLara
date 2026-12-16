#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"

if [ -f .env ]; then set -a; . ./.env; set +a; fi

CALL_URL="http://localhost:${CALL_SERVICE_PORT:-8001}"
BILLING_URL="http://localhost:${BILLING_SERVICE_PORT:-8002}"
LEAD_URL="http://localhost:${LEAD_SERVICE_PORT:-8003}"
NOTIFICATION_URL="http://localhost:${NOTIFICATION_SERVICE_PORT:-8004}"
KAFKA_BIN=/opt/kafka/bin

new_uuid() {
  if command -v uuidgen >/dev/null 2>&1; then uuidgen | tr '[:upper:]' '[:lower:]'; else cat /proc/sys/kernel/random/uuid; fi
}

ORG_ID="${ORG_ID:-$(new_uuid)}"

bold=$'\e[1m'; green=$'\e[32m'; red=$'\e[31m'; reset=$'\e[0m'
step() { printf '\n%s==> %s%s\n' "$bold" "$*" "$reset"; }
ok()   { printf '%s✔ %s%s\n' "$green" "$*" "$reset"; }
fail() { printf '%s✘ %s%s\n' "$red" "$*" "$reset"; exit 1; }

sql()    { docker compose exec -T postgres psql -U obro -d "$1" -P pager=off -c "$2"; }
scalar() { docker compose exec -T postgres psql -U obro -d "$1" -tAc "$2"; }

wait_for() {
  local desc="$1" cmd="$2" expected="$3" value=""
  for _ in $(seq 1 30); do
    value="$(eval "$cmd" | tr -d '[:space:]')"
    [ "$value" = "$expected" ] && { ok "$desc: $value"; return 0; }
    sleep 1
  done
  fail "$desc: ожидалось $expected, получено ${value:-<пусто>}"
}

step "Проверяю, что сервисы отвечают"
for url in "$CALL_URL" "$BILLING_URL" "$LEAD_URL" "$NOTIFICATION_URL"; do
  curl -fsS "$url/up" >/dev/null || fail "$url не отвечает — запустите make up"
  ok "$url"
done

step "Организация для демо: $ORG_ID"

step "1. Звонок С ЛИДОМ (2 мин 5 сек → спишется 3 минуты)"
RESPONSE_1=$(curl -fsS -X POST "$CALL_URL/api/calls" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d @- <<JSON
{
  "organization_id": "$ORG_ID",
  "phone": "+7 701 555 12 34",
  "source": "instagram_ads",
  "duration_sec": 125,
  "transcript": "Агент: Здравствуйте, это Obro! Клиент: Хочу узнать про тариф для клиники на 5 врачей. Агент: Отлично, передам менеджеру.",
  "lead": {"name": "Айгерим Сапарова", "phone": "8 (701) 555-12-34", "summary": "Клиника, 5 врачей, интересует годовой тариф"}
}
JSON
)
echo "$RESPONSE_1"
CALL_WITH_LEAD=$(echo "$RESPONSE_1" | sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/')
ok "call_id = $CALL_WITH_LEAD"

step "2. Звонок БЕЗ ЛИДА (47 сек → спишется 1 минута)"
RESPONSE_2=$(curl -fsS -X POST "$CALL_URL/api/calls" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d @- <<JSON
{
  "organization_id": "$ORG_ID",
  "phone": "+7 702 000 00 01",
  "source": "website",
  "duration_sec": 47,
  "transcript": "Агент: Здравствуйте! Клиент: Ошиблись номером.",
  "lead": null
}
JSON
)
echo "$RESPONSE_2"
CALL_WITHOUT_LEAD=$(echo "$RESPONSE_2" | sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/')
ok "call_id = $CALL_WITHOUT_LEAD"

step "Жду, пока consumer-ы обработают события"
wait_for "calls_db: звонок получил lead_id" \
  "scalar calls_db \"SELECT status FROM calls WHERE id='$CALL_WITH_LEAD' AND lead_id IS NOT NULL\"" "lead_created"
wait_for "billing_db: записей списания" \
  "scalar billing_db \"SELECT count(*) FROM usage_records WHERE organization_id='$ORG_ID'\"" "2"
wait_for "notifications_db: уведомлений" \
  "scalar notifications_db \"SELECT count(*) FROM notifications WHERE organization_id='$ORG_ID'\"" "3"

step "calls_db.calls (call-service)"
sql calls_db "SELECT id, phone, duration_sec, status, lead_id FROM calls WHERE organization_id='$ORG_ID' ORDER BY created_at"

step "billing_db.accounts + usage_records (billing-service)"
sql billing_db "SELECT organization_id, balance_minutes, used_minutes, calls_count FROM accounts WHERE organization_id='$ORG_ID'"
sql billing_db "SELECT call_id, duration_sec, minutes_charged, balance_before, balance_after FROM usage_records WHERE organization_id='$ORG_ID' ORDER BY created_at"

step "leads_db.leads (lead-service)"
sql leads_db "SELECT id, call_id, name, phone_raw, phone, summary FROM leads WHERE organization_id='$ORG_ID'"

step "notifications_db.notifications (notification-service)"
sql notifications_db "SELECT type, recipient, channel, payload->>'call_id' AS call_id, status FROM notifications WHERE organization_id='$ORG_ID' ORDER BY created_at"
sql notifications_db "SELECT type, message FROM notifications WHERE organization_id='$ORG_ID' ORDER BY created_at"

step "Проверки"
[ "$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")" = "96" ] \
  && ok "баланс: 100 - 3 - 1 = 96 минут" || fail "баланс не равен 96"
[ "$(scalar leads_db "SELECT count(*) FROM leads WHERE organization_id='$ORG_ID'")" = "1" ] \
  && ok "лид создан один раз (звонок без лида пропущен)" || fail "ожидался ровно один лид"
[ "$(scalar notifications_db "SELECT count(*) FROM notifications WHERE payload->>'call_id'='$CALL_WITH_LEAD'")" = "2" ] \
  && ok "звонок с лидом: 2 уведомления (сводка владельцу + алерт менеджеру)" || fail "ожидалось 2 уведомления"
[ "$(scalar notifications_db "SELECT count(*) FROM notifications WHERE payload->>'call_id'='$CALL_WITHOUT_LEAD'")" = "1" ] \
  && ok "звонок без лида: 1 уведомление (только сводка)" || fail "ожидалось 1 уведомление"

step "3. Повторная доставка: отправляю в call.completed ТО ЖЕ САМОЕ сообщение ещё раз"
ORIGINAL_EVENT=$(docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $KAFKA_BIN/kafka-console-consumer.sh \
  --bootstrap-server kafka-1:9092 --topic call.completed --from-beginning --timeout-ms 15000 2>/dev/null \
  | grep "\"call_id\":\"$CALL_WITH_LEAD\"" | head -1 || true)
[ -n "$ORIGINAL_EVENT" ] || fail "не нашёл исходное событие в Kafka"
echo "$ORIGINAL_EVENT"
printf '%s|%s\n' "$ORG_ID" "$ORIGINAL_EVENT" | docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $KAFKA_BIN/kafka-console-producer.sh \
  --bootstrap-server kafka-1:9092 --topic call.completed --property parse.key=true --property 'key.separator=|' >/dev/null
ok "дубликат отправлен, жду обработки..."
sleep 6

docker compose logs --since 15s billing-service lead-service notification-service 2>/dev/null | grep -Ei 'duplicate|handled' || true

sql billing_db "SELECT balance_minutes, used_minutes, calls_count, (SELECT count(*) FROM usage_records u WHERE u.call_id='$CALL_WITH_LEAD') AS charges_for_call FROM accounts WHERE organization_id='$ORG_ID'"
[ "$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")" = "96" ] \
  && ok "минуты второй раз НЕ списались (баланс всё ещё 96)" || fail "минуты списались повторно!"
[ "$(scalar leads_db "SELECT count(*) FROM leads WHERE call_id='$CALL_WITH_LEAD'")" = "1" ] \
  && ok "лид не задвоился" || fail "лид задвоился"
[ "$(scalar notifications_db "SELECT count(*) FROM notifications WHERE organization_id='$ORG_ID'")" = "3" ] \
  && ok "уведомления не задвоились (их по-прежнему 3)" || fail "уведомления задвоились"

step "4. Битое сообщение в call.completed: consumer-ы не падают"
echo 'это не JSON' | docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $KAFKA_BIN/kafka-console-producer.sh \
  --bootstrap-server kafka-1:9092 --topic call.completed >/dev/null
sleep 3
docker compose logs --since 10s billing-service lead-service notification-service 2>/dev/null | grep -i 'malformed' || true
for url in "$BILLING_URL" "$LEAD_URL" "$NOTIFICATION_URL"; do
  curl -fsS "$url/up" >/dev/null && ok "$url жив"
done

step "Готово. Kafka UI (make kafka-ui): http://localhost:${KAFKA_UI_PORT:-8080}"
