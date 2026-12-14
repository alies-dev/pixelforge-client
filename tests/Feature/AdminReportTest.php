<?php

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeError;
use App\Pricing\Pricing;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // The deployed app's real day (state.md): 2026-12-07 cost 0.455380000 at Pixelforge.
    $this->travelTo('2026-12-07 23:37:54');
    $this->actingAs(User::factory()->operator()->create());
});

/** A succeeded generation, billed by Pixelforge on the UTC day of $completedAt. */
function spend(string $completedAt, int $cost, int $charge, ?User $user = null): Generation
{
    return Generation::factory()->succeeded()->for($user ?? User::factory())->create([
        'completed_at' => $completedAt,
        'provider_cost_n' => $cost,
        'charge_n' => $charge,
        'estimate_min_n' => 0,
        'estimate_max_n' => max($charge, 467_343_750),
    ]);
}

/**
 * GET /v1/usage as Pixelforge answers it: every day of the requested range, zero unless listed.
 *
 * @param  array<string, string>  $costs  UTC day => cost_usd
 */
function usageAnswer(Request $request, array $costs): PromiseInterface
{
    $data = [];

    for ($day = CarbonImmutable::parse($request['start_date']); $day->lte(CarbonImmutable::parse($request['end_date'])); $day = $day->addDay()) {
        $data[] = ['date' => $day->toDateString(), 'generations' => 0, 'cost_usd' => $costs[$day->toDateString()] ?? '0.000000000'];
    }

    return Http::response(['object' => 'usage', 'data' => $data]);
}

/** @param  array<string, string>  $costs */
function fakeUsage(array $costs = []): void
{
    Http::fake(['*/usage*' => fn (Request $request) => usageAnswer($request, $costs)]);
}

/** @return array{from: string, to: string} the last 30 UTC days, as the undated route anchors them */
function lastThirtyDays(): array
{
    return ['from' => now()->utc()->subDays(29)->toDateString(), 'to' => now()->utc()->toDateString()];
}

/** @return array<string, mixed> the props of the first response, which never calls Pixelforge */
function adminReport(array $query = []): array
{
    $page = test()->get(route('admin.report', $query ?: lastThirtyDays()))->assertOk()->viewData('page');

    expect($page['component'])->toBe('admin/Report');

    return $page['props'];
}

/** @return array<string, mixed> the deferred comparison, loaded the way the page's second request loads it */
function usageCheck(array $query = []): array
{
    return checkedReport($query)['reconciliation'];
}

/** @return array<string, mixed> the props the page's second request returns: the comparison and the report it compared */
function checkedReport(array $query = []): array
{
    return reconciliationRequest($query ?: lastThirtyDays())->assertOk()->viewData('page')['props'];
}

function reconciliationRequest(array $query = []): TestResponse
{
    return test()->get(route('admin.report', $query), [
        'X-Inertia-Partial-Component' => 'admin/Report',
        'X-Inertia-Partial-Data' => 'reconciliation',
    ]);
}

/** The oracle: plain integer arithmetic, independent of Pricing. */
function exactDollars(int $nanodollars): string
{
    return '$'.intdiv($nanodollars, 1_000_000_000).'.'.str_pad((string) ($nanodollars % 1_000_000_000), 9, '0', STR_PAD_LEFT);
}

it('counts a generation on the UTC day Pixelforge completed it, not the day it was created', function () {
    spend('2026-12-02 00:00:05', 366_225_000, 457_781_250)->forceFill(['created_at' => '2026-12-01 23:59:50'])->save();

    expect(array_column(adminReport()['report']['days'], 'date'))->toBe(['2026-12-02']);
});

