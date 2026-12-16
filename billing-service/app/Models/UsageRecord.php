<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UsageRecord extends Model
{
    use HasUuids;

    public const STATUS_CHARGED = 'charged';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'account_id', 'organization_id', 'call_id', 'event_id', 'duration_sec',
        'minutes_charged', 'balance_before', 'balance_after', 'status',
    ];

    protected function casts(): array
    {
        return [
            'duration_sec' => 'integer',
            'minutes_charged' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
        ];
    }
}
