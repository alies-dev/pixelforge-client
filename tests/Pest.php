<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

/** @return array<array-key, mixed> GET /v1/pricing as Pixelforge returned it on 2026-12-02 */
function pricingJson(): array
{
    /** @var array<array-key, mixed> */
    return json_decode((string) file_get_contents(__DIR__.'/Fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);
}

function fakePricing(): void
{
    Http::fake(['*/pricing' => Http::response(pricingJson())]);
}
