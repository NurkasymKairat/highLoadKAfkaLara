<?php

return [
    'brokers' => env('KAFKA_BROKERS', 'kafka:9092'),
    'group_id' => env('KAFKA_GROUP_ID', 'billing-group'),
    'flush_timeout_ms' => (int) env('KAFKA_FLUSH_TIMEOUT_MS', 10000),
    'handler_attempts' => (int) env('KAFKA_HANDLER_ATTEMPTS', 3),

    'topics' => [
        'call_completed' => 'call.completed',
        'lead_created' => 'lead.created',
    ],

    'subscriptions' => [
        'call.completed' => App\Handlers\ChargeCallMinutes::class,
    ],
];
