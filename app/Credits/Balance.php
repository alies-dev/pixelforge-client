<?php

namespace App\Credits;

use App\Pricing\Pricing;
use Brick\Math\RoundingMode;

/** A user's credit at one instant, in nanodollars: what the ledger holds, minus what unfinished generations reserve. */
final readonly class Balance
{
    public function __construct(
        /** Sum of the user's ledger rows: grants and purchases add, charges take. */
        public int $credits,
        /** Sum of estimate_max_n over the user's generations that are not succeeded or failed yet. */
        public int $reserved,
    ) {}

    public function available(): int
    {
        return $this->credits - $this->reserved;
    }

    public function covers(int $amount): bool
    {
        return $this->available() >= $amount;
    }

    /**
     * Display strings, so the browser does no money math. Available rounds down and reserved rounds up: neither ever
     * overstates what the user can spend. Reserved is null when nothing is in progress.
     *
     * @return array{available: array{amount: string, exact: string}, reserved: array{amount: string, exact: string}|null}
     */
    public function toArray(): array
    {
        return [
            'available' => self::money($this->available(), RoundingMode::Floor),
            'reserved' => $this->reserved === 0 ? null : self::money($this->reserved, RoundingMode::Ceiling),
        ];
    }

    /** Available in cents, rounded down: "$0.46". */
    public function availableUsd(): string
    {
        return self::money($this->available(), RoundingMode::Floor)['amount'];
    }

    /** @return array{amount: string, exact: string} */
    private static function money(int $nanodollars, RoundingMode $rounding): array
    {
        // A legacy in-flight generation can leave available below zero on deployment.
        return [
            'amount' => str_replace('$-', '−$', Pricing::usd($nanodollars, $rounding)),
            'exact' => str_replace('$-', '−$', '$'.Pricing::exactUsd($nanodollars)),
        ];
    }
}
