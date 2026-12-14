<?php

namespace App\Generations;

use App\Credits\Credits;
use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use App\Pricing\PriceList;
use App\Pricing\Pricing;
use Brick\Math\RoundingMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Re-quotes the request, refuses a price above the one the user saw or above their balance, saves the generation
 * (which reserves its maximum until it ends) and lets it take a free slot.
 */
final readonly class CreateGeneration
{
    public function __construct(
        private PixelforgeClient $pixelforge,
        private FillPixelforgeSlots $fillSlots,
        private Credits $credits,
    ) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $params
     *
     * @throws ValidationException
     */
    public function __invoke(User $user, array $params, int $quotedMax): Generation
    {
        // May fetch pricing over HTTP: before the lock, never while holding it.
        $estimate = Pricing::estimate($this->prices(), $params['prompt'], $params['quality'], $params['size'], count($params['reference_images']));

        // Pixelforge's rates went up since the user's estimate: never store a guarantee they did not see.
        if ($estimate->max > $quotedMax) {
            throw ValidationException::withMessages(['quoted_max_n' => 'Prices changed, review the new estimate.']);
        }

        $generation = DB::transaction(function () use ($user, $params, $estimate): Generation {
            // After waiting for the lock, the balance statement needs a fresh snapshot of earlier reservations.
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

            // One submit per user at a time. Everything else that changes a balance only raises it (a purchase, a
            // failure, a charge no higher than its reservation), so only submits have to queue up.
            User::query()->lockForUpdate()->findOrFail($user->id);
            // A future submission-id lookup goes here, before a replay can be refused for its own reservation.

            // An account the cutover missed is opened before its first admission, never after work it paid for.
            Credits::open($user);
            $balance = $this->credits->balance($user);

            if (! $balance->covers($estimate->max)) {
                $max = Pricing::usd($estimate->max, RoundingMode::Ceiling);

                throw ValidationException::withMessages(['balance' => "Not enough credits: this image can cost up to {$max} and you have {$balance->availableUsd()} available."]);
            }

            // Only the request is mass-assigned; status and the price guarantee are ours to set. Saving the row
            // reserves estimate_max_n until GenerationLifecycle makes it final.
            $generation = $user->generations()->make($params);
            $generation->status = GenerationStatus::Waiting;
            $generation->estimate_min_n = $estimate->min;
            $generation->estimate_max_n = $estimate->max;
            $generation->save();

            return $generation;
        });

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
