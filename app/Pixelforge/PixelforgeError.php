<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;

/** An error response from Pixelforge, classified by what it tells us about the request. */
final class PixelforgeError extends RuntimeException
{
    /** Documented errors that mean "this request created nothing; waiting and resending can work". */
    private const array TEMPORARY = ['rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded'];

    /** Documented errors that mean "this request created nothing and never will". */
    private const array REJECTED = ['validation_failed', 'content_policy_violation', 'daily_limit_exceeded', 'idempotency_key_reused', 'invalid_api_key', 'not_found'];

    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        public readonly ?int $retryAfter,
        string $message,
    ) {
        parent::__construct("Pixelforge {$httpStatus} {$errorCode}: {$message}");
    }

    public static function fromResponse(Response $response): self
    {
        $code = $response->json('error.code');
        $message = $response->json('error.message');
        $retryAfter = $response->header('Retry-After');

        return new self(
            errorCode: is_string($code) ? $code : "http_{$response->status()}",
            httpStatus: $response->status(),
            retryAfter: ctype_digit($retryAfter) ? (int) $retryAfter : null,
            message: is_string($message) ? $message : '',
        );
    }

    public function isTemporary(): bool
    {
        return in_array($this->errorCode, self::TEMPORARY, true);
    }

    public function isRejection(): bool
    {
        return in_array($this->errorCode, self::REJECTED, true);
    }
}