it('shows each user per day, the day total and the grand total, named by name and id only', function () {
    $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
    $bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);
    spend('2026-12-07 10:00:00', 366_225_000, 457_781_250, $bob);
    spend('2026-12-07 11:00:00', 110_747_500, 138_434_375, $ada);
    spend('2026-12-07 12:00:00', 110_747_500, 138_434_375, $ada);

    $report = adminReport()['report'];
    $day = $report['days'][0];

    expect($day['date'])->toBe('2026-12-07')
        ->and($day['users'][0])->toBe([
            'user' => ['id' => $ada->id, 'name' => 'Ada'],
            'generations' => 2,
            'charged' => ['amount' => '≈ $0.28', 'exact' => '$0.276868750'],
            'provider_cost' => ['amount' => '≈ $0.22', 'exact' => '$0.221495000'],
            'profit' => ['amount' => '≈ $0.06', 'exact' => '$0.055373750'],
            'loss' => false,
        ])
        ->and($day['users'][1]['user'])->toBe(['id' => $bob->id, 'name' => 'Bob'])
        ->and($day['total']['charged'])->toBe(['amount' => '≈ $0.73', 'exact' => '$0.734650000'])
        ->and($day['total']['provider_cost'])->toBe(['amount' => '≈ $0.59', 'exact' => '$0.587720000'])
        ->and($day['total']['profit'])->toBe(['amount' => '≈ $0.15', 'exact' => '$0.146930000'])
        ->and($report['total'])->toBe($day['total'])
        ->and(array_column(array_column($report['users'], 'user'), 'name'))->toBe(['Ada', 'Bob'])
        ->and(json_encode($report))->not->toContain('@example.com');
});

it('counts only succeeded generations', function () {
    Generation::factory()->failed()->create(['completed_at' => '2026-12-07 10:00:00']);
    Generation::factory()->create();
    Generation::factory()->processing()->create();

    expect(adminReport()['report']['days'])->toBe([]);
});

it('includes both ends of the range, to the second', function () {
    spend('2026-11-30 23:59:59', 1, 2);
    spend('2026-12-01 00:00:00', 10, 13);
    spend('2026-12-03 23:59:59', 100, 125);
    spend('2026-12-04 00:00:00', 1_000, 1_250);

    $report = adminReport(['from' => '2026-12-01', 'to' => '2026-12-03'])['report'];

    expect(array_column($report['days'], 'date'))->toBe(['2026-12-03', '2026-12-01'])
        ->and($report['total']['provider_cost']['exact'])->toBe('$0.000000110');
});

it('shows the charges as recorded and never recomputes the markup', function () {
    // 1 n$ x 1.25 rounds up to 2 n$ each: 100% profit, not 25%.
    spend('2026-12-07 10:00:00', 1, 2);
    spend('2026-12-07 11:00:00', 1, 2);

    expect(adminReport()['report']['total'])->toMatchArray([
        'generations' => 2,
        'charged' => ['amount' => '< $0.01', 'exact' => '$0.000000004'],
        'provider_cost' => ['amount' => '< $0.01', 'exact' => '$0.000000002'],
        'profit' => ['amount' => '< $0.01', 'exact' => '$0.000000002'],
    ]);
});

it('shows a charge capped below its cost as a loss on the row, the day and the total', function () {
    $capped = User::factory()->create(['name' => 'Capped']);
    $profitable = User::factory()->create(['name' => 'Profitable']);
    spend('2026-12-07 10:00:00', 366_225_000, 300_000_000, $capped);
    spend('2026-12-07 11:00:00', 366_225_000, 400_000_000, $profitable);

    $report = adminReport()['report'];
    [$cappedRow, $profitableRow] = $report['days'][0]['users'];

    expect($cappedRow['profit'])->toBe(['amount' => '≈ −$0.07', 'exact' => '−$0.066225000'])
        ->and($cappedRow['loss'])->toBeTrue()
        // Capped at the quote but still above cost: less than 25%, not a loss.
        ->and($profitableRow['profit'])->toBe(['amount' => '≈ $0.03', 'exact' => '$0.033775000'])
        ->and($profitableRow['loss'])->toBeFalse()
        ->and($report['days'][0]['total']['profit'])->toBe(['amount' => '≈ −$0.03', 'exact' => '−$0.032450000'])
        ->and($report['days'][0]['total']['loss'])->toBeTrue()
        ->and($report['total']['loss'])->toBeTrue();
});

