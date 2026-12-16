<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Запрос «история звонков по номеру»: когда номер звонит снова, агенту нужны его прошлые звонки.
 *   SELECT ... FROM calls WHERE phone = ? ORDER BY started_at DESC LIMIT 20
 * Без индекса — Seq Scan по каждой партиции и сортировка; с индексом (phone, started_at DESC) —
 * Index Scan в каждой партиции, результат уже отсортирован (см. make demo-index).
 * Индекс на партиционированной таблице создаётся во всех партициях автоматически.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX calls_phone_started_at_index ON calls (phone, started_at DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS calls_phone_started_at_index');
    }
};
