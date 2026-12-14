<?php

namespace App\Reports;

use App\Pricing\Pricing;

/**
 * The money of one report cell (a user on a day, a day, a user, or everything), in nanodollars. Totals are built with
 * plus(), so a new column is one property, one term in plus() and one key in toArray().
 */
final readonly class SpendTotals
{
    public function __construct(
        public int $generations = 0,
        public int $chargedN = 0,
        public int $providerCostN = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self(
            $this->generations + $other->generations,
            $this->chargedN + $other->chargedN,
            $this->providerCostN + $other->providerCostN,
        );
    }

    /** What we recorded, never recomputed as 25%: each charge was rounded up on its own and may be capped at its quote. */
    public function profitN(): int
    {
        return $this->chargedN - $this->providerCostN;
    }

    /**
     * Display strings: cents with the exact amount for the tooltip. Totals are formatted from summed nanodollars, so a
     * column of rounded cells need not add up to its rounded total.
     *
     * @return array{generations: int, charged: array{amount: string, exact: string}, provider_cost: array{amount: string, exact: string}, profit: array{amount: string, exact: string}, loss: bool}
     */
    public function toArray(): array
    {
        return [
            'generations' => $this->generations,
            'charged' => self::money($this->chargedN),
            'provider_cost' => self::money($this->providerCostN),
            'profit' => self::money($this->profitN()),
            'loss' => $this->profitN() < 0,
        ];
    }

    /** @return array{amount: string, exact: string} */
    private static function money(int $nanodollars): array
    {
        return [
            'amount' => Pricing::approximateUsd($nanodollars),
            'exact' => ($nanodollars < 0 ? '−$' : '$').Pricing::exactUsd(abs($nanodollars)),
        ];
    }
}
