<?php

namespace Database\Factories;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Generation>
 */
final class GenerationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'status' => GenerationStatus::Waiting,
            'estimate_min_n' => 300_000_000,
            'estimate_max_n' => 467_343_750,
        ];
    }

    public function submitting(): static
    {
        return $this->state(fn (): array => ['status' => GenerationStatus::Submitting, 'claimed_at' => now()]);
    }

    public function processing(string $providerId = 'gen_01TEST'): static
    {
        return $this->state(['status' => GenerationStatus::Processing, 'provider_id' => $providerId]);
    }

    /** The worked example's usage at its rates: 366 225 000 n$, charged 457 781 250 n$. */
    public function succeeded(): static
    {
        return $this->state(fn (): array => [
            'status' => GenerationStatus::Succeeded,
            'provider_id' => 'gen_'.fake()->unique()->bothify('########'),
            'usage' => ['input_text_tokens' => 115, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 8000],
            'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
            'provider_cost_n' => 366_225_000,
            'charge_n' => 457_781_250,
            'image_url' => 'https://pixelforge.promptedit.dev/images/gen.png?signature=x',
            'image_url_expires_at' => now()->addDay(),
            'started_at' => now()->subSeconds(20),
            'completed_at' => now(),
        ]);
    }

    public function failed(string $code = 'generation_failed', string $message = "Pixelforge couldn't produce an image for this prompt. You were not charged."): static
    {
        return $this->state([
            'status' => GenerationStatus::Failed,
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => now(),
        ]);
    }
}
