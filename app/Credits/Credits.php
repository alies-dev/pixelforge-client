<?php

namespace App\Credits;

use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Users' credit: the only place a balance is computed and the only writer of grant and purchase rows. A reservation is
 * not a row: an unfinished generation reserves its estimate_max_n until GenerationLifecycle makes it final.
 */
final readonly class Credits
{
    /** What every account starts with: $1.00. */
    public const int WELCOME = 1_000_000_000;

    // Keep in sync with GenerationStatus::isFinal() and the partial index.
    private const string UNFINISHED = "status NOT IN ('succeeded', 'failed')";

    /**
     * The user's balance now. A caller that decides on it must hold the user's row lock (CreateGeneration), so no other
     * submit reserves in between; everything else that changes a balance only raises it.
     */
    public function balance(User $user): Balance
    {
        // Read Committed takes a snapshot per statement. If a success committed between two separate reads,
        // its estimate could already be released while its charge was not counted yet.
        $unfinished = self::UNFINISHED;
        /** @var object{credits: int, reserved: int} $row */
        $row = DB::selectOne(<<<SQL
            SELECT
                (SELECT COALESCE(SUM(amount_n), 0)::bigint FROM ledger_entries WHERE user_id = ?) AS credits,
                (
                    SELECT COALESCE(SUM(estimate_max_n), 0)::bigint FROM generations
                    WHERE user_id = ? AND {$unfinished}
                ) AS reserved
            SQL, [$user->id, $user->id], useReadPdo: false);

        return new Balance($row->credits, $row->reserved);
    }

    /** The starting credit, once per account: calling it again (a re-run seeder) adds nothing. */
    public function grantWelcome(User $user): void
    {
        // ON CONFLICT DO NOTHING against the one-grant-per-user index.
        LedgerEntry::query()->insertOrIgnore([
            'user_id' => $user->id,
            'type' => LedgerEntry::GRANT,
            'amount_n' => self::WELCOME,
        ]);
    }

    /**
     * The opening grant for accounts without one (only $user's when given): $1.00 minus their charges. The balances
     * migration and credits:open open every account; admission opens its own first, so a later catch-up can never
     * offset a charge for work admitted under balances. Keep this query stable for the balances migration.
     */
    public static function open(?User $user = null): int
    {
        $only = $user === null ? '' : 'AND users.id = ?';

        // Only charges existed before balances. A purchase made before the catch-up must keep its full value.
        return DB::affectingStatement(<<<SQL
            INSERT INTO ledger_entries (user_id, type, amount_n)
            SELECT users.id, 'grant', 1000000000 - COALESCE(SUM(charges.amount_n), 0)
            FROM users
            LEFT JOIN ledger_entries AS charges ON charges.user_id = users.id AND charges.type = 'charge'
            WHERE NOT EXISTS (
                SELECT 1 FROM ledger_entries AS grants WHERE grants.user_id = users.id AND grants.type = 'grant'
            ) {$only}
            GROUP BY users.id
            ON CONFLICT (user_id) WHERE type = 'grant' DO NOTHING
            SQL, $user === null ? [] : [$user->id]);
    }
}
