<?php

use App\Enums\GenerationStatus;
use App\Generations\GenerationLifecycle;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

function submit(Generation $generation): SubmitGeneration
{
    $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
    $job->handle(app(PixelforgeClient::class), app(GenerationLifecycle::class));

    return $job;
}

function pixelforgeError(int $status, string $code, ?int $retryAfter = null): Closure
{
    return fn () => Http::response(['error' => ['type' => 'x', 'code' => $code, 'message' => 'Nope.']], $status, $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter]);
}

it('posts with our id as Idempotency-Key and metadata, then records the accepted generation', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued', ['id' => 'gen_NEW']), 202)]);

    submit($generation);

    Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$generation->id]
        && $request['metadata'] === ['generation_id' => $generation->id]);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($generation->provider_id)->toBe('gen_NEW');
});

it('waits out limits and overloads without failing', function (int $status, string $code, int $retryAfter, int $expectedDelay) {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => pixelforgeError($status, $code, $retryAfter)]);

    submit($generation)->assertReleased(delay: $expectedDelay);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting);
})->with([
    'concurrency limit' => [429, 'concurrency_limit_exceeded', 5, 5],
    'rate limit' => [429, 'rate_limit_exceeded', 17, 17],
    'overloaded' => [503, 'overloaded', 2, 2],
]);

it('fails at $0 with a reason when Pixelforge definitively rejects, and frees the slot', function (int $status, string $code, string $reason) {
    $generation = Generation::factory()->submitting()->create();
    $next = Generation::factory()->create();
    Http::fake(['*/generations' => pixelforgeError($status, $code)]);

    submit($generation);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_message)->toContain($reason)->toContain('You were not charged.')
        ->and($next->refresh()->status)->toBe(GenerationStatus::Submitting);
})->with([
    'content policy' => [400, 'content_policy_violation', 'content policy'],
    'validation' => [422, 'validation_failed', 'reference image URLs'],
    'daily limit' => [429, 'daily_limit_exceeded', '00:00 UTC'],
]);

it('never gives up on a generation whose POST response was lost', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(fn () => throw new ConnectionException('Operation timed out'));

    expect(fn () => submit($generation))->toThrow(ConnectionException::class);
    (new SubmitGeneration($generation->id))->failed(null); // deadline reached

    expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->post_may_exist)->toBeTrue();
});

it('gives up at the deadline when Pixelforge provably has nothing', function () {
    $generation = Generation::factory()->submitting()->create();

    (new SubmitGeneration($generation->id))->failed(null);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('provider_busy');
});

it('keeps the slot at the deadline when applying an accepted response failed', function () {
    Queue::swap(Queue::getFacadeRoot()->queue);
    $this->freezeTime();
    $generation = Generation::factory()->submitting()->create();
    $other = Generation::factory()->processing()->create();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued', ['id' => $other->provider_id]), 202)]);

    SubmitGeneration::dispatch($generation->id)->onConnection('database');
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0);

    $this->travel(599)->seconds();
    $worker->runNextJob('database', 'default', $options);
    $this->assertDatabaseCount('jobs', 1);

    $this->travel(6)->seconds();
    $worker->runNextJob('database', 'default', $options);
    $this->assertDatabaseCount('jobs', 0);
    Http::assertSentCount(1);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->post_may_exist)->toBeTrue();
});

/** Runs the next job on the real database queue, middleware included. */
function work(): void
{
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
}

it('releases a second attempt for the same generation without sending it while the first holds the lock', function () {
    Queue::swap(Queue::getFacadeRoot()->queue);
    $this->freezeTime();
    $generation = Generation::factory()->submitting()->create();
    $job = new SubmitGeneration($generation->id);
    $lock = Cache::lock((new WithoutOverlapping($generation->id))->getLockKey($job), 60);
    expect($lock->get())->toBeTrue();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued'), 202)]);

    dispatch($job)->onConnection('database');
    work();

    Http::assertNothingSent();
    expect(DB::table('jobs')->sole()->available_at)->toBe(now()->addSeconds(15)->getTimestamp());
    $lock->release();
});

