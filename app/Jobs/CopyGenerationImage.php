<?php

namespace App\Jobs;

use App\Models\Generation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Keeps our own copy of a succeeded generation's PNG, because Pixelforge's signed URL expires after 24 hours. */
final class CopyGenerationImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $generationId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation === null || $generation->image_path !== null || $generation->image_url === null || $generation->image_url_expires_at?->isPast()) {
            return;
        }

        $png = Http::timeout(30)->get($generation->image_url)->throw()->body();
        $path = "generations/{$generation->id}.png";

        if (! Storage::put($path, $png)) {
            throw new RuntimeException("Could not store {$path}.");
        }

        Generation::query()->whereKey($generation->id)->whereNull('image_path')->update(['image_path' => $path]);
    }
}
