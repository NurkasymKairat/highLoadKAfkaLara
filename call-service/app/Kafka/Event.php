<?php

namespace App\Kafka;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * JSON-конверт события: {schema_version, event_id, event_type, occurred_at, data}.
 * Сообщения без schema_version (до этапа 2) читаются как версия 1.
 */
final class Event
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly string $occurredAt,
        public readonly array $data,
        public readonly int $schemaVersion = self::SCHEMA_VERSION,
    ) {}

    public static function make(string $eventType, array $data): self
    {
        return new self((string) Str::uuid(), $eventType, now()->utc()->format('Y-m-d\TH:i:s.v\Z'), $data);
    }

    public static function fromJson(string $payload): self
    {
        try {
            $raw = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('Invalid JSON: '.$e->getMessage());
        }

        foreach (['event_id', 'event_type', 'occurred_at', 'data'] as $field) {
            if (! is_array($raw) || ! array_key_exists($field, $raw)) {
                throw new InvalidArgumentException("Missing field: {$field}");
            }
        }

        if (! is_array($raw['data'])) {
            throw new InvalidArgumentException('Field "data" must be an object');
        }

        return new self(
            (string) $raw['event_id'],
            (string) $raw['event_type'],
            (string) $raw['occurred_at'],
            $raw['data'],
            (int) ($raw['schema_version'] ?? 1),
        );
    }

    public function toArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'occurred_at' => $this->occurredAt,
            'data' => $this->data,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
