<?php

namespace App\Pixelforge;

use App\Models\Generation;
use App\Pricing\PriceList;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/** The only class that talks to the Pixelforge HTTP API. */
final readonly class PixelforgeClient
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
    ) {}

    /**
     * Creates the generation, or returns it as it is now when it already exists: the Idempotency-Key is our id,
     * so resending after a lost response cannot create a second one.
     *
     * @throws PixelforgeError|ConnectionException
     */
    public function create(Generation $generation): PixelforgeGeneration
    {
        $response = $this->request()
            ->withHeader('Idempotency-Key', $generation->id)
            ->post('generations', [
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images,
                'metadata' => ['generation_id' => $generation->id],
            ]);

        return PixelforgeGeneration::fromArray($this->json($response));
    }

    /** @throws PixelforgeError|ConnectionException */
    public function find(string $providerId): PixelforgeGeneration
    {
        return PixelforgeGeneration::fromArray($this->json($this->request()->get("generations/{$providerId}")));
    }

    /**
     * Cached for 10 minutes; the raw array is cached because config/cache.php disallows unserializing objects.
     *
     * @throws PixelforgeError|ConnectionException
     */
    public function pricing(): PriceList
    {
        /** @var array<array-key, mixed> $json */
        $json = Cache::remember('pixelforge.pricing', now()->addMinutes(10), fn (): array => $this->json($this->request(authenticated: false)->get('pricing')));

        return new PriceList($json);
    }

    /**
     * What Pixelforge billed this key per UTC completion day, one entry per row of the answer and in its order, with
     * the exact USD string such as "0.110747500". Rows are kept as sent, so a caller can notice a repeated day.
     *
     * @return list<array{date: string, cost_usd: string}>
     *
     * @throws PixelforgeError|ConnectionException
     */
    public function usage(string $startDate, string $endDate): array
    {
        $json = $this->json($this->request()->get('usage', ['start_date' => $startDate, 'end_date' => $endDate]));

        return array_values(array_map(fn (mixed $day): array => [
            'date' => Arr::string(Arr::wrap($day), 'date'),
            'cost_usd' => Arr::string(Arr::wrap($day), 'cost_usd'),
        ], Arr::array($json, 'data')));
    }

    private function request(bool $authenticated = true): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15);

        return $authenticated ? $request->withToken($this->apiKey) : $request;
    }

    /** @return array<array-key, mixed> */
    private function json(Response $response): array
    {
        if (! $response->successful()) {
            throw PixelforgeError::fromResponse($response);
        }

        $json = $response->json();

        return is_array($json) ? $json : throw new UnexpectedValueException('Pixelforge returned a non-JSON body.');
    }
}
