<?php

use App\Pricing\PriceList;
use App\Pricing\Pricing;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;

function livePrices(): PriceList
{
    return new PriceList(pricingJson());
}

it('matches the documented worked example to the nanodollar', function () {
    $estimate = Pricing::estimate(livePrices(), str_repeat('a', 400), 'high', '1536x1024', 2);

    expect($estimate->tokens['input_text_tokens'][1])->toBe(115)
        ->and($estimate->providerCostMax)->toBe(373_875_000)
        ->and(Pricing::exactUsd($estimate->providerCostMax))->toBe('0.373875000')
        ->and($estimate->max)->toBe(467_343_750)
        ->and(Pricing::usd($estimate->max, RoundingMode::Ceiling))->toBe('$0.47');
});

it('reads the variance JSON number as an exact decimal', function () {
    expect((string) livePrices()->textTokenVariance())->toBe('0.15');
});

dataset('every quality, size and reference count', function () {
    $output = ['low' => [280, 420, 420], 'medium' => [1100, 1650, 1650], 'high' => [4300, 6450, 6450]];
    $reasoning = ['low' => [0, 500], 'medium' => [200, 2000], 'high' => [1000, 8000]];

    foreach ($output as $quality => $tokens) {
        foreach (['1024x1024', '1536x1024', '1024x1536'] as $i => $size) {
            foreach (range(0, 4) as $refs) {
                yield "{$quality} {$size} {$refs} refs" => [$quality, $size, $refs, $tokens[$i], $reasoning[$quality]];
            }
        }
    }
});

it('estimates every combination with plain integer arithmetic as the oracle', function (string $quality, string $size, int $refs, int $output, array $reasoning) {
    $prompt = str_repeat('é', 401); // 401 code points, 802 bytes: ceil(401/4) = 101 text tokens
    $estimate = Pricing::estimate(livePrices(), $prompt, $quality, $size, $refs);

    // n$ per token at the live rates: text 5000, image 10000, output 40000, reasoning 12500.
    $minCost = intdiv(101 * 85, 100) * 5000 + $refs * 765 * 10000 + $output * 40000 + $reasoning[0] * 12500;
    $maxCost = intdiv(101 * 115 + 99, 100) * 5000 + $refs * 765 * 10000 + $output * 40000 + $reasoning[1] * 12500;

    expect($estimate->providerCostMin)->toBe($minCost)
        ->and($estimate->providerCostMax)->toBe($maxCost)
        ->and($estimate->min)->toBe(intdiv($minCost * 5 + 3, 4))
        ->and($estimate->max)->toBe(intdiv($maxCost * 5 + 3, 4));
})->with('every quality, size and reference count');

it('counts Unicode characters, not bytes', function (string $prompt, int $textTokensMax) {
    expect(Pricing::estimate(livePrices(), $prompt, 'low', '1024x1024', 0)->tokens['input_text_tokens'][1])->toBe($textTokensMax);
})->with([
    'ascii 4' => ['abcd', 2],            // ceil(1 * 1.15)
    'emoji 4 (16 bytes)' => ['🦊🦊🦊🦊', 2],
    'cjk 9 chars' => ['日本語のプロンプト', 4], // ceil(9/4) = 3 -> ceil(3 * 1.15) = 4
    'max prompt 4000' => [str_repeat('x', 4000), 1150],
]);

it('computes the exact cost of real Pixelforge generations and matches GET /v1/usage for that day', function () {
    /** @var array{generations: list<array<string, mixed>>, usage: array{data: list<array{date: string, cost_usd: string}>}} $sample */
    $sample = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/live-sample.json'), true, flags: JSON_THROW_ON_ERROR);

    $byDay = [];
    foreach ($sample['generations'] as $generation) {
        /** @var array<string, string> $rates */
        $rates = $generation['rates'];
        /** @var array<string, int> $usage */
        $usage = $generation['usage'];
        $day = substr((string) $generation['completed_at'], 0, 10);
        $byDay[$day] = ($byDay[$day] ?? 0) + Pricing::providerCost($rates, $usage);
    }

    foreach ($sample['usage']['data'] as $day) {
        expect(Pricing::exactUsd($byDay[$day['date']] ?? 0))->toBe($day['cost_usd']);
    }
});

