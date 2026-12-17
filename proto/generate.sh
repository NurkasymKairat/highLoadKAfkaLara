#!/usr/bin/env bash
# Generates PHP classes from proto/*/call_completed.proto with protoc inside Docker
# (nothing to install locally) and copies them into the services.
# Producer (call-service) gets v1 and v2; consumers keep v1 only — they are the "old" readers.
set -euo pipefail
cd "$(dirname "$0")/.."

OUT=$(mktemp -d)
trap 'rm -rf "$OUT"' EXIT

docker run --rm -v "$PWD/proto:/proto:ro" -v "$OUT:/out" alpine:3.23 sh -c \
  "apk add -q protobuf protobuf-dev >/dev/null && protoc --version && \
   protoc -I /proto --php_out=/out v1/call_completed.proto v2/call_completed.proto"

copy() {   # $1 — service, $2 — version (V1 / V2)
  mkdir -p "$1/app/Proto/$2" "$1/app/Proto/Metadata/$2"
  cp "$OUT/App/Proto/$2/"*.php "$1/app/Proto/$2/"
  cp "$OUT/App/Proto/Metadata/$2/"*.php "$1/app/Proto/Metadata/$2/"
}

rm -rf call-service/app/Proto billing-service/app/Proto lead-service/app/Proto notification-service/app/Proto
copy call-service V1
copy call-service V2
for service in billing-service lead-service notification-service; do copy "$service" V1; done

find ./*-service/app/Proto -name '*.php' | sort
