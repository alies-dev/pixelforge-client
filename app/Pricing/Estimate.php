<?php

namespace App\Pricing;

use Brick\Math\RoundingMode;

/** Price range shown before submit. All amounts in nanodollars; min/max are user prices (markup included). */
final readonly class Estimate
{
    /**
     * @param  array<string, array{int, int}>  $tokens  token type => [min, max] tokens
     * @param  array<string, string>  $rates  token type => USD per 1M tokens
     */
    public function __construct(
        public array $tokens,
        public array $rates,
        public int $providerCostMin,
        public int $providerCostMax,
        public int $min,
        public int $max,
    ) {}

    /**
     * Display-ready strings: the browser does no money math. Lines are all-in prices per token type (markup
     * included, provider cost never shown); they are for display only, the charge applies the markup once on the total.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...self::range($this->min, $this->max),
            // Echoed back on submit so the server can refuse a quote higher than the one the user saw.
            'max_n' => (string) $this->max,
            'lines' => array_map(fn (string $type): array => [
                'type' => $type,
                'tokens_min' => $this->tokens[$type][0],
                'tokens_max' => $this->tokens[$type][1],
                ...self::range(
                    Pricing::withMarkup(Pricing::tokenCost($this->rates[$type], $this->tokens[$type][0])),
                    Pricing::withMarkup(Pricing::tokenCost($this->rates[$type], $this->tokens[$type][1])),
                ),
            ], Pricing::TOKEN_TYPES),
        ];
    }

    /** @return array{min: string, max: string, min_exact: string, max_exact: string} */
    private static function range(int $min, int $max): array
    {
        return [
            'min' => Pricing::usd($min, RoundingMode::Floor),
            'max' => Pricing::usd($max, RoundingMode::Ceiling),
            'min_exact' => '$'.Pricing::exactUsd($min),
            'max_exact' => '$'.Pricing::exactUsd($max),
        ];
    }
}
