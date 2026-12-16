<?php

namespace App\Kafka;

use Illuminate\Support\Facades\DB;

/**
 * Transactional outbox: событие пишется в таблицу outbox той же транзакцией,
 * что и бизнес-данные. В Kafka его отправляет отдельный процесс outbox:relay.
 * Итог: либо сохранены и данные, и событие, либо ничего.
 */
class Outbox
{
    public static function add(string $topic, Event $event, string $key): void
    {
        DB::table('outbox')->insert([
            'topic' => $topic,
            'message_key' => $key,
            'event_type' => $event->eventType,
            'payload' => $event->toJson(),
            'created_at' => now(),
        ]);
    }
}