it('keeps sums above 2^53 nanodollars exact in one day and user group', function () {
    $user = User::factory()->create();
    spend('2026-12-07 10:00:00', 9_007_199_254_740_992, 9_007_199_254_740_992, $user);
    spend('2026-12-07 11:00:00', 1, 1, $user);
    fakeUsage(['2026-12-07' => '9007199.254740993']);

    $checked = checkedReport();

    expect($checked['report']['days'][0]['users'][0]['provider_cost'])->toBe(['amount' => '≈ $9007199.25', 'exact' => '$9007199.254740993'])
        ->and($checked['report']['total']['charged']['exact'])->toBe('$9007199.254740993')
        ->and($checked['reconciliation']['days'][0])->toMatchArray(['ours' => '9007199.254740993', 'matches' => true]);
});

it('adds up the same at every level', function () {
    $users = User::factory()->count(3)->create();
    $charged = 0;
    $cost = 0;

    foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $d => $day) {
        foreach ($users as $u => $user) {
            foreach (range(1, $u + 1) as $n) {
                $providerCost = 123_456_789 * ($d + 1) + 1_000_003 * $n + $u;
                $charge = intdiv($providerCost * 5 + 3, 4);
                spend("{$day} 1{$n}:00:00", $providerCost, $charge, $user);
                $charged += $charge;
                $cost += $providerCost;
            }
        }
    }

    $report = adminReport()['report'];
    $sum = fn (array $rows, string $column): int => array_sum(array_map(
        fn (array $row): int => Pricing::nanodollars(ltrim($row[$column]['exact'], '$')),
        $rows,
    ));

    expect($report['total']['charged']['exact'])->toBe(exactDollars($charged))
        ->and($report['total']['provider_cost']['exact'])->toBe(exactDollars($cost))
        ->and($report['total']['profit']['exact'])->toBe(exactDollars($charged - $cost))
        ->and($report['total']['generations'])->toBe(18)
        ->and($sum(array_column($report['days'], 'total'), 'charged'))->toBe($charged)
        ->and($sum($report['users'], 'charged'))->toBe($charged)
        ->and($sum(array_column($report['days'], 'total'), 'provider_cost'))->toBe($cost)
        ->and($sum($report['users'], 'provider_cost'))->toBe($cost);

    foreach ($report['days'] as $day) {
        expect($sum($day['users'], 'charged'))->toBe(Pricing::nanodollars(ltrim($day['total']['charged']['exact'], '$')));
    }
});

it('merges deleted accounts into one row per day and keeps their money in every total', function () {
    $ada = User::factory()->create(['name' => 'Ada']);
    $gone = User::factory()->count(2)->create();
    spend('2026-12-06 10:00:00', 100, 125, $gone[0]);
    spend('2026-12-07 10:00:00', 200, 250, $gone[0]);
    spend('2026-12-07 11:00:00', 300, 375, $gone[1]);
    spend('2026-12-07 12:00:00', 400, 500, $ada);
    fakeUsage(['2026-12-06' => '0.000000100', '2026-12-07' => '0.000000900']);
    $before = adminReport()['report']['total'];

    $gone->each->delete();
    $report = adminReport()['report'];

    expect($report['total'])->toBe($before)
        ->and(array_column($report['days'][0]['users'], 'user'))->toBe([['id' => $ada->id, 'name' => 'Ada'], null])
        ->and($report['days'][0]['users'][1]['provider_cost']['exact'])->toBe('$0.000000500')
        ->and(array_column($report['days'][1]['users'], 'user'))->toBe([null])
        ->and(array_column($report['users'], 'user'))->toBe([['id' => $ada->id, 'name' => 'Ada'], null])
        ->and(usageCheck()['differing'])->toBe(0);
});

it('shows an empty range as zero', function () {
    $report = adminReport()['report'];

    expect($report['days'])->toBe([])
        ->and($report['users'])->toBe([])
        ->and($report['total'])->toMatchArray(['generations' => 0, 'charged' => ['amount' => '$0.00', 'exact' => '$0.000000000'], 'loss' => false]);
});

