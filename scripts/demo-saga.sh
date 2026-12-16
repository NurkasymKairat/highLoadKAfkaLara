#!/usr/bin/env bash
# Сага оплаты звонка на событиях:
#   call.completed -> billing (минут не хватило) -> billing.failed
#   -> call: звонок unpaid + агент приостановлен (компенсация)
#   -> notification: письмо владельцу
. "$(dirname "$0")/lib.sh"

require_up
ORG_ID="$(new_uuid)"

step "1. Организация $ORG_ID: обнуляю баланс (100 приветственных минут списываю через POST /charges)"
post "$BILLING_URL/api/charges" "{\"organization_id\":\"$ORG_ID\",\"minutes\":100}" >/dev/null
BALANCE=$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")
[ "$BALANCE" = "0" ] || fail "баланс $BALANCE, ожидался 0"
ok "баланс: $BALANCE минут"

step "2. Агент принимает звонок на 2 мин 5 сек (нужно 3 минуты)"
RESPONSE=$(post "$CALL_URL/api/calls" "{\"organization_id\":\"$ORG_ID\",\"phone\":\"+77015550000\",\"source\":\"website\",\"duration_sec\":125,\"lead\":null}")
CALL_ID=$(sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/' <<<"$RESPONSE")
ok "звонок принят: $CALL_ID, payment_status = pending"

step "3. Жду, пока сага дойдёт до конца"
wait_for "billing: попытка списания" \
  "scalar billing_db \"SELECT status FROM usage_records WHERE call_id='$CALL_ID'\"" "failed"
wait_for "call: звонок" \
  "scalar calls_db \"SELECT payment_status FROM calls WHERE id='$CALL_ID'\"" "unpaid"
wait_for "call: агент организации" \
  "scalar calls_db \"SELECT status FROM agents WHERE organization_id='$ORG_ID'\"" "suspended"
wait_for "notification: уведомлений billing_failed" \
  "scalar notifications_db \"SELECT count(*) FROM notifications WHERE organization_id='$ORG_ID' AND type='billing_failed'\"" "1"

step "billing_db: попытка списания и исходящее событие в outbox"
sql billing_db "SELECT status, minutes_charged, balance_before, balance_after FROM usage_records WHERE call_id='$CALL_ID'"
sql billing_db "SELECT id, topic, event_type, published_at IS NOT NULL AS published, payload::jsonb->'data' AS data FROM outbox WHERE message_key='$ORG_ID' AND topic='billing.failed'"

step "calls_db: звонок и агент"
sql calls_db "SELECT id, duration_sec, payment_status FROM calls WHERE id='$CALL_ID'"
sql calls_db "SELECT organization_id, status, suspended_reason, suspended_by_call_id FROM agents WHERE organization_id='$ORG_ID'"

step "notifications_db: письмо владельцу"
sql notifications_db "SELECT type, recipient, subject, message FROM notifications WHERE organization_id='$ORG_ID'"

step "4. Следующий звонок этой организации: агент приостановлен"
CODE=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$CALL_URL/api/calls" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d "{\"organization_id\":\"$ORG_ID\",\"phone\":\"+77015550001\",\"source\":\"website\",\"duration_sec\":30}")
[ "$CODE" = "423" ] && ok "POST /api/calls -> 423 Locked" || fail "ожидался 423, получен $CODE"

step "5. Повторная доставка billing.failed: компенсация не выполняется второй раз"
SUSPENDED_AT=$(scalar calls_db "SELECT suspended_at FROM agents WHERE organization_id='$ORG_ID'")
PAYLOAD=$(scalar billing_db "SELECT payload FROM outbox WHERE message_key='$ORG_ID' AND topic='billing.failed'")
FAILED_EVENT_ID=$(scalar billing_db "SELECT payload::jsonb->>'event_id' FROM outbox WHERE message_key='$ORG_ID' AND topic='billing.failed'")
printf '%s|%s\n' "$ORG_ID" "$PAYLOAD" | docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $KAFKA_BIN/kafka-console-producer.sh \
  --bootstrap-server kafka-1:9092 --topic billing.failed --property parse.key=true --property 'key.separator=|' >/dev/null
# Ждём, пока дубликат реально обработан: в логах каждого консьюмера вторая строка "<event_id> handled".
handled() { docker compose logs "$1" 2>/dev/null | grep -c "$FAILED_EVENT_ID handled" || true; }
wait_for "call-service обработал billing.failed (раз)" "handled call-service" "2"
wait_for "notification-service обработал billing.failed (раз)" "handled notification-service" "2"
[ "$(scalar calls_db "SELECT suspended_at FROM agents WHERE organization_id='$ORG_ID'")" = "$SUSPENDED_AT" ] \
  && ok "агент не тронут (suspended_at не изменился)" || fail "компенсация выполнилась повторно"
[ "$(scalar notifications_db "SELECT count(*) FROM notifications WHERE organization_id='$ORG_ID' AND type='billing_failed'")" = "1" ] \
  && ok "уведомление billing_failed не задвоилось" || fail "уведомление задвоилось"

step "6. Пополнение на 10 минут: billing.topped_up -> агент снова active"
post "$BILLING_URL/api/topups" "{\"organization_id\":\"$ORG_ID\",\"minutes\":10}" >/dev/null
ok "POST /api/topups: баланс $(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'") минут"
wait_for "call: агент организации" \
  "scalar calls_db \"SELECT status FROM agents WHERE organization_id='$ORG_ID'\"" "active"
RESPONSE=$(post "$CALL_URL/api/calls" "{\"organization_id\":\"$ORG_ID\",\"phone\":\"+77015550003\",\"source\":\"website\",\"duration_sec\":30}")
CALL_AFTER=$(sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/' <<<"$RESPONSE")
[[ "$CALL_AFTER" =~ ^[0-9a-f-]{36}$ ]] || fail "звонок не принят: $RESPONSE"
ok "следующий звонок принят: $CALL_AFTER"
wait_for "call: звонок после пополнения" \
  "scalar calls_db \"SELECT payment_status FROM calls WHERE id='$CALL_AFTER'\"" "paid"
ok "баланс: $(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'") (10 − 1)"

step "7. Для сравнения: организация с балансом -> billing.charged -> звонок оплачен"
ORG_OK="$(new_uuid)"
RESPONSE=$(post "$CALL_URL/api/calls" "{\"organization_id\":\"$ORG_OK\",\"phone\":\"+77015550002\",\"source\":\"website\",\"duration_sec\":125}")
CALL_OK=$(sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/' <<<"$RESPONSE")
wait_for "call: звонок $CALL_OK" \
  "scalar calls_db \"SELECT payment_status FROM calls WHERE id='$CALL_OK'\"" "paid"
ok "баланс: $(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_OK'") (100 − 3)"

result "Баланс 0, звонок на 3 минуты -> billing.failed (через outbox) ->
  call: звонок unpaid, агент suspended, новые звонки 423;
  notification: письмо владельцу.
Повторное billing.failed ничего не меняет.
Пополнение -> billing.topped_up -> агент active, следующий звонок принят и оплачен.
С балансом та же цепочка сразу даёт billing.charged -> paid."
