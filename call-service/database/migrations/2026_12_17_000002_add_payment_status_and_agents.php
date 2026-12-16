<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Сага оплаты звонка:
 *   calls.payment_status: pending -> paid    (billing.charged)
 *                         pending -> unpaid  (billing.failed, компенсация)
 *   agents: AI-агент организации; при billing.failed приостанавливается.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE calls ADD COLUMN payment_status varchar(16) NOT NULL DEFAULT 'pending'");

        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('organization_id')->primary();
            $table->string('status', 16)->default('active');
            $table->string('suspended_reason')->nullable();
            $table->uuid('suspended_by_call_id')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agents');
        DB::statement('ALTER TABLE calls DROP COLUMN payment_status');
    }
};
