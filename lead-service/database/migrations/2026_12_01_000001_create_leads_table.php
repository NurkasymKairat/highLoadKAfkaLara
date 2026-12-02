<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('call_id')->unique();
            $table->uuid('organization_id')->index();
            $table->string('name');
            $table->string('phone', 16)->index();
            $table->string('phone_raw', 32)->nullable();
            $table->text('summary')->nullable();
            $table->string('source', 64)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
