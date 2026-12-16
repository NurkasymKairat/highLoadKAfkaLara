# Общие функции для demo-скриптов. Подключается через: . "$(dirname "$0")/lib.sh"
set -euo pipefail
cd "$(dirname "$0")/.."

if [ -f .env ]; then set -a; . ./.env; set +a; fi

CALL_URL="http://localhost:${CALL_SERVICE_PORT:-8001}"
BILLING_URL="http://localhost:${BILLING_SERVICE_PORT:-8002}"
LEAD_URL="http://localhost:${LEAD_SERVICE_PORT:-8003}"
NOTIFICATION_URL="http://localhost:${NOTIFICATION_SERVICE_PORT:-8004}"
KAFKA_BIN=/opt/kafka/bin

bold=$'\e[1m'; green=$'\e[32m'; red=$'\e[31m'; yellow=$'\e[33m'; reset=$'\e[0m'
step()   { printf '\n%s==> %s%s\n' "$bold" "$*" "$reset"; }
ok()     { printf '%s✔ %s%s\n' "$green" "$*" "$reset"; }
warn()   { printf '%s! %s%s\n' "$yellow" "$*" "$reset"; }
fail()   { printf '%s✘ %s%s\n' "$red" "$*" "$reset"; exit 1; }
result() { printf '\n%s━━ ИТОГ ━━%s\n%s\n' "$bold" "$reset" "$*"; }

new_uuid() { uuidgen | tr '[:upper:]' '[:lower:]'; }

# sql <db> <query> — таблица; scalar <db> <query> — одно значение
sql()    { docker compose exec -T postgres psql -U obro -d "$1" -P pager=off -c "$2"; }
scalar() { docker compose exec -T postgres psql -U obro -d "$1" -tAc "$2"; }

post() { curl -sS -X POST "$1" -H 'Content-Type: application/json' -H 'Accept: application/json' -d "$2"; }

# wait_for <описание> <команда> <ожидаемое значение> [секунд]
wait_for() {
  local desc="$1" cmd="$2" expected="$3" timeout="${4:-30}" value=""
  for _ in $(seq 1 "$timeout"); do
    value="$(eval "$cmd" | tr -d '[:space:]')"
    [ "$value" = "$expected" ] && { ok "$desc: $value"; return 0; }
    sleep 1
  done
  fail "$desc: ожидалось $expected, получено ${value:-<пусто>}"
}

require_up() {
  for url in "$CALL_URL" "$BILLING_URL" "$LEAD_URL" "$NOTIFICATION_URL"; do
    curl -fsS "$url/up" >/dev/null || fail "$url не отвечает — запустите make up"
  done
}

# kafka_tool <контейнер-брокер> <утилита.sh> [аргументы] — CLI Kafka в облегчённой JVM
kafka_tool() {
  local broker="$1" tool="$2"; shift 2
  docker compose exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 \
    "$broker" "$KAFKA_BIN/$tool" "$@"
}

# new_call <organization_id> <duration_sec> — POST /api/calls, печатает id звонка
new_call() {
  post "$CALL_URL/api/calls" "{\"organization_id\":\"$1\",\"phone\":\"+77015550100\",\"source\":\"website\",\"duration_sec\":$2}" \
    | sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/'
}

# now_ms — текущее время в миллисекундах (в macOS date не умеет %N)
now_ms() { perl -MTime::HiRes=time -e 'printf "%d\n", time * 1000'; }
