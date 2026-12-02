<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Notification;
use App\Services\Notifier;
use Illuminate\Support\Str;

class NotifyOwnerAboutCall implements EventHandler
{
    public function __construct(private readonly Notifier $notifier) {}

    public function handle(Event $event): void
    {
        $data = $event->data;

        if (empty($data['call_id']) || empty($data['organization_id'])) {
            logger()->warning('CallCompleted without call_id/organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $duration = (int) ($data['duration_sec'] ?? 0);
        $lead = $data['lead'] ?? null;

        $lines = [
            sprintf('Звонок %s, источник: %s', $data['phone'] ?? '—', $data['source'] ?? '—'),
            sprintf('Длительность: %d мин %02d сек (к оплате %d мин)', intdiv($duration, 60), $duration % 60, (int) ceil($duration / 60)),
            $lead
                ? sprintf('Итог: лид — %s. %s', $lead['name'] ?? 'без имени', $lead['summary'] ?? '')
                : 'Итог: собеседник не квалифицирован как лид',
        ];

        if (! empty($data['transcript'])) {
            $lines[] = 'Фрагмент разговора: '.Str::limit($data['transcript'], 200);
        }

        $this->notifier->send([
            'dedup_key' => 'call_summary:'.$data['call_id'],
            'type' => Notification::TYPE_CALL_SUMMARY,
            'organization_id' => $data['organization_id'],
            'recipient' => 'owner@org-'.$data['organization_id'],
            'channel' => 'email',
            'subject' => $lead ? 'Звонок завершён: новый лид' : 'Звонок завершён',
            'message' => trim(implode("\n", $lines)),
            'payload' => ['call_id' => $data['call_id']],
            'event_id' => $event->eventId,
        ]);
    }
}
