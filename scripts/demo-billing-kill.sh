#!/usr/bin/env bash
# Падение billing посреди потока звонков (SIGKILL — как упавший процесс).
# Звонки продолжают приниматься, события копятся в Kafka (lag консьюмер-группы).
# После старта billing дочитывает их с последнего закоммиченного offset; двойных списаний нет.
. "$(dirname "$0")/lib.sh"

require_up
CALLS=30
KILL_AT=10
ORG_ID="$(new_uuid)"
charged() { scalar billing_db "SELECT count(*) FROM usage_records WHERE organization_id='$ORG_ID'"; }
lag() {
  kafka_tool kafka-1 kafka-consumer-groups.sh --bootstrap-server kafka-1:9092 --describe --group billing-group 2>/dev/null \
    | awk '$2 == "call.completed" {sum += $6} END {print sum + 0}'
}

step "Организация $ORG_ID (100 приветственных минут). $CALLS звонков по 30 с = $CALLS минут"
for i in $(seq 1 "$CALLS"); do
  CALL_ID=$(new_call "$ORG_ID" 30)
  [[ "$CALL_ID" =~ ^[0-9a-f-]{36}$ ]] || fail "звонок $i не принят"
  if [ "$i" -eq "$KILL_AT" ]; then
    sleep 1
    docker compose kill billing-service >/dev/null 2>&1
    warn "после звонка $i: billing-service убит (SIGKILL), успел списать $(charged)"
  fi
  sleep 0.2
done
ok "call-service принял все $CALLS звонков — он не зависит от billing"

step "Пока billing лежит"
wait_for "outbox call-service: неопубликованных" \
  "scalar calls_db \"SELECT count(*) FROM outbox WHERE published_at IS NULL\"" "0" 60
BEFORE=$(charged)
ok "списано звонков: $BEFORE из $CALLS"
ok "lag billing-group по call.completed: $(lag) сообщений ждут в Kafka"

step "Запускаю billing-service"
docker compose start billing-service >/dev/null 2>&1
wait_for "billing дочитал: списано звонков" "charged" "$CALLS" 120
ok "lag billing-group: $(lag)"

step "Проверка: каждый звонок списан ровно один раз"
sql billing_db "SELECT count(*) AS records, count(DISTINCT call_id) AS distinct_calls, sum(minutes_charged) AS minutes,
  (SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID') AS balance
  FROM usage_records WHERE organization_id='$ORG_ID'"
[ "$(scalar billing_db "SELECT count(*) - count(DISTINCT call_id) FROM usage_records WHERE organization_id='$ORG_ID'")" = "0" ] \
  && ok "двойных списаний нет" || fail "есть двойные списания"
[ "$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")" = "$((100 - CALLS))" ] \
  && ok "баланс 100 − $CALLS = $((100 - CALLS))" || fail "баланс не сходится"
wait_for "call: оплаченных звонков" \
  "scalar calls_db \"SELECT count(*) FROM calls WHERE organization_id='$ORG_ID' AND payment_status='paid'\"" "$CALLS" 60
DUPS=$(docker compose logs --since 3m billing-service 2>/dev/null | grep -c "duplicate ignored" || true)
ok "повторно доставленных и отброшенных сообщений после рестарта: $DUPS"

result "billing убит после $BEFORE списаний; звонки продолжали приниматься, события ждали в Kafka.
После рестарта консьюмер продолжил с закоммиченного offset и списал оставшиеся.
Итог: $CALLS звонков = $CALLS записей, двойных списаний нет (UNIQUE(call_id)), все звонки paid."
