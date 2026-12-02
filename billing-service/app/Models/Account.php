<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
}
