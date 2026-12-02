<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Pixelforge\PixelforgeClient;
use App\Pricing\Pricing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Compares our exact provider cost per UTC completion day with what Pixelforge billed this key (GET /v1/usage). */
#[Signature('pixelforge:usage-check {--days=7 : UTC days to compare, ending today}')]
#[Description('Compare our recorded Pixelforge costs with GET /v1/usage, day by day')]
final class CheckPixelforgeUsage extends Command
{
    public function handle(PixelforgeClient $pixelforge): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 92]]);

        if ($days === false) {
            $this->error('--days must be between 1 and 92.');

            return self::INVALID;
        }

        $end = now()->utc();
        $start = $end->subDays($days - 1);
        $theirs = $pixelforge->usage($start->toDateString(), $end->toDateString());

        /** @var array<string, int> $ours */
        $ours = DB::table('generations')
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $start->startOfDay())
            ->selectRaw('completed_at::date::text AS day, SUM(provider_cost_n)::bigint AS cost')
            ->groupBy('day')
            ->pluck('cost', 'day')
            ->all();

        $rows = [];
        $differences = 0;

        foreach (array_unique([...array_keys($theirs), ...array_keys($ours)]) as $day) {
            $oursUsd = Pricing::exactUsd($ours[$day] ?? 0);
            $theirsUsd = $theirs[$day] ?? '(not reported)';
            $matches = $oursUsd === $theirsUsd;
            $differences += $matches ? 0 : 1;
            $rows[] = [$day, $theirsUsd, $oursUsd, $matches ? 'MATCH' : 'DIFF'];
        }

        sort($rows);
        $this->table(['UTC day', 'Pixelforge', 'Ours', ''], $rows);

        if ($differences > 0) {
            $this->error("{$differences} day(s) differ.");

            return self::FAILURE;
        }

        $this->info('Every day matches to the nanodollar.');

        return self::SUCCESS;
    }
}
