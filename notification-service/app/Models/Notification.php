<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasUuids;

    public const TYPE_CALL_SUMMARY = 'call_summary';

    public const TYPE_NEW_LEAD = 'new_lead';

    public const TYPE_BILLING_FAILED = 'billing_failed';

    protected $fillable = [
        'dedup_key', 'type', 'organization_id', 'recipient', 'channel', 'subject',
        'message', 'payload', 'event_id', 'status', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sent_at' => 'datetime',
        ];
    }
}
