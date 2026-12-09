<?php

use App\Generations\GenerationLifecycle;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

// Other processes must see the rows, so these tests commit and truncate instead of rolling back. Truncating after
// each one too keeps the committed rows away from the transactional tests, whatever order the suites run in.
pest()->extend(TestCase::class)
    ->use(DatabaseTruncation::class)
    ->afterEach(fn () => $this->truncateTablesForAllConnections())
    ->in('Concurrency');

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

/** @return array<string, mixed> */
function workedExample(array $overrides = []): array
{
    return [
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
        ...$overrides,
    ];
}

/** Submits the worked example as $user, then settles it through Pixelforge at its 457 781 250 n$ charge. */
function admitAndSettle(User $user): void
{
    Queue::fake();
    fakePricing();
    test()->actingAs($user)->post('/generations', workedExample(['quoted_max_n' => '467343750']))->assertSessionHasNoErrors();
    $generation = $user->generations()->latest('id')->firstOrFail();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued'), 202)]);
    (new SubmitGeneration($generation->id))->withFakeQueueInteractions()
        ->handle(app(PixelforgeClient::class), app(GenerationLifecycle::class));
    sendWebhook(pixelforgeObject($generation->refresh(), 'succeeded'), 'generation.succeeded')->assertNoContent();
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

/**
 * A webhook body as Pixelforge sends it; the event id defaults to one per type, as each status change is one event.
 *
 * @param  array<string, mixed>  $object
 */
function webhookBody(array $object, string $type, ?string $eventId = null): string
{
    return (string) json_encode([
        'id' => $eventId ?? "evt_{$type}",
        'object' => 'event',
        'type' => $type,
        'created_at' => '2026-12-02T10:00:20Z',
        'data' => ['object' => $object],
    ]);
}

function webhookSignature(string $body, ?int $timestamp = null, string $secret = 'whsec_test'): string
{
    $timestamp ??= now()->getTimestamp();

    return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
}

/** @param  array<string, mixed>  $object */
function sendWebhook(array $object, string $type, ?string $eventId = null, ?int $timestamp = null, string $secret = 'whsec_test', int $attempt = 1): TestResponse
{
    $body = webhookBody($object, $type, $eventId);

    return test()->call('POST', '/webhooks/pixelforge', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => webhookSignature($body, $timestamp, $secret),
        'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => (string) $attempt,
    ], content: $body);
}
