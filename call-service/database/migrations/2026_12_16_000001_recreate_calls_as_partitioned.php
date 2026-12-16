<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Таблица calls пересоздаётся как партиционированная: PARTITION BY RANGE (started_at), партиция = месяц.
 * В партиционированной таблице PK и UNIQUE обязаны включать ключ партиционирования,
 * поэтому PK = (id, started_at), а lead_id — обычный индекс.
 * Данные не переносятся: таблица наполняется через make seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP TABLE IF EXISTS calls');

        DB::statement(<<<'SQL'
            CREATE TABLE calls (
                id              uuid         NOT NULL,
                organization_id uuid         NOT NULL,
                phone           varchar(32)  NOT NULL,
                source          varchar(64)  NOT NULL,
                duration_sec    integer      NOT NULL,
                transcript      text,
                lead            jsonb,
                status          varchar(32)  NOT NULL DEFAULT 'completed',
                lead_id         uuid,
                event           jsonb,
                started_at      timestamp(0) NOT NULL,
                created_at      timestamp(0),
                updated_at      timestamp(0),
                PRIMARY KEY (id, started_at)
            ) PARTITION BY RANGE (started_at)
        SQL);

        // Партиции: 6 месяцев назад … 12 месяцев вперёд. Всё, что вне диапазона, попадёт в calls_default.
        $month = Carbon::now()->startOfMonth()->subMonths(6);
        for ($i = 0; $i < 19; $i++, $month->addMonth()) {
            $name = 'calls_'.$month->format('Y_m');
            $from = $month->toDateString();
            $to = $month->copy()->addMonth()->toDateString();
            DB::statement("CREATE TABLE {$name} PARTITION OF calls FOR VALUES FROM ('{$from}') TO ('{$to}')");
        }
        DB::statement('CREATE TABLE calls_default PARTITION OF calls DEFAULT');

        DB::statement('CREATE INDEX calls_organization_id_index ON calls (organization_id)');
        DB::statement('CREATE INDEX calls_status_index ON calls (status)');
        DB::statement('CREATE INDEX calls_lead_id_index ON calls (lead_id)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS calls');
    }
};
