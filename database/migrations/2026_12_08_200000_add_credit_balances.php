<?php

use App\Credits\Credits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Settlement writes generations before the ledger. Take the DDL locks in that order too.
        // The predicate matches GenerationStatus::isFinal() and the reserved sum.
        DB::statement(<<<'SQL'
            CREATE INDEX generations_unfinished_by_user ON generations (user_id) INCLUDE (estimate_max_n)
                WHERE status NOT IN ('succeeded', 'failed')
            SQL);

        Schema::table('ledger_entries', function (Blueprint $table) {
            // The buyer's key for one purchase (later a payment provider's id): a replayed request adds nothing.
            $table->uuid('purchase_id')->nullable()->unique();
        });

        // Sign and shape per type, whatever the application does: a purchase or a grant only adds, a charge only takes.
        DB::statement(<<<'SQL'
            ALTER TABLE ledger_entries
                ADD CONSTRAINT ledger_entries_shape CHECK (
                    (type = 'charge' AND amount_n <= 0 AND generation_id IS NOT NULL AND purchase_id IS NULL)
                    OR (type = 'purchase' AND amount_n > 0 AND generation_id IS NULL AND purchase_id IS NOT NULL)
                    OR (type = 'grant' AND amount_n > 0 AND generation_id IS NULL AND purchase_id IS NULL)
                )
            SQL);

        // An account gets its starting credit once.
        DB::statement("CREATE UNIQUE INDEX ledger_entries_one_grant_per_user ON ledger_entries (user_id) WHERE type = 'grant'");

        Credits::open();
    }

    public function down(): void
    {
        DB::statement('DROP INDEX generations_unfinished_by_user');
        // Only rows of the types this migration introduced; charge rows are never touched.
        DB::table('ledger_entries')->whereIn('type', ['grant', 'purchase'])->delete();
        DB::statement('DROP INDEX ledger_entries_one_grant_per_user');
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_shape');

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropColumn('purchase_id');
        });
    }
};
