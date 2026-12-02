<?php

namespace App\Generations;

use App\Enums\GenerationStatus;
use App\Events\EstimateExceeded;
use App\Events\GenerationStatusChanged;
use App\Jobs\CopyGenerationImage;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Pixelforge\PixelforgeGeneration;
use App\Pricing\Pricing;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/** Applies provider snapshots and local failures under a row lock, charging exactly once. */
final readonly class GenerationLifecycle
{
    /** Rejections that identical parameters always get, so an earlier attempt whose response was lost got them too. */
    private const array REPEATABLE_REJECTIONS = ['content_policy_violation', 'validation_failed'];

    public function __construct(private FillPixelforgeSlots $fillSlots) {}

    /** Applies what Pixelforge says (POST response, poll or webhook). Repeated and out-of-order snapshots are no-ops. */
    public function apply(Generation $generation, PixelforgeGeneration $snapshot): void
    {
        $this->transition($generation, function (Generation $locked) use ($snapshot): void {
            if ($locked->provider_id !== null && $locked->provider_id !== $snapshot->id) {
                throw new LogicException("Generation {$locked->id} is {$locked->provider_id} at Pixelforge, not {$snapshot->id}.");
            }

            $locked->provider_id = $snapshot->id;

            if (! $locked->status->canMoveTo($snapshot->status)) {
                if ($locked->status->isFinal() && $snapshot->status->isFinal() && $locked->status !== $snapshot->status) {
                    Log::error('Pixelforge reports a different final status than ours', [
                        'generation_id' => $locked->id,
                        'ours' => $locked->status->value,
                        'pixelforge' => $snapshot->status->value,
                    ]);
                }

                return;
            }

            $locked->status = $snapshot->status;
            $locked->started_at = $snapshot->startedAt;
            $locked->completed_at = $snapshot->completedAt;

            if ($snapshot->status === GenerationStatus::Failed) {
                $locked->error_code = $snapshot->errorCode;
                $locked->error_message = FailureReason::message($snapshot->errorCode ?? 'unknown');
            }

            if ($snapshot->status === GenerationStatus::Succeeded && $snapshot->usage !== null) {
                $locked->usage = $snapshot->usage;
                $locked->rates = $snapshot->rates;
                $locked->provider_cost_n = Pricing::providerCost($snapshot->rates, $snapshot->usage);
                $locked->charge_n = Pricing::charge($locked->provider_cost_n, $locked->estimate_max_n);
                $locked->image_url = $snapshot->imageUrl;
                $locked->image_url_expires_at = $snapshot->imageUrlExpiresAt;
            }
        });
    }

    /**
     * Pixelforge answered this attempt's POST with a definitive rejection, so this attempt created nothing. That is
     * proof only if no earlier POST may exist, or if the earlier one must have got the same rejection.
     */
    public function reject(Generation $generation, string $code, bool $earlierPostMayExist): void
    {
        $this->transition($generation, function (Generation $locked) use ($code, $earlierPostMayExist): void {
            if (! in_array($locked->status, [GenerationStatus::Waiting, GenerationStatus::Submitting], true)) {
                return;
            }

            if ($earlierPostMayExist && ! in_array($code, self::REPEATABLE_REJECTIONS, true)) {
                // 409 under our own key can only be a bug; the rest (401, daily limit) resolve once resent later.
                Log::log($code === 'idempotency_key_reused' ? 'error' : 'warning', 'Pixelforge rejected a resend of a generation it may already have; keeping it', [
                    'generation_id' => $locked->id,
                    'code' => $code,
                ]);

                return;
            }

            $this->fail($locked, $code);
        });
    }

    /** Give up after the deadline, unless an attempted POST might have created the generation. */
    public function abandon(Generation $generation): void
    {
        $this->transition($generation, function (Generation $locked): void {
            if (in_array($locked->status, [GenerationStatus::Waiting, GenerationStatus::Submitting], true) && ! $locked->post_may_exist) {
                $this->fail($locked, 'provider_busy');
            }
        });
    }

    private function fail(Generation $locked, string $code): void
    {
        $locked->status = GenerationStatus::Failed;
        $locked->post_may_exist = false;
        $locked->error_code = $code;
        $locked->error_message = FailureReason::message($code);
        $locked->completed_at = now();
    }

    /** @param  Closure(Generation): void  $change */
    private function transition(Generation $generation, Closure $change): void
    {
        DB::transaction(function () use ($generation, $change): void {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);
            $before = $locked->status;

            $change($locked);
            $locked->save();

            if ($before === $locked->status) {
                return;
            }

            if ($locked->status === GenerationStatus::Succeeded) {
                $locked->ledgerEntries()->create([
                    'user_id' => $locked->user_id,
                    'type' => LedgerEntry::CHARGE,
                    'amount_n' => -$locked->charge_n,
                ]);
            }

            // After the outermost commit (a webhook wraps this in its own transaction), never for a rolled-back change.
            DB::afterCommit(fn () => $this->afterTransition($locked, $before));
        });
    }

    private function afterTransition(Generation $generation, GenerationStatus $from): void
    {
        GenerationStatusChanged::dispatch($generation, $from);

        if ($generation->status === GenerationStatus::Succeeded) {
            $uncapped = Pricing::withMarkup((int) $generation->provider_cost_n);

            if ($uncapped > $generation->charge_n) {
                EstimateExceeded::dispatch($generation, $uncapped);
            }

            CopyGenerationImage::dispatch($generation->id);
        }

        if ($generation->status->isFinal()) {
            ($this->fillSlots)();
        }
    }
}
