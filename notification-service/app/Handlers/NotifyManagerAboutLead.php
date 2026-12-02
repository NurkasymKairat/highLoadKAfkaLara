<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Notification;
use App\Services\Notifier;

class NotifyManagerAboutLead implements EventHandler
{
    public function __construct(private readonly Notifier $notifier) {}

    public function handle(Event $event): void
    {
        $data = $event->data;

        if (empty($data['lead_id']) || empty($data['organization_id'])) {
            logger()->warning('LeadCreated without lead_id/organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $message = sprintf(
            "Новый лид: %s, %s\n%s\nПерезвоните в течение 15 минут.",
            $data['name'] ?? 'без имени',
            $data['phone'] ?? '—',
            $data['summary'] ?? 'Без комментария',
        );

        $this->notifier->send([
            'dedup_key' => 'new_lead:'.$data['lead_id'],
            'type' => Notification::TYPE_NEW_LEAD,
            'organization_id' => $data['organization_id'],
            'recipient' => 'sales-manager@org-'.$data['organization_id'],
            'channel' => 'telegram',
            'subject' => 'Новый лид',
            'message' => $message,
            'payload' => ['lead_id' => $data['lead_id'], 'call_id' => $data['call_id'] ?? null],
            'event_id' => $event->eventId,
        ]);
    }
}
