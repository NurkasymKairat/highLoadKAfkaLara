#!/bin/sh
# Создаёт все топики: 3 партиции, replication.factor=3, min.insync.replicas=2.
# Для каждого топика, который кто-то читает, есть <topic>.dlq.
set -e

BOOTSTRAP=kafka-1:9092
TOPICS="call.completed lead.created billing.charged billing.failed"

for topic in $TOPICS; do
  for name in "$topic" "$topic.dlq"; do
    /opt/kafka/bin/kafka-topics.sh --bootstrap-server "$BOOTSTRAP" --create --if-not-exists \
      --topic "$name" --partitions 3 --replication-factor 3 \
      --config min.insync.replicas=2
  done
done

/opt/kafka/bin/kafka-topics.sh --bootstrap-server "$BOOTSTRAP" --describe
