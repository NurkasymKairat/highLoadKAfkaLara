<?php

namespace App\Services;

use App\Models\Notification;
use Illuminate\Database\UniqueConstraintViolationException;

class Notifier
{
    public function send(array $attributes): ?Notification
    {
        if (Notification::where('dedup_key', $attributes['dedup_key'])->exists()) {
            logger()->info('Notification already sent, duplicate ignored', ['dedup_key' => $attributes['dedup_key']]);

            return null;
        }

        try {
            $notification = Notification::create($attributes + [
                'status' => 'sent',
                'sent_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        logger()->info('Notification sent', [
            'type' => $notification->type,
            'recipient' => $notification->recipient,
            'channel' => $notification->channel,
        ]);

        return $notification;
    }
}
