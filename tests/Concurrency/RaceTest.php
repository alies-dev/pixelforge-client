<?php

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\LedgerEntry;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

const RACERS = 8;

/**
 * Starts RACERS processes that act at the same instant and returns what each printed.
 *
 * @param  Closure(int): array<string, string>  $env  extra environment per racer
 * @return list<string>
 */
function race(string $race, ?Closure $env = null): array
{
    $startAt = (string) (microtime(true) + 3);

    $results = Process::pool(function (Pool $pool) use ($race, $startAt, $env): void {
        foreach (range(1, RACERS) as $racer) {
            $pool->path(base_path())
                ->env(['QUEUE_CONNECTION' => 'null', 'LOG_CHANNEL' => 'null', ...($env === null ? [] : $env($racer))])
                ->command([PHP_BINARY, 'tests/Concurrency/racer.php', $race, $startAt]);
        }
    })->start()->wait();

    return array_values(array_map(fn ($result): string => trim($result->output().$result->errorOutput()), $results->collect()->all()));
}

it('charges once when the same success is delivered many times at the same instant', function (bool $sameEvent) {
    $generation = Generation::factory()->processing()->create();

    $outputs = race('webhook', function (int $racer) use ($generation, $sameEvent): array {
        $body = webhookBody(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', $sameEvent ? 'evt_1' : "evt_{$racer}");

        return ['RACE_BODY' => $body, 'RACE_SIGNATURE' => webhookSignature($body)];
    });

    expect($outputs)->each->toBe('204')
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(LedgerEntry::query()->count())->toBe(1)
        ->and(LedgerEntry::query()->sole()->amount_n)->toBe(-457_781_250)
        ->and(DB::table('webhook_events')->count())->toBe($sameEvent ? 1 : RACERS);
})->with([
    'one event redelivered' => true,
    'different events, same state' => false,
]);

it('never hands out more than 3 slots, however many workers fill them at once', function () {
    Generation::factory()->count(10)->create();

    $outputs = race('slots');

    expect(array_sum(array_map(intval(...), $outputs)))->toBe(3)
        ->and(Generation::query()->where('status', GenerationStatus::Submitting)->count())->toBe(3);
});
