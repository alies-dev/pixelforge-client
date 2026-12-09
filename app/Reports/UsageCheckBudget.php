<?php

namespace App\Reports;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The admin report's share of the 60 requests per minute that every key of the Pixelforge account shares: at most
 * PER_MINUTE usage requests in any 60 seconds, and none while Pixelforge has asked us to wait (429 Retry-After).
 * Shared by every web worker through Postgres.
 */
final readonly class UsageCheckBudget
{
    public const int PER_MINUTE = 10;

    /** Arbitrary constant, distinct from FillPixelforgeSlots': every admission serializes on this advisory lock. */
    public const int LOCK = 7_303_002;

    private const string SENT = 'admin-report.usage-sent';

    private const string PAUSED_UNTIL = 'admin-report.usage-paused-until';

    private const int WINDOW_SECONDS = 60;

    private const int MICROSECONDS = 1_000_000;

    /**
     * Reserves one usage request, or returns the seconds to wait before one may be sent. Reserved before sending,
     * because Pixelforge counts failed and timed-out requests too. HTTP happens after the transaction commits.
     *
     * @return int 0 when the request may be sent
     */
    public function reserve(): int
    {
        return self::locked(function (DatabaseStore $store): int {
            $now = self::now();
            $pausedUntil = self::pausedUntil($store);

            if ($pausedUntil > $now) {
                return self::secondsUntil($pausedUntil, $now);
            }

            /** @var list<int> $sent */
            $sent = $store->get(self::SENT) ?? [];
            $window = self::WINDOW_SECONDS * self::MICROSECONDS;
            $sent = array_values(array_filter($sent, fn (int $at): bool => $at > $now - $window));

            if (count($sent) >= self::PER_MINUTE) {
                return self::secondsUntil(min($sent) + $window, $now);
            }

            $sent[] = $now;
            // The database store expires keys at whole seconds; don't let it drop a live reservation early.
            $store->put(self::SENT, $sent, self::WINDOW_SECONDS + 1);

            return 0;
        }, 'Admin report: the usage check budget was busy for two seconds, so this check is shown as unchecked.') ?? 1;
    }

    /**
     * Pixelforge answered 429 with Retry-After: send nothing from the page until then. Best effort: if the budget
     * stays busy for two seconds, the pause is not stored and a warning is logged. Other workers may then send before
     * Retry-After ends, still within the rolling cap. The provider request is never retried here.
     */
    public function pauseFor(int $seconds): void
    {
        self::locked(function (DatabaseStore $store) use ($seconds): int {
            $until = self::now() + $seconds * self::MICROSECONDS;

            // A shorter Retry-After from another in-flight check must not end the pause early.
            if ($until > self::pausedUntil($store)) {
                $store->put(self::PAUSED_UNTIL, $until, $seconds + 1);
            }

            return 0;
        }, "Admin report: Pixelforge asked to wait {$seconds} s, but the budget was busy for two seconds, so the pause was not stored for other workers.");
    }

    /**
     * Runs $critical in a short transaction holding a transaction-scoped advisory lock, like FillPixelforgeSlots. The
     * state lives in the database cache store, read and written on the same connection inside that transaction: a
     * slow worker cannot lose the lock halfway (as a cache lock lease can expire) and its writes commit or roll back
     * with it, and no new table is needed. Waiting longer than two seconds for the lock counts as unavailable: it logs
     * $unavailable as a warning and returns null, so the page shows the comparison as unchecked instead of failing.
     *
     * @param  callable(DatabaseStore): int  $critical
     */
    private static function locked(callable $critical, string $unavailable): ?int
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof DatabaseStore) {
            throw new LogicException('The usage check budget needs the database cache store.');
        }

        $connection = $store->getConnection();

        try {
            return $connection->transaction(function () use ($connection, $store, $critical): int {
                $connection->statement("SET LOCAL lock_timeout = '2s'");
                $connection->select('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);

                return $critical($store);
            });
        } catch (QueryException $exception) {
            Log::warning($unavailable, ['exception' => $exception]);

            return null;
        }
    }

    private static function pausedUntil(DatabaseStore $store): int
    {
        /** @var int|null $until */
        $until = $store->get(self::PAUSED_UNTIL);

        return $until ?? 0;
    }

    private static function now(): int
    {
        return (int) now()->format('Uu');
    }

    private static function secondsUntil(int $deadline, int $now): int
    {
        return intdiv($deadline - $now + self::MICROSECONDS - 1, self::MICROSECONDS);
    }
}
