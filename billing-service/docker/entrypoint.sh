#!/bin/sh
# Процессы контейнера (каждый перезапускается через 3 секунды, если упал):
#   1. HTTP-сервер     (php artisan serve)
#   2. kafka:consume
#   3. outbox:relay    — только если OUTBOX_RELAY=true

pids=""

shutdown() {
  echo "[$APP_NAME] shutting down..."
  [ -n "$pids" ] && kill -TERM $pids 2>/dev/null
  wait
  echo "[$APP_NAME] stopped"
  exit 0
}
# Обработчик ставим сразу: скрипт работает как PID 1 и без trap не реагирует на docker stop.
trap shutdown TERM INT

echo "[$APP_NAME] running migrations..."
until php artisan migrate --force; do
  echo "[$APP_NAME] database is not ready, retrying in 2s"
  sleep 2
done

# supervise <artisan-команда> [аргументы]: запуск в фоне с перезапуском после падения.
supervise() {
  (
    running=true
    child=""
    trap 'running=false; [ -n "$child" ] && kill -TERM "$child" 2>/dev/null' TERM INT
    while $running; do
      php artisan "$@" &
      child=$!
      wait "$child"
      while kill -0 "$child" 2>/dev/null; do wait "$child"; done
      if $running; then
        echo "[$APP_NAME] $1 exited, restarting in 3s"
        sleep 3
      fi
    done
  ) &
  pids="$pids $!"
}

echo "[$APP_NAME] starting HTTP server on :8000"
supervise serve --host=0.0.0.0 --port=8000 --no-reload

echo "[$APP_NAME] starting kafka:consume"
supervise kafka:consume

if [ "$OUTBOX_RELAY" = "true" ]; then
  echo "[$APP_NAME] starting outbox:relay"
  supervise outbox:relay
fi

wait   # до сигнала; дальше работает shutdown()
