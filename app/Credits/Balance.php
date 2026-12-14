<?php

namespace App\Credits;

use App\Pricing\Pricing;
use Brick\Math\BigDecimal;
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
     * Display strings, so the browser does no money math. Credit and available round down and reserved rounds up: none
     * ever overstates what the user can spend. Reserved is null when nothing is in progress.
     *
     * @return array{credit: array{amount: string, exact: string}, available: array{amount: string, exact: string}, reserved: array{amount: string, exact: string}|null}
     */
    public function toArray(): array
    {
        return [
            'credit' => self::money($this->credits, RoundingMode::Floor),
            'available' => self::money($this->available(), RoundingMode::Floor),
            'reserved' => $this->reserved === 0 ? null : self::money($this->reserved, RoundingMode::Ceiling),
        ];
    }

    /**
     * How much more credit $amount needs, or null when available covers it. The cents are the shown maximum (rounded
     * up) minus the shown available (rounded down), so the amounts on screen add up and adding that much always
     * covers the price. The exact amount is the true shortfall.
     *
     * @return array{amount: string, exact: string}|null
     */
    public function shortfall(int $amount): ?array
    {
        if ($this->covers($amount)) {
            return null;
        }

        $cents = BigDecimal::ofUnscaledValue($amount, 9)->toScale(2, RoundingMode::Ceiling)
            ->minus(BigDecimal::ofUnscaledValue($this->available(), 9)->toScale(2, RoundingMode::Floor));

        return ['amount' => "\${$cents}", 'exact' => '$'.Pricing::exactUsd($amount - $this->available())];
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
