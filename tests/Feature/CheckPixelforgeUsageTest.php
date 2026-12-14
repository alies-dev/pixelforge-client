<?php

use App\Models\Generation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo('2026-12-02 12:00:00');
});

function usageResponse(string $yesterday, string $today): Closure
{
    return fn () => Http::response(['object' => 'usage', 'data' => [
        ['date' => '2026-12-01', 'generations' => 1, 'cost_usd' => $yesterday],
        ['date' => '2026-12-02', 'generations' => 2, 'cost_usd' => $today],
    ]]);
}

it('matches Pixelforge per UTC day of completion, not of creation', function () {
    // Created yesterday, completed today: Pixelforge bills it today.
    Generation::factory()->succeeded()->create(['created_at' => '2026-12-01 23:59:50', 'completed_at' => '2026-12-02 00:00:05']);
    Generation::factory()->succeeded()->create(['completed_at' => '2026-12-02 10:00:00', 'provider_cost_n' => 110_747_500, 'charge_n' => 138_434_375]);
    Generation::factory()->succeeded()->create(['completed_at' => '2026-12-01 10:00:00']);
    Generation::factory()->failed()->create(['completed_at' => '2026-12-02 11:00:00']);
    Http::fake(['*/usage*' => usageResponse('0.366225000', '0.476972500')]);

    $this->artisan('pixelforge:usage-check', ['--days' => 2])
        ->expectsOutputToContain('Every day matches')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request['start_date'] === '2026-12-01' && $request['end_date'] === '2026-12-02');
});

it('fails and shows the day when a cost differs', function () {
    Generation::factory()->succeeded()->create(['completed_at' => '2026-12-02 10:00:00']);
    Http::fake(['*/usage*' => usageResponse('0.000000000', '0.366225001')]);

    $this->artisan('pixelforge:usage-check', ['--days' => 2])
        ->expectsOutputToContain('DIFF')
        ->assertFailed();
});

it('asks Pixelforge before reading our records, so a success settling meanwhile is on both sides', function () {
    $generation = Generation::factory()->processing()->create();
    Http::fake(['*/usage*' => function () use ($generation) {
        // Pixelforge billed the generation when it completed; our webhook lands while the usage answer is on its way.
        $generation->forceFill(Generation::factory()->succeeded()->raw(['completed_at' => '2026-12-02 11:59:00']))->save();

        return usageResponse('0.000000000', '0.366225000')();
    }]);

    $this->artisan('pixelforge:usage-check', ['--days' => 2])
        ->expectsOutputToContain('Every day matches')
        ->assertSuccessful();
});

it('asks Pixelforge on every run, unlike the admin report', function () {
    Http::fake(['*/usage*' => usageResponse('0.000000000', '0.000000000')]);

    $this->artisan('pixelforge:usage-check', ['--days' => 2])->assertSuccessful();
    $this->artisan('pixelforge:usage-check', ['--days' => 2])->assertSuccessful();

    Http::assertSentCount(2);
});
