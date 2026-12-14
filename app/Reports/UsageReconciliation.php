<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use App\Pricing\Pricing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * Compares our provider cost per UTC day with what Pixelforge billed (GET /v1/usage), to the nanodollar. The CLI asks
 * every time; the admin report reuses answers and spends UsageCheckBudget, because every usage request counts toward
 * the 60 per minute that submissions and the reconciler share.
 */
final readonly class UsageReconciliation
{
    private const string LAST_ANSWER = 'admin-report.usage';

    private const int REUSE_SECONDS = 60;

    public function __construct(
        private PixelforgeClient $pixelforge,
        private UsageCheckBudget $budget,
    ) {}

    /**
     * One GET /v1/usage for exactly the range, then our records, then every day either side knows, oldest first.
     * `theirs` is null for a day Pixelforge did not report.
     *
     * Pixelforge first: it bills a generation when the generation completes, before we record it, so a success we
     * record while the request is out is already in its answer. Reading ours first would report it as a difference.
     *
     * @return list<array{date: string, ours: int, theirs: int|null, matches: bool}>
     *
     * @throws PixelforgeError|ConnectionException
     */
    public function compare(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $theirs = [];

        // A repeated day keeps its last row, as the command always did; only the page refuses such an answer.
        foreach ($this->usage($from, $to) as [$date, $cost]) {
            $theirs[$date] = $cost;
        }

        return self::days(SpendReport::between($from, $to)->providerCostByDay(), $theirs);
    }

    /**
     * The comparison for the admin report, newest day first, listing only days with usage or a difference. $ours must
     * come from the same SpendReport the page shows next to it.
     *
     * Pixelforge's last answer is reused for up to a minute, but only for the same range while our numbers for it
     * are unchanged. A reused answer therefore gives exactly the verdict it gave when it was fetched: it can delay
     * noticing a change by a minute, never invent a difference. Only a well-formed answer, exactly one row for every
     * requested day as documented, is a verdict and is kept.
     *
     * @param  array<string, int>  $ours  UTC day => our provider cost
     * @return array<string, mixed>
     *
     * @throws PixelforgeError|ConnectionException
     */
    public function forPage(array $ours, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = "{$from->toDateString()}..{$to->toDateString()}";
        /** @var array{range: string, ours: array<string, int>, at: string, theirs: array<string, int>}|null $last */
        $last = Cache::get(self::LAST_ANSWER);

        if ($last === null || $last['range'] !== $range || $last['ours'] !== $ours) {
            $wait = $this->budget->reserve();

            if ($wait > 0) {
                return ['status' => 'too_often', 'retry_in' => $wait];
            }

            try {
                $rows = $this->usage($from, $to);
            } catch (PixelforgeError $exception) {
                if ($exception->httpStatus !== 429 || $exception->retryAfter === null) {
                    throw $exception;
                }

                report($exception);
                $this->budget->pauseFor($exception->retryAfter);

                return ['status' => 'too_often', 'retry_in' => $exception->retryAfter];
            }

            $dates = array_fill_keys(self::dates($from, $to), true);
            $theirs = [];
            $repeated = 0;

            foreach ($rows as [$date, $cost]) {
                if (isset($dates[$date])) {
                    $repeated += isset($theirs[$date]) ? 1 : 0;
                    $theirs[$date] = $cost;
                }
            }

            $missing = count($dates) - count($theirs);

            if ($missing > 0 || $repeated > 0) {
                return ['status' => 'incomplete', 'missing' => $missing, 'repeated' => $repeated];
            }

            $last = ['range' => $range, 'ours' => $ours, 'at' => now()->utc()->format('H:i:s'), 'theirs' => $theirs];
            Cache::put(self::LAST_ANSWER, $last, self::REUSE_SECONDS);
        }

        $days = array_reverse(self::days($ours, $last['theirs']));
        $listed = array_filter($days, fn (array $day): bool => ! $day['matches'] || $day['ours'] > 0);

        return [
            'status' => 'checked',
            'checked_at' => "{$last['at']} UTC",
            'compared' => count($days),
            'differing' => count(array_filter($days, fn (array $day): bool => ! $day['matches'])),
            // Pixelforge bills a generation when it completes, shortly before we record it: a difference can be one.
            'in_flight' => Generation::query()->whereIn('status', GenerationStatus::IN_FLIGHT)->count(),
            'days' => array_values(array_map(self::row(...), $listed)),
        ];
    }

    /** @return list<string> every UTC day of the range */
    private static function dates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * @return list<array{string, int}> [UTC day, what Pixelforge billed], one per row of the answer
     *
     * @throws PixelforgeError|ConnectionException
     */
    private function usage(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(
            fn (array $row): array => [$row['date'], Pricing::nanodollars($row['cost_usd'])],
            $this->pixelforge->usage($from->toDateString(), $to->toDateString()),
        );
    }

    /**
     * @param  array<string, int>  $ours
     * @param  array<string, int>  $theirs
     * @return list<array{date: string, ours: int, theirs: int|null, matches: bool}>
     */
    private static function days(array $ours, array $theirs): array
    {
        $dates = array_unique([...array_keys($theirs), ...array_keys($ours)]);
        sort($dates);

        return array_map(fn (string $date): array => [
            'date' => $date,
            'ours' => $ours[$date] ?? 0,
            'theirs' => $theirs[$date] ?? null,
            'matches' => ($ours[$date] ?? 0) === ($theirs[$date] ?? null),
        ], $dates);
    }

    /**
     * Exact amounts, as Pixelforge and the CLI print them: the numbers an operator compares.
     *
     * @param  array{date: string, ours: int, theirs: int|null, matches: bool}  $day
     * @return array{date: string, pixelforge: string|null, ours: string, difference: string|null, matches: bool}
     */
    private static function row(array $day): array
    {
        $difference = $day['ours'] - ($day['theirs'] ?? 0);

        return [
            'date' => $day['date'],
            'pixelforge' => $day['theirs'] === null ? null : Pricing::exactUsd($day['theirs']),
            'ours' => Pricing::exactUsd($day['ours']),
            'difference' => $day['matches'] ? null : ($difference < 0 ? '−' : '+').Pricing::exactUsd(abs($difference)),
            'matches' => $day['matches'],
        ];
    }
}
