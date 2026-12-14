<?php

use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

it('alerts on every negative account but not on zero or positive credit', function () {
    Log::spy();
    $negative = User::factory()->withCredits(500_000_000)->create();
    Generation::factory()->succeeded()->for($negative)->create()->ledgerEntries()->create([
        'user_id' => $negative->id,
        'type' => LedgerEntry::CHARGE,
        'amount_n' => -32_656_251,
    ]);
    Generation::factory()->for($negative)->create();
    $unfunded = Generation::factory()->create();
    Generation::factory()->for(User::factory()->withCredits(467_343_750))->create();
    User::factory()->withCredits(1_000_000_000)->create();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->artisan('credits:check')->assertFailed();

    expect($queries)->toBe(1);

    Log::shouldHaveReceived('alert')->twice();
    Log::shouldHaveReceived('alert')->with('Negative available credit', ['user_id' => $negative->id, 'available_n' => -1])->once();
    Log::shouldHaveReceived('alert')->with('Negative available credit', ['user_id' => $unfunded->user_id, 'available_n' => -467_343_750])->once();
});
