<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Agent;

/**
 * billing.topped_up -> агент организации снова принимает звонки.
 * Идемпотентность через переход статуса: suspended -> active срабатывает один раз,
 * повторное событие (или пополнение без приостановки) ничего не меняет.
 */
class ResumeAgent implements EventHandler
{
    public function handle(Event $event): void
    {
        $organizationId = $event->data['organization_id'] ?? null;

        if (! $organizationId) {
            logger()->warning('BillingToppedUp without organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        if (($event->data['balance_minutes'] ?? 0) <= 0) {
            logger()->info('Balance is still empty, agent stays suspended', ['organization_id' => $organizationId]);

            return;
        }

        if (! Agent::resume($organizationId)) {
            logger()->info('Agent is not suspended (duplicate or never suspended), ignored', ['organization_id' => $organizationId]);

            return;
        }

        logger()->info('Agent resumed after top-up', ['organization_id' => $organizationId, 'balance' => $event->data['balance_minutes']]);
    }
}
