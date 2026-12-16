<?php

return [
    'brokers' => env('KAFKA_BROKERS', 'kafka:9092'),
    'group_id' => env('KAFKA_GROUP_ID', 'call-group'),
    'flush_timeout_ms' => (int) env('KAFKA_FLUSH_TIMEOUT_MS', 10000),
    'handler_attempts' => (int) env('KAFKA_HANDLER_ATTEMPTS', 3),

    'topics' => [
        'call_completed' => 'call.completed',
        'lead_created' => 'lead.created',
        'billing_charged' => 'billing.charged',
        'billing_failed' => 'billing.failed',
        'billing_topped_up' => 'billing.topped_up',
    ],

    'subscriptions' => [
        'lead.created' => App\Handlers\LeadCreatedHandler::class,
        'billing.charged' => App\Handlers\MarkCallPaid::class,
        'billing.failed' => App\Handlers\MarkCallUnpaid::class,
        'billing.topped_up' => App\Handlers\ResumeAgent::class,
    ],
];
