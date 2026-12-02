<?php

namespace App\Kafka;

interface EventHandler
{
    public function handle(Event $event): void;
}
