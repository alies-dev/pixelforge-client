<?php

namespace App\Generations;

use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use App\Pricing\PriceList;
use App\Pricing\Pricing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;

/** Re-quotes the request, refuses a price above the one the user saw, saves the generation and lets it take a free slot. */
final readonly class CreateGeneration
{
    public function __construct(
        private PixelforgeClient $pixelforge,
        private FillPixelforgeSlots $fillSlots,
    ) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $params
     *
     * @throws ValidationException
     */
    public function __invoke(User $user, array $params, int $quotedMax): Generation
    {
        $estimate = Pricing::estimate($this->prices(), $params['prompt'], $params['quality'], $params['size'], count($params['reference_images']));

        // Pixelforge's rates went up since the user's estimate: never store a guarantee they did not see.
        if ($estimate->max > $quotedMax) {
            throw ValidationException::withMessages(['quoted_max_n' => 'Prices changed, review the new estimate.']);
        }

        // Only the request is mass-assigned; status and the price guarantee are ours to set.
        $generation = $user->generations()->make($params);
        $generation->status = GenerationStatus::Waiting;
        $generation->estimate_min_n = $estimate->min;
        $generation->estimate_max_n = $estimate->max;
        $generation->save();

        GenerationStatusChanged::dispatch($generation, null);
        ($this->fillSlots)();

        return $generation;
    }

    /** @throws ValidationException */
    private function prices(): PriceList
    {
        try {
            return $this->pixelforge->pricing();
        } catch (ConnectionException|PixelforgeError $exception) {
            report($exception);

            throw ValidationException::withMessages(['quoted_max_n' => 'Pricing is unavailable right now. Try again in a moment.']);
        }
    }
}
