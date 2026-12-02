<?php

namespace App\Kafka;

use RdKafka\Conf;
use RdKafka\Message;
use RdKafka\Producer as RdKafkaProducer;
use RuntimeException;

class Producer
{
    private ?RdKafkaProducer $producer = null;

    private ?string $deliveryError = null;

    public function publish(string $topic, Event $event, ?string $key = null): void
    {
        $producer = $this->producer();
        $this->deliveryError = null;

        $producer->newTopic($topic)->produce(RD_KAFKA_PARTITION_UA, 0, $event->toJson(), $key);
        $producer->poll(0);

        $result = $producer->flush((int) config('kafka.flush_timeout_ms'));

        if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            throw new RuntimeException("Kafka flush failed for topic {$topic}: ".rd_kafka_err2str($result));
        }

        if ($this->deliveryError !== null) {
            throw new RuntimeException("Kafka delivery failed for topic {$topic}: {$this->deliveryError}");
        }

        logger()->info('Event published', [
            'topic' => $topic,
            'event_type' => $event->eventType,
            'event_id' => $event->eventId,
            'key' => $key,
        ]);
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
