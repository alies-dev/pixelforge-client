<?php

namespace App\Http\Controllers;

use App\Enums\GenerationStatus;
use App\Generations\GenerationLifecycle;
use App\Models\Generation;
use App\Pixelforge\PixelforgeGeneration;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Records each signed Pixelforge event once and applies it synchronously, so a 2xx means the change is committed. */
final class PixelforgeWebhookController
{
    public function __invoke(Request $request, GenerationLifecycle $lifecycle): Response
    {
        /** @var array<array-key, mixed> $event */
        $event = $request->json()->all();
        $type = Arr::string($event, 'type');
        $attempt = $request->headers->get('Pixelforge-Delivery-Attempt');
        $snapshot = str_starts_with($type, 'generation.') ? $this->snapshot($event) : null;
        $generation = $snapshot === null ? null : Generation::findForSnapshot($snapshot);

        Log::info('Pixelforge webhook', ['event_id' => Arr::get($event, 'id'), 'type' => $type, 'attempt' => $attempt]);

        if ($snapshot !== null && $generation === null) {
            Log::warning('Pixelforge webhook for a generation we do not have', ['provider_id' => $snapshot->id]);
        }

        // One transaction: if applying fails, the event is forgotten too, so Pixelforge's redelivery is processed.
        DB::transaction(function () use ($event, $type, $attempt, $request, $snapshot, $generation, $lifecycle): void {
            $isFirstDelivery = DB::table('webhook_events')->insertOrIgnore([
                'id' => Arr::string($event, 'id'),
                'type' => $type,
                'generation_id' => $generation?->id,
                'delivery_attempt' => ctype_digit((string) $attempt) ? (int) $attempt : null,
                'payload' => $request->getContent(),
                'received_at' => now(),
            ]) === 1;

            if ($isFirstDelivery && $snapshot !== null && $generation !== null) {
                $lifecycle->apply($generation, $snapshot);
            }
        });

        return response()->noContent();
    }

    /** @param  array<array-key, mixed>  $event */
    private function snapshot(array $event): ?PixelforgeGeneration
    {
        $data = Arr::array($event, 'data.object');
        $status = Arr::string($data, 'status');

        if (GenerationStatus::tryFrom($status) === null) {
            Log::warning('Ignoring undocumented Pixelforge status', ['event_id' => Arr::get($event, 'id'), 'status' => $status]);

            return null;
        }

        return PixelforgeGeneration::fromArray($data);
    }
}
