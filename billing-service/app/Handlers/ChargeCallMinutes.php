<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Kafka\Outbox;
use App\Models\Account;
use App\Models\UsageRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * call.completed -> списание минут.
 * Одна транзакция: блокировка аккаунта (FOR UPDATE), проверка баланса,
 * запись в usage_records, изменение баланса и исходящее событие в outbox.
 * Хватило минут — billing.charged, не хватило — billing.failed, баланс не трогаем.
 */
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
                // Идемпотентность: на звонок уже есть запись (charged или failed) — это дубль.
                if (UsageRecord::where('call_id', $callId)->exists()) {
                    logger()->info('Call already billed, duplicate ignored', ['call_id' => $callId, 'event_id' => $event->eventId]);

                    return;
                }

                $account = Account::lockForOrganization($organizationId);
                $before = $account->balance_minutes;
                $enough = $before >= $minutes;

                UsageRecord::create([
                    'account_id' => $account->id,
                    'organization_id' => $organizationId,
                    'call_id' => $callId,
                    'event_id' => $event->eventId,
                    'duration_sec' => $durationSec,
                    'minutes_charged' => $enough ? $minutes : 0,
                    'balance_before' => $before,
                    'balance_after' => $enough ? $before - $minutes : $before,
                    'status' => $enough ? UsageRecord::STATUS_CHARGED : UsageRecord::STATUS_FAILED,
                ]);

                if (! $enough) {
                    Outbox::add(config('kafka.topics.billing_failed'), Event::make('BillingFailed', [
                        'call_id' => $callId,
                        'organization_id' => $organizationId,
                        'reason' => 'insufficient_balance',
                        'minutes_required' => $minutes,
                        'balance_minutes' => $before,
                    ]), $organizationId);

                    logger()->warning('Not enough minutes, call not charged', [
                        'organization_id' => $organizationId, 'call_id' => $callId, 'required' => $minutes, 'balance' => $before,
                    ]);

                    return;
                }

                $account->update([
                    'balance_minutes' => $before - $minutes,
                    'used_minutes' => $account->used_minutes + $minutes,
                    'calls_count' => $account->calls_count + 1,
                ]);

                Outbox::add(config('kafka.topics.billing_charged'), Event::make('BillingCharged', [
                    'call_id' => $callId,
                    'organization_id' => $organizationId,
                    'minutes_charged' => $minutes,
                    'balance_minutes' => $before - $minutes,
                ]), $organizationId);

                logger()->info('Minutes charged', [
                    'organization_id' => $organizationId,
                    'call_id' => $callId,
                    'minutes' => $minutes,
                    'balance_after' => $before - $minutes,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            logger()->info('Call already billed (concurrent), duplicate ignored', ['call_id' => $callId]);
        }
    }
}
