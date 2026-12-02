<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            // Our id is also the Idempotency-Key and metadata.generation_id sent to Pixelforge.
            $table->uuid('id')->primary();
            // Money rows outlive the account that produced them.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->jsonb('reference_images');
            $table->string('status')->index();
            // When the row got a Pixelforge slot; time in submitting is measured from here, not from creation.
            $table->timestamp('claimed_at')->nullable();
            // User prices in nanodollars (markup included). max is the price guarantee.
            $table->bigInteger('estimate_min_n');
            $table->bigInteger('estimate_max_n');
            $table->string('provider_id')->nullable()->unique();
            // Written before a POST, restored only when the response proves it created nothing.
            $table->boolean('post_may_exist')->default(false);
            $table->jsonb('usage')->nullable();
            $table->jsonb('rates')->nullable();
            $table->bigInteger('provider_cost_n')->nullable();
            $table->bigInteger('charge_n')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamp('started_at')->nullable();
            // Pixelforge's completion time (UTC): the day GET /v1/usage bills it on.
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE generations
                ADD CONSTRAINT generations_money_only_when_succeeded
                    CHECK (
                        (status = 'succeeded') = (provider_cost_n IS NOT NULL)
                        AND (status = 'succeeded') = (charge_n IS NOT NULL)
                    ),
                ADD CONSTRAINT generations_charge_within_estimate
                    CHECK (charge_n <= estimate_max_n),
                ADD CONSTRAINT generations_estimate_range
                    CHECK (0 <= estimate_min_n AND estimate_min_n <= estimate_max_n)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
