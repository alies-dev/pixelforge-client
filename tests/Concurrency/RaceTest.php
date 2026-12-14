<?php

use App\Credits\Credits;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Reports\UsageCheckBudget;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

const RACERS = 8;

/**
 * Starts RACERS processes that act at the same instant and returns what each printed.
 *
 * @param  string|Closure(int): string  $race
 * @param  Closure(int): array<string, string>|null  $env  extra environment per racer
 * @param  Closure(float): void  $meanwhile  runs in this process while the racers run, given their start instant
 * @return list<string>
 */
function race(string|Closure $race, ?Closure $env = null, ?Closure $meanwhile = null, int $count = RACERS): array
{
    $startAt = microtime(true) + 3;

    $pool = Process::pool(function (Pool $pool) use ($race, $startAt, $env, $count): void {
        foreach (range(1, $count) as $racer) {
            $pool->path(base_path())
                ->env([
                    'APP_ENV' => 'testing',
                    'DB_DATABASE' => Config::string('database.connections.pgsql.database'),
                    'QUEUE_CONNECTION' => 'null',
                    'CACHE_STORE' => 'array',
                    'LOG_CHANNEL' => 'null',
                    'PIXELFORGE_WEBHOOK_SECRET' => 'whsec_test',
                    ...($env === null ? [] : $env($racer)),
                ])
                ->command([PHP_BINARY, 'tests/Concurrency/racer.php', is_string($race) ? $race : $race($racer), (string) $startAt]);
        }
    })->start();

    if ($meanwhile !== null) {
        $meanwhile($startAt);
    }

    $results = $pool->wait();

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

it('gives the admin report\'s last usage request of the minute to exactly one worker', function () {
    $budget = app(UsageCheckBudget::class);
    foreach (range(1, UsageCheckBudget::PER_MINUTE - 1) as $request) {
        expect($budget->reserve())->toBe(0);
    }

    $outputs = race('usage-budget');

    // Each racer prints the seconds it must wait; 0 means it may send.
    expect(array_count_values($outputs)['0'] ?? 0)->toBe(1)
        ->and($outputs)->each->toMatch('/^[1-9][0-9]*$|^0$/')
        ->and($budget->reserve())->toBeGreaterThan(0);
});

it('makes the usage budget wait for a slow writer instead of overruling it', function () {
    $outputs = race('usage-budget', meanwhile: function (float $startAt): void {
        DB::transaction(function () use ($startAt): void {
            $budget = app(UsageCheckBudget::class);
            foreach (range(1, UsageCheckBudget::PER_MINUTE - 1) as $request) {
                $budget->reserve();
            }

            // Still holding the lock, uncommitted, a second after the racers started.
            usleep((int) (($startAt + 1 - microtime(true)) * 1_000_000));
        });
    });

    expect(array_count_values($outputs)['0'] ?? 0)->toBe(1);
});

it('shows the check as unchecked, not as an error, when the budget cannot be reached in time', function () {
    $outputs = race('usage-budget', meanwhile: function (float $startAt): void {
        DB::transaction(function () use ($startAt): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [UsageCheckBudget::LOCK]);
            usleep((int) (($startAt + 3 - microtime(true)) * 1_000_000));
        });
    });

    // Nothing was reserved: each racer gave up on the lock and asks to try again in a second.
    expect($outputs)->each->toBe('1')
        ->and(app(UsageCheckBudget::class)->reserve())->toBe(0);
});

it('logs a provider cooldown it could not store in time, and still answers', function () {
    $outputs = race('usage-pause', fn (): array => ['LOG_CHANNEL' => 'stderr'], function (float $startAt): void {
        DB::transaction(function () use ($startAt): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [UsageCheckBudget::LOCK]);
            usleep((int) (($startAt + 3 - microtime(true)) * 1_000_000));
        });
    });

    // Best effort, as documented: the pause is lost, the rolling cap still applies, nothing failed.
    expect($outputs)->each->toContain('asked to wait 30 s, but the budget was busy', 'returned')
        ->and(app(UsageCheckBudget::class)->reserve())->toBe(0);
});

it('keeps a provider cooldown for every worker', function () {
    app(UsageCheckBudget::class)->pauseFor(30);

    $outputs = race('usage-budget');

    expect(array_map(intval(...), $outputs))->each->toBeGreaterThan(0)->toBeLessThanOrEqual(30);
});

it('admits only what the account can afford across simultaneous submits', function (int $slots, int $count) {
    $user = User::factory()->withCredits($slots * 467_343_750)->create();

    $outputs = race('submit', fn () => ['RACE_USER' => (string) $user->id], count: $count);

    expect(array_count_values($outputs))->toEqual(['accepted' => $slots, 'balance' => $count - $slots])
        ->and($user->generations()->count())->toBe($slots)
        ->and(app(Credits::class)->balance($user)->available())->toBe(0);
})->with([[1, 2], [2, RACERS]]);

it('counts a simultaneous success as either reserved or charged, never neither', function () {
    $user = User::factory()->withCredits(925_124_999)->create();
    $generation = Generation::factory()->processing()->for($user)->create();
    $body = webhookBody(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    $outputs = race(
        fn (int $racer) => $racer === 1 ? 'webhook' : 'submit',
        fn () => ['RACE_USER' => (string) $user->id, 'RACE_BODY' => $body, 'RACE_SIGNATURE' => webhookSignature($body)],
        count: 2,
    );

    // Neither snapshot can afford the submit, even after settlement frees the difference.
    expect($outputs)->toBe(['204', 'balance'])
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($user->generations()->count())->toBe(1)
        ->and(app(Credits::class)->balance($user)->available())->toBe(467_343_749);
});

it('adds one credit for simultaneous replays of a purchase', function () {
    $user = User::factory()->create();
    $id = (string) Str::uuid();

    $outputs = race('purchase', fn () => ['RACE_USER' => (string) $user->id, 'RACE_PURCHASE' => $id]);

    expect($outputs)->each->toBe('purchased')
        ->and(LedgerEntry::query()->sole()->purchase_id)->toBe($id)
        ->and(app(Credits::class)->balance($user)->available())->toBe(5_000_000_000);
});