it('anchors the default range, the last 30 UTC days, in the URL', function () {
    $this->get(route('admin.report'))->assertRedirect(route('admin.report', ['from' => '2026-11-08', 'to' => '2026-12-07']));

    expect(adminReport()['range'])->toBe([
        'from' => '2026-11-08',
        'to' => '2026-12-07',
        'max_days' => 92,
        'presets' => [
            ['label' => 'Last 7 days', 'from' => '2026-12-01', 'to' => '2026-12-07'],
            ['label' => 'Last 30 days', 'from' => '2026-11-08', 'to' => '2026-12-07'],
            ['label' => 'Last 92 days', 'from' => '2026-09-07', 'to' => '2026-12-07'],
        ],
    ]);
});

it('checks the days the page shows, even after midnight UTC', function () {
    $this->travelTo('2026-12-07 23:59:59');
    $redirect = $this->get(route('admin.report'))
        ->assertRedirect(route('admin.report', ['from' => '2026-11-08', 'to' => '2026-12-07']));
    $url = $redirect->headers->get('Location');
    $shown = $this->get($url)->assertOk()->viewData('page')['props'];
    parse_str(parse_url($url, PHP_URL_QUERY), $range);

    $this->travelTo('2026-12-08 00:00:01');
    spend('2026-12-08 00:00:00', 455_380_000, 569_225_000);
    fakeUsage();

    $checked = checkedReport($range);

    Http::assertSent(fn (Request $request) => $request['start_date'] === '2026-11-08' && $request['end_date'] === '2026-12-07');
    expect($shown['range']['to'])->toBe('2026-12-07')
        ->and($checked['report']['days'])->toBe($shown['report']['days'])
        ->and($checked['reconciliation'])->toMatchArray(['status' => 'checked', 'compared' => 30, 'differing' => 0]);
});

it('refuses an invalid range without asking Pixelforge, back on the report it came from', function (array $query, string $field, string $message) {
    Http::fake();
    $shown = route('admin.report', ['from' => '2026-12-01', 'to' => '2026-12-07']);

    // The form's GET submit from a valid dated report, sent as an XHR that wants HTML, like Inertia's.
    $this->from($shown)
        ->get(route('admin.report', $query), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])
        ->assertRedirect($shown)
        ->assertSessionHasErrors([$field => $message]);

    Http::assertNothingSent();
})->with([
    'from after to' => [['from' => '2026-12-07', 'to' => '2026-12-06'], 'to', 'The end date must not be before the start date.'],
    'only from' => [['from' => '2026-12-01'], 'to', 'The to field is required when from is present.'],
    'only to' => [['to' => '2026-12-01'], 'from', 'The from field is required when to is present.'],
    'not a date' => [['from' => '2026-02-30', 'to' => '2026-12-01'], 'from', 'The from field must match the format Y-m-d.'],
    '93 days' => [['from' => '2026-09-06', 'to' => '2026-12-07'], 'to', 'Choose at most 92 days: Pixelforge reports usage for at most 92 days at a time.'],
]);

it('lands a refused URL opened directly on the default dated report, with the reason in the page errors', function (?string $previous) {
    $refused = route('admin.report', ['from' => '2026-09-06', 'to' => '2026-12-07']);
    $request = $previous === null ? $this : $this->from($previous === 'itself' ? $refused : $previous);

    $request->get($refused)->assertRedirect(route('admin.report', ['from' => '2026-11-08', 'to' => '2026-12-07']));
    $page = $this->get(route('admin.report', ['from' => '2026-11-08', 'to' => '2026-12-07']))->assertOk()->viewData('page');

    expect((array) $page['props']['errors'])->toBe(['to' => 'Choose at most 92 days: Pixelforge reports usage for at most 92 days at a time.'])
        ->and($page['props']['range']['from'])->toBe('2026-11-08');
})->with([
    'no referrer' => [null],
    'from itself, which would loop' => ['itself'],
    'from the undated report' => [fn () => route('admin.report')],
    'from another page' => [fn () => route('generations.index')],
]);

