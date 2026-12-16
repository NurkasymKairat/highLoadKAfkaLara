<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** AI-агент организации. Строка появляется только при приостановке; нет строки — агент активен. */
class Agent extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $primaryKey = 'organization_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['organization_id', 'status', 'suspended_reason', 'suspended_by_call_id', 'suspended_at'];

    protected function casts(): array
    {
        return ['suspended_at' => 'datetime'];
    }

    public static function isSuspended(string $organizationId): bool
    {
        return static::where('organization_id', $organizationId)->where('status', self::STATUS_SUSPENDED)->exists();
    }

    /**
     * Переход suspended -> active. Возвращает true, если агент был приостановлен и теперь работает;
     * false — агент и так активен (повторное событие ничего не меняет).
     */
    public static function resume(string $organizationId): bool
    {
        return static::where('organization_id', $organizationId)
            ->where('status', self::STATUS_SUSPENDED)
            ->update([
                'status' => self::STATUS_ACTIVE,
                'suspended_reason' => null,
                'suspended_by_call_id' => null,
                'suspended_at' => null,
                'updated_at' => now(),
            ]) > 0;
    }

    public static function suspend(string $organizationId, string $reason, string $callId): void
    {
        static::upsert([[
            'organization_id' => $organizationId,
            'status' => self::STATUS_SUSPENDED,
            'suspended_reason' => $reason,
            'suspended_by_call_id' => $callId,
            'suspended_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['organization_id'], ['status', 'suspended_reason', 'suspended_by_call_id', 'suspended_at', 'updated_at']);
    }
}
