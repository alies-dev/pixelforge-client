<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Inertia\Testing\AssertableInertia;

it('tells the page whether the user is an operator', function (bool $operator) {
    $user = $operator ? User::factory()->operator()->create() : User::factory()->create();

    $this->actingAs($user)->get('/generations')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.isOperator', $operator));
})->with(['operator' => true, 'everyone else' => false]);

it('never makes a user an operator from a request', function () {
    $this->post(route('register.store'), [
        'name' => 'Eve',
        'email' => 'eve@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'is_operator' => '1',
    ])->assertSessionHasNoErrors();

    $eve = User::query()->where('email', 'eve@example.com')->sole();

    $this->actingAs($eve)
        ->patch(route('profile.update'), ['name' => 'Eve', 'email' => 'eve@example.com', 'is_operator' => '1'])
        ->assertSessionHasNoErrors();

    expect($eve->fresh()?->is_operator)->toBeFalse();
});

it('refuses is_operator in mass assignment on the model itself', function () {
    (new User)->fill(['name' => 'Eve', 'email' => 'eve@example.com', 'is_operator' => true]);
})->throws(MassAssignmentException::class, 'is_operator');

it('grants and revokes operator access by email', function () {
    $user = User::factory()->create(['email' => 'ops@example.com']);

    $this->artisan('operator:grant', ['email' => 'ops@example.com'])->assertSuccessful();
    expect($user->fresh()?->is_operator)->toBeTrue();

    $this->artisan('operator:grant', ['email' => 'ops@example.com', '--revoke' => true])->assertSuccessful();
    expect($user->fresh()?->is_operator)->toBeFalse();
});

it('creates nobody for an unknown email', function () {
    $this->artisan('operator:grant', ['email' => 'nobody@example.com'])
        ->expectsOutputToContain('No user has the email nobody@example.com.')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('seeds the demo account as the operator', function () {
    (new DatabaseSeeder)->run();
    (new DatabaseSeeder)->run();

    expect(User::query()->sole()->is_operator)->toBeTrue();
});
