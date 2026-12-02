#!/bin/sh

echo "[$APP_NAME] running migrations..."
until php artisan migrate --force; do
  echo "[$APP_NAME] database is not ready, retrying in 2s"
  sleep 2
done

running=true
consumer_pid=""

shutdown() {
  echo "[$APP_NAME] shutting down..."
  running=false
  [ -n "$consumer_pid" ] && kill -TERM "$consumer_pid" 2>/dev/null
  kill -TERM "$server_pid" 2>/dev/null
}

trap shutdown TERM INT

echo "[$APP_NAME] starting HTTP server on :8000"
php artisan serve --host=0.0.0.0 --port=8000 --no-reload &
server_pid=$!

echo "[$APP_NAME] starting Kafka consumer..."
while $running; do
  php artisan kafka:consume &
  consumer_pid=$!
  wait "$consumer_pid"
  while kill -0 "$consumer_pid" 2>/dev/null; do wait "$consumer_pid"; done
  if $running; then
    echo "[$APP_NAME] consumer exited, restarting in 3s"
    sleep 3
  fi
done

wait "$server_pid" 2>/dev/null
echo "[$APP_NAME] stopped"
