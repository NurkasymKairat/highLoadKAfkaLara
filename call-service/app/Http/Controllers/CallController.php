<?php

namespace App\Http\Controllers;

use App\Kafka\Event;
use App\Kafka\Outbox;
use App\Models\Agent;
use App\Models\Call;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CallController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtered = Call::query()
            ->when($request->query('organization_id'), fn ($q, $org) => $q->where('organization_id', $org));

        $calls = (clone $filtered)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('phone'), fn ($q, $phone) => $q->where('phone', $phone))
            ->latest()
            ->limit(min((int) $request->query('limit', 50), 200))
            ->get();

        $stats = (clone $filtered)->toBase()->selectRaw(
            'count(*) as total, count(lead_id) as with_lead, coalesce(sum(duration_sec), 0) as duration_sec'
        )->first();

        return $this->json([
            'data' => $calls,
            'meta' => [
                'total' => (int) $stats->total,
                'with_lead' => (int) $stats->with_lead,
                'duration_sec' => (int) $stats->duration_sec,
            ],
        ]);
    }

    public function show(Call $call): JsonResponse
    {
        return $this->json(['data' => $call->makeVisible('event')]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'uuid'],
            'phone' => ['required', 'string', 'max:32'],
            'source' => ['required', 'string', 'max:64'],
            'duration_sec' => ['required', 'integer', 'min:0', 'max:86400'],
            'started_at' => ['nullable', 'date'],
            'transcript' => ['nullable', 'string'],
            'lead' => ['nullable', 'array'],
            'lead.name' => ['required_with:lead', 'string', 'max:255'],
            'lead.phone' => ['nullable', 'string', 'max:32'],
            'lead.summary' => ['nullable', 'string', 'max:2000'],
            'language' => ['nullable', 'string', 'max:8'],   // поле схемы v2 (proto/v2)
        ]);

        // Компенсация саги: после billing.failed агент приостановлен и звонки не принимает.
        if (Agent::isSuspended($validated['organization_id'])) {
            return $this->json(['message' => 'Agent is suspended: not enough minutes, top up the balance'], 423);
        }

        $lead = isset($validated['lead']) ? [
            'name' => $validated['lead']['name'],
            'phone' => $validated['lead']['phone'] ?? null,
            'summary' => $validated['lead']['summary'] ?? null,
        ] : null;

        // Звонок и событие пишутся одной транзакцией. В Kafka событие отправит outbox:relay,
        // поэтому приём звонка больше не зависит от доступности Kafka.
        $call = DB::transaction(function () use ($validated, $lead) {
            $call = Call::create([
                'organization_id' => $validated['organization_id'],
                'phone' => $validated['phone'],
                'source' => $validated['source'],
                'duration_sec' => $validated['duration_sec'],
                'transcript' => $validated['transcript'] ?? null,
                'lead' => $lead,
                'status' => Call::STATUS_COMPLETED,
                // ключ партиционирования calls: если агент не прислал время начала, считаем от длительности
                'started_at' => $validated['started_at'] ?? now()->subSeconds($validated['duration_sec']),
            ]);

            $event = Event::make('CallCompleted', [
                'call_id' => $call->id,
                'organization_id' => $call->organization_id,
                'phone' => $call->phone,
                'source' => $call->source,
                'duration_sec' => $call->duration_sec,
                'transcript' => $call->transcript,
                'lead' => $lead,
                'completed_at' => $call->created_at->utc()->toIso8601ZuluString(),
                'language' => $validated['language'] ?? null,
            ]);

            $call->update(['event' => $event->toArray()]);
            Outbox::add(config('kafka.topics.call_completed'), $event, $call->organization_id);

            return $call;
        });

        return $this->json(['data' => $call], 201);
    }

    /** Повторная отправка исходного события (демо идемпотентности): тоже через outbox. */
    public function republish(Call $call): JsonResponse
    {
        if (! $call->event) {
            return $this->json(['message' => 'Original event is not stored for this call'], 409);
        }

        $event = Event::fromJson(json_encode($call->event, JSON_THROW_ON_ERROR));
        Outbox::add(config('kafka.topics.call_completed'), $event, $call->organization_id);

        return $this->json(['data' => ['call_id' => $call->id, 'event_id' => $event->eventId, 'republished' => true]], 202);
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_UNICODE);
    }
}
