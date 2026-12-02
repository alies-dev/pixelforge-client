<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Generations\GenerationLifecycle;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends one generation (which already holds a slot) to Pixelforge, waiting out limits until a deadline. */
final class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public function __construct(public string $generationId) {}

    /** Decision 6: retries are capped. Waiting for a local slot happens before this job exists, so it doesn't count. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    /** @return list<int> seconds before retrying after an unknown outcome */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        // A rejection must not undo a concurrent attempt's marker. Expire after the worker timeout.
        return [(new WithoutOverlapping($this->generationId))->releaseAfter(15)->expireAfter(60)];
    }

    public function handle(PixelforgeClient $pixelforge, GenerationLifecycle $lifecycle): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation === null || $generation->status !== GenerationStatus::Submitting) {
            return; // a webhook, a poll or another job got there first
        }

        // Write-ahead: from here on Pixelforge may have it, even if the worker dies or a 202 cannot be saved.
        // If abandonment won, the update matches no row and nothing is sent.
        $earlierPostMayExist = $generation->post_may_exist;
        $submitting = Generation::query()->whereKey($generation->id)->where('status', GenerationStatus::Submitting);

        if ($submitting->update(['post_may_exist' => true]) !== 1) {
            return;
        }

        try {
            $snapshot = $pixelforge->create($generation);
        } catch (PixelforgeError $error) {
            $temporary = $error->isTemporary();
            if (! $temporary && ! $error->isRejection()) {
                throw $error;
            }

            if (! $temporary) {
                $lifecycle->reject($generation, $error->errorCode, $earlierPostMayExist);

                return;
            }

            // This attempt created nothing, so the flag goes back to what earlier attempts left.
            if (! $earlierPostMayExist) {
                $submitting->update(['post_may_exist' => false]);
            }

            $delay = max($error->retryAfter ?? 1, min(60, 2 ** min(6, $this->attempts())));
            Log::info('Pixelforge is busy; retrying the submission', ['generation_id' => $generation->id, 'code' => $error->errorCode, 'delay' => $delay]);
            $this->release($delay);

            return;
        }

        $lifecycle->apply($generation, $snapshot);
    }

    /** Runs once the deadline passed: give up unless Pixelforge may have it; then the reconciler keeps resending. */
    public function failed(?Throwable $exception): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation !== null) {
            app(GenerationLifecycle::class)->abandon($generation);
        }
    }
}
