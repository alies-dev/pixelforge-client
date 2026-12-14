<?php

use App\Credits\Credits;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('appends just enough opening credit, without changing historical charges', function () {
    $migration = require database_path('migrations/2026_12_08_200000_add_credit_balances.php');
    $migration->down();

    $empty = User::factory()->create();
    $spent = User::factory()->create();
    Generation::factory()->for($spent)->create();
    $finished = Generation::factory()->succeeded()->for($spent)->create();
    $finished->ledgerEntries()->create(['user_id' => $spent->id, 'type' => LedgerEntry::CHARGE, 'amount_n' => -457_781_250]);
    Generation::factory()->succeeded()->create(['user_id' => null])->ledgerEntries()->create([
        'user_id' => null, 'type' => LedgerEntry::CHARGE, 'amount_n' => -457_781_250,
    ]);
    $charges = fn () => DB::table('ledger_entries')->where('type', 'charge')->orderBy('id')
        ->get(['id', 'type', 'user_id', 'generation_id', 'amount_n', 'created_at'])->toArray();
    $before = $charges();

    $migration->up();

    $credits = app(Credits::class);
    expect($credits->balance($empty)->available())->toBe(1_000_000_000)
        ->and($credits->balance($spent)->credits)->toBe(1_000_000_000)
        ->and($credits->balance($spent)->available())->toBe(532_656_250)
        ->and(LedgerEntry::query()->where('type', 'grant')->orderBy('user_id')->pluck('amount_n')->all())
        ->toBe([1_000_000_000, 1_457_781_250])
        ->and($charges())->toEqual($before);

    $migration->down();

    expect(DB::table('ledger_entries')->count())->toBe(2)
        ->and($charges())->toEqual($before);
});

it('opens only accounts that missed their grant, including legacy charges, and can be rerun', function () {
    $empty = User::factory()->create();
    $spent = User::factory()->create();
    $alreadyFunded = User::factory()->withCredits(500_000_000)->create();
    $generation = Generation::factory()->succeeded()->for($spent)->create();
    $charge = $generation->ledgerEntries()->create([
        'user_id' => $spent->id,
        'type' => LedgerEntry::CHARGE,
        'amount_n' => -457_781_250,
    ]);

    $this->artisan('credits:open')->assertSuccessful();
    $this->artisan('credits:open')->assertSuccessful();

    expect(LedgerEntry::query()->where('type', LedgerEntry::GRANT)->orderBy('user_id')->pluck('amount_n')->all())
        ->toBe([1_000_000_000, 1_457_781_250, 500_000_000])
        ->and($charge->refresh()->amount_n)->toBe(-457_781_250)
        ->and(app(Credits::class)->balance($empty)->available())->toBe(1_000_000_000)
        ->and(app(Credits::class)->balance($spent)->available())->toBe(1_000_000_000)
        ->and(app(Credits::class)->balance($alreadyFunded)->available())->toBe(500_000_000);
});

it('opens a legacy account at admission, so a later catch-up cannot offset the new charge', function () {
    $user = User::factory()->create();
    Generation::factory()->succeeded()->for($user)->create()->ledgerEntries()->create([
        'user_id' => $user->id, 'type' => LedgerEntry::CHARGE, 'amount_n' => -457_781_250,
    ]);
    $grants = fn () => LedgerEntry::query()->where('type', LedgerEntry::GRANT)->pluck('amount_n')->all();

    admitAndSettle($user);
    expect($grants())->toBe([1_457_781_250]);

    $this->artisan('credits:open')->assertSuccessful();

    expect($grants())->toBe([1_457_781_250])
        ->and(app(Credits::class)->balance($user)->available())->toBe(1_000_000_000 - 457_781_250);
});
