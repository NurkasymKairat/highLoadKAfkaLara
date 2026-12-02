<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Models\Account;
use App\Models\UsageRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChargeCallMinutes implements EventHandler
{
    public function handle(Event $event): void
    {
        $data = $event->data;
        $callId = $data['call_id'] ?? null;
        $organizationId = $data['organization_id'] ?? null;

        if (! $callId || ! $organizationId || ! isset($data['duration_sec'])) {
            logger()->warning('CallCompleted without call_id/organization_id/duration_sec, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $durationSec = max(0, (int) $data['duration_sec']);
        $minutes = (int) ceil($durationSec / 60);

        try {
            DB::transaction(function () use ($event, $callId, $organizationId, $durationSec, $minutes) {
                if (UsageRecord::where('call_id', $callId)->exists()) {
                    logger()->info('Call already charged, duplicate ignored', ['call_id' => $callId, 'event_id' => $event->eventId]);

                    return;
                }

                $account = $this->lockAccount($organizationId);
                $before = $account->balance_minutes;

                UsageRecord::create([
                    'account_id' => $account->id,
                    'organization_id' => $organizationId,
                    'call_id' => $callId,
                    'event_id' => $event->eventId,
                    'duration_sec' => $durationSec,
                    'minutes_charged' => $minutes,
                    'balance_before' => $before,
                    'balance_after' => $before - $minutes,
                ]);

                $account->update([
                    'balance_minutes' => $before - $minutes,
                    'used_minutes' => $account->used_minutes + $minutes,
                    'calls_count' => $account->calls_count + 1,
                ]);

                logger()->info('Minutes charged', [
                    'organization_id' => $organizationId,
                    'call_id' => $callId,
                    'minutes' => $minutes,
                    'balance_after' => $before - $minutes,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            logger()->info('Call already charged (concurrent), duplicate ignored', ['call_id' => $callId]);
        }
    }

    private function lockAccount(string $organizationId): Account
    {
        Account::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'balance_minutes' => Account::WELCOME_MINUTES,
            'used_minutes' => 0,
            'calls_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Account::where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
    }
}
