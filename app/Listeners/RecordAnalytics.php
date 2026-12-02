<?php

namespace App\Listeners;

use App\Analytics\AnalyticsSink;
use App\Events\EstimateExceeded;
use App\Events\GenerationStatusChanged;
use Illuminate\Support\Facades\Log;

/** Turns domain events into analytics events. */
final readonly class RecordAnalytics
{
    public function __construct(private AnalyticsSink $sink) {}

    public function handleStatusChanged(GenerationStatusChanged $event): void
    {
        $generation = $event->generation;

        $this->sink->record('generation_status_changed', [
            'generation_id' => $generation->id,
            'user_id' => $generation->user_id,
            'from' => $event->from?->value,
            'to' => $generation->status->value,
            'quality' => $generation->quality,
            'size' => $generation->size,
            'reference_images' => count($generation->reference_images),
            'estimate_max_n' => $generation->estimate_max_n,
            'provider_cost_n' => $generation->provider_cost_n,
            'charge_n' => $generation->charge_n,
            'error_code' => $generation->error_code,
        ]);
    }

    public function handleEstimateExceeded(EstimateExceeded $event): void
    {
        $properties = [
            'generation_id' => $event->generation->id,
            'estimate_max_n' => $event->generation->estimate_max_n,
            'uncapped_charge_n' => $event->uncappedCharge,
        ];

        Log::warning('Actual cost exceeded the quoted maximum; charge capped', $properties);
        $this->sink->record('estimate_exceeded', $properties);
    }
}
