<?php

use App\Analytics\AnalyticsSink;
use App\Events\EstimateExceeded;
use App\Models\Generation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('caps the charge at the quote and reports the overrun when Pixelforge used more than estimated', function () {
    Event::fake([EstimateExceeded::class]);
    // Quoted 400 000 000 n$; cost + 25% is 457 781 250 n$.
    $generation = Generation::factory()->processing()->create(['estimate_max_n' => 400_000_000]);

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    expect($generation->refresh()->charge_n)->toBe(400_000_000)
        ->and($generation->provider_cost_n)->toBe(366_225_000);
    Event::assertDispatched(EstimateExceeded::class, fn (EstimateExceeded $event) => $event->uncappedCharge === 457_781_250);
});

it('sends every status change to the analytics sink', function () {
    $recorded = [];
    app()->instance(AnalyticsSink::class, new class($recorded) implements AnalyticsSink
    {
        /** @param  list<array{string, array<string, scalar|null>}>  $recorded */
        public function __construct(private array &$recorded) {}

        public function record(string $event, array $properties): void
        {
            $this->recorded[] = [$event, $properties];
        }
    });
    $generation = Generation::factory()->processing()->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    expect($recorded)->toHaveCount(1)
        ->and($recorded[0][0])->toBe('generation_status_changed')
        ->and($recorded[0][1])->toMatchArray(['from' => 'processing', 'to' => 'succeeded', 'charge_n' => 457_781_250]);
});
