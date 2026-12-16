<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Notification;
use App\Services\Notifier;

/** billing.failed -> письмо владельцу: минут не хватило, агент приостановлен. */
class NotifyOwnerAboutFailedCharge implements EventHandler
{
    public function __construct(private readonly Notifier $notifier) {}

    public function handle(Event $event): void
    {
        $data = $event->data;

        if (empty($data['call_id']) || empty($data['organization_id'])) {
            logger()->warning('BillingFailed without call_id/organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $message = sprintf(
            "Звонок не оплачен: нужно %d мин, на балансе %d мин.\nAI-агент приостановлен и не принимает звонки. Пополните баланс.",
            $data['minutes_required'] ?? 0,
            $data['balance_minutes'] ?? 0,
        );

        $this->notifier->send([
            'dedup_key' => 'billing_failed:'.$data['call_id'],
            'type' => Notification::TYPE_BILLING_FAILED,
            'organization_id' => $data['organization_id'],
            'recipient' => 'owner@org-'.$data['organization_id'],
            'channel' => 'email',
            'subject' => 'Недостаточно минут: агент приостановлен',
            'message' => $message,
            'payload' => ['call_id' => $data['call_id'], 'reason' => $data['reason'] ?? null],
            'event_id' => $event->eventId,
        ]);
    }
}
