<?php

namespace App\Generations;

/** What the user reads, and can do next, when a generation failed. Every failure costs nothing. */
final class FailureReason
{
    public const string EDIT = 'edit';

    public const string WAIT = 'wait';

    public const string RETRY = 'retry';

    public static function message(string $code): string
    {
        return match ($code) {
            'content_policy_violation' => 'Pixelforge declined this prompt under its content policy. Edit it and try again.',
            'validation_failed' => 'Pixelforge rejected the request. Check the reference image URLs.',
            'daily_limit_exceeded' => "Pixelforge's daily limit is used up; it resets at 00:00 UTC.",
            'provider_busy' => 'The request could not be sent in time. Try again.',
            'generation_failed' => "Pixelforge couldn't produce an image for this prompt.",
            'internal_error' => 'Pixelforge had an internal error. Retrying usually works.',
            default => 'Something went wrong while talking to Pixelforge.',
        }.' You were not charged.';
    }

    /** Resending the same request is pointless when Pixelforge rejects the parameters, or until the daily limit resets. */
    public static function action(string $code): string
    {
        return match ($code) {
            'content_policy_violation', 'validation_failed' => self::EDIT,
            'daily_limit_exceeded' => self::WAIT,
            default => self::RETRY,
        };
    }
}
