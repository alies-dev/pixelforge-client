<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only record of money moving on a user's account. v1 writes only "charge".
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('generation_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type');
            // Signed nanodollars: negative debits the user's balance.
            $table->bigInteger('amount_n');
            $table->timestamp('created_at')->useCurrent();

            // At most one charge per generation, whatever the application does.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
