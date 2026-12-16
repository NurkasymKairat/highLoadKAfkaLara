<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            $table->string('topic', 128);
            $table->string('message_key', 64);
            $table->string('event_type', 64);
            $table->text('payload');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('published_at')->nullable();
        });

        // relay ищет только неотправленные строки: частичный индекс остаётся маленьким
        DB::statement('CREATE INDEX outbox_unpublished_index ON outbox (id) WHERE published_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
