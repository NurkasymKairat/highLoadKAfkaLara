#!/usr/bin/env bash
# Streaming-репликация и read/write split в billing:
# запись (POST /topups) — в primary, чтение (GET /accounts) — с реплики, плюс лаг репликации.
. "$(dirname "$0")/lib.sh"

require_up
ORG_ID="00000000-0000-4000-8000-000000000007"   # аккаунт из make seed
replica() { docker compose exec -T postgres-replica psql -U obro -d billing_db -tAc "$1"; }
balance_via_api() { curl -fsS "$BILLING_URL/api/accounts?organization_id=$ORG_ID" | sed -E 's/.*"balance_minutes":([0-9]+).*"read_from":"([a-z]+)".*/\1 \2/'; }
# Если скрипт прервётся, реплика не должна остаться на паузе.
trap 'replica "SELECT pg_wal_replay_resume()" >/dev/null 2>&1 || true' EXIT

step "1. Репликация на primary (pg_stat_replication)"
sql postgres "SELECT client_addr, state, sync_state, sent_lsn, replay_lsn,
  pg_wal_lsn_diff(sent_lsn, replay_lsn) AS lag_bytes, replay_lag FROM pg_stat_replication"
ok "реплика в режиме hot standby: pg_is_in_recovery() = $(replica "SELECT pg_is_in_recovery()")"

step "2. Запись в primary, чтение с реплики"
RESPONSE=$(post "$BILLING_URL/api/topups" "{\"organization_id\":\"$ORG_ID\",\"minutes\":5}")
EXPECTED=$(sed -E 's/.*"balance_minutes":([0-9]+).*/\1/' <<<"$RESPONSE")
FROM_WRITE=$(sed -E 's/.*"read_from":"([a-z]+)".*/\1/' <<<"$RESPONSE")
ok "POST /api/topups +5 -> баланс $EXPECTED; чтение после записи в том же запросе: $FROM_WRITE (sticky)"
ATTEMPTS=0
for _ in $(seq 1 100); do
  ATTEMPTS=$((ATTEMPTS + 1))
  read -r GOT FROM <<<"$(balance_via_api)"
  [ "$GOT" = "$EXPECTED" ] && break
  sleep 0.05
done
[ "$GOT" = "$EXPECTED" ] || fail "реплика не догнала primary"
ok "GET /api/accounts -> баланс $GOT, read_from = $FROM (новое значение видно с попытки №$ATTEMPTS)"
ok "лаг по pg_stat_replication: $(scalar postgres "SELECT coalesce(replay_lag::text, '0') FROM pg_stat_replication")"

step "3. Ставлю воспроизведение WAL на реплике на паузу и снова пишу"
replica "SELECT pg_wal_replay_pause()" >/dev/null
RESPONSE=$(post "$BILLING_URL/api/topups" "{\"organization_id\":\"$ORG_ID\",\"minutes\":5}")
EXPECTED2=$(sed -E 's/.*"balance_minutes":([0-9]+).*/\1/' <<<"$RESPONSE")
sleep 2
read -r STALE FROM <<<"$(balance_via_api)"
warn "primary: $EXPECTED2, а GET /api/accounts ($FROM) отдаёт $STALE — устаревшее чтение"
sql postgres "SELECT pg_wal_lsn_diff(sent_lsn, replay_lsn) AS lag_bytes, replay_lag FROM pg_stat_replication"
ok "на реплике последняя применённая транзакция $(replica "SELECT round(extract(epoch FROM now() - pg_last_xact_replay_timestamp()))") с назад"

step "4. Возобновляю репликацию"
replica "SELECT pg_wal_replay_resume()" >/dev/null
wait_for "GET /api/accounts догнал primary" "balance_via_api | cut -d' ' -f1" "$EXPECTED2" 20
sql postgres "SELECT pg_wal_lsn_diff(sent_lsn, replay_lsn) AS lag_bytes FROM pg_stat_replication"

step "5. Реплика только для чтения"
docker compose exec -T postgres-replica psql -U obro -d billing_db -c "UPDATE accounts SET balance_minutes = 0" 2>&1 | tail -1 || true

result "Запись идёт в primary, GET /accounts читает с реплики (read_from=replica).
После записи в том же запросе чтение идёт в primary (sticky=true): клиент видит свою запись.
Лаг обычно миллисекунды; на паузе реплики чтение отстаёт — это и есть цена async-репликации."
