<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

final class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Inertia keeps every visited page's props in the browser history, and Back renders them without a request. So
     * pages for a signed-in user are encrypted, whichever route renders them, and every page a guest sees (login,
     * register, password reset, two-factor challenge) clears the history, which drops the encryption key. Clearing on
     * every guest render, not once at logout, means no other request (a poll still running, say) can take the only
     * signal: the page the browser lands on after signing out always carries it. JSON requests (the passkey sign-in
     * options, say) render no page, so nothing would take the flag and it would reach the first signed-in page.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $signedIn = $request->user() !== null;
        Inertia::encryptHistory($signedIn);

        if (! $signedIn && $request->isMethodSafe() && ! $request->expectsJson()) {
            Inertia::clearHistory();
        }

        return parent::handle($request, $next);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                'isDemo' => $request->user()?->isDemo() ?? false,
                'isOperator' => $request->user()?->is_operator === true,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
