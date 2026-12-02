<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('dedup_key')->unique();
            $table->string('type', 32)->index();
            $table->uuid('organization_id')->index();
            $table->string('recipient');
            $table->string('channel', 32);
            $table->string('subject');
            $table->text('message');
            $table->jsonb('payload');
            $table->uuid('event_id');
            $table->string('status', 16);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
