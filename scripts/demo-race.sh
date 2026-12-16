#!/usr/bin/env bash
# 200 параллельных списаний по 1 минуте с одного аккаунта через POST /charges.
#   ./scripts/demo-race.sh          — с SELECT ... FOR UPDATE: баланс сходится до минуты
#   ./scripts/demo-race.sh unsafe   — без блокировки: часть списаний теряется (lost update)
. "$(dirname "$0")/lib.sh"

MODE="${1:-safe}"
REQUESTS=200
PARALLEL=50
START_MINUTES=1000
UNSAFE=false; [ "$MODE" = "unsafe" ] && UNSAFE=true

require_up
ORG_ID="$(new_uuid)"

step "Режим: $MODE (unsafe=$UNSAFE). Организация $ORG_ID"
post "$BILLING_URL/api/topups" "{\"organization_id\":\"$ORG_ID\",\"minutes\":$((START_MINUTES - 100))}" >/dev/null
START=$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")
ok "аккаунт создан: 100 приветственных + пополнение = $START минут"

step "Отправляю $REQUESTS запросов POST /charges по 1 минуте, по $PARALLEL одновременно"
T0=$(date +%s)
CODES=$(seq "$REQUESTS" | xargs -P "$PARALLEL" -I{} curl -s -o /dev/null -w '%{http_code}\n' \
  -X POST "$BILLING_URL/api/charges" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d "{\"organization_id\":\"$ORG_ID\",\"minutes\":1,\"unsafe\":$UNSAFE}")
T1=$(date +%s)
CREATED=$(grep -c '^201$' <<<"$CODES" || true)
ok "ответов 201: $CREATED из $REQUESTS за $((T1 - T0)) с"

FINAL=$(scalar billing_db "SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID'")
RECORDS=$(scalar billing_db "SELECT count(*) FROM usage_records WHERE organization_id='$ORG_ID'")
EXPECTED=$((START - RECORDS))
LOST=$((FINAL - EXPECTED))

step "Сверка: записи списаний против баланса"
sql billing_db "SELECT $START AS start_balance, count(*) AS charges_recorded, sum(minutes_charged) AS minutes_charged,
  $EXPECTED AS expected_balance, (SELECT balance_minutes FROM accounts WHERE organization_id='$ORG_ID') AS actual_balance
  FROM usage_records WHERE organization_id='$ORG_ID'"

if [ "$UNSAFE" = true ]; then
  sql billing_db "SELECT balance_before, count(*) AS requests_read_same_balance FROM usage_records
    WHERE organization_id='$ORG_ID' GROUP BY balance_before HAVING count(*) > 1 ORDER BY balance_before DESC LIMIT 5"
  if [ "$LOST" -gt 0 ]; then
    result "Без блокировки: записано $RECORDS списаний, а баланс уменьшился только на $((START - FINAL)).
Потеряно обновлений: $LOST. Несколько запросов прочитали один и тот же баланс,
и каждый записал «прочитанное − 1» поверх чужой записи (lost update)."
  else
    warn "в этот раз потерь нет: запросы не пересеклись, запустите ещё раз"
  fi
else
  [ "$CREATED" -eq "$REQUESTS" ] || fail "успешных списаний $CREATED, ожидалось $REQUESTS"
  [ "$LOST" -eq 0 ] || fail "баланс не сошёлся: ожидалось $EXPECTED, получено $FINAL"
  result "С SELECT ... FOR UPDATE: $RECORDS списаний, $START − $RECORDS = $FINAL. Баланс сходится до минуты.
Запросы по одному аккаунту ждали блокировку строки и выполнялись по очереди."
fi
