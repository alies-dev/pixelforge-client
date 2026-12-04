<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Generations\FailureReason;
use App\Models\Generation;
use App\Pricing\Pricing;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A history card: status and display-ready money strings, so the browser does no money math.
 *
 * @mixin Generation
 */
final class GenerationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,
            'status' => $this->status->value,
            'error_message' => $this->error_message,
            'failure' => $this->status === GenerationStatus::Failed ? $this->failure() : null,
            'estimate' => [
                'min' => Pricing::usd($this->estimate_min_n, RoundingMode::Floor),
                'max' => Pricing::usd($this->estimate_max_n, RoundingMode::Ceiling),
                'min_exact' => '$'.Pricing::exactUsd($this->estimate_min_n),
                'max_exact' => '$'.Pricing::exactUsd($this->estimate_max_n),
            ],
            'charge' => $this->charge_n === null || $this->provider_cost_n === null ? null : [
                'amount' => Pricing::approximateUsd($this->charge_n),
                'exact' => '$'.Pricing::exactUsd($this->charge_n),
                'capped' => Pricing::withMarkup($this->provider_cost_n) > $this->charge_n,
            ],
            // A stable URL of ours, so polling never reloads the image; it redirects to wherever the PNG is now.
            'image_url' => $this->hasImage() ? route('generations.image', $this->resource) : null,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            // When it got a Pixelforge slot: the card measures "taking longer than usual" from here.
            'claimed_at' => $this->claimed_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array{action: string, resets_at: string|null} */
    private function failure(): array
    {
        $action = FailureReason::action($this->error_code ?? 'unknown');

        if ($action !== FailureReason::WAIT) {
            return ['action' => $action, 'resets_at' => null];
        }

        // Pixelforge's daily quota is per UTC day.
        $resetsAt = ($this->completed_at ?? now())->utc()->addDay()->startOfDay();

        // Once that day is over the limit no longer explains this failure, so the card offers a fresh try instead.
        return $resetsAt->isFuture()
            ? ['action' => $action, 'resets_at' => $resetsAt->toIso8601ZuluString()]
            : ['action' => FailureReason::RETRY, 'resets_at' => null];
    }

    private function hasImage(): bool
    {
        return $this->status === GenerationStatus::Succeeded
            && ($this->image_path !== null || $this->image_url_expires_at?->isFuture() === true);
    }
}
