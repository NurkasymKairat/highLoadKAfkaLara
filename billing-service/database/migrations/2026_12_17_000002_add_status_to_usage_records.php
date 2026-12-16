<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * usage_records — журнал всех попыток списания:
 *   status = charged — минуты списаны;
 *   status = failed  — минут не хватило, баланс не тронут (minutes_charged = 0).
 * UNIQUE(call_id) по-прежнему даёт идемпотентность: на один звонок одна запись, успешная или нет.
 * call_id/event_id NULL — прямое списание через POST /charges (не звонок).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE usage_records ADD COLUMN status varchar(16) NOT NULL DEFAULT 'charged'");
        DB::statement('ALTER TABLE usage_records ALTER COLUMN call_id DROP NOT NULL');
        DB::statement('ALTER TABLE usage_records ALTER COLUMN event_id DROP NOT NULL');
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_balance_non_negative CHECK (balance_minutes >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE accounts DROP CONSTRAINT accounts_balance_non_negative');
        DB::statement('ALTER TABLE usage_records DROP COLUMN status');
    }
};
