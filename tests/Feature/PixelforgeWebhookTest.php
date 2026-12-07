<?php

use App\Enums\GenerationStatus;
use App\Generations\GenerationLifecycle;
use App\Jobs\CopyGenerationImage;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Pixelforge\PixelforgeGeneration;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('charges a succeeded generation exactly: provider cost + 25%, rounded up', function () {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded')->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_cost_n)->toBe(366_225_000)
        ->and($generation->charge_n)->toBe(457_781_250)
        ->and($generation->completed_at?->toIso8601ZuluString())->toBe('2026-12-02T23:59:59Z')
        ->and(LedgerEntry::query()->sole()->only(['user_id', 'amount_n']))->toBe(['user_id' => $generation->user_id, 'amount_n' => -457_781_250]);
    Queue::assertPushed(CopyGenerationImage::class, fn (CopyGenerationImage $job) => $job->generationId === $generation->id);
});

it('records every event once, with its payload, and ignores redeliveries of it', function () {
    $generation = Generation::factory()->processing()->create();

    foreach (range(1, 3) as $attempt) {
        sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', 'evt_1', attempt: $attempt)->assertNoContent();
    }

    $event = DB::table('webhook_events')->sole();
    expect(LedgerEntry::query()->count())->toBe(1)
        ->and($event->id)->toBe('evt_1')
        ->and($event->generation_id)->toBe($generation->id)
        ->and($event->delivery_attempt)->toBe(1)
        ->and(json_decode((string) $event->payload, true))->toMatchArray(['type' => 'generation.succeeded']);
});

it('charges once when different events and a poll report the same success', function () {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', 'evt_1')->assertNoContent();
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', 'evt_2')->assertNoContent();
    app(GenerationLifecycle::class)->apply($generation, PixelforgeGeneration::fromArray(pixelforgeObject($generation, 'succeeded')));

    expect(LedgerEntry::query()->count())->toBe(1)
        ->and(DB::table('webhook_events')->count())->toBe(2);
});

it('forgets an event it failed to apply, so the redelivery is processed', function () {
    $generation = Generation::factory()->processing()->create();

    // Pixelforge's id contradicts ours: applying throws, the transaction rolls back, Pixelforge sees a 500.
    sendWebhook(pixelforgeObject($generation, 'succeeded', ['id' => 'gen_OTHER']), 'generation.succeeded', 'evt_1')->assertServerError();
    expect(DB::table('webhook_events')->count())->toBe(0);

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', 'evt_1')->assertNoContent();
    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded);
});

it('never moves back from succeeded when a retried processing event arrives late', function () {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');
    sendWebhook(pixelforgeObject($generation, 'processing'), 'generation.processing')->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(LedgerEntry::query()->count())->toBe(1);
});

it('never turns a failure into a success, or back', function (string $first, string $second) {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, $first), "generation.{$first}");
    sendWebhook(pixelforgeObject($generation, $second), "generation.{$second}")->assertNoContent();

    expect($generation->refresh()->status->value)->toBe($first)
        ->and(LedgerEntry::query()->count())->toBe($first === 'succeeded' ? 1 : 0);
})->with([
    'failed, then succeeded' => ['failed', 'succeeded'],
    'succeeded, then failed' => ['succeeded', 'failed'],
]);

it('matches a webhook that arrives before the POST returned, by our id in metadata', function () {
    $generation = Generation::factory()->submitting()->create();

    sendWebhook(pixelforgeObject($generation, 'processing', ['id' => 'gen_EARLY']), 'generation.processing')->assertNoContent();
    // ...then the POST finally returns its 202 "queued" snapshot.
    app(GenerationLifecycle::class)->apply($generation, PixelforgeGeneration::fromArray(pixelforgeObject($generation, 'queued', ['id' => 'gen_EARLY'])));

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->provider_id)->toBe('gen_EARLY');
});

it('records a failure at $0 with a reason', function () {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'failed'), 'generation.failed')->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->charge_n)->toBeNull()
        ->and($generation->error_message)->toBe('Pixelforge had an internal error. Retrying usually works. You were not charged.')
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('hands the freed slot to the oldest waiting generation', function () {
    $finishing = Generation::factory()->processing()->create();
    Generation::factory()->processing('gen_B')->create();
    Generation::factory()->processing('gen_C')->create();
    $waiting = Generation::factory()->create();

    sendWebhook(pixelforgeObject($finishing, 'succeeded'), 'generation.succeeded');

    expect($waiting->refresh()->status)->toBe(GenerationStatus::Submitting);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $waiting->id);
});

it('rejects requests that are not signed by Pixelforge, without touching state', function (?int $timestamp, string $secret) {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', timestamp: $timestamp, secret: $secret)->assertBadRequest();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and(DB::table('webhook_events')->count())->toBe(0);
})->with([
    'wrong secret' => [null, 'whsec_attacker'],
    'replayed 6 minutes later' => [fn () => now()->subMinutes(6)->getTimestamp(), 'whsec_test'],
    'from the future' => [fn () => now()->addMinutes(6)->getTimestamp(), 'whsec_test'],
]);

it('rejects a body changed after signing', function () {
    $generation = Generation::factory()->processing()->create();
    $signed = webhookBody(pixelforgeObject($generation, 'failed'), 'generation.failed');
    $tampered = webhookBody(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    $this->call('POST', '/webhooks/pixelforge', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => webhookSignature($signed),
    ], content: $tampered)->assertBadRequest();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('fails closed when no webhook secret is configured', function () {
    config(['services.pixelforge.webhook_secret' => '']);
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', secret: '')->assertBadRequest();
});

it('acknowledges pings and generations we do not know', function () {
    $stranger = Generation::factory()->make(['id' => '019adead-0000-7000-8000-000000000000']);

    sendWebhook([], 'ping')->assertNoContent();
    sendWebhook(pixelforgeObject($stranger, 'succeeded', ['id' => 'gen_OTHER']), 'generation.succeeded')->assertNoContent();

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(DB::table('webhook_events')->whereNull('generation_id')->count())->toBe(2);
});

it('acknowledges generations other clients of the same account tagged with non-UUID ids', function () {
    // Seen live on the shared key: metadata {"generation_id": "fable-b"} from another client.
    $stranger = Generation::factory()->make(['id' => 'fable-b']);

    sendWebhook(pixelforgeObject($stranger, 'succeeded', ['id' => 'gen_FOREIGN']), 'generation.succeeded')->assertNoContent();
});

it('acknowledges and records an undocumented status without changing the generation', function () {
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'canceled'), 'generation.canceled', 'evt_canceled')->assertNoContent();

    $this->assertDatabaseHas('webhook_events', ['id' => 'evt_canceled']);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('lets Postgres refuse a second charge for one generation', function () {
    $generation = Generation::factory()->processing()->create();
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    $generation->ledgerEntries()->create(['user_id' => $generation->user_id, 'type' => LedgerEntry::CHARGE, 'amount_n' => -1]);
})->throws(UniqueConstraintViolationException::class);

it('lets Postgres refuse a charge above the price shown before submit', function () {
    $generation = Generation::factory()->processing()->create();
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    Generation::query()->whereKey($generation->id)->update(['charge_n' => $generation->estimate_max_n + 1]);
})->throws(QueryException::class, 'generations_charge_within_estimate');

it('lets Postgres refuse money on a generation that did not succeed', function () {
    $generation = Generation::factory()->processing()->create();

    Generation::query()->whereKey($generation->id)->update(['charge_n' => 1, 'provider_cost_n' => 1]);
})->throws(QueryException::class, 'generations_money_only_when_succeeded');
