#!/bin/sh
# Создаёт все топики: 3 партиции, replication.factor=3, min.insync.replicas=2.
# Для каждого топика, который кто-то читает, есть <topic>.dlq.
# Каждый вызов kafka-topics.sh — отдельная JVM, поэтому создаём параллельно.
set -e

BOOTSTRAP=kafka-1:9092
TOPICS="call.completed lead.created billing.charged billing.failed billing.topped_up"
BIN=/opt/kafka/bin

for topic in $TOPICS; do
  for name in "$topic" "$topic.dlq"; do
    $BIN/kafka-topics.sh --bootstrap-server "$BOOTSTRAP" --create --if-not-exists \
      --topic "$name" --partitions 3 --replication-factor 3 \
      --config min.insync.replicas=2 &
  done
done
wait

# Проверка: все 8 топиков на месте, иначе kafka-init падает и сервисы не стартуют.
expected=$(( $(echo $TOPICS | wc -w) * 2 ))
actual=$($BIN/kafka-topics.sh --bootstrap-server "$BOOTSTRAP" --list | grep -cE '^(call|lead|billing)\.')
echo "topics: $actual / $expected"
[ "$actual" -eq "$expected" ]
