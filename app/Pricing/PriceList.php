<?php

namespace App\Pricing;

use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/** Typed view of GET /v1/pricing: rates and token tables, never hardcoded. */
final readonly class PriceList
{
    /** @param  array<array-key, mixed>  $json  body of GET /v1/pricing */
    public function __construct(private array $json) {}

    /** @return array<string, string> token type => USD per 1M tokens, exact decimal string such as "12.50" */
    public function rates(): array
    {
        return array_combine(Pricing::TOKEN_TYPES, array_map(
            fn (string $type): string => Arr::string($this->json, "rates.{$type}"),
            Pricing::TOKEN_TYPES,
        ));
    }

    public function charactersPerTextToken(): int
    {
        return Arr::integer($this->json, 'tokens.characters_per_text_token');
    }

    /** "Within 15% either way". The API sends a JSON number; it becomes an exact decimal here and nowhere else. */
    public function textTokenVariance(): BigDecimal
    {
        $variance = Arr::get($this->json, 'tokens.text_token_variance');

        if (! is_int($variance) && ! is_float($variance)) {
            throw new InvalidArgumentException('Pricing has no numeric text_token_variance.');
        }

        return BigDecimal::of((string) $variance);
    }

    public function tokensPerReferenceImage(): int
    {
        return Arr::integer($this->json, 'tokens.per_reference_image');
    }

    public function outputTokens(string $quality, string $size): int
    {
        return Arr::integer($this->json, "tokens.output.{$quality}.{$size}");
    }

    /** @return array{int, int} [min, max] */
    public function reasoningTokens(string $quality): array
    {
        return [
            Arr::integer($this->json, "tokens.reasoning.{$quality}.min"),
            Arr::integer($this->json, "tokens.reasoning.{$quality}.max"),
        ];
    }
}
