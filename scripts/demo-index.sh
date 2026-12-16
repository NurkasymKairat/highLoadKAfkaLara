#!/usr/bin/env bash
# EXPLAIN ANALYZE до и после индекса calls (phone, started_at DESC).
# «До» — в транзакции индекс удаляется и откатывается обратно (ROLLBACK), данные не меняются.
# Каждый запрос выполняется дважды, показан второй (прогретый) запуск.
. "$(dirname "$0")/lib.sh"

PHONE=$(scalar calls_db "SELECT phone FROM calls GROUP BY phone ORDER BY count(*) DESC LIMIT 1")
[ -n "$PHONE" ] || fail "calls пустая — сначала make seed"
QUERY="SELECT id, started_at, duration_sec, payment_status FROM calls
  WHERE phone = '$PHONE' AND started_at >= now() - interval '3 months'
  ORDER BY started_at DESC LIMIT 20"
EXPLAIN="EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF, SUMMARY ON)"

# Пустые партиции (будущие месяцы) сворачиваем в одну строку, чтобы план читался.
fold_empty() {
  awk '{l[NR] = $0} END {
    for (i = 1; i <= NR; i++) {
      if (l[i] ~ /Seq Scan on calls_/ && l[i] ~ /actual rows=0 / && l[i + 2] !~ /Rows Removed/) { empty++; i++; continue }
      print l[i]
    }
    if (empty) print "  (+ " empty " пустых партиций: Seq Scan, 0 строк — скрыты)"
  }'
}

explain_warm() {   # $1 — SQL, выполняемый до запроса (например, DROP INDEX)
  docker compose exec -T postgres psql -U obro -d calls_db -P pager=off -q <<SQL | grep -vE '^\s*$|^-+$|QUERY PLAN|rows\)$'
BEGIN;
$1
\o /dev/null
$EXPLAIN $QUERY;
\o
$EXPLAIN $QUERY;
ROLLBACK;
SQL
}

step "Запрос «история номера за 3 месяца» (строк в calls: $(scalar calls_db "SELECT count(*) FROM calls"))"
sed 's/^/  /' <<<"$QUERY"

step "До: без индекса"
BEFORE=$(explain_warm "DROP INDEX calls_phone_started_at_index;" | fold_empty)
echo "$BEFORE"

step "После: индекс calls_phone_started_at_index (phone, started_at DESC)"
AFTER=$(explain_warm "" | fold_empty)
echo "$AFTER"

T_BEFORE=$(grep -o 'Execution Time: [0-9.]*' <<<"$BEFORE" | awk '{print $3}')
T_AFTER=$(grep -o 'Execution Time: [0-9.]*' <<<"$AFTER" | awk '{print $3}')
result "Без индекса: Seq Scan по каждой месячной партиции + Sort — $T_BEFORE мс.
С индексом: (Bitmap) Index Scan по (phone, started_at) в каждой партиции — $T_AFTER мс.
«Subplans Removed» — партиции старше 3 месяцев отброшены ещё до чтения (partition pruning)."
