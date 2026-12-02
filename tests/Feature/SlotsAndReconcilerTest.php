<?php

use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Generations\FillPixelforgeSlots;
use App\Jobs\CopyGenerationImage;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('gives at most 3 slots, oldest first, across all users', function () {
    $waiting = collect(range(1, 5))->map(fn (int $i) => Generation::factory()->create(['created_at' => now()->subSeconds(10 - $i)]));

    $claimed = app(FillPixelforgeSlots::class)();

    expect($claimed->all())->toBe($waiting->take(3)->pluck('id')->all());
    Queue::assertPushed(SubmitGeneration::class, 3);
    expect(Generation::query()->where('status', GenerationStatus::Waiting)->count())->toBe(2);
});

it('emits the slot claim after commit with the new status', function () {
    $generation = Generation::factory()->create();
    Event::fake([GenerationStatusChanged::class]);

    DB::transaction(function () {
        app(FillPixelforgeSlots::class)();
        Event::assertNotDispatched(GenerationStatusChanged::class);
    });

    Event::assertDispatched(GenerationStatusChanged::class, fn (GenerationStatusChanged $event) => $event->generation->id === $generation->id
        && $event->from === GenerationStatus::Waiting
        && $event->generation->status === GenerationStatus::Submitting);
});

it('queues every claimed submission before telling listeners, so a throwing listener cannot strand a slot', function () {
    Generation::factory()->count(3)->create();
    Event::listen(GenerationStatusChanged::class, fn () => throw new RuntimeException('analytics sink is down'));

    expect(fn () => app(FillPixelforgeSlots::class)())->toThrow(RuntimeException::class, 'analytics sink is down');

    Queue::assertPushed(SubmitGeneration::class, 3);
    expect(Generation::query()->where('status', GenerationStatus::Submitting)->count())->toBe(3);
});

it('rejects either money column by itself on a failed generation', function (string $column) {
    $generation = Generation::factory()->failed()->create();

    expect(fn () => Generation::query()->whereKey($generation->id)->update([$column => 1]))
        ->toThrow(QueryException::class, 'generations_money_only_when_succeeded');
})->with(['charge_n', 'provider_cost_n']);

it('counts generations already at Pixelforge against the limit', function () {
    Generation::factory()->processing('gen_A')->create();
    Generation::factory()->submitting()->create();
    Generation::factory()->count(3)->create();

    expect(app(FillPixelforgeSlots::class)())->toHaveCount(1);
});

it('polls Pixelforge for a generation whose webhooks were all lost', function () {
    $generation = Generation::factory()->processing()->create();
    Generation::query()->whereKey($generation->id)->update(['updated_at' => now()->subMinutes(3)]);
    Http::fake(['*/generations/gen_01TEST' => Http::response(pixelforgeObject($generation, 'succeeded'))]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(LedgerEntry::query()->count())->toBe(1);
});

it('leaves recently updated generations to their webhooks', function () {
    Generation::factory()->processing()->create();

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('resends a submission whose job is gone', function () {
    $generation = Generation::factory()->submitting()->create(['post_may_exist' => true]);
    Generation::query()->whereKey($generation->id)->update(['updated_at' => now()->subMinutes(16)]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id);
});

it('leaves a submission alone while its job may still be retrying', function () {
    Generation::factory()->submitting()->create(['updated_at' => now()->subMinutes(14)]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertNotPushed(SubmitGeneration::class);
});

it('warns about generations still submitting an hour after they got a slot', function () {
    Log::spy();
    $stuck = Generation::factory()->submitting()->create(['claimed_at' => now()->subMinutes(61), 'post_may_exist' => true]);
    // Waited two hours for a slot (backlog), then got one 59 minutes ago: not stuck.
    Generation::factory()->submitting()->create(['created_at' => now()->subHours(2), 'claimed_at' => now()->subMinutes(59)]);
    Generation::factory()->processing()->create(['claimed_at' => now()->subHours(2)]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Log::shouldHaveReceived('warning')->once()->with('Generations still submitting an hour after they got a slot', ['generation_ids' => [$stuck->id]]);
});

it('hands free slots to waiting generations even when nothing else happens', function () {
    $waiting = Generation::factory()->create();

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($waiting->refresh()->status)->toBe(GenerationStatus::Submitting);
});

it('retries the image copy while Pixelforge\'s URL is still valid', function () {
    $missing = Generation::factory()->succeeded()->create(['updated_at' => now()->subMinutes(11)]);
    Generation::factory()->succeeded()->create(['updated_at' => now()->subMinutes(11), 'image_url_expires_at' => now()->subMinute()]);
    Generation::factory()->succeeded()->create(['updated_at' => now()->subMinutes(11), 'image_path' => 'generations/copied.png']);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertPushed(CopyGenerationImage::class, 1);
    Queue::assertPushed(CopyGenerationImage::class, fn (CopyGenerationImage $job) => $job->generationId === $missing->id);
});
