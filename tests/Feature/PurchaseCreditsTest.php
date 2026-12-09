<?php

use App\Credits\Credits;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('credits each fixed pack only once when a purchase is replayed', function (int $amount, string $display) {
    $user = User::factory()->create();
    $id = (string) Str::uuid();
    $payload = ['amount_n' => (string) $amount, 'purchase_id' => $id];

    $this->actingAs($user);
    for ($i = 0; $i < 2; $i++) {
        $this->post(route('credits.purchase'), $payload)
            ->assertRedirect('/generations')
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => "Added {$display} to your balance."]);
    }

    expect(LedgerEntry::query()->sole()->only(['type', 'amount_n', 'purchase_id', 'user_id']))
        ->toBe(['type' => 'purchase', 'amount_n' => $amount, 'purchase_id' => $id, 'user_id' => $user->id])
        ->and(app(Credits::class)->balance($user)->available())->toBe($amount);
})->with([[5_000_000_000, '$5.00'], [10_000_000_000, '$10.00'], [25_000_000_000, '$25.00']]);

it('preserves a purchase made by an account that missed its opening grant', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('credits.purchase'), [
        'amount_n' => '5000000000',
        'purchase_id' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();

    $this->artisan('credits:open')->assertSuccessful();

    expect(app(Credits::class)->balance($user)->available())->toBe(6_000_000_000);
});

it('charges work paid for before the catch-up, without a second grant', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('credits.purchase'), [
        'amount_n' => '5000000000',
        'purchase_id' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();

    admitAndSettle($user);
    $this->artisan('credits:open')->assertSuccessful();

    expect(LedgerEntry::query()->where('type', LedgerEntry::GRANT)->sole()->amount_n)->toBe(Credits::WELCOME)
        ->and(app(Credits::class)->balance($user)->available())->toBe(1_000_000_000 + 5_000_000_000 - 457_781_250);
});

it('refuses to replay an ID with a different buyer or pack', function (bool $sameBuyer) {
    $buyer = User::factory()->create();
    $id = (string) Str::uuid();
    $this->actingAs($buyer)->post(route('credits.purchase'), ['amount_n' => '5000000000', 'purchase_id' => $id])->assertSessionHasNoErrors();

    $other = $sameBuyer ? $buyer : User::factory()->create();
    $this->actingAs($other)->postJson(route('credits.purchase'), [
        'amount_n' => $sameBuyer ? '10000000000' : '5000000000',
        'purchase_id' => $id,
    ])->assertUnprocessable()->assertJsonValidationErrors('purchase_id');

    expect(LedgerEntry::query()->sole()->only(['amount_n', 'user_id']))
        ->toBe(['amount_n' => 5_000_000_000, 'user_id' => $buyer->id]);
})->with(['different pack' => true, 'different buyer' => false]);

it('refuses an amount that does not name a pack', function (mixed $amount) {
    $this->actingAs(User::factory()->create())->postJson(route('credits.purchase'), [
        'amount_n' => $amount,
        'purchase_id' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertJsonValidationErrors('amount_n');

    $this->assertDatabaseEmpty('ledger_entries');
})->with([[0], [-5_000_000_000], [1], [6_000_000_000], ['five'], [null]]);

it('requires a UUID to buy credits', function (?string $id) {
    $this->actingAs(User::factory()->create())->postJson(route('credits.purchase'), [
        'amount_n' => '5000000000', 'purchase_id' => $id,
    ])->assertUnprocessable()->assertJsonValidationErrors('purchase_id');

    $this->assertDatabaseEmpty('ledger_entries');
})->with([[null], ['not-a-uuid']]);

it('requires authentication to buy credits', function () {
    $this->post(route('credits.purchase'))->assertRedirect(route('login'));
});

it('limits purchases independently of estimates and credits different IDs separately', function () {
    fakePricing();
    $user = User::factory()->create();
    $this->actingAs($user)->postJson('/generations/estimate', workedExample())->assertOk();

    for ($i = 0; $i < 10; $i++) {
        $this->post(route('credits.purchase'), ['amount_n' => '5000000000', 'purchase_id' => (string) Str::uuid()])
            ->assertRedirect('/generations');
    }
    $this->post(route('credits.purchase'), ['amount_n' => '5000000000', 'purchase_id' => (string) Str::uuid()])->assertTooManyRequests();

    expect(app(Credits::class)->balance($user)->available())->toBe(50_000_000_000);
});

it('lets the demo account buy and immediately spend the credit', function () {
    Queue::fake();
    fakePricing();
    $demo = User::factory()->withCredits(1)->create(['email' => config('app.demo_user.email')]);
    $payload = workedExample(['quoted_max_n' => '467343750']);

    $this->actingAs($demo)->post('/generations', $payload)->assertSessionHasErrors('balance');
    $this->flushSession();
    $this->post(route('credits.purchase'), ['amount_n' => '5000000000', 'purchase_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $this->post('/generations', $payload)->assertSessionHasNoErrors();

    expect(app(Credits::class)->balance($demo)->available())->toBe(4_532_656_251);
});

it('uses integer arithmetic for mixed credits, charges, and reservations', function () {
    Queue::fake();
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $this->actingAs($user)->post(route('credits.purchase'), ['amount_n' => '5000000000', 'purchase_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $generation = Generation::factory()->processing()->for($user)->create();
    sendWebhook(pixelforgeObject($generation, 'succeeded'), 'generation.succeeded')->assertNoContent();
    Generation::factory()->processing('gen_other')->for($user)->create();

    $balance = app(Credits::class)->balance($user);
    expect($balance->credits)->toBe(5_542_218_750)
        ->and($balance->reserved)->toBe(467_343_750)
        ->and($balance->available())->toBe(5_074_875_000)
        ->and($balance->toArray())->toBe([
            'available' => ['amount' => '$5.07', 'exact' => '$5.074875000'],
            'reserved' => ['amount' => '$0.47', 'exact' => '$0.467343750'],
        ]);
});

it('enforces ledger sign, shape and uniqueness in Postgres', function (array $invalid, string $constraint) {
    $user = User::factory()->withCredits(Credits::WELCOME)->create();
    $generation = Generation::factory()->succeeded()->for($user)->create();
    $id = (string) Str::uuid();
    app(Credits::class)->purchase($user, $id, 5_000_000_000);
    $row = ['user_id' => $user->id, 'generation_id' => null, 'purchase_id' => null, ...$invalid];
    $row = array_map(fn ($value) => match ($value) {
        'a generation' => $generation->id,
        'same purchase' => $id,
        'new purchase' => (string) Str::uuid(),
        default => $value,
    }, $row);

    expect(fn () => DB::transaction(fn () => DB::table('ledger_entries')->insert($row)))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'negative purchase' => [['type' => 'purchase', 'amount_n' => -5_000_000_000, 'purchase_id' => 'new purchase'], 'ledger_entries_shape'],
    'purchase without ID' => [['type' => 'purchase', 'amount_n' => 5_000_000_000], 'ledger_entries_shape'],
    'positive charge' => [['type' => 'charge', 'amount_n' => 1, 'generation_id' => 'a generation'], 'ledger_entries_shape'],
    'second grant' => [['type' => 'grant', 'amount_n' => 1], 'ledger_entries_one_grant_per_user'],
    'second purchase' => [['type' => 'purchase', 'amount_n' => 5_000_000_000, 'purchase_id' => 'same purchase'], 'ledger_entries_purchase_id_unique'],
]);
