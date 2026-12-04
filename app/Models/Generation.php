<?php

namespace App\Models;

use App\Enums\GenerationStatus;
use App\Pixelforge\PixelforgeGeneration;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One image a user asked for; mirrors exactly one Pixelforge generation.
 *
 * @property string $id
 * @property int|null $user_id
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property list<string> $reference_images
 * @property GenerationStatus $status
 * @property CarbonImmutable|null $claimed_at
 * @property int $estimate_min_n
 * @property int $estimate_max_n
 * @property string|null $provider_id
 * @property bool $post_may_exist set before every POST; cleared only when Pixelforge proves no POST created anything
 * @property array<string, int>|null $usage
 * @property array<string, string>|null $rates
 * @property int|null $provider_cost_n
 * @property int|null $charge_n
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property string|null $image_path
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['prompt', 'size', 'quality', 'reference_images'])]
final class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'reference_images' => 'array',
            'usage' => 'array',
            'rates' => 'array',
            'post_may_exist' => 'boolean',
            'estimate_min_n' => 'integer',
            'estimate_max_n' => 'integer',
            'provider_cost_n' => 'integer',
            'charge_n' => 'integer',
            'image_url_expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * The local generation a Pixelforge generation belongs to: by our id in metadata (works before the POST
     * returned), else by Pixelforge's id. Other clients on the same account put other ids in metadata.
     */
    public static function findForSnapshot(PixelforgeGeneration $snapshot): ?self
    {
        return self::query()
            ->when(
                Str::isUuid($snapshot->localId),
                fn ($query) => $query->whereKey($snapshot->localId),
                fn ($query) => $query->where('provider_id', $snapshot->id),
            )
            ->first();
    }
}
