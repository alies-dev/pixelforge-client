<?php

use App\Credits\Credits;
use App\Enums\GenerationStatus;
use App\Events\GenerationStatusChanged;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
});

it('sends guests to the login page', function (string $method, string $uri) {
    $this->call($method, $uri)->assertRedirect(route('login'));
})->with([
    'history' => ['GET', '/generations'],
    'estimate' => ['POST', '/generations/estimate'],
    'submit' => ['POST', '/generations'],
    'image' => ['GET', '/generations/019adead-0000-7000-8000-000000000000/image'],
]);

it('opens on the generations page', function () {
    $this->get('/')->assertRedirect('/generations');
});

it('lists only the user\'s own generations, newest first, with display-ready money', function () {
    $user = User::factory()->create();
    $failed = Generation::factory()->failed()->for($user)->create(['created_at' => now()->subMinute()]);
    $succeeded = Generation::factory()->succeeded()->for($user)->create();
    Generation::factory()->succeeded()->create();

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('generations/Index')
        ->has('generations', 2)
        ->where('generations.0.id', $succeeded->id)
        ->where('generations.0.estimate', ['min' => '$0.30', 'max' => '$0.47', 'min_exact' => '$0.300000000', 'max_exact' => '$0.467343750'])
        ->where('generations.0.charge', ['amount' => '≈ $0.46', 'exact' => '$0.457781250', 'capped' => false])
        ->where('generations.0.image_url', route('generations.image', $succeeded))
        ->where('generations.1.id', $failed->id)
        ->where('generations.1.charge', null)
        ->where('generations.1.error_message', $failed->error_message)
        ->where('generations.0.failure', null));
});

it('says when an in-flight generation got its slot, so the page can tell a slow one from a queued one', function () {
    $user = User::factory()->create();
    Generation::factory()->submitting()->for($user)->create(['claimed_at' => '2026-12-02 21:47:00']);
    Generation::factory()->for($user)->create(['created_at' => now()->subMinute()]);

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('generations.0.claimed_at', '2026-12-02T21:47:00Z')
        ->where('generations.1.claimed_at', null));
});

it('tells the user what to do next after a failure', function (string $code, string $action, ?string $resetsAt) {
    $this->travelTo('2026-12-02 22:00:00');
    $user = User::factory()->create();
    Generation::factory()->failed($code)->for($user)->create(['completed_at' => '2026-12-02 21:47:00']);

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('generations.0.failure', ['action' => $action, 'resets_at' => $resetsAt]));
})->with([
    'declined prompt: edit it' => ['content_policy_violation', 'edit_prompt', null],
    'rejected parameters: edit them' => ['validation_failed', 'edit_request', null],
    'invalid key: unavailable' => ['invalid_api_key', 'unavailable', null],
    'missing endpoint: unavailable' => ['not_found', 'unavailable', null],
    'conflicting integration key: unavailable' => ['idempotency_key_reused', 'unavailable', null],
    'daily limit: wait for 00:00 UTC' => ['daily_limit_exceeded', 'wait', '2026-12-03T00:00:00Z'],
    'random failure: try again' => ['generation_failed', 'retry', null],
    'gave up sending: try again' => ['provider_busy', 'retry', null],
]);

it('offers a fresh try once the daily limit has reset', function (string $now, string $action, ?string $resetsAt) {
    $user = User::factory()->create();
    Generation::factory()->failed('daily_limit_exceeded')->for($user)->create(['completed_at' => '2026-12-02 21:47:00']);
    $this->travelTo($now);

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('generations.0.failure', ['action' => $action, 'resets_at' => $resetsAt]));
})->with([
    'a second before' => ['2026-12-02 23:59:59', 'wait', '2026-12-03T00:00:00Z'],
    'at the reset' => ['2026-12-03 00:00:00', 'retry', null],
    'days later' => ['2026-12-05 10:00:00', 'retry', null],
]);

it('says when the charge was capped at the quote', function () {
    $user = User::factory()->create();
    // Cost + 25% would be 457 781 250 n$, above this quote.
    Generation::factory()->succeeded()->for($user)->create(['estimate_max_n' => 400_000_000, 'charge_n' => 400_000_000]);

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('generations.0.charge', ['amount' => '$0.40', 'exact' => '$0.400000000', 'capped' => true]));
});

