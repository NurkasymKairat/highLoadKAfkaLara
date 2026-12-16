#!/usr/bin/env bash
# Отказ брокера-лидера: останавливаем узел, который сейчас лидер контроллеров KRaft
# (он же лидер части партиций). Кворум выбирает нового лидера, партиции переезжают,
# RF=3 и min.insync.replicas=2 позволяют писать дальше. Потом узел возвращается в ISR.
. "$(dirname "$0")/lib.sh"

require_up
quorum_leader() { kafka_tool "$1" kafka-metadata-quorum.sh --bootstrap-server "$1:9092" describe --status 2>/dev/null | awk '/^LeaderId:/ {print $2}'; }
describe() {
  kafka_tool "$1" kafka-topics.sh --bootstrap-server "$1:9092" --describe --topic call.completed 2>/dev/null \
    | grep 'Partition:' | awk '{print "  partition " $4 "  leader " $6 "  replicas " $8 "  isr " $10}'
}

step "1. Кластер до отказа"
LEADER=$(quorum_leader kafka-1)
[ -n "$LEADER" ] || fail "не удалось получить лидера кворума"
kafka_tool kafka-1 kafka-metadata-quorum.sh --bootstrap-server kafka-1:9092 describe --status 2>/dev/null \
  | grep -E 'LeaderId|LeaderEpoch|CurrentVoters' | sed 's/^/  /'
echo "  call.completed:"; describe kafka-1
ok "лидер контроллеров KRaft: kafka-$LEADER"

ALIVE=1; [ "$LEADER" = "1" ] && ALIVE=2
step "2. Останавливаю kafka-$LEADER (docker compose stop)"
docker compose stop "kafka-$LEADER" >/dev/null 2>&1
ok "kafka-$LEADER остановлен; дальше спрашиваю kafka-$ALIVE"

step "3. Новый лидер"
NEW_LEADER=""
for _ in $(seq 1 30); do
  NEW_LEADER=$(quorum_leader "kafka-$ALIVE")
  [ -n "$NEW_LEADER" ] && [ "$NEW_LEADER" != "$LEADER" ] && break
  sleep 2
done
[ -n "$NEW_LEADER" ] && [ "$NEW_LEADER" != "$LEADER" ] || fail "новый лидер не выбран"
kafka_tool "kafka-$ALIVE" kafka-metadata-quorum.sh --bootstrap-server "kafka-$ALIVE:9092" describe --status 2>/dev/null \
  | grep -E 'LeaderId|LeaderEpoch' | sed 's/^/  /'
ok "новый лидер контроллеров: kafka-$NEW_LEADER"
sleep 3
echo "  call.completed (лидеры партиций переехали, в ISR нет узла $LEADER):"; describe "kafka-$ALIVE"

step "4. Система работает на двух брокерах: звонок проходит всю цепочку"
ORG_ID="$(new_uuid)"
CALL_ID=$(new_call "$ORG_ID" 90)
[[ "$CALL_ID" =~ ^[0-9a-f-]{36}$ ]] || fail "звонок не принят"
ok "POST /api/calls -> $CALL_ID"
wait_for "outbox call-service опубликован" \
  "scalar calls_db \"SELECT count(*) FROM outbox WHERE published_at IS NULL\"" "0" 60
wait_for "billing списал минуты" \
  "scalar billing_db \"SELECT status FROM usage_records WHERE call_id='$CALL_ID'\"" "charged" 90
wait_for "call: звонок" \
  "scalar calls_db \"SELECT payment_status FROM calls WHERE id='$CALL_ID'\"" "paid" 60

step "5. Возвращаю kafka-$LEADER"
docker compose start "kafka-$LEADER" >/dev/null 2>&1
isr_full() { describe "kafka-$ALIVE" | awk '{n = split($8, isr, ","); if (n != 3) bad++} END {print bad ? "no" : "yes"}'; }
wait_for "все партиции call.completed снова с 3 репликами в ISR" "isr_full" "yes" 90
describe "kafka-$ALIVE"

result "Остановлен лидер kafka-$LEADER -> кворум KRaft выбрал kafka-$NEW_LEADER, лидеры партиций переехали.
С двумя живыми репликами (min.insync.replicas=2) запись с acks=all продолжается: звонок оплачен.
После возврата узел догнал лидеров и вернулся в ISR."
