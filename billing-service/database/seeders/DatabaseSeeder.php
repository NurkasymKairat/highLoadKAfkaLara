<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 1000 аккаунтов с балансом минут.
 * organization_id детерминированный: 00000000-0000-4000-8000-000000000001 … 000000001000
 * (те же id у звонков в сидере call-service).
 */
class DatabaseSeeder extends Seeder
{
    public const ORGANIZATIONS = 1000;

    public function run(): void
    {
        DB::statement('TRUNCATE usage_records, accounts');

        DB::statement(<<<'SQL'
            INSERT INTO accounts (id, organization_id, balance_minutes, used_minutes, calls_count, created_at, updated_at)
            SELECT gen_random_uuid(),
                   ('00000000-0000-4000-8000-' || lpad(i::text, 12, '0'))::uuid,
                   50 + (i * 37) % 500,
                   0, 0, now(), now()
            FROM generate_series(1, ?) AS i
        SQL, [self::ORGANIZATIONS]);

        $this->command->info(sprintf(
            'accounts: %d, total balance: %d minutes',
            DB::table('accounts')->count(),
            DB::table('accounts')->sum('balance_minutes'),
        ));
    }
}
