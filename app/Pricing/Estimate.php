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
        $lines = [];

        foreach (Pricing::TOKEN_TYPES as $type) {
            [$tokensMin, $tokensMax] = $this->tokens[$type];
            $min = Pricing::withMarkup(Pricing::tokenCost($this->rates[$type], $tokensMin));
            $max = Pricing::withMarkup(Pricing::tokenCost($this->rates[$type], $tokensMax));

            if ($max === 0) {
                continue; // e.g. no reference images: nothing to explain
            }

            $lines[] = [
                'type' => $type,
                'tokens_min' => $tokensMin,
                'tokens_max' => $tokensMax,
                'shown' => self::line($min, $max),
                'exact' => $min === $max
                    ? '$'.Pricing::exactUsd($max)
                    : '$'.Pricing::exactUsd($min).' – $'.Pricing::exactUsd($max),
            ];
        }

        return [
            ...self::range($this->min, $this->max),
            // Echoed back on submit so the server can refuse a quote higher than the one the user saw.
            'max_n' => (string) $this->max,
            'lines' => $lines,
        ];
    }

    /**
     * A line rounds outward like the headline (floor the minimum, ceil the maximum), so no line ever shows more
     * than the headline maximum or contradicts its minimum. A fixed amount between two cents shows both cents.
     */
    private static function line(int $min, int $max): string
    {
        $low = Pricing::usd($min, RoundingMode::Floor);
        $high = Pricing::usd($max, RoundingMode::Ceiling);

        return match (true) {
            $low === $high => $high,
            $min === $max && $max < 10_000_000 => '< $0.01',
            $min < 10_000_000 => "up to {$high}",
            default => "{$low} – {$high}",
        };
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
