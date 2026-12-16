<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Account extends Model
{
    use HasUuids;

    public const WELCOME_MINUTES = 100;

    protected $fillable = ['organization_id', 'balance_minutes', 'used_minutes', 'calls_count'];

    protected function casts(): array
    {
        return [
            'balance_minutes' => 'integer',
            'used_minutes' => 'integer',
            'calls_count' => 'integer',
        ];
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    /** Новая организация получает аккаунт с приветственными минутами. Повторный вызов ничего не делает. */
    public static function ensureExists(string $organizationId): void
    {
        static::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'balance_minutes' => self::WELCOME_MINUTES,
            'used_minutes' => 0,
            'calls_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * SELECT ... FOR UPDATE: строка аккаунта заблокирована до конца транзакции,
     * параллельные списания по этой организации ждут своей очереди.
     * Вызывать только внутри DB::transaction.
     */
    public static function lockForOrganization(string $organizationId): self
    {
        self::ensureExists($organizationId);

        return static::where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
    }
}
