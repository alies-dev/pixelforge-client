<?php

use App\Models\Generation;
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

/**
 * A Pixelforge generation object for $generation, as the API or a webhook would send it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pixelforgeObject(Generation $generation, string $status, array $overrides = []): array
{
    $finished = in_array($status, ['succeeded', 'failed'], true);

    return array_replace([
        'id' => $generation->provider_id ?? 'gen_01TEST',
        'object' => 'generation',
        'status' => $status,
        'prompt' => $generation->prompt,
        'size' => $generation->size,
        'quality' => $generation->quality,
        'reference_images' => $generation->reference_images,
        'metadata' => ['generation_id' => $generation->id],
        'image_url' => $status === 'succeeded' ? 'https://pixelforge.promptedit.dev/images/gen_01TEST.png?signature=x' : null,
        'image_url_expires_at' => $status === 'succeeded' ? '2026-12-03T10:00:20Z' : null,
        // 115*5000 + 765*10000 + 6450*40000 + 8000*12500 = 366 225 000 n$
        'usage' => $status === 'succeeded'
            ? ['input_text_tokens' => 115, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 8000, 'total_tokens' => 15330]
            : null,
        'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
        'error' => $status === 'failed' ? ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'] : null,
        'created_at' => '2026-12-02T10:00:00Z',
        'started_at' => $status === 'queued' ? null : '2026-12-02T10:00:02Z',
        'completed_at' => $finished ? '2026-12-02T23:59:59Z' : null,
    ], $overrides);
}
