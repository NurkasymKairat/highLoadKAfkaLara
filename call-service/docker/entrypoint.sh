#!/bin/sh
# Процессы контейнера:
#   1. HTTP-сервер (php artisan serve)
#   2. kafka:consume  — перезапускается, если упал
#   3. outbox:relay   — только если OUTBOX_RELAY=true, перезапускается так же

echo "[$APP_NAME] running migrations..."
until php artisan migrate --force; do
  echo "[$APP_NAME] database is not ready, retrying in 2s"
  sleep 2
done

# Запускает artisan-команду в фоне и перезапускает её через 3 секунды после падения.
supervise() {
  (
    running=true
    child=""
    trap 'running=false; [ -n "$child" ] && kill -TERM "$child" 2>/dev/null' TERM INT
    while $running; do
      php artisan "$1" &
      child=$!
      wait "$child"
      while kill -0 "$child" 2>/dev/null; do wait "$child"; done
      if $running; then
        echo "[$APP_NAME] $1 exited, restarting in 3s"
        sleep 3
      fi
    done
  ) &
}

echo "[$APP_NAME] starting HTTP server on :8000"
php artisan serve --host=0.0.0.0 --port=8000 --no-reload &
pids="$!"

echo "[$APP_NAME] starting kafka:consume"
supervise kafka:consume
pids="$pids $!"

if [ "$OUTBOX_RELAY" = "true" ]; then
  echo "[$APP_NAME] starting outbox:relay"
  supervise outbox:relay
  pids="$pids $!"
fi

shutdown() {
  echo "[$APP_NAME] shutting down..."
  kill -TERM $pids 2>/dev/null
}
trap shutdown TERM INT

wait   # прерывается сигналом => shutdown()
wait   # ждём, пока дочерние процессы завершатся
echo "[$APP_NAME] stopped"
