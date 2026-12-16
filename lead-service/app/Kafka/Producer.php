<?php

namespace App\Kafka;

use RdKafka\Conf;
use RdKafka\Message;
use RdKafka\Producer as RdKafkaProducer;
use RuntimeException;

/**
 * Синхронный продюсер: после отправки ждёт подтверждения (flush).
 * acks=all + enable.idempotence=true: сообщение подтверждено, когда его записали
 * все in-sync реплики (минимум min.insync.replicas=2), и ретраи не создают дублей в партиции.
 */
class Producer
{
    private ?RdKafkaProducer $producer = null;

    private ?string $deliveryError = null;

    public function publish(string $topic, Event $event, ?string $key = null): void
    {
        $this->send($topic, $event->toJson(), $key);

        logger()->info('Event published', [
            'topic' => $topic,
            'event_type' => $event->eventType,
            'event_id' => $event->eventId,
            'key' => $key,
        ]);
    }

    /** Отправка готовых байтов (используют outbox:relay и DLQ). */
    public function send(string $topic, string $payload, ?string $key = null, array $headers = []): void
    {
        $producer = $this->producer();
        $this->deliveryError = null;

        $producer->newTopic($topic)->producev(RD_KAFKA_PARTITION_UA, 0, $payload, $key, $headers ?: null);
        $producer->poll(0);

        $result = $producer->flush((int) config('kafka.flush_timeout_ms'));

        if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            throw new RuntimeException("Kafka flush failed for topic {$topic}: ".rd_kafka_err2str($result));
        }

        if ($this->deliveryError !== null) {
            throw new RuntimeException("Kafka delivery failed for topic {$topic}: {$this->deliveryError}");
        }
    }

    private function producer(): RdKafkaProducer
    {
        if ($this->producer !== null) {
            return $this->producer;
        }

        $conf = new Conf;
        $conf->set('bootstrap.servers', config('kafka.brokers'));
        $conf->set('client.id', config('app.name'));
        $conf->set('acks', 'all');
        $conf->set('enable.idempotence', 'true');
        $conf->set('message.timeout.ms', (string) config('kafka.flush_timeout_ms'));
        $conf->setDrMsgCb(function (RdKafkaProducer $kafka, Message $message): void {
            if ($message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                $this->deliveryError = rd_kafka_err2str($message->err);
            }
        });

        return $this->producer = new RdKafkaProducer($conf);
    }
}
