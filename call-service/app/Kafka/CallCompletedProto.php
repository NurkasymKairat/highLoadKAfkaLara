<?php

namespace App\Kafka;

use App\Proto\V1;
use App\Proto\V2;
use Exception;
use InvalidArgumentException;

/**
 * call.completed в Protobuf. call-service — продюсер, он уже пишет схему v2
 * (proto/v2/call_completed.proto: новое необязательное поле language).
 * В outbox событие лежит JSON-конвертом, в Protobuf его превращает relay перед отправкой.
 * Схема v1 оставлена для демо (make demo-proto): так пишет «старый» продюсер.
 */
final class CallCompletedProto
{
    public const LATEST_SCHEMA = 2;

    public static function encode(Event $event, int $schema = self::LATEST_SCHEMA): string
    {
        $data = $event->data;
        $message = $schema === 1 ? new V1\CallCompleted : new V2\CallCompleted;

        $message->setSchemaVersion($schema);
        $message->setEventId($event->eventId);
        $message->setOccurredAt($event->occurredAt);
        $message->setCallId((string) $data['call_id']);
        $message->setOrganizationId((string) $data['organization_id']);
        $message->setPhone((string) $data['phone']);
        $message->setSource((string) $data['source']);
        $message->setDurationSec((int) $data['duration_sec']);
        $message->setCompletedAt((string) ($data['completed_at'] ?? ''));

        if (isset($data['transcript'])) {
            $message->setTranscript((string) $data['transcript']);
        }

        if (isset($data['lead'])) {
            $lead = $schema === 1 ? new V1\Lead : new V2\Lead;
            $lead->setName((string) $data['lead']['name']);
            if (isset($data['lead']['phone'])) {
                $lead->setPhone((string) $data['lead']['phone']);
            }
            if (isset($data['lead']['summary'])) {
                $lead->setSummary((string) $data['lead']['summary']);
            }
            $message->setLead($lead);
        }

        if ($schema >= 2 && isset($data['language'])) {
            $message->setLanguage((string) $data['language']);
        }

        return $message->serializeToString();
    }

    public static function decode(string $bytes): Event
    {
        $message = new V2\CallCompleted;

        try {
            $message->mergeFromString($bytes);
        } catch (Exception $e) {
            throw new InvalidArgumentException('Invalid protobuf: '.$e->getMessage());
        }

        if ($message->getEventId() === '' || $message->getCallId() === '') {
            throw new InvalidArgumentException('Invalid protobuf: event_id and call_id are required');
        }

        $lead = $message->hasLead() ? [
            'name' => $message->getLead()->getName(),
            'phone' => $message->getLead()->hasPhone() ? $message->getLead()->getPhone() : null,
            'summary' => $message->getLead()->hasSummary() ? $message->getLead()->getSummary() : null,
        ] : null;

        return new Event(
            $message->getEventId(),
            'CallCompleted',
            $message->getOccurredAt(),
            [
                'call_id' => $message->getCallId(),
                'organization_id' => $message->getOrganizationId(),
                'phone' => $message->getPhone(),
                'source' => $message->getSource(),
                'duration_sec' => $message->getDurationSec(),
                'transcript' => $message->hasTranscript() ? $message->getTranscript() : null,
                'lead' => $lead,
                'completed_at' => $message->getCompletedAt(),
                'language' => $message->hasLanguage() ? $message->getLanguage() : null,
            ],
            $message->getSchemaVersion() ?: 1,
        );
    }
}
