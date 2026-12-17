<?php

namespace App\Console\Commands;

use App\Kafka\CallCompletedProto;
use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Kafka\Producer;
use Illuminate\Console\Command;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use Throwable;

/**
 * At-least-once: offset коммитится только после того, как сообщение обработано
 * или переложено в <topic>.dlq. Дубли отсекают обработчики (UNIQUE / переход статуса).
 * В DLQ попадают только «плохие» сообщения. Если упала база (временная ошибка),
 * offset не коммитится: процесс перезапускается и читает сообщение снова.
 */
class KafkaConsume extends Command
{
    use DetectsLostConnections;

    protected $signature = 'kafka:consume';

    protected $description = 'Читает события из Kafka и передаёт их обработчикам сервиса';

    private bool $running = true;

    public function handle(): int
    {
        $subscriptions = config('kafka.subscriptions');
        $topics = array_keys($subscriptions);

        $consumer = new KafkaConsumer($this->conf());
        $consumer->subscribe($topics);

        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);

        $this->info(sprintf('Consumer group "%s" subscribed to: %s', config('kafka.group_id'), implode(', ', $topics)));
        logger()->info('Kafka consumer started', ['group' => config('kafka.group_id'), 'topics' => $topics]);

        while ($this->running) {
            $message = $consumer->consume(1000);

            switch ($message->err) {
                case RD_KAFKA_RESP_ERR_NO_ERROR:
                    $this->process($message, $subscriptions);
                    $consumer->commit($message);
                    break;

                case RD_KAFKA_RESP_ERR__PARTITION_EOF:
                case RD_KAFKA_RESP_ERR__TIMED_OUT:
                    break;

                case RD_KAFKA_RESP_ERR_UNKNOWN_TOPIC_OR_PART:
                case RD_KAFKA_RESP_ERR__UNKNOWN_TOPIC:
                    logger()->warning('Topic is not available yet, waiting', ['error' => $message->errstr()]);
                    sleep(2);
                    break;

                default:
                    logger()->error('Kafka consume error', ['code' => $message->err, 'error' => $message->errstr()]);
                    sleep(1);
            }
        }

        $consumer->close();
        logger()->info('Kafka consumer stopped');

        return self::SUCCESS;
    }

    private function process(Message $message, array $subscriptions): void
    {
        $context = ['topic' => $message->topic_name, 'partition' => $message->partition, 'offset' => $message->offset];

        try {
            // call.completed — Protobuf, остальные топики — JSON-конверт.
            $event = $message->topic_name === config('kafka.topics.call_completed')
                ? CallCompletedProto::decode((string) $message->payload)
                : Event::fromJson((string) $message->payload);
        } catch (InvalidArgumentException $e) {
            // Повторять разбор бессмысленно: сразу в DLQ.
            logger()->warning('Skipping malformed message', $context + ['reason' => $e->getMessage()]);
            $this->warn("[{$message->topic_name}] malformed message: {$e->getMessage()}");
            $this->sendToDlq($message, 'malformed: '.$e->getMessage(), 0);

            return;
        }

        $context += ['event_id' => $event->eventId, 'event_type' => $event->eventType];
        $handler = app($subscriptions[$message->topic_name]);
        $attempts = (int) config('kafka.handler_attempts');
        $error = '';
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $handler->handle($event);
                $this->line("[{$message->topic_name}] {$event->eventType} {$event->eventId} handled");

                return;
            } catch (Throwable $e) {
                $lastException = $e;
                $error = get_class($e).': '.$e->getMessage();
                logger()->error('Event handler failed', $context + ['attempt' => $attempt, 'error' => $error]);

                if ($attempt < $attempts) {
                    sleep($attempt);
                }
            }
        }

        if ($this->causedByLostConnection($lastException)) {
            // Сообщение не виновато — недоступна база. Без коммита: после перезапуска прочитаем его снова.
            logger()->error('Database unavailable, message will be redelivered', $context);
            throw $lastException;
        }

        logger()->error('Event moved to DLQ after retries', $context);
        $this->sendToDlq($message, $error, $attempts);
    }

    /**
     * Исходные байты и ключ без изменений, причина — в заголовках.
     * Если DLQ недоступна, исключение пробрасывается: offset не коммитится,
     * процесс перезапускается и сообщение будет прочитано снова.
     */
    private function sendToDlq(Message $message, string $error, int $attempts): void
    {
        $dlqTopic = $message->topic_name.'.dlq';

        app(Producer::class)->send($dlqTopic, (string) $message->payload, $message->key, [
            'dlq.error' => Str::limit(Str::squish($error), 200),   // полный текст — в логах
            'dlq.attempts' => (string) $attempts,
            'dlq.consumer_group' => (string) config('kafka.group_id'),
            'dlq.original_topic' => $message->topic_name,
            'dlq.original_partition' => (string) $message->partition,
            'dlq.original_offset' => (string) $message->offset,
            'dlq.failed_at' => now()->utc()->toIso8601ZuluString(),
        ]);

        $this->warn("[{$message->topic_name}] offset {$message->offset} moved to {$dlqTopic}: {$error}");
    }

    private function conf(): Conf
    {
        $conf = new Conf;
        $conf->set('bootstrap.servers', config('kafka.brokers'));
        $conf->set('group.id', config('kafka.group_id'));
        $conf->set('client.id', config('app.name'));
        $conf->set('auto.offset.reset', 'earliest');
        $conf->set('enable.auto.commit', 'false');
        $conf->set('allow.auto.create.topics', 'false');
        $conf->set('topic.metadata.refresh.interval.ms', '10000');

        return $conf;
    }
}
