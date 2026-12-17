#!/usr/bin/env bash
# Два вида партиционирования:
#   Kafka:    сообщение попадает в партицию по hash(ключа) % 3, ключ = organization_id
#             => все события одной организации в одной партиции, порядок внутри неё сохраняется.
#   Postgres: calls PARTITION BY RANGE (started_at) по месяцам => partition pruning.
. "$(dirname "$0")/lib.sh"

require_up
ORGS=6
PER_ORG=4

step "Kafka: $ORGS организаций по $PER_ORG звонка"
ORG_LIST=()
for o in $(seq 1 "$ORGS"); do
  ORG=$(new_uuid); ORG_LIST+=("$ORG")
  for _ in $(seq 1 "$PER_ORG"); do new_call "$ORG" 20 >/dev/null; done
done
wait_for "outbox call-service опубликован" \
  "scalar calls_db \"SELECT count(*) FROM outbox WHERE published_at IS NULL\"" "0" 60

MESSAGES=$(kafka_tool kafka-1 kafka-console-consumer.sh --bootstrap-server kafka-1:9092 --topic call.completed \
  --from-beginning --timeout-ms 15000 --property print.key=true --property print.partition=true --property print.value=false 2>/dev/null \
  | awk '{print $1, $2}' | sed 's/^Partition://')   # "<partition> <key>"

echo
printf '  %-38s %s\n' "organization_id (ключ)" "партиции, куда попали её $PER_ORG сообщения"
for ORG in "${ORG_LIST[@]}"; do
  PARTS=$(awk -v k="$ORG" '$2 == k {print $1}' <<<"$MESSAGES" | sort -u | tr '\n' ' ')
  printf '  %-38s %s\n' "$ORG" "$PARTS"
done
BAD=$(for ORG in "${ORG_LIST[@]}"; do awk -v k="$ORG" '$2 == k {print $1}' <<<"$MESSAGES" | sort -u | wc -l; done | grep -vc '^ *1$' || true)
[ "$BAD" = "0" ] && ok "каждая организация целиком в одной партиции" || fail "ключ разошёлся по партициям"

echo
echo "  Всего сообщений в call.completed по партициям:"
awk '{c[$1]++} END {for (p in c) printf "    partition %s: %d\n", p, c[p]}' <<<"$MESSAGES" | sort
echo "  Конечные offset-ы (kafka-get-offsets):"
kafka_tool kafka-1 kafka-get-offsets.sh --bootstrap-server kafka-1:9092 --topic call.completed 2>/dev/null | sed 's/^/    /'

step "Postgres: партиции таблицы calls (RANGE по started_at, месяц)"
sql calls_db "SELECT * FROM (
    SELECT c.relname AS partition, pg_get_expr(c.relpartbound, c.oid) AS bounds,
           (SELECT count(*) FROM calls WHERE tableoid = c.oid) AS rows
    FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
    WHERE i.inhparent = 'calls'::regclass
  ) p WHERE rows > 0 ORDER BY partition"
echo "  (показаны только непустые партиции; всего: $(scalar calls_db "SELECT count(*) FROM pg_inherits WHERE inhparent = 'calls'::regclass"))"

FROM=$(scalar calls_db "SELECT to_char(date_trunc('month', now()), 'YYYY-MM-DD')")
TO=$(scalar calls_db "SELECT to_char(date_trunc('month', now()) + interval '1 month', 'YYYY-MM-DD')")
step "Partition pruning: звонки за текущий месяц ($FROM … $TO)"
sql calls_db "EXPLAIN (COSTS OFF) SELECT count(*) FROM calls WHERE started_at >= '$FROM' AND started_at < '$TO'"
ALL=$(scalar calls_db "EXPLAIN (COSTS OFF) SELECT count(*) FROM calls" | grep -cE 'Scan (using [a-z0-9_]+ )?on calls_')
ok "тот же запрос без условия на started_at читает все партиции: сканов партиций — $ALL"

result "Kafka: ключ organization_id -> одна партиция на организацию (порядок её событий сохранён),
разные организации распределяются по 3 партициям и читаются параллельно.
Postgres: строки лежат в месячных партициях; запрос с условием на started_at читает только нужную."
