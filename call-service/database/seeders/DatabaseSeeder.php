<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Исторические звонки за 3 календарных месяца (текущий и два предыдущих) для 1000 организаций.
 * organization_id детерминированный: 00000000-0000-4000-8000-000000000001 … 000000001000,
 * те же id создаёт сидер billing-service.
 * Событий в Kafka не публикует — это архив, а не новые звонки.
 */
class DatabaseSeeder extends Seeder
{
    public const ORGANIZATIONS = 1000;

    public const CALLS = 90000;

    public function run(): void
    {
        DB::statement('TRUNCATE calls');

        DB::statement(<<<'SQL'
            INSERT INTO calls (id, organization_id, phone, source, duration_sec, status, payment_status, started_at, created_at, updated_at)
            SELECT gen_random_uuid(),
                   ('00000000-0000-4000-8000-' || lpad(((g % ?) + 1)::text, 12, '0'))::uuid,
                   '+7701' || lpad((g % 20000)::text, 7, '0'),   -- 20 000 номеров, у каждого ~4-5 звонков
                   (ARRAY['instagram_ads', 'website', 'google_ads', '2gis'])[1 + g % 4],
                   duration_sec,
                   'completed',
                   'paid',
                   started_at,
                   started_at + make_interval(secs => duration_sec),
                   started_at + make_interval(secs => duration_sec)
            FROM (
                -- random() в списке SELECT считается для каждой строки отдельно
                SELECT g,
                       (10 + random() * 600)::int AS duration_sec,
                       date_trunc('month', now()) - interval '2 months'
                           + random() * (now() - (date_trunc('month', now()) - interval '2 months')) AS started_at
                FROM generate_series(1, ?) AS g
            ) AS t
        SQL, [self::ORGANIZATIONS, self::CALLS]);

        DB::statement('ANALYZE calls');

        $this->command->info(sprintf('calls: %d rows', DB::table('calls')->count()));
    }
}
