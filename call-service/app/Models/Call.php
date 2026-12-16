<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Call extends Model
{
    use HasUuids;

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_LEAD_CREATED = 'lead_created';

    public const PAYMENT_PENDING = 'pending';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_UNPAID = 'unpaid';

    protected $fillable = [
        'organization_id', 'phone', 'source', 'duration_sec', 'transcript', 'lead', 'status', 'lead_id', 'event', 'started_at', 'payment_status',
    ];

    protected $hidden = ['event'];

    protected function casts(): array
    {
        return [
            'lead' => 'array',
            'event' => 'array',
            'duration_sec' => 'integer',
            'started_at' => 'datetime',
        ];
    }
}
