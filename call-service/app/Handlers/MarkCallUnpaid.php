<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Agent;
use App\Models\Call;
use Illuminate\Support\Facades\DB;

/**
 * billing.failed -> компенсирующее действие саги:
 * звонок помечается неоплаченным, агент организации приостанавливается.
 * Оба изменения в одной транзакции. Идемпотентность: переход pending -> unpaid
 * выполняется один раз, повторное событие ничего не меняет.
 */
class MarkCallUnpaid implements EventHandler
{
    public function handle(Event $event): void
    {
        $callId = $event->data['call_id'] ?? null;
        $organizationId = $event->data['organization_id'] ?? null;

        if (! $callId || ! $organizationId) {
            logger()->warning('BillingFailed without call_id/organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        DB::transaction(function () use ($event, $callId, $organizationId) {
            $updated = Call::where('id', $callId)
                ->where('payment_status', Call::PAYMENT_PENDING)
                ->update(['payment_status' => Call::PAYMENT_UNPAID]);

            if ($updated === 0) {
                logger()->info('Call is not pending (duplicate or unknown), ignored', ['call_id' => $callId]);

                return;
            }

            $reason = sprintf(
                'Недостаточно минут: нужно %d, на балансе %d',
                $event->data['minutes_required'] ?? 0,
                $event->data['balance_minutes'] ?? 0,
            );
            Agent::suspend($organizationId, $reason, $callId);

            logger()->warning('Call unpaid, agent suspended', ['call_id' => $callId, 'organization_id' => $organizationId]);
        });
    }
}
