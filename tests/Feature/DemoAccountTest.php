<?php

use App\Credits\Credits;
use App\Models\LedgerEntry;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

function demoUser(): User
{
    (new DatabaseSeeder)->run();

    return User::query()->where('email', 'demo@pixelforge.test')->sole();
}

it('seeds only the demo user, with the configured password and one starting credit, any number of times', function () {
    demoUser();
    $demo = demoUser();

    expect(User::query()->count())->toBe(1)
        ->and(Hash::check('demo-password', $demo->password))->toBeTrue()
        ->and($demo->isDemo())->toBeTrue()
        ->and(LedgerEntry::query()->sole()->only(['user_id', 'type', 'amount_n']))
        ->toBe(['user_id' => $demo->id, 'type' => 'grant', 'amount_n' => Credits::WELCOME]);
});

it('refuses to seed a demo user without a password', function () {
    config(['app.demo_user.password' => '']);

    (new DatabaseSeeder)->run();
})->throws(RuntimeException::class, 'DEMO_USER_PASSWORD');

it('keeps the demo account\'s credentials and security settings fixed', function (string $method, string $route, array $data) {
    $demo = demoUser();
    $before = $demo->getAttributes();

    $this->actingAs($demo)
        ->from(route('profile.edit'))
        ->call($method, route($route), $data)
        ->assertRedirect(route('profile.edit'))
        ->assertInertiaFlash('toast.type', 'error');

    expect($demo->fresh()?->getAttributes())->toBe($before);
})->with([
    'email' => ['PATCH', 'profile.update', ['name' => 'Demo', 'email' => 'mine@example.com']],
    'password' => ['PUT', 'user-password.update', ['current_password' => 'demo-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1']],
    'account deletion' => ['DELETE', 'profile.destroy', ['password' => 'demo-password']],
    'two-factor' => ['POST', 'two-factor.enable', []],
]);

it('refuses passkey registration for the demo account', function () {
    $this->actingAs(demoUser())->postJson(route('passkey.store'), [])->assertForbidden();
});

it('lets the demo account generate', function () {
    Queue::fake();
    fakePricing();

    $this->actingAs(demoUser())
        ->post('/generations', ['prompt' => 'A fox', 'size' => '1024x1024', 'quality' => 'low', 'quoted_max_n' => '1000000000'])
        ->assertSessionHasNoErrors();
});

it('leaves other users\' settings alone', function () {
    demoUser();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Someone', 'email' => 'someone@example.com'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()?->email)->toBe('someone@example.com');
});
