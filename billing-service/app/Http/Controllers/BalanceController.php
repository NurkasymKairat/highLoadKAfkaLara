<?php

namespace App\Http\Controllers;

use App\Kafka\Event;
use App\Kafka\Outbox;
use App\Models\Account;
use App\Models\UsageRecord;
use App\Support\DbNode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BalanceController extends Controller
{
    /** Пауза между чтением баланса и записью: имитирует работу и делает гонку заметной. */
    private const SIMULATED_WORK_US = 20_000;

    /**
     * POST /api/topups {organization_id, minutes} — пополнение под FOR UPDATE.
     * В той же транзакции в outbox пишется billing.topped_up: по нему call-service
     * возвращает приостановленного агента в работу.
     */
    public function topup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'uuid'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        $account = DB::transaction(function () use ($validated) {
            $account = Account::lockForOrganization($validated['organization_id']);
            $account->update(['balance_minutes' => $account->balance_minutes + $validated['minutes']]);

            Outbox::add(config('kafka.topics.billing_topped_up'), Event::make('BillingToppedUp', [
                'organization_id' => $account->organization_id,
                'minutes_added' => $validated['minutes'],
                'balance_minutes' => $account->balance_minutes,
            ]), $account->organization_id);

            return $account;
        });

        // После записи sticky=true направляет чтения этого запроса на primary.
        return $this->json(['data' => $account, 'meta' => ['read_from' => DbNode::forReads()]]);
    }

    /**
     * POST /api/charges {organization_id, minutes, unsafe?} — прямое списание (для демо гонки).
     * Безопасный режим: SELECT ... FOR UPDATE, запросы по одному аккаунту выполняются по очереди.
     * unsafe=true: тот же код без блокировки. Два запроса читают одинаковый баланс,
     * каждый записывает «прочитанное минус своё», и одно списание теряется (lost update).
     */
    public function charge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'uuid'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1000000'],
            'unsafe' => ['sometimes', 'boolean'],
        ]);

        $organizationId = $validated['organization_id'];
        $minutes = $validated['minutes'];
        $lock = ! $request->boolean('unsafe');

        Account::ensureExists($organizationId);

        return DB::transaction(function () use ($organizationId, $minutes, $lock) {
            $query = Account::where('organization_id', $organizationId);
            if ($lock) {
                $query->lockForUpdate();   // единственное отличие safe от unsafe
            }
            $account = $query->firstOrFail();
            $before = $account->balance_minutes;

            usleep(self::SIMULATED_WORK_US);

            if ($before < $minutes) {
                return $this->json(['message' => 'Not enough minutes', 'balance_minutes' => $before], 409);
            }

            UsageRecord::create([
                'account_id' => $account->id,
                'organization_id' => $organizationId,
                'duration_sec' => $minutes * 60,
                'minutes_charged' => $minutes,
                'balance_before' => $before,
                'balance_after' => $before - $minutes,
                'status' => UsageRecord::STATUS_CHARGED,
            ]);

            $account->update([
                'balance_minutes' => $before - $minutes,
                'used_minutes' => $account->used_minutes + $minutes,
            ]);

            return $this->json(['data' => ['balance_before' => $before, 'balance_after' => $before - $minutes, 'locked' => $lock]], 201);
        });
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_UNICODE);
    }
}