it('runs one attempt per generation at a time, so a concurrent attempt neither sends nor clears the flag', function () {
    Queue::swap(Queue::getFacadeRoot()->queue);
    $this->freezeTime();
    $generation = Generation::factory()->submitting()->create();
    SubmitGeneration::dispatch($generation->id)->onConnection('database'); // A
    SubmitGeneration::dispatch($generation->id)->onConnection('database'); // B, e.g. a reconciler resend
    $posts = 0;
    Http::fake(['*/generations' => function () use (&$posts) {
        if (++$posts === 1) {
            work(); // B runs while A's POST is in flight...

            throw new ConnectionException('Operation timed out'); // ...and A's response is then lost.
        }

        return pixelforgeError(503, 'overloaded', 2)();
    }]);

    work();

    expect($posts)->toBe(1)
        ->and($generation->refresh()->post_may_exist)->toBeTrue()
        ->and($generation->status)->toBe(GenerationStatus::Submitting);
});

it('does not send a replacement POST if abandonment wins before the fence', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued'), 202)]);
    $abandoned = false;
    Generation::retrieved(function (Generation $row) use ($generation, &$abandoned): void {
        if ($row->id === $generation->id && ! $abandoned) {
            $abandoned = true;
            (new SubmitGeneration($row->id))->failed(null);
        }
    });

    submit($generation);

    Http::assertNothingSent();
    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);
});

it('refuses abandonment if a replacement fenced its POST first', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => function () use ($generation) {
        (new SubmitGeneration($generation->id))->failed(null);

        return Http::response(pixelforgeObject($generation, 'queued'), 202);
    }]);

    submit($generation);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('gives up after only definite temporary rejections', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => pixelforgeError(503, 'overloaded', 2)]);

    submit($generation)->assertReleased(delay: 2);
    (new SubmitGeneration($generation->id))->failed(null);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);
});

it('keeps an older uncertain outcome through a concurrency rejection', function () {
    $generation = Generation::factory()->submitting()->create(['post_may_exist' => true]);
    Http::fake(['*/generations' => pixelforgeError(429, 'concurrency_limit_exceeded', 5)]);

    submit($generation)->assertReleased(delay: 5);
    (new SubmitGeneration($generation->id))->failed(null);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting);
});

it('a definite rejection of the current attempt never clears uncertainty from an older attempt', function (int $status, string $code) {
    $generation = Generation::factory()->submitting()->create();
    Http::fakeSequence('*/generations')
        ->pushFailedConnection()
        ->push(['error' => ['type' => 'x', 'code' => $code, 'message' => 'Nope.']], $status);

    expect(fn () => submit($generation))->toThrow(ConnectionException::class); // attempt 1: Pixelforge may have it
    submit($generation); // attempt 2: rejected, which says nothing about attempt 1
    (new SubmitGeneration($generation->id))->failed(null);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->post_may_exist)->toBeTrue();
})->with([
    'key revoked' => [401, 'invalid_api_key'],
    'daily limit' => [429, 'daily_limit_exceeded'],
    'key reused' => [409, 'idempotency_key_reused'],
]);

it('fails after a lost response when the resend gets a rejection the same parameters always get', function (int $status, string $code) {
    $generation = Generation::factory()->submitting()->create();
    Http::fakeSequence('*/generations')
        ->pushFailedConnection()
        ->push(['error' => ['type' => 'x', 'code' => $code, 'message' => 'Nope.']], $status);

    expect(fn () => submit($generation))->toThrow(ConnectionException::class);
    submit($generation);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe($code);
})->with([
    'content policy' => [400, 'content_policy_violation'],
    'validation' => [422, 'validation_failed'],
]);

it('treats an undocumented gateway error as a possibly created generation', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => Http::response('<html>Bad gateway</html>', 502)]);

    expect(fn () => submit($generation))->toThrow(PixelforgeError::class);

    expect($generation->refresh()->post_may_exist)->toBeTrue()
        ->and($generation->status)->toBe(GenerationStatus::Submitting);
});

it('backs off further on each temporary rejection, never below Retry-After, at most a minute', function (int $attempt, int $expectedDelay) {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => pixelforgeError(503, 'overloaded', 2)]);

    $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(PixelforgeClient::class), app(GenerationLifecycle::class));

    $job->assertReleased(delay: $expectedDelay);
})->with([
    'first retry honours Retry-After' => [1, 2],
    'third: 2^3' => [3, 8],
    'capped at 60 s' => [9, 60],
]);

it('records whatever an idempotent replay reports', function () {
    $generation = Generation::factory()->submitting()->create();
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'processing'), 202, ['Idempotent-Replayed' => 'true'])]);

    submit($generation);

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('does nothing when a webhook already moved the generation on', function () {
    $generation = Generation::factory()->processing()->create();

    submit($generation);

    Http::assertNothingSent();
});
