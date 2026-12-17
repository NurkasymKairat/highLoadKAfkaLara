<?php

namespace App\Console\Commands;

use App\Kafka\CallCompletedProto;
use App\Kafka\Event;
use App\Kafka\Producer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Демо-инструмент: отправляет в call.completed событие в Protobuf схемы v1 или v2,
 * минуя таблицу calls и outbox. Нужен для make demo-proto и make demo-dlq.
 */
class SendProtoCall extends Command
{
    protected $signature = 'proto:send
        {--schema=2 : 1 — старый продюсер, 2 — новый (с полем language)}
        {--organization= : organization_id, он же ключ сообщения}
        {--language= : значение нового поля (только для схемы 2)}
        {--duration=60 : длительность звонка в секундах}';

    protected $description = 'Отправляет CallCompleted в Protobuf в топик call.completed';

    public function handle(Producer $producer): int
    {
        $schema = (int) $this->option('schema');
        $organizationId = $this->option('organization') ?: (string) Str::uuid();

        $event = Event::make('CallCompleted', [
            'call_id' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'phone' => '+77010000000',
            'source' => 'demo-proto',
            'duration_sec' => (int) $this->option('duration'),
            'transcript' => null,
            'lead' => null,
            'completed_at' => now()->utc()->toIso8601ZuluString(),
            'language' => $this->option('language'),
        ]);

        $bytes = CallCompletedProto::encode($event, $schema);
        $producer->send(config('kafka.topics.call_completed'), $bytes, $organizationId);

        $this->line('schema='.$schema);
        $this->line('event_id='.$event->eventId);
        $this->line('call_id='.$event->data['call_id']);
        $this->line('bytes='.strlen($bytes));
        $this->line('hex='.bin2hex($bytes));

        return self::SUCCESS;
    }
}
