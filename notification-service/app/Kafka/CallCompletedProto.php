<?php

namespace App\Kafka;

use App\Proto\V1\CallCompleted;
use Exception;
use InvalidArgumentException;

/**
 * call.completed приходит в Protobuf (proto/v1/call_completed.proto).
 * Этот сервис — «старый» читатель: знает только схему v1.
 * Сообщения v2 читаются им же: незнакомое поле language (номер 12) просто пропускается.
 * На выходе тот же Event, что и для JSON, поэтому обработчики не меняются.
 */
final class CallCompletedProto
{
    public static function decode(string $bytes): Event
    {
        $message = new CallCompleted;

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
            ],
            $message->getSchemaVersion() ?: 1,
        );
    }
}