it('accepts 92 days, the most one usage request covers', function () {
    fakeUsage();

    expect(adminReport(['from' => '2026-09-07', 'to' => '2026-12-07'])['range']['from'])->toBe('2026-09-07')
        ->and(usageCheck(['from' => '2026-09-07', 'to' => '2026-12-07'])['compared'])->toBe(92);
});

it('renders our numbers first and asks Pixelforge once, in the deferred request, for exactly the range', function () {
    fakeUsage(['2026-12-07' => '0.455380000']);

    $page = $this->get(route('admin.report', lastThirtyDays()))->viewData('page');

    expect($page['props'])->toHaveKey('report')->not->toHaveKey('reconciliation')
        ->and($page['deferredProps'])->toBe(['default' => ['reconciliation']]);
    Http::assertNothingSent();

    expect(checkedReport())->toHaveKeys(['report', 'reconciliation']);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['start_date'] === '2026-11-08' && $request['end_date'] === '2026-12-07');
});

it('re-sends the report with its comparison, so a success landing in between never leaves a stale table', function () {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    fakeUsage(['2026-12-07' => '0.566127500']);

    $shown = adminReport()['report'];
    spend('2026-12-07 23:37:50', 110_747_500, 138_434_375);
    $checked = checkedReport();

    expect($shown['days'][0]['total']['provider_cost']['exact'])->toBe('$0.455380000')
        ->and($checked['report']['days'][0]['total']['provider_cost']['exact'])->toBe('$0.566127500')
        ->and($checked['report']['as_of'])->toBe('2026-12-07 23:37:54 UTC')
        ->and($checked['reconciliation']['differing'])->toBe(0)
        ->and($checked['reconciliation']['days'][0]['ours'])->toBe('0.566127500');
});

it('lists the days that match to the nanodollar', function () {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    fakeUsage(['2026-12-07' => '0.455380000']);

    expect(usageCheck())->toBe([
        'status' => 'checked',
        'checked_at' => '23:37:54 UTC',
        'compared' => 30,
        'differing' => 0,
        'in_flight' => 0,
        'days' => [
            ['date' => '2026-12-07', 'pixelforge' => '0.455380000', 'ours' => '0.455380000', 'difference' => null, 'matches' => true],
        ],
    ]);
});

it('shows a difference of one nanodollar with its sign', function (string $theirs, string $difference) {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    fakeUsage(['2026-12-07' => $theirs]);

    $check = usageCheck();

    expect($check['differing'])->toBe(1)
        ->and($check['days'][0])->toBe(['date' => '2026-12-07', 'pixelforge' => $theirs, 'ours' => '0.455380000', 'difference' => $difference, 'matches' => false]);
})->with([
    'Pixelforge higher' => ['0.455380001', '−0.000000001'],
    'ours higher' => ['0.455379999', '+0.000000001'],
]);

it('lists a day only Pixelforge billed, and skips days without usage on either side', function () {
    fakeUsage(['2026-12-02' => '0.110747500']);

    $check = usageCheck();

    expect($check['compared'])->toBe(30)
        ->and($check['differing'])->toBe(1)
        ->and($check['days'])->toBe([
            ['date' => '2026-12-02', 'pixelforge' => '0.110747500', 'ours' => '0.000000000', 'difference' => '−0.110747500', 'matches' => false],
        ]);
});

it('compares the same provider cost the table shows', function () {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    spend('2026-12-07 11:00:00', 1, 2)->forceFill(['user_id' => null])->save();
    fakeUsage(['2026-12-07' => '0.455380001']);

    expect('$'.usageCheck()['days'][0]['ours'])->toBe(adminReport()['report']['days'][0]['total']['provider_cost']['exact']);
});

