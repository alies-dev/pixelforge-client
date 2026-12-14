<?php

namespace App\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;

/** All money math. Amounts are integer nanodollars (1 USD = 10^9 n$); brick/math does the decimal steps. */
final class Pricing
{
    public const array TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    private const string MARKUP = '1.25';

    /** The documented range: output and image tokens are exact, text is ceil(chars/4) ±15%, reasoning by quality. */
    public static function estimate(PriceList $prices, string $prompt, string $quality, string $size, int $referenceImages): Estimate
    {
        $perToken = $prices->charactersPerTextToken();
        $textTokens = BigDecimal::of(intdiv(mb_strlen($prompt) + $perToken - 1, $perToken));
        $variance = $prices->textTokenVariance();
        $imageTokens = $referenceImages * $prices->tokensPerReferenceImage();
        $outputTokens = $prices->outputTokens($quality, $size);

        $tokens = [
            'input_text_tokens' => [
                $textTokens->multipliedBy(BigDecimal::one()->minus($variance))->toScale(0, RoundingMode::Floor)->toInt(),
                $textTokens->multipliedBy(BigDecimal::one()->plus($variance))->toScale(0, RoundingMode::Ceiling)->toInt(),
            ],
            'input_image_tokens' => [$imageTokens, $imageTokens],
            'output_tokens' => [$outputTokens, $outputTokens],
            'reasoning_tokens' => $prices->reasoningTokens($quality),
        ];

        $rates = $prices->rates();
        $costMin = self::providerCost($rates, array_map(fn (array $range): int => $range[0], $tokens));
        $costMax = self::providerCost($rates, array_map(fn (array $range): int => $range[1], $tokens));

        return new Estimate($tokens, $rates, $costMin, $costMax, self::withMarkup($costMin), self::withMarkup($costMax));
    }

    /**
     * Exact Pixelforge cost: sum of tokens x USD-per-1M / 1M, in nanodollars, from the generation's own rates.
     *
     * @param  array<string, string>  $rates  token type => USD per 1M tokens
     * @param  array<string, int>  $tokens  token type => count
     */
    public static function providerCost(array $rates, array $tokens): int
    {
        $cost = 0;

        foreach (self::TOKEN_TYPES as $type) {
            $cost += self::tokenCost(Arr::string($rates, $type), Arr::integer($tokens, $type));
        }

        return $cost;
    }

    /**
     * Exact cost of one token type in nanodollars. It never rounds: a cost below a whole nanodollar throws,
     * because rounding silently would break reconciliation with GET /v1/usage.
     */
    public static function tokenCost(string $usdPerMillion, int $tokens): int
    {
        // USD per 1M tokens -> USD (/10^6) -> nanodollars (x10^9)
        return BigDecimal::of($usdPerMillion)->multipliedBy($tokens)->withPointMovedRight(3)->toScale(0, RoundingMode::Unnecessary)->toInt();
    }

    /** Provider cost plus 25%, rounded up to a whole nanodollar so we never lose money. */
    public static function withMarkup(int $providerCost): int
    {
        return BigDecimal::of($providerCost)->multipliedBy(self::MARKUP)->toScale(0, RoundingMode::Ceiling)->toInt();
    }

    /** What a succeeded generation costs the user: cost + markup, but never more than the maximum shown before submit. */
    public static function charge(int $providerCost, int $maxEstimate): int
    {
        return min(self::withMarkup($providerCost), $maxEstimate);
    }

    /** "0.467343750": the exact amount for tooltips and reconciliation. */
    public static function exactUsd(int $nanodollars): string
    {
        return (string) BigDecimal::ofUnscaledValue($nanodollars, 9);
    }

    /**
     * The exact nanodollars of a USD string such as GET /v1/usage's "0.455380000". Like tokenCost, it never rounds:
     * an amount finer than a nanodollar throws.
     */
    public static function nanodollars(string $usd): int
    {
        return BigDecimal::of($usd)->withPointMovedRight(9)->toScale(0, RoundingMode::Unnecessary)->toInt();
    }

    /**
     * "$0.47" for display. Estimates floor the min and ceil the max so "at most" is never understated.
     * A positive amount that would show as $0.00 shows as "< $0.01" instead, so nothing looks free that isn't.
     */
    public static function usd(int $nanodollars, RoundingMode $rounding): string
    {
        $cents = BigDecimal::ofUnscaledValue($nanodollars, 9)->toScale(2, $rounding);

        return $nanodollars > 0 && $cents->isZero() ? '< $0.01' : "\${$cents}";
    }

    /**
     * "≈ $0.43" for a charge, marked approximate when cents hide part of the exact amount. A loss reads "≈ −$0.07",
     * and a loss below a cent "> −$0.01".
     */
    public static function approximateUsd(int $nanodollars): string
    {
        $usd = self::usd(abs($nanodollars), RoundingMode::HalfUp);

        if ($nanodollars < 0) {
            $usd = str_starts_with($usd, '<') ? '> −$0.01' : "−{$usd}";
        }

        return $nanodollars % 10_000_000 === 0 || str_starts_with($usd, '<') || str_starts_with($usd, '>') ? $usd : "≈ {$usd}";
    }
}
