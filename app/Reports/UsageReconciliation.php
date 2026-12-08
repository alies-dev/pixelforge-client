<?php

namespace App\Reports;

use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use App\Pricing\Pricing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;

/** Compares our provider cost per UTC day with what Pixelforge billed (GET /v1/usage), to the nanodollar. */
final readonly class UsageReconciliation
{
    public function __construct(private PixelforgeClient $pixelforge) {}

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
        $theirs = $this->usage($from, $to);

        return self::days(SpendReport::between($from, $to)->providerCostByDay(), $theirs);
    }

    /**
     * @return array<string, int> UTC day => what Pixelforge billed
     *
     * @throws PixelforgeError|ConnectionException
     */
    private function usage(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(Pricing::nanodollars(...), $this->pixelforge->usage($from->toDateString(), $to->toDateString()));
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
}