it('rounds the markup up and caps the charge at the maximum estimate', function (int $cost, int $max, int $charge) {
    expect(Pricing::charge($cost, $max))->toBe($charge);
})->with([
    'zero' => [0, 100, 0],
    '1 n$ -> 1.25 -> 2' => [1, 100, 2],
    '3 n$ -> 3.75 -> 4' => [3, 100, 4],
    '4 n$ -> exactly 5' => [4, 100, 5],
    'worked example' => [373_875_000, 467_343_750, 467_343_750],
    'actual above the estimate is capped' => [400_000_000, 467_343_750, 467_343_750],
]);

it('refuses to round a sub-nanodollar provider cost', function () {
    $rates = ['input_text_tokens' => '0.0001', 'input_image_tokens' => '0', 'output_tokens' => '0', 'reasoning_tokens' => '0'];
    $tokens = ['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0];

    Pricing::providerCost($rates, $tokens);
})->throws(RoundingNecessaryException::class);

it('shows money in cents, outward for ranges, and never shows a positive amount as free', function (int $nanodollars, RoundingMode $rounding, string $shown) {
    expect(Pricing::usd($nanodollars, $rounding))->toBe($shown);
})->with([
    'zero' => [0, RoundingMode::Floor, '$0.00'],
    'min floors' => [349_999_999, RoundingMode::Floor, '$0.34'],
    'max ceils' => [460_000_001, RoundingMode::Ceiling, '$0.47'],
    'exact cents stay' => [470_000_000, RoundingMode::Ceiling, '$0.47'],
    'sub-cent floored is not free' => [9_999_999, RoundingMode::Floor, '< $0.01'],
    'sub-cent ceiled' => [1, RoundingMode::Ceiling, '$0.01'],
    'a dollar' => [1_000_000_000, RoundingMode::HalfUp, '$1.00'],
]);

it('marks a charge approximate only when cents hide part of it', function (int $nanodollars, string $shown) {
    expect(Pricing::approximateUsd($nanodollars))->toBe($shown);
})->with([
    'rounded down' => [430_123_750, '≈ $0.43'],
    'rounded up' => [436_000_000, '≈ $0.44'],
    'exact cents' => [430_000_000, '$0.43'],
    'sub-cent' => [4_999_999, '< $0.01'],
    'loss in exact cents' => [-430_000_000, '−$0.43'],
    'loss rounded away from zero' => [-436_000_000, '≈ −$0.44'],
    'loss below a cent' => [-4_999_999, '> −$0.01'],
    'smallest loss' => [-1, '> −$0.01'],
]);

it('parses an exact USD amount into nanodollars', function (string $usd, int $nanodollars) {
    expect(Pricing::nanodollars($usd))->toBe($nanodollars);
})->with([
    'zero' => ['0.000000000', 0],
    'one nanodollar' => ['0.000000001', 1],
    'a usage day' => ['0.455380000', 455_380_000],
    'above a dollar' => ['1.416690000', 1_416_690_000],
    'fewer decimals' => ['12.5', 12_500_000_000],
    'large and exact' => ['9000.000000001', 9_000_000_000_001],
]);

it('reads back every amount it prints', function (int $nanodollars) {
    expect(Pricing::nanodollars(Pricing::exactUsd($nanodollars)))->toBe($nanodollars);
})->with([0, 1, 999_999_999, 1_000_000_000, 123_456_789_012_345_678]);

it('refuses to round an amount finer than a nanodollar', function () {
    Pricing::nanodollars('0.0000000001');
})->throws(RoundingNecessaryException::class);

it('serializes the estimate for display: outward cents, exact amounts, and all-in lines per token type', function () {
    $shown = Pricing::estimate(livePrices(), str_repeat('a', 400), 'high', '1536x1024', 2)->toArray();

    expect($shown)->toMatchArray([
        'min' => '$0.35',
        'max' => '$0.47',
        'max_exact' => '$0.467343750',
        'max_n' => '467343750',
    ])->and($shown['lines'])->toBe([
        // 85..115 tokens x $5/1M x 1.25: below a cent at the low end.
        ['type' => 'input_text_tokens', 'tokens_min' => 85, 'tokens_max' => 115, 'shown' => 'up to $0.01', 'exact' => '$0.000531250 – $0.000718750'],
        // Fixed amounts between two cents show both, like the headline, never a rounded-up single value.
        ['type' => 'input_image_tokens', 'tokens_min' => 1530, 'tokens_max' => 1530, 'shown' => '$0.01 – $0.02', 'exact' => '$0.019125000'],
        ['type' => 'output_tokens', 'tokens_min' => 6450, 'tokens_max' => 6450, 'shown' => '$0.32 – $0.33', 'exact' => '$0.322500000'],
        ['type' => 'reasoning_tokens', 'tokens_min' => 1000, 'tokens_max' => 8000, 'shown' => '$0.01 – $0.13', 'exact' => '$0.015625000 – $0.125000000'],
    ]);
});

it('hides lines that cost nothing and never shows a line above the headline range', function () {
    $shown = Pricing::estimate(livePrices(), 'A fox', 'medium', '1024x1024', 0)->toArray();

    expect(array_column($shown['lines'], 'type'))->toBe(['input_text_tokens', 'output_tokens', 'reasoning_tokens'])
        ->and($shown['min'])->toBe('$0.05')
        // $0.055 exactly: rounding it up to $0.06 alone would sit above the $0.05 minimum of the headline.
        ->and($shown['lines'][1]['shown'])->toBe('$0.05 – $0.06');
});

it('shows a fixed amount below a cent as below a cent, not as a range', function () {
    $lines = collect(Pricing::estimate(livePrices(), 'A fox', 'low', '1024x1024', 1)->toArray()['lines'])->keyBy('type');

    expect($lines['input_image_tokens']['shown'])->toBe('< $0.01');
});

it('keeps every line within the headline and the lines together around it', function () {
    /** @return array{int, int} shown amount as [low, high] cents */
    $cents = function (string $shown): array {
        $amount = fn (string $usd): int => (int) round((float) ltrim($usd, '$') * 100);

        return match (true) {
            $shown === '< $0.01' => [0, 1],
            str_starts_with($shown, 'up to ') => [0, $amount(substr($shown, 6))],
            str_contains($shown, ' – ') => array_map($amount, explode(' – ', $shown)),
            default => [$amount($shown), $amount($shown)],
        };
    };

    foreach (['low', 'medium', 'high'] as $quality) {
        foreach (['1024x1024', '1536x1024', '1024x1536'] as $size) {
            foreach (range(0, 4) as $references) {
                foreach ([1, 3, 4, 5, 87, 400, 401, 1999, 4000] as $length) {
                    $shown = Pricing::estimate(livePrices(), str_repeat('a', $length), $quality, $size, $references)->toArray();
                    [$min] = $cents($shown['min']);
                    [, $max] = $cents($shown['max']);
                    $lines = array_map(fn (array $line): array => $cents($line['shown']), $shown['lines']);

                    foreach ($lines as [$low, $high]) {
                        expect($low)->toBeLessThanOrEqual($min)->and($high)->toBeLessThanOrEqual($max);
                    }
                    expect(array_sum(array_column($lines, 0)))->toBeLessThanOrEqual($min)
                        ->and(array_sum(array_column($lines, 1)))->toBeGreaterThanOrEqual($max);
                }
            }
        }
    }
});
