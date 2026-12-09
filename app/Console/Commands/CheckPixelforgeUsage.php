<?php

namespace App\Console\Commands;

use App\Pricing\Pricing;
use App\Reports\UsageReconciliation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Compares our exact provider cost per UTC completion day with what Pixelforge billed this key (GET /v1/usage).
 * One deliberate, fresh request: it neither reuses the admin report's last answer nor counts toward its cap.
 */
#[Signature('pixelforge:usage-check {--days=7 : UTC days to compare, ending today}')]
#[Description('Compare our recorded Pixelforge costs with GET /v1/usage, day by day')]
final class CheckPixelforgeUsage extends Command
{
    public function handle(UsageReconciliation $reconciliation): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 92]]);

        if ($days === false) {
            $this->error('--days must be between 1 and 92.');

            return self::INVALID;
        }

        $to = now()->utc()->startOfDay();
        $from = $to->subDays($days - 1);
        $rows = [];
        $differences = 0;

        foreach ($reconciliation->compare($from, $to) as $day) {
            $differences += $day['matches'] ? 0 : 1;
            $rows[] = [
                $day['date'],
                $day['theirs'] === null ? '(not reported)' : Pricing::exactUsd($day['theirs']),
                Pricing::exactUsd($day['ours']),
                $day['matches'] ? 'MATCH' : 'DIFF',
            ];
        }

        $this->table(['UTC day', 'Pixelforge', 'Ours', ''], $rows);

        if ($differences > 0) {
            $this->error("{$differences} day(s) differ.");

            return self::FAILURE;
        }

        $this->info('Every day matches to the nanodollar.');

        return self::SUCCESS;
    }
}
