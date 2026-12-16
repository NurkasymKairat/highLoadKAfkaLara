<?php

namespace App\Handlers;

use App\Kafka\Event;
use App\Kafka\EventHandler;
use App\Kafka\Producer;
use App\Models\Lead;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;

class CreateLeadFromCall implements EventHandler
{
    public function __construct(private readonly Producer $producer) {}

    public function handle(Event $event): void
    {
        $data = $event->data;
        $leadData = $data['lead'] ?? null;

        if (empty($leadData) || ! is_array($leadData)) {
            logger()->info('Call has no lead, skipped', ['call_id' => $data['call_id'] ?? null]);

            return;
        }

        if (empty($data['call_id']) || empty($data['organization_id'])) {
            logger()->warning('CallCompleted without call_id/organization_id, skipped', ['event_id' => $event->eventId]);

            return;
        }

        $rawPhone = ($leadData['phone'] ?? null) ?: ($data['phone'] ?? null);
        $phone = PhoneNormalizer::normalize($rawPhone);

        if ($phone === null) {
            logger()->warning('Lead phone is invalid, lead not created', ['call_id' => $data['call_id'], 'phone' => $rawPhone]);

            return;
        }

        $lead = $this->findOrCreate($data, $leadData, $phone, $rawPhone);

        if ($lead->published_at !== null) {
            logger()->info('Lead already exists and published, duplicate ignored', ['call_id' => $lead->call_id, 'lead_id' => $lead->id]);

            return;
        }

        $this->producer->publish(config('kafka.topics.lead_created'), Event::make('LeadCreated', [
            'lead_id' => $lead->id,
            'call_id' => $lead->call_id,
            'organization_id' => $lead->organization_id,
            'name' => $lead->name,
            'phone' => $lead->phone,
            'summary' => $lead->summary,
            'source' => $lead->source,
            'created_at' => $lead->created_at->utc()->toIso8601ZuluString(),
        ]), $lead->organization_id);

        $lead->update(['published_at' => now()]);
    }

    private function findOrCreate(array $data, array $leadData, string $phone, ?string $rawPhone): Lead
    {
        if ($existing = Lead::where('call_id', $data['call_id'])->first()) {
            return $existing;
        }

        try {
            return Lead::create([
                'call_id' => $data['call_id'],
                'organization_id' => $data['organization_id'],
                'name' => trim((string) ($leadData['name'] ?? '')) ?: 'Без имени',
                'phone' => $phone,
                'phone_raw' => $rawPhone,
                'summary' => $leadData['summary'] ?? null,
                'source' => $data['source'] ?? null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return Lead::where('call_id', $data['call_id'])->firstOrFail();
        }
    }
}
