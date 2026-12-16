<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Какой сервер Postgres ответил бы на чтение прямо сейчас: primary или replica. */
class DbNode
{
    public static function forReads(): string
    {
        // Обычный SELECT: Laravel отправит его туда же, куда и остальные чтения
        // (реплика, либо primary, если включился sticky или открыта транзакция).
        return DB::selectOne('SELECT pg_is_in_recovery() AS replica')->replica ? 'replica' : 'primary';
    }
}
