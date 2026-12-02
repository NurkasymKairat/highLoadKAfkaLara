<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('phone', 32);
            $table->string('source', 64);
            $table->unsignedInteger('duration_sec');
            $table->text('transcript')->nullable();
            $table->jsonb('lead')->nullable();
            $table->string('status', 32)->default('completed')->index();
            $table->uuid('lead_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
