<?php

namespace App\Console\Commands;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use Throwable;

class KafkaConsume extends Command
{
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
            $event = Event::fromJson((string) $message->payload);
        } catch (InvalidArgumentException $e) {
            logger()->warning('Skipping malformed message', $context + ['reason' => $e->getMessage()]);
            $this->warn("[{$message->topic_name}] malformed message skipped: {$e->getMessage()}");

            return;
        }

        $context += ['event_id' => $event->eventId, 'event_type' => $event->eventType];
        $handler = app($subscriptions[$message->topic_name]);
        $attempts = (int) config('kafka.handler_attempts');

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $handler->handle($event);
                $this->line("[{$message->topic_name}] {$event->eventType} {$event->eventId} handled");

                return;
            } catch (Throwable $e) {
                logger()->error('Event handler failed', $context + ['attempt' => $attempt, 'error' => $e->getMessage()]);

                if ($attempt < $attempts) {
                    sleep($attempt);
                }
            }
        }

        logger()->error('Event dropped after retries', $context);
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
