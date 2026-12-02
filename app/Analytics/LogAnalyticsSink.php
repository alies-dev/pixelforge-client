<?php

namespace App\Analytics;

use Illuminate\Support\Facades\Log;

/** Writes analytics events as structured log lines. */
final class LogAnalyticsSink implements AnalyticsSink
{
    public function record(string $event, array $properties): void
    {
        Log::info("analytics: {$event}", $properties);
    }
}
