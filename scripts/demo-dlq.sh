#!/usr/bin/env bash
# Сообщение, которое обработчик не может обработать: 3 попытки -> <topic>.dlq с причиной в заголовках.
. "$(dirname "$0")/lib.sh"

require_up
step "Отправляю в call.completed событие (Protobuf) с organization_id = 'not-a-uuid'"
SENT=$(docker compose exec -T call-service php artisan proto:send --organization=not-a-uuid)
EVENT_ID=$(sed -n 's/^event_id=//p' <<<"$SENT")
echo "  event_id $EVENT_ID"
ok "отправлено. billing и notification упадут на INSERT (invalid uuid), lead пропустит (лида нет)"

step "Жду 3 попытки (паузы 1 с и 2 с) и перекладку в call.completed.dlq"
dlq() {
  docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $KAFKA_BIN/kafka-console-consumer.sh --bootstrap-server kafka-1:9092 \
    --topic call.completed.dlq --from-beginning --timeout-ms 10000 --property print.headers=true 2>/dev/null | grep -a "$EVENT_ID" || true
}
for _ in $(seq 1 10); do
  FOUND=$(dlq)
  [ "$(grep -ac . <<<"$FOUND")" -ge 2 ] && break
  sleep 2
done
[ "$(grep -ac . <<<"$FOUND")" -ge 2 ] || fail "в DLQ нет обоих сообщений"

step "call.completed.dlq: заголовки"
# Строка консольного консьюмера: "h1:v1,h2:v2,...<TAB>payload". Печатаем заголовки по одному.
cut -f1 <<<"$FOUND" | awk '{n = split($0, h, ",dlq\\."); for (i = 1; i <= n; i++) print "  " (i > 1 ? "dlq." : "") substr(h[i], 1, 160); print ""}'

step "Логи консьюмеров"
docker compose logs --since 90s billing-service notification-service 2>/dev/null | grep "moved to call.completed.dlq" || true

result "Обработчик упал 3 раза -> сообщение без изменений ушло в call.completed.dlq,
причина и исходные topic/partition/offset — в заголовках, offset закоммичен, консьюмер читает дальше.
Каждая consumer group кладёт свою копию (dlq.consumer_group)."
