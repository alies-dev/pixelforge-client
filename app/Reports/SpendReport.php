<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** What users were charged and what Pixelforge charged us, per UTC completion day and user, with every total. */
final readonly class SpendReport
{
    /** Generations of deleted accounts keep their money and lose their user (nullOnDelete); user ids start at 1. */
    private const int DELETED_USERS = 0;

    /** @param  array<string, array<int, SpendTotals>>  $days  UTC day, newest first => user id => totals */
    private function __construct(private array $days) {}

    /**
     * Succeeded generations from $from to $to, both whole UTC days. The day is Pixelforge's completed_at, the day
     * GET /v1/usage bills on, so the page and the usage check share one day basis.
     */
    public static function between(CarbonImmutable $from, CarbonImmutable $to): self
    {
        /** @var list<object{day: string, user_id: int|null, generations: int, charged_n: int, provider_cost_n: int}> $rows */
        $rows = DB::table('generations')
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $from->startOfDay())
            ->where('completed_at', '<', $to->addDay()->startOfDay())
            // ::bigint because SUM(bigint) is numeric in Postgres, which reaches PHP as a string.
            ->selectRaw('completed_at::date::text AS day, user_id, COUNT(*) AS generations, SUM(charge_n)::bigint AS charged_n, SUM(provider_cost_n)::bigint AS provider_cost_n')
            ->groupBy('day', 'user_id')
            ->get()
            ->all();

        $days = [];

        foreach ($rows as $row) {
            $user = $row->user_id ?? self::DELETED_USERS;
            $days[$row->day][$user] = ($days[$row->day][$user] ?? new SpendTotals)
                ->plus(new SpendTotals($row->generations, $row->charged_n, $row->provider_cost_n));
        }

        krsort($days);

        return new self($days);
    }

    /** @return array<string, int> UTC day, oldest first => our provider cost */
    public function providerCostByDay(): array
    {
        $costs = array_map(fn (array $users): int => self::sum($users)->providerCostN, $this->days);
        ksort($costs);

        return $costs;
    }

    /**
     * Display rows for the page. Users are named by name and id only: the report never shows an email.
     *
     * @return array{days: list<array{date: string, total: array<string, mixed>, users: list<array<string, mixed>>}>, users: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function toArray(): array
    {
        $byUser = [];

        foreach ($this->days as $users) {
            foreach ($users as $id => $totals) {
                $byUser[$id] = ($byUser[$id] ?? new SpendTotals)->plus($totals);
            }
        }

        /** @var array<int, string> $names */
        $names = User::query()->whereKey(array_keys($byUser))->pluck('name', 'id')->all();
        $days = [];

        foreach ($this->days as $date => $users) {
            $days[] = ['date' => $date, 'total' => self::sum($users)->toArray(), 'users' => self::rows($users, $names)];
        }

        return ['days' => $days, 'users' => self::rows($byUser, $names), 'total' => self::sum($byUser)->toArray()];
    }

    /** @param  array<int, SpendTotals>  $totals */
    private static function sum(array $totals): SpendTotals
    {
        return array_reduce($totals, fn (SpendTotals $sum, SpendTotals $next): SpendTotals => $sum->plus($next), new SpendTotals);
    }

    /**
     * One row per user, by name, with all deleted accounts as one last row.
     *
     * @param  array<int, SpendTotals>  $byUser
     * @param  array<int, string>  $names
     * @return list<array<string, mixed>>
     */
    private static function rows(array $byUser, array $names): array
    {
        $order = fn (int $id): array => [$id === self::DELETED_USERS, $names[$id] ?? '', $id];
        uksort($byUser, fn (int $a, int $b): int => $order($a) <=> $order($b));
        $rows = [];

        foreach ($byUser as $id => $totals) {
            $rows[] = [
                'user' => $id === self::DELETED_USERS ? null : ['id' => $id, 'name' => $names[$id] ?? ''],
                ...$totals->toArray(),
            ];
        }

        return $rows;
    }
}
