<?php

namespace App\Http\Controllers;

use App\Credits\Credits;
use App\Generations\CreateGeneration;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use App\Pricing\Pricing;
use Brick\Math\RoundingMode;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** The generations page: history, live estimate, submitting, and the user's images. */
final class GenerationController
{
    private const int HISTORY_SIZE = 50;

    public function index(Request $request, Credits $credits, #[CurrentUser] User $user): Response
    {
        return Inertia::render('generations/Index', [
            'generations' => fn (): array => GenerationResource::collection(
                $user->generations()->latest()->limit(self::HISTORY_SIZE)->get(),
            )->resolve($request),
            'historySize' => self::HISTORY_SIZE,
            'balance' => fn (): array => $credits->balance($user)->toArray(),
            'creditPacks' => fn (): array => array_map(fn (int $amount): array => [
                'amount_n' => (string) $amount,
                'label' => Pricing::usd($amount, RoundingMode::Unnecessary),
            ], Credits::PACKS),
        ]);
    }

    /** Quotes the request and checks affordability without reserving any credit. */
    public function estimate(StoreGenerationRequest $request, PixelforgeClient $pixelforge, Credits $credits, #[CurrentUser] User $user): JsonResponse
    {
        $params = $request->generation();

        try {
            $prices = $pixelforge->pricing();
        } catch (ConnectionException|PixelforgeError $exception) {
            report($exception);

            return response()->json(['message' => 'Pricing is unavailable right now. Try again in a moment.'], 503);
        }

        $estimate = Pricing::estimate($prices, $params['prompt'], $params['quality'], $params['size'], count($params['reference_images']));
        $balance = $credits->balance($user);

        return response()->json([
            ...$estimate->toArray(),
            'affordable' => $balance->covers($estimate->max),
            'available' => $balance->toArray()['available'],
            'needed' => $balance->shortfall($estimate->max),
            // What was priced, as validated (blank reference rows dropped): the page labels the lines with this, never
            // with options picked after the request left.
            'quoted_for' => [
                'size' => $params['size'],
                'quality' => $params['quality'],
                'reference_images' => count($params['reference_images']),
            ],
        ]);
    }

    public function store(StoreGenerationRequest $request, CreateGeneration $createGeneration, #[CurrentUser] User $user): RedirectResponse
    {
        $generation = $createGeneration($user, $request->generation(), $request->integer('quoted_max_n'));
        Inertia::flash('generation_id', $generation->id);

        return to_route('generations.index');
    }

    /** A stable, authorized image URL: redirects to our copy, or to Pixelforge's URL until the copy exists. */
    public function image(Generation $generation, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($generation->user_id === $user->id, 404);

        $url = match (true) {
            $generation->image_path !== null => Storage::temporaryUrl($generation->image_path, now()->addMinutes(10)),
            $generation->image_url !== null && $generation->image_url_expires_at?->isFuture() === true => $generation->image_url,
            default => abort(404),
        };

        return redirect()->away($url)->header('Cache-Control', 'private, no-store');
    }
}