it('matches GET /v1/usage for the real generations of the live sample', function () {
    $this->travelTo('2026-12-02 12:00:00');
    /** @var array{generations: list<array<string, mixed>>, usage: array<string, mixed>} $sample */
    $sample = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/live-sample.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($sample['generations'] as $generation) {
        $cost = Pricing::providerCost($generation['rates'], $generation['usage']);
        spend(CarbonImmutable::parse($generation['completed_at'])->toDateTimeString(), $cost, Pricing::withMarkup($cost));
    }

    Http::fake(['*/usage*' => Http::response($sample['usage'])]);
    $check = usageCheck();

    expect($check['differing'])->toBe(0)
        ->and($check['compared'])->toBe(30)
        ->and($check['days'])->toBe([
            ['date' => '2026-12-02', 'pixelforge' => '0.110747500', 'ours' => '0.110747500', 'difference' => null, 'matches' => true],
        ]);
});

it('counts the generations still in flight, which can explain a temporary difference', function () {
    Generation::factory()->submitting()->create();
    Generation::factory()->create(['status' => GenerationStatus::Queued, 'provider_id' => 'gen_queued']);
    Generation::factory()->processing()->create();
    Generation::factory()->create();
    fakeUsage();

    expect(usageCheck()['in_flight'])->toBe(3);
});

it('reuses the last answer for a minute while our records are unchanged', function () {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    fakeUsage(['2026-12-07' => '0.455380000']);

    usageCheck();
    $this->travel(59)->seconds();
    $check = usageCheck();

    Http::assertSentCount(1);
    expect($check['checked_at'])->toBe('23:37:54 UTC');

    $this->travel(2)->seconds();
    usageCheck();

    Http::assertSentCount(2);
});

it('asks again as soon as we record a new success, so a reused answer never shows a stale difference', function () {
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    $costs = ['2026-12-07' => '0.455380000'];
    Http::fake(['*/usage*' => function (Request $request) use (&$costs) {
        return usageAnswer($request, $costs);
    }]);

    expect(usageCheck()['differing'])->toBe(0);

    spend('2026-12-07 23:37:50', 110_747_500, 138_434_375);
    $costs = ['2026-12-07' => '0.566127500'];

    expect(usageCheck()['differing'])->toBe(0);
    Http::assertSentCount(2);
});

it('asks again for a different range', function () {
    fakeUsage();

    usageCheck();
    usageCheck(['from' => '2026-12-01', 'to' => '2026-12-07']);

    Http::assertSentCount(2);
});

it('sends at most 10 usage requests a minute and still shows our numbers', function () {
    fakeUsage();

    foreach (range(1, 10) as $day) {
        expect(usageCheck(['from' => sprintf('2026-11-%02d', $day), 'to' => '2026-12-07'])['status'])->toBe('checked');
    }

    $eleventh = ['from' => '2026-11-11', 'to' => '2026-12-07'];

    expect(usageCheck($eleventh))->toBe(['status' => 'too_often', 'retry_in' => 60])
        ->and(adminReport($eleventh)['report']['total']['generations'])->toBe(0);
    Http::assertSentCount(10);

    $this->travel(61)->seconds();

    expect(usageCheck($eleventh)['status'])->toBe('checked');
    Http::assertSentCount(11);
});

it('counts the last 60 seconds, not a fixed minute, so no burst straddles a boundary', function () {
    fakeUsage();
    $check = fn (int $day): array => usageCheck(['from' => sprintf('2026-11-%02d', $day), 'to' => '2026-12-07']);

    $this->travelTo('2026-12-07 23:37:54.900000');
    $check(1);
    $this->travel(59)->seconds();
    foreach (range(2, 10) as $day) {
        $check($day);
    }

    $this->travel(200)->milliseconds();
    expect($check(11))->toBe(['status' => 'too_often', 'retry_in' => 1]);
    $this->travel(1800)->milliseconds();

    // The first request left the window; the nine sent two seconds ago did not.
    expect($check(11)['status'])->toBe('checked')
        ->and($check(12))->toBe(['status' => 'too_often', 'retry_in' => 58]);
    Http::assertSentCount(11);
});

