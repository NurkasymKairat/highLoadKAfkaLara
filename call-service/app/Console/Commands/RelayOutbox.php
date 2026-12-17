<?php

namespace App\Console\Commands;

use App\Kafka\CallCompletedProto;
use App\Kafka\Event;
use App\Kafka\Producer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Публикует неотправленные строки outbox в Kafka по порядку id.
 * Строка помечается published_at только после подтверждения от Kafka (acks=all).
 * Упали между отправкой и коммитом — строка уйдёт ещё раз (at-least-once),
 * дубль отсекут консьюмеры.
 */
class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--batch=100}';

    protected $description = 'Публикует события из таблицы outbox в Kafka';

    private bool $running = true;

    public function handle(Producer $producer): int
    {
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);
        $this->info('Outbox relay started');

        while ($this->running) {
            try {
                $sent = $this->relayBatch($producer, (int) $this->option('batch'));
            } catch (Throwable $e) {
                logger()->error('Outbox relay failed, will retry', ['error' => $e->getMessage()]);
                sleep(1);

                continue;
            }

            if ($sent === 0) {
                usleep(200_000);
            }
        }

        $this->info('Outbox relay stopped');

        return self::SUCCESS;
    }

    private function relayBatch(Producer $producer, int $batch): int
    {
        return DB::transaction(function () use ($producer, $batch) {
            // SKIP LOCKED: если запустить второй relay, он возьмёт другие строки, а не будет ждать.
            $rows = DB::table('outbox')
                ->whereNull('published_at')
                ->orderBy('id')
                ->limit($batch)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            foreach ($rows as $row) {
                $producer->send($row->topic, $this->encode($row), $row->message_key);
                DB::table('outbox')->where('id', $row->id)->update(['published_at' => now()]);
                $this->line("[outbox #{$row->id}] {$row->event_type} -> {$row->topic} (key {$row->message_key})");
            }

            return $rows->count();
        });
    }

    /** В outbox лежит JSON-конверт; call.completed уходит в Kafka в Protobuf (схема v2). */
    private function encode(object $row): string
    {
        return $row->topic === config('kafka.topics.call_completed')
            ? CallCompletedProto::encode(Event::fromJson($row->payload))
            : $row->payload;
    }
}
