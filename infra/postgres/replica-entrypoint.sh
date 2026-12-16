#!/bin/sh
# Streaming-реплика (hot standby).
# При первом старте копирует данные с primary через pg_basebackup.
# Флаг -R создаёт standby.signal и primary_conninfo => postgres стартует как реплика.
set -e

if [ ! -s "$PGDATA/PG_VERSION" ]; then
  echo "[replica] cloning primary with pg_basebackup..."
  until pg_basebackup -h postgres -U replicator -D "$PGDATA" -R -X stream -S replica_1; do
    echo "[replica] primary is not ready, retrying in 2s"
    rm -rf "${PGDATA:?}"/*
    sleep 2
  done
  chmod 700 "$PGDATA"
fi

exec docker-entrypoint.sh postgres -c hot_standby=on