it('counts failed usage requests toward the limit, as Pixelforge does', function () {
    Exceptions::fake();
    Http::fake(['*/usage*' => Http::response(['error' => ['code' => 'internal_error', 'message' => 'Oops']], 500)]);

    foreach (range(1, 10) as $day) {
        usageCheck(['from' => sprintf('2026-11-%02d', $day), 'to' => '2026-12-07']);
    }

    expect(usageCheck(['from' => '2026-11-11', 'to' => '2026-12-07'])['status'])->toBe('too_often');
    Http::assertSentCount(10);
});

it('waits as long as Pixelforge asks after a 429, sending nothing until then', function () {
    Exceptions::fake();
    Http::fake(['*/usage*' => Http::sequence()
        ->push(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down']], 429, ['Retry-After' => '30'])
        ->push(['object' => 'usage', 'data' => [
            ['date' => '2026-12-07', 'generations' => 0, 'cost_usd' => '0.000000000'],
        ]])]);

    expect(usageCheck())->toBe(['status' => 'too_often', 'retry_in' => 30]);
    Exceptions::assertReported(PixelforgeError::class);

    $this->travel(29)->seconds();

    expect(usageCheck(['from' => '2026-12-07', 'to' => '2026-12-07']))->toBe(['status' => 'too_often', 'retry_in' => 1]);
    Http::assertSentCount(1);

    $this->travel(1)->seconds();

    expect(usageCheck(['from' => '2026-12-07', 'to' => '2026-12-07'])['status'])->toBe('checked');
    Http::assertSentCount(2);
});

it('treats an answer that leaves out requested days as unchecked, and does not keep it', function () {
    Http::fake(['*/usage*' => Http::response(['object' => 'usage', 'data' => [
        ['date' => '2026-12-07', 'generations' => 0, 'cost_usd' => '0.000000000'],
    ]])]);

    $range = ['from' => '2026-12-06', 'to' => '2026-12-07'];

    expect(usageCheck($range))->toBe(['status' => 'incomplete', 'missing' => 1, 'repeated' => 0])
        ->and(usageCheck($range))->toBe(['status' => 'incomplete', 'missing' => 1, 'repeated' => 0]);
    Http::assertSentCount(2);
});

it('treats contradictory rows for one day as unchecked, whichever comes first, and does not keep them', function (array $rows) {
    Http::fake(['*/usage*' => Http::response(['object' => 'usage', 'data' => $rows])]);
    $day = ['from' => '2026-12-07', 'to' => '2026-12-07'];

    expect(usageCheck($day))->toBe(['status' => 'incomplete', 'missing' => 0, 'repeated' => 1])
        ->and(usageCheck($day))->toBe(['status' => 'incomplete', 'missing' => 0, 'repeated' => 1]);
    Http::assertSentCount(2);
})->with([
    'a dollar, then zero' => [[
        ['date' => '2026-12-07', 'generations' => 1, 'cost_usd' => '1.000000000'],
        ['date' => '2026-12-07', 'generations' => 0, 'cost_usd' => '0.000000000'],
    ]],
    'zero, then a dollar' => [[
        ['date' => '2026-12-07', 'generations' => 0, 'cost_usd' => '0.000000000'],
        ['date' => '2026-12-07', 'generations' => 1, 'cost_usd' => '1.000000000'],
    ]],
]);

it('shows our numbers unchecked when Pixelforge does not answer', function (Closure $answer, string $exception) {
    Exceptions::fake();
    spend('2026-12-07 10:00:00', 455_380_000, 569_225_000);
    Http::fake(['*/usage*' => $answer]);

    expect(usageCheck())->toBe(['status' => 'unavailable'])
        ->and(adminReport()['report']['total']['generations'])->toBe(1);
    Exceptions::assertReported($exception);
})->with([
    'server error' => [fn () => Http::response(['error' => ['code' => 'internal_error', 'message' => 'Oops']], 500), PixelforgeError::class],
    'timeout' => [fn () => Http::failedConnection(), ConnectionException::class],
]);
