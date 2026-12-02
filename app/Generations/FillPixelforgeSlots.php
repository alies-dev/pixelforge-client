<?php

namespace App\Generations;

use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Hands Pixelforge's account-wide concurrent slots (3) to the oldest waiting generations, across all users and workers. */
final class FillPixelforgeSlots
{
    /** Arbitrary constant: every slot claim in every process serializes on this Postgres advisory lock. */
    private const int LOCK = 7_303_001;

    /** @return Collection<int, string> ids that were given a slot */
    public function __invoke(): Collection
    {
        return DB::transaction(function (): Collection {
            // Transaction-scoped, so it is released on commit and works behind a transaction-mode pooler.
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);

            $free = Config::integer('services.pixelforge.concurrency') - Generation::query()
                ->whereIn('status', GenerationStatus::IN_FLIGHT)
                ->count();

            $claimed = Generation::query()
                ->where('status', GenerationStatus::Waiting)
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(max($free, 0))
                ->lockForUpdate()
                ->get();

            $ids = $claimed->modelKeys();
            $claimedAt = now();
            Generation::query()->whereKey($ids)->update(['status' => GenerationStatus::Submitting, 'claimed_at' => $claimedAt, 'updated_at' => $claimedAt]);

            DB::afterCommit(function () use ($claimed, $claimedAt): void {
                // Every job first: a throwing listener must not leave a claimed slot without a sender.
                $claimed->each(fn (Generation $generation) => SubmitGeneration::dispatch($generation->id));

                foreach ($claimed as $generation) {
                    $generation->status = GenerationStatus::Submitting;
                    $generation->claimed_at = $claimedAt;
                    $generation->updated_at = $claimedAt;
                    GenerationStatusChanged::dispatch($generation, GenerationStatus::Waiting);
                }
            });

            return collect($ids);
        });
    }
}
