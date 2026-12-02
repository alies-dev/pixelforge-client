<?php

namespace App\Enums;

enum GenerationStatus: string
{
    /** Saved locally, waiting for one of Pixelforge's 3 concurrent slots. */
    case Waiting = 'waiting';
    /** Holds a slot; POST /v1/generations is being sent or retried. */
    case Submitting = 'submitting';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /** Statuses that occupy one of Pixelforge's account-wide concurrent generation slots. */
    public const array IN_FLIGHT = [self::Submitting, self::Queued, self::Processing];

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    /** A generation only moves forward, so a late or repeated event can never undo a final status. */
    public function canMoveTo(self $next): bool
    {
        return $next->rank() > $this->rank();
    }

    private function rank(): int
    {
        return match ($this) {
            self::Waiting => 0,
            self::Submitting => 1,
            self::Queued => 2,
            self::Processing => 3,
            self::Succeeded, self::Failed => 4,
        };
    }
}
