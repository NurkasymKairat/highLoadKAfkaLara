#!/usr/bin/env bash
# Protobuf и эволюция схемы call.completed.
#   proto/v1 — схема, которую знают консьюмеры (billing, lead, notification) — «старые» читатели.
#   proto/v2 — добавлено необязательное поле language = 12; так пишет call-service.
# Показываем: старый консьюмер читает сообщение v2, новый читатель — сообщение v1.
. "$(dirname "$0")/lib.sh"

require_up

step "Схемы: чем v2 отличается от v1"
diff proto/v1/call_completed.proto proto/v2/call_completed.proto | sed 's/^/  /' || true

step "1. Звонок через API с новым полем language = \"kk\" (outbox -> relay кодирует в Protobuf v2)"
ORG=$(new_uuid)
CALL_ID=$(post "$CALL_URL/api/calls" "{\"organization_id\":\"$ORG\",\"phone\":\"+77015550100\",\"source\":\"website\",\"duration_sec\":120,\"language\":\"kk\"}" \
  | sed -E 's/.*"id":"([0-9a-f-]{36})".*/\1/')
echo "  call_id $CALL_ID"
wait_for "billing (схема v1) списал минуты за звонок v2" \
  "scalar billing_db \"SELECT status || ':' || minutes_charged FROM usage_records WHERE call_id='$CALL_ID'\"" "charged:2" 30
wait_for "notification (схема v1) записал сводку" \
  "scalar notifications_db \"SELECT count(*) FROM notifications WHERE dedup_key='call_summary:$CALL_ID'\"" "1" 30
wait_for "call-service получил billing.charged, звонок оплачен" \
  "scalar calls_db \"SELECT payment_status FROM calls WHERE id='$CALL_ID'\"" "paid" 30

step "2. Как выглядит сообщение v2 на проводе (proto:send --schema=2 --language=kk)"
SENT=$(docker compose exec -T call-service php artisan proto:send --schema=2 --language=kk --organization="$ORG")
sed 's/^/  /' <<<"$SENT"
HEX=$(sed -n 's/^hex=//p' <<<"$SENT")
EVENT_ID=$(sed -n 's/^event_id=//p' <<<"$SENT")
CALL_ID_2=$(sed -n 's/^call_id=//p' <<<"$SENT")
[[ "$HEX" == *62026b6b ]] \
  && ok "в конце сообщения поле 12: 62 (тег: номер 12, тип length-delimited) 02 (длина) 6b6b (\"kk\")" \
  || fail "не нашёл поле 12 в байтах"
JSON_BYTES=$(scalar calls_db "SELECT octet_length(event::text) FROM calls WHERE id='$CALL_ID'")
echo "  размер: Protobuf $(sed -n 's/^bytes=//p' <<<"$SENT") байт против JSON-конверта ~$JSON_BYTES байт"

wait_for "billing (v1) обработал и это сообщение" \
  "scalar billing_db \"SELECT count(*) FROM usage_records WHERE call_id='$CALL_ID_2'\"" "1" 30
docker compose logs --since 60s billing-service 2>/dev/null | grep -a "$EVENT_ID" | sed 's/^/  /' || true

step "3. Старый читатель не знает про language: поле пропущено, ошибки нет"
docker compose exec -T billing-service php -r '
require "vendor/autoload.php";
$m = new App\Proto\V1\CallCompleted;
$m->mergeFromString(hex2bin($argv[1]));
printf("  v1 прочитал: call_id=%s duration_sec=%d schema_version=%d\n", $m->getCallId(), $m->getDurationSec(), $m->getSchemaVersion());
printf("  у класса v1 есть getLanguage()? %s\n", method_exists($m, "getLanguage") ? "да" : "нет");
' "$HEX"
ok "старый консьюмер читает v2"

step "4. Обратная сторона: новый читатель (v2) получает сообщение старого продюсера (v1)"
docker compose exec -T call-service php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$event = App\Kafka\Event::make("CallCompleted", ["call_id" => (string) Illuminate\Support\Str::uuid(), "organization_id" => (string) Illuminate\Support\Str::uuid(),
  "phone" => "+77010000000", "source" => "demo", "duration_sec" => 30, "transcript" => null, "lead" => null, "completed_at" => ""]);
$bytes = App\Kafka\CallCompletedProto::encode($event, 1);
$decoded = App\Kafka\CallCompletedProto::decode($bytes);
printf("  v1: %d байт, v2 прочитал: schema_version=%d, language=%s\n", strlen($bytes), $decoded->schemaVersion, var_export($decoded->data["language"], true));
'
ok "новое поле необязательное: в сообщении v1 его нет, читатель v2 получает null"

result "call.completed идёт в Kafka в Protobuf. Продюсер уже пишет схему v2 (новое поле language = 12),
а billing, lead и notification по-прежнему собраны со схемой v1 — и читают эти сообщения без ошибок:
незнакомое поле просто пропускается. Номера полей 1–11 не менялись — это и есть правило совместимости."
