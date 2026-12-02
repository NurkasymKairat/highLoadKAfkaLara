<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->unique();
            $table->integer('balance_minutes');
            $table->unsignedInteger('used_minutes')->default(0);
            $table->unsignedInteger('calls_count')->default(0);
            $table->timestamps();
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id')->index();
            $table->uuid('organization_id')->index();
            $table->uuid('call_id')->unique();
            $table->uuid('event_id');
            $table->unsignedInteger('duration_sec');
            $table->unsignedInteger('minutes_charged');
            $table->integer('balance_before');
            $table->integer('balance_after');
            $table->timestamps();

            $table->foreign('account_id')->references('id')->on('accounts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('accounts');
    }
};
