<?php

namespace App\Generations;

/** What the user reads when a generation failed. Every failure costs nothing. */
final class FailureReason
{
    public static function message(string $code): string
    {
        return match ($code) {
            'content_policy_violation' => 'Pixelforge declined this prompt under its content policy.',
            'validation_failed' => 'Pixelforge rejected the request. Check the reference image URLs.',
            'daily_limit_exceeded' => "Pixelforge's daily limit is used up; it resets at 00:00 UTC.",
            'provider_busy' => 'The request could not be sent in time. Try again.',
            'generation_failed' => "Pixelforge couldn't produce an image for this prompt.",
            'internal_error' => 'Pixelforge had an internal error. Retrying usually works.',
            default => 'Something went wrong while talking to Pixelforge.',
        }.' You were not charged.';
    }
}
