<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Support\SessionKey;

/** @return array<string, mixed> the Inertia page object of a response */
function inertiaPage(string $uri, array $headers = []): array
{
    return test()->get($uri, $headers)->assertOk()->viewData('page');
}

it('encrypts the history of every page a signed-in user sees, whichever route renders it', function (Closure $uri, array $headers) {
    Http::fake(['*/usage*' => Http::response(['object' => 'usage', 'data' => [['date' => '2026-12-07', 'generations' => 0, 'cost_usd' => '0.000000000']]])]);
    $this->actingAs(User::factory()->operator()->create());

    $page = inertiaPage($uri(), $headers);

    expect($page['encryptHistory'] ?? false)->toBeTrue()
        ->and($page)->not->toHaveKey('clearHistory');
})->with([
    'generations' => [fn () => '/generations', []],
    'admin report' => [fn () => '/admin/report?from=2026-12-07&to=2026-12-07', []],
    'deferred comparison' => [fn () => '/admin/report?from=2026-12-07&to=2026-12-07', ['X-Inertia-Partial-Component' => 'admin/Report', 'X-Inertia-Partial-Data' => 'reconciliation']],
    'profile settings' => [fn () => '/settings/profile', []],
    'Fortify password confirmation' => [fn () => route('password.confirm'), []],
]);

it('clears the history on every guest page, every time', function (Closure $uri) {
    $first = inertiaPage($uri());
    $second = inertiaPage($uri());

    expect($first['clearHistory'] ?? false)->toBeTrue()
        ->and($second['clearHistory'] ?? false)->toBeTrue()
        ->and($first)->not->toHaveKey('encryptHistory');
})->with([
    'login' => [fn () => route('login')],
    'register' => [fn () => route('register')],
    'forgot password' => [fn () => route('password.request')],
    'reset password' => [fn () => route('password.reset', ['token' => 'token'])],
    'two-factor challenge' => [function () {
        test()->withSession(['login.id' => User::factory()->withTwoFactor()->create()->id]);

        return route('two-factor.login');
    }],
]);

it('leaves no history clear pending after a guest JSON request, which renders no page', function () {
    // The passkey sign-in fetches its options as JSON; a flag left behind would reach the first signed-in page.
    $this->getJson(route('passkey.login-options'))->assertOk()->assertSessionMissing(SessionKey::CLEAR_HISTORY);

    expect(inertiaPage(route('login'))['clearHistory'] ?? false)->toBeTrue();
});

it('clears the history where signing out lands, even after another request rendered a guest page first', function (Closure $signOut) {
    $this->actingAs(User::factory()->operator()->create());
    inertiaPage('/generations');

    $signOut();

    // A poll from the old page, still running, follows its redirect to the login page first.
    $this->get('/generations', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'generations/Index', 'X-Inertia-Partial-Data' => 'generations'])
        ->assertRedirect(route('login'));
    expect(inertiaPage(route('login'))['clearHistory'] ?? false)->toBeTrue()
        // The browser's own landing still clears.
        ->and(inertiaPage(route('login'))['clearHistory'] ?? false)->toBeTrue();
})->with([
    'logout' => [fn () => test()->post(route('logout'))->assertRedirect(route('home'))],
    'account deletion' => [fn () => test()->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/')],
]);
