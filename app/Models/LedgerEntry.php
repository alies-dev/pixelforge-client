<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only money movement on a user's account (signed nanodollars): a charge takes, a grant or a purchase adds.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $generation_id
 * @property string|null $purchase_id
 * @property string $type
 * @property int $amount_n
 * @property CarbonImmutable $created_at
 */
#[Fillable(['user_id', 'type', 'amount_n'])]
final class LedgerEntry extends Model
{
    public const string CHARGE = 'charge';

    /** The starting credit, once per account. */
    public const string GRANT = 'grant';

    /** A Buy credits pack, once per purchase_id. */
    public const string PURCHASE = 'purchase';

    public const null UPDATED_AT = null;

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Ledger entries are append-only.'));
        self::deleting(fn () => throw new LogicException('Ledger entries are append-only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount_n' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Generation, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
