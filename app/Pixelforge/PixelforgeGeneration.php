<?php

namespace App\Pixelforge;

use App\Enums\GenerationStatus;
use App\Pricing\Pricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/** A Pixelforge generation object as it was at one moment (POST response, GET, or webhook data.object). */
final readonly class PixelforgeGeneration
{
    /**
     * @param  array<string, int>|null  $usage  token type => count, set once succeeded
     * @param  array<string, string>  $rates  token type => USD per 1M tokens, fixed at creation
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public ?string $localId,
        public ?array $usage,
        public array $rates,
        public ?string $errorCode,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
    ) {}

    /** @param  array<array-key, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $status = GenerationStatus::from(Arr::string($data, 'status'));
        $usage = Arr::get($data, 'usage');

        if ($status === GenerationStatus::Succeeded && ! is_array($usage)) {
            throw new InvalidArgumentException('A succeeded generation must report usage.');
        }

        $localId = Arr::get($data, 'metadata.generation_id');

        return new self(
            id: Arr::string($data, 'id'),
            status: $status,
            localId: is_string($localId) ? $localId : null,
            usage: is_array($usage) ? self::typed($usage, Arr::integer(...)) : null,
            rates: self::typed(Arr::array($data, 'rates'), Arr::string(...)),
            errorCode: self::nullableString($data, 'error.code'),
            imageUrl: self::nullableString($data, 'image_url'),
            imageUrlExpiresAt: self::nullableDate($data, 'image_url_expires_at'),
            startedAt: self::nullableDate($data, 'started_at'),
            completedAt: self::nullableDate($data, 'completed_at'),
        );
    }

    /**
     * @template T
     *
     * @param  array<array-key, mixed>  $values
     * @param  callable(array<array-key, mixed>, string): T  $get
     * @return array<string, T>
     */
    private static function typed(array $values, callable $get): array
    {
        return array_combine(Pricing::TOKEN_TYPES, array_map(fn (string $type) => $get($values, $type), Pricing::TOKEN_TYPES));
    }

    /** @param  array<array-key, mixed>  $data */
    private static function nullableString(array $data, string $key): ?string
    {
        return Arr::get($data, $key) === null ? null : Arr::string($data, $key);
    }

    /** @param  array<array-key, mixed>  $data */
    private static function nullableDate(array $data, string $key): ?CarbonImmutable
    {
        $value = self::nullableString($data, $key);

        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }
}
