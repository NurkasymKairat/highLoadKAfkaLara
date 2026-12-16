<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Call;

/**
 * billing.charged -> звонок оплачен.
 * Идемпотентность через переход статуса: UPDATE сработает только из pending.
 * Повторное событие обновит 0 строк и ничего не изменит.
 */
class MarkCallPaid implements EventHandler
{
    public function handle(Event $event): void
    {
        $callId = $event->data['call_id'] ?? null;

        if (! $callId) {
            logger()->warning('BillingCharged without call_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $updated = Call::where('id', $callId)
            ->where('payment_status', Call::PAYMENT_PENDING)
            ->update(['payment_status' => Call::PAYMENT_PAID]);

        if ($updated === 0) {
            logger()->info('Call is not pending (duplicate or unknown), ignored', ['call_id' => $callId]);

            return;
        }

        logger()->info('Call paid', ['call_id' => $callId, 'minutes' => $event->data['minutes_charged'] ?? null]);
    }
}
