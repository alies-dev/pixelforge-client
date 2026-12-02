<?php

namespace App\Events;

use App\Models\Generation;
use Illuminate\Foundation\Events\Dispatchable;

/** Pixelforge's cost + markup came out above the maximum we quoted; the user paid the quote and we absorbed the gap. */
final class EstimateExceeded
{
    use Dispatchable;

    public function __construct(
        public Generation $generation,
        public int $uncappedCharge,
    ) {}
}
