<?php

namespace App\Generations;

/** What the user reads, and can do next, when a generation failed. Every failure costs nothing. */
final class FailureReason
{
    public const string EDIT_PROMPT = 'edit_prompt';

    public const string EDIT_REQUEST = 'edit_request';

    public const string WAIT = 'wait';

    public const string RETRY = 'retry';

    public const string UNAVAILABLE = 'unavailable';

    public static function message(string $code): string
    {
        return match ($code) {
            'content_policy_violation' => 'Pixelforge declined this prompt under its content policy. Edit it and try again.',
            'validation_failed' => 'Pixelforge rejected the request. Check the reference image URLs.',
            'daily_limit_exceeded' => "Pixelforge's daily limit is used up; it resets at 00:00 UTC.",
            'invalid_api_key', 'not_found', 'idempotency_key_reused' => 'Image generation is temporarily unavailable because of a problem on our side.',
            'provider_busy' => 'The request could not be sent in time. Try again.',
            'generation_failed' => "Pixelforge couldn't produce an image for this prompt.",
            'internal_error' => 'Pixelforge had an internal error. Retrying usually works.',
            default => 'Something went wrong while talking to Pixelforge.',
        }.' You were not charged.';
    }

    public static function action(string $code): string
    {
        return match ($code) {
            'content_policy_violation' => self::EDIT_PROMPT,
            'validation_failed' => self::EDIT_REQUEST,
            'daily_limit_exceeded' => self::WAIT,
            'invalid_api_key', 'not_found', 'idempotency_key_reused' => self::UNAVAILABLE,
            default => self::RETRY,
        };
    }
}
