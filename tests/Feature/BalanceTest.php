<?php

use App\Credits\Credits;
use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Generations\GenerationLifecycle;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeGeneration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @return array<string, mixed> */
function balanceSubmit(): array
{
    return workedExample(['quoted_max_n' => '467343750']);
}

function availableCredit(User $user): int
{
    return app(Credits::class)->balance($user)->available();
}

function runBalanceSubmitJob(Generation $generation): void
{
    (new SubmitGeneration($generation->id))->withFakeQueueInteractions()
        ->handle(app(PixelforgeClient::class), app(GenerationLifecycle::class));
}

beforeEach(function () {
    Queue::fake();
});

it('calculates the balance only from the account’s own rows', function () {
    $deleted = User::factory()->withCredits(Credits::WELCOME)->create();
    Generation::factory()->for($deleted)->create();
    $deleted->delete();
    $other = User::factory()->withCredits(Credits::WELCOME)->create();
    Generation::factory()->for($other)->create();

    $user = User::factory()->create();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $balance = app(Credits::class)->balance($user);

    expect($queries)->toBe(1)
        ->and($balance->credits)->toBe(0)
        ->and($balance->reserved)->toBe(0)
        ->and($balance->toArray())->toBe([
            'credit' => ['amount' => '$0.00', 'exact' => '$0.000000000'],
            'available' => ['amount' => '$0.00', 'exact' => '$0.000000000'],
            'reserved' => null,
        ]);
});

it('uses the same final statuses as the lifecycle and the reservation index', function (GenerationStatus $status) {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $factory = Generation::factory()->for($user);

    $generation = match ($status) {
        GenerationStatus::Succeeded => $factory->succeeded()->create(),
        GenerationStatus::Failed => $factory->failed()->create(),
        default => $factory->create(['status' => $status]),
    };
    /** @var object{predicate: string} $index */
    $index = DB::selectOne(<<<'SQL'
        SELECT pg_get_expr(indpred, indrelid) AS predicate
        FROM pg_index WHERE indexrelid = 'generations_unfinished_by_user'::regclass
        SQL);
    /** @var object{reserves: bool} $indexed */
    $indexed = DB::selectOne("SELECT EXISTS (SELECT 1 FROM generations WHERE id = ? AND ({$index->predicate})) AS reserves", [$generation->id]);
    $balance = app(Credits::class)->balance($user);

    expect($balance->reserved)->toBe($status->isFinal() ? 0 : $generation->estimate_max_n)
        ->and($indexed->reserves)->toBe(! $status->isFinal());
})->with(GenerationStatus::cases());

it('lets a submit reserve the last nanodollar and refuses the next one', function () {
    fakePricing();
    $user = User::factory()->withCredits(467_343_750)->create();

    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasNoErrors();
    expect(availableCredit($user))->toBe(0);

    $this->post('/generations', balanceSubmit())->assertSessionHasErrors('balance');
    expect($user->generations()->count())->toBe(1);
});

it('refuses a submit without side effects when it is even one nanodollar short', function (int $credit, string $display, bool $inFlight = false) {
    fakePricing();
    Event::fake([GenerationStatusChanged::class]);
    $user = User::factory()->withCredits($credit)->create();
    if ($inFlight) {
        Generation::factory()->for($user)->create();
    }

    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasErrors([
        'balance' => "Not enough credits: this image can cost up to \$0.47 and you have {$display} available.",
    ]);

    expect($user->generations()->count())->toBe($inFlight ? 1 : 0);
    Queue::assertNothingPushed();
    Event::assertNotDispatched(GenerationStatusChanged::class);

    $this->flushSession();
    $this->actingAs(User::factory()->withCredits(467_343_750)->create())
        ->post('/generations', balanceSubmit())->assertSessionHasNoErrors();
})->with([
    'one nanodollar short' => [467_343_749, '$0.46'],
    'all credit reserved' => [467_343_750, '$0.00', true],
    'sub-cent' => [1, '< $0.01'],
    'legacy reservation exceeds credit' => [467_343_749, '−$0.01', true],
]);

it('reserves waiting requests even when all slots are occupied', function () {
    fakePricing();
    Generation::factory()->submitting()->count(3)->create();
    $user = User::factory()->withCredits(934_687_500)->create();

    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasNoErrors();
    $this->post('/generations', balanceSubmit())->assertSessionHasNoErrors();
    $this->post('/generations', balanceSubmit())->assertSessionHasErrors('balance');

    expect($user->generations()->pluck('status')->all())->toBe([GenerationStatus::Waiting, GenerationStatus::Waiting])
        ->and(availableCredit($user))->toBe(0);
    Queue::assertNothingPushed();
});

it('does not reserve when pricing is unavailable', function () {
    Http::fake(['*/pricing' => fn () => throw new ConnectionException('timed out')]);
    $user = User::factory()->withCredits(Credits::WELCOME)->create();

    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasErrors('quoted_max_n');
    expect($user->generations()->count())->toBe(0)
        ->and(availableCredit($user))->toBe(Credits::WELCOME);
});

