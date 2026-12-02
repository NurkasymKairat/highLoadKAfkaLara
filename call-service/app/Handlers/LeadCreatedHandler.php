<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Call;

class LeadCreatedHandler implements EventHandler
{
    public function handle(Event $event): void
    {
        $callId = $event->data['call_id'] ?? null;
        $leadId = $event->data['lead_id'] ?? null;

        if (! $callId || ! $leadId) {
            logger()->warning('LeadCreated without call_id/lead_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $call = Call::find($callId);

        if (! $call) {
            logger()->warning('LeadCreated for unknown call, skipped', ['call_id' => $callId, 'lead_id' => $leadId]);

            return;
        }

        if ($call->lead_id === $leadId && $call->status === Call::STATUS_LEAD_CREATED) {
            logger()->info('Lead already linked to call, duplicate ignored', ['call_id' => $callId]);

            return;
        }

        $call->update(['lead_id' => $leadId, 'status' => Call::STATUS_LEAD_CREATED]);

        logger()->info('Lead linked to call', ['call_id' => $callId, 'lead_id' => $leadId]);
    }
}
