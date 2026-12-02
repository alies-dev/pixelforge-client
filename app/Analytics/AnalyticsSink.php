<?php

namespace App\Analytics;

/** Where product analytics events go. Postgres stays the money source of truth; a ClickHouse sink can replace the log one. */
interface AnalyticsSink
{
    /** @param  array<string, scalar|null>  $properties */
    public function record(string $event, array $properties): void;
}
