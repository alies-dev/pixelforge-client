<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Keeps the shared demo account usable by every reviewer: its credentials and security settings cannot change. */
final class ProtectDemoAccount
{
    private const array BLOCKED_ROUTES = [
        'profile.update',
        'profile.destroy',
        'user-password.update',
        'two-factor.*',
        'passkey.store',
        'passkey.destroy',
    ];

    private const string MESSAGE = 'The demo account can generate images, but its settings are read-only.';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isDemo() !== true || ! $request->routeIs(...self::BLOCKED_ROUTES) || $request->isMethodSafe()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, self::MESSAGE);
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => self::MESSAGE]);

        return back();
    }
}
