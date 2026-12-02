<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Generations\FillPixelforgeSlots;
use App\Generations\GenerationLifecycle;
use App\Jobs\CopyGenerationImage;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Every minute: finishes what webhooks missed, resends submissions whose job died, retries image copies, refills slots. */
#[Signature('pixelforge:reconcile')]
#[Description('Poll Pixelforge for generations whose webhooks are late and resume stuck submissions')]
final class ReconcileGenerations extends Command
{
    public function handle(PixelforgeClient $pixelforge, GenerationLifecycle $lifecycle, FillPixelforgeSlots $fillSlots): void
    {
        // At most 3 rows (the slot limit), so at most 3 of the 60 requests per minute.
        Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->where('updated_at', '<', now()->subMinutes(2))
            ->each(function (Generation $generation) use ($pixelforge, $lifecycle): void {
                try {
                    Log::info('Polling Pixelforge for a generation without recent webhooks', ['generation_id' => $generation->id]);
                    $lifecycle->apply($generation, $pixelforge->find((string) $generation->provider_id));
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        // Older than SubmitGeneration's 10-minute deadline, so its job is gone. Same Idempotency-Key: no duplicate.
        Generation::query()
            ->where('status', GenerationStatus::Submitting)
            ->where('updated_at', '<', now()->subMinutes(15))
            ->each(function (Generation $generation): void {
                $generation->touch();
                SubmitGeneration::dispatch($generation->id);
            });

        // A revoked key, the daily quota after a lost response, or a replay that cannot be applied holds a slot
        // until someone looks: say so loudly.
        $stuck = Generation::query()
            ->where('status', GenerationStatus::Submitting)
            ->where('claimed_at', '<', now()->subHour())
            ->pluck('id');

        if ($stuck->isNotEmpty()) {
            Log::warning('Generations still submitting an hour after they got a slot', ['generation_ids' => $stuck->all()]);
        }

        // The copy job gave up (or never ran) while Pixelforge's URL is still valid.
        Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->whereNull('image_path')
            ->where('image_url_expires_at', '>', now())
            ->where('updated_at', '<', now()->subMinutes(10))
            ->each(function (Generation $generation): void {
                $generation->touch();
                CopyGenerationImage::dispatch($generation->id);
            });

        $fillSlots();
    }
}