it('quotes the documented worked example from cached pricing', function () {
    fakePricing();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/generations/estimate', workedExample())
        ->assertOk()
        ->assertJson(['min' => '$0.35', 'max' => '$0.47', 'max_exact' => '$0.467343750', 'max_n' => '467343750']);
    $this->actingAs($user)->postJson('/generations/estimate', workedExample(['quality' => 'low']))->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/pricing') && ! $request->hasHeader('Authorization'));
});

it('counts the prompt in Unicode characters, like Pixelforge', function (string $prompt, int $status) {
    fakePricing();

    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', workedExample(['prompt' => $prompt]))
        ->assertStatus($status);
})->with([
    '4000 emoji (16 000 bytes, 8000 UTF-16 units)' => [str_repeat('🦊', 4000), 200],
    '4000 emoji with surrounding whitespace' => [" \t".str_repeat('🦊', 4000)." \n", 200],
    '4001 characters' => [str_repeat('a', 4001), 422],
]);

it('ignores blank reference rows and points errors at the row they belong to', function () {
    fakePricing();
    $user = User::factory()->create();

    // The page labels the lines from quoted_for, so a blank row must not read as "2 reference images".
    $this->actingAs($user)
        ->postJson('/generations/estimate', workedExample(['reference_images' => ['', 'https://example.com/a.png', '   ']]))
        ->assertOk()
        ->assertJsonPath('lines.1.type', 'input_image_tokens')
        ->assertJsonPath('lines.1.tokens_max', 765)
        ->assertJsonPath('quoted_for', ['size' => '1536x1024', 'quality' => 'high', 'reference_images' => 1]);

    $this->actingAs($user)
        ->postJson('/generations/estimate', workedExample(['reference_images' => ['', 'ftp://example.com/a.png']]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_images.1' => 'Enter a full http(s) image URL.']);
});

it('refuses more than 4 reference images', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', workedExample(['reference_images' => array_fill(0, 5, 'https://example.com/a.png')]))
        ->assertJsonValidationErrors(['reference_images' => 'Use at most 4 reference images.']);
});

it('says pricing is unavailable instead of guessing', function (Closure $response) {
    Http::fake(['*/pricing' => $response]);

    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', workedExample())
        ->assertServiceUnavailable()
        ->assertJson(['message' => 'Pricing is unavailable right now. Try again in a moment.']);
})->with([
    'Pixelforge error' => [fn () => fn () => Http::response('', 500)],
    'timeout' => [fn () => fn () => throw new ConnectionException('timed out')],
]);

it('saves the generation with the quoted range and gives it a free slot', function () {
    fakePricing();
    Event::fake([GenerationStatusChanged::class]);
    $user = User::factory()->withCredits(Credits::WELCOME)->create();

    $response = $this->actingAs($user)
        ->post('/generations', workedExample(['quoted_max_n' => '467343750']))
        ->assertRedirect('/generations');

    $generation = $user->generations()->sole();
    expect($generation->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->estimate_min_n)->toBe(357_781_250)
        ->and($generation->estimate_max_n)->toBe(467_343_750)
        ->and($generation->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png']);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id);
    $response->assertInertiaFlash('generation_id', $generation->id);
    Event::assertDispatched(GenerationStatusChanged::class, fn (GenerationStatusChanged $event) => $event->from === null);
});

it('refuses to submit at a higher price than the user saw', function () {
    fakePricing();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/generations', workedExample(['quoted_max_n' => '467343749']))
        ->assertSessionHasErrors(['quoted_max_n' => 'Prices changed, review the new estimate.']);

    expect(Generation::query()->count())->toBe(0);
});

it('keeps the lower price when rates dropped after the quote', function () {
    fakePricing();
    $user = User::factory()->withCredits(Credits::WELCOME)->create();

    $this->actingAs($user)->post('/generations', workedExample(['quoted_max_n' => '500000000']))->assertSessionHasNoErrors();

    expect($user->generations()->sole()->estimate_max_n)->toBe(467_343_750);
});

it('requires the quoted maximum to submit', function () {
    $this->actingAs(User::factory()->create())
        ->post('/generations', workedExample())
        ->assertSessionHasErrors('quoted_max_n');
});

it('limits submissions to ten per minute per user, without limiting estimates', function () {
    $this->freezeTime();
    fakePricing();
    $user = User::factory()->withCredits(6_000_000_000)->create();
    $payload = workedExample(['quoted_max_n' => '467343750']);
    $this->actingAs($user);

    for ($i = 0; $i < 10; $i++) {
        $this->post('/generations', $payload)->assertRedirect('/generations');
    }

    // The page counts down from Retry-After instead of letting the user press a button that cannot work.
    $this->travel(20)->seconds();
    $this->post('/generations', $payload)->assertTooManyRequests()->assertHeader('Retry-After', '40');
    expect($user->generations()->count())->toBe(10);
    $this->postJson('/generations/estimate', workedExample())->assertOk();

    $this->actingAs(User::factory()->withCredits(Credits::WELCOME)->create())->post('/generations', $payload)->assertRedirect('/generations');
    $this->travel(41)->seconds();
    $this->actingAs($user)->post('/generations', $payload)->assertRedirect('/generations');
});

it('serves the image from a stable URL that redirects to wherever the PNG is', function (array $state, string $location) {
    Storage::fake();
    $generation = Generation::factory()->succeeded()->create($state);

    $this->actingAs($generation->user)
        ->get("/generations/{$generation->id}/image")
        ->assertRedirectContains($location)
        ->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'our copy' => [['image_path' => 'generations/copy.png'], 'generations/copy.png?expiration='],
    'Pixelforge until copied' => [[], 'https://pixelforge.promptedit.dev/images/gen.png'],
]);

it('hides images from other users and once nothing is left to show', function (bool $owner, array $state) {
    $generation = Generation::factory()->succeeded()->create($state);

    $this->actingAs($owner ? $generation->user : User::factory()->create())
        ->get("/generations/{$generation->id}/image")
        ->assertNotFound();
})->with([
    'another user' => [false, []],
    'provider URL expired, never copied' => [true, ['image_url_expires_at' => now()->subMinute()]],
]);

it('keeps money records when a user deletes their account', function () {
    $generation = Generation::factory()->processing()->create();
    $user = $generation->user;
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded');

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();

    expect($generation->refresh()->user_id)->toBeNull()
        ->and($generation->charge_n)->toBe(457_781_250)
        ->and(LedgerEntry::query()->sole()->user_id)->toBeNull();
});

it('quotes whether the exact maximum is affordable and how much more it needs', function (int $credit, string $available, ?array $needed, bool $inFlight = false) {
    fakePricing();
    $user = User::factory()->withCredits($credit)->create();
    if ($inFlight) {
        Generation::factory()->for($user)->create();
    }

    $this->actingAs($user)->postJson('/generations/estimate', workedExample())
        ->assertOk()
        ->assertJsonPath('max', '$0.47')
        ->assertJsonPath('available.amount', $available)
        ->assertJsonPath('affordable', $needed === null)
        ->assertJsonPath('needed', $needed);
})->with([
    'exactly enough' => [467_343_750, '$0.46', null],
    'one nanodollar short' => [467_343_749, '$0.46', ['amount' => '$0.01', 'exact' => '$0.000000001']],
    // Shown amounts add up ($0.47 − $0.45), so the cents can exceed the exact shortfall rounded up on its own.
    'cents that add up on screen' => [459_900_000, '$0.45', ['amount' => '$0.02', 'exact' => '$0.007443750']],
    'sub-cent available' => [1, '< $0.01', ['amount' => '$0.47', 'exact' => '$0.467343749']],
    'legacy reservation exceeds credit' => [467_343_749, '−$0.01', ['amount' => '$0.48', 'exact' => '$0.467343751'], true],
]);

it('includes the balance and packs and lets polling reload just the balance', function () {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    Generation::factory()->for($user)->create();

    $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('balance.credit', ['amount' => '$1.00', 'exact' => '$1.000000000'])
        ->where('balance.available', ['amount' => '$0.53', 'exact' => '$0.532656250'])
        ->where('balance.reserved', ['amount' => '$0.47', 'exact' => '$0.467343750'])
        ->where('creditPacks', [
            ['amount_n' => '5000000000', 'label' => '$5.00'],
            ['amount_n' => '10000000000', 'label' => '$10.00'],
            ['amount_n' => '25000000000', 'label' => '$25.00'],
        ])
        ->reloadOnly('balance', fn (AssertableInertia $reload) => $reload
            ->where('balance.available.exact', '$0.532656250')
            ->missing('generations')
            ->missing('creditPacks')));
});