it('keeps the same reservation through slot claim, provider acceptance and processing', function () {
    fakePricing();
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasNoErrors();

    $generation = $user->generations()->sole();
    expect($generation->status)->toBe(GenerationStatus::Submitting)
        ->and(availableCredit($user))->toBe(532_656_250);
    Http::fake(['*/generations' => Http::response(pixelforgeObject($generation, 'queued'), 202)]);
    runBalanceSubmitJob($generation);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and(availableCredit($user))->toBe(532_656_250);
    sendWebhook(pixelforgeObject($generation, 'processing'), 'generation.processing')->assertNoContent();
    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and(availableCredit($user))->toBe(532_656_250);
});

it('swaps the reservation for the capped charge exactly once', function (int $max, int $charge) {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $generation = Generation::factory()->processing()->for($user)->create(['estimate_max_n' => $max]);
    $success = pixelforgeObject($generation, 'succeeded');
    expect(availableCredit($user))->toBe(Credits::WELCOME - $max);

    sendWebhook($success, 'generation.succeeded', 'evt_1')->assertNoContent();
    expect(availableCredit($user))->toBe(Credits::WELCOME - $charge);
    sendWebhook($success, 'generation.succeeded', 'evt_1')->assertNoContent();
    sendWebhook($success, 'generation.succeeded', 'evt_2')->assertNoContent();
    app(GenerationLifecycle::class)->apply($generation, PixelforgeGeneration::fromArray($success));
    sendWebhook(pixelforgeObject($generation, 'failed'), 'generation.failed')->assertNoContent();
    sendWebhook(pixelforgeObject($generation, 'processing'), 'generation.processing')->assertNoContent();

    expect($generation->ledgerEntries()->sole()->amount_n)->toBe(-$charge)
        ->and(app(Credits::class)->balance($user)->reserved)->toBe(0)
        ->and(availableCredit($user))->toBe(Credits::WELCOME - $charge);
})->with([
    'below the quote' => [467_343_750, 457_781_250],
    'above the quote' => [400_000_000, 400_000_000],
]);

it('releases all reserved credit on failure, even if a success arrives later', function () {
    fakePricing();
    $user = User::factory()->withCredits(467_343_750)->create();
    $generation = Generation::factory()->processing()->for($user)->create();
    $this->actingAs($user)->post('/generations', balanceSubmit())->assertSessionHasErrors('balance');

    sendWebhook(pixelforgeObject($generation, 'failed'), 'generation.failed')->assertNoContent();
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded')->assertNoContent();
    expect(availableCredit($user))->toBe(467_343_750)
        ->and($generation->ledgerEntries()->count())->toBe(0);

    $this->flushSession();
    $this->post('/generations', balanceSubmit())->assertSessionHasNoErrors();
    expect(availableCredit($user))->toBe(0);
});

it('releases after a rejection only if the provider could not have accepted the request', function (int $httpStatus, string $code, bool $earlierPost, bool $released) {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $generation = Generation::factory()->submitting()->for($user)->create(['post_may_exist' => $earlierPost]);
    Http::fake(['*/generations' => Http::response(['error' => ['type' => 'x', 'code' => $code, 'message' => 'Nope.']], $httpStatus)]);

    runBalanceSubmitJob($generation);

    expect(availableCredit($user))->toBe($released ? Credits::WELCOME : 532_656_250)
        ->and($generation->ledgerEntries()->count())->toBe(0);
})->with([
    'declined prompt' => [400, 'content_policy_violation', false, true],
    'rejected parameters' => [422, 'validation_failed', false, true],
    'daily limit' => [429, 'daily_limit_exceeded', false, true],
    'lost response then invalid key' => [401, 'invalid_api_key', true, false],
    'lost response then daily limit' => [429, 'daily_limit_exceeded', true, false],
    'lost response then conflicting key' => [409, 'idempotency_key_reused', true, false],
    'lost response then declined prompt' => [400, 'content_policy_violation', true, true],
    'lost response then rejected parameters' => [422, 'validation_failed', true, true],
]);

it('releases at the deadline only if no earlier POST may exist', function (bool $mayExist, int $available) {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $generation = Generation::factory()->submitting()->for($user)->create(['post_may_exist' => $mayExist]);

    app(GenerationLifecycle::class)->abandon($generation);

    expect(availableCredit($user))->toBe($available);
})->with([
    'nothing sent' => [false, 1_000_000_000],
    'provider may have it' => [true, 532_656_250],
]);

it('keeps the reservation if a webhook rolls back, then settles on redelivery', function () {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $generation = Generation::factory()->processing()->for($user)->create();

    sendWebhook(pixelforgeObject($generation, 'succeeded', ['id' => 'gen_OTHER']), 'generation.succeeded', 'evt_retry')->assertServerError();
    expect(availableCredit($user))->toBe(532_656_250);

    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded', 'evt_retry')->assertNoContent();
    expect(availableCredit($user))->toBe(542_218_750);
});
