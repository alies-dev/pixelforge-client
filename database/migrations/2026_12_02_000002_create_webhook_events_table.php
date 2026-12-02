<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every signed Pixelforge event we processed, once: the primary key is the event id.
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('type');
            // No foreign key: it would take a key-share lock on the generation that deadlocks with the row lock
            // a concurrent delivery of another event for the same generation takes next.
            $table->uuid('generation_id')->nullable()->index();
            $table->unsignedSmallInteger('delivery_attempt')->nullable();
            // The raw event, for audit and debugging.
            $table->jsonb('payload');
            $table->timestamp('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
