<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/** Rejects webhooks not signed with our secret over the raw body, or signed more than 5 minutes away from now. */
final class VerifyPixelforgeSignature
{
    private const int TOLERANCE_SECONDS = 300;

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = Config::string('services.pixelforge.webhook_secret');
        $signature = [];

        foreach (explode(',', (string) $request->header('Pixelforge-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $signature[$key] = $value;
        }

        $timestamp = $signature['t'] ?? '';
        $expected = hash_hmac('sha256', "{$timestamp}.{$request->getContent()}", $secret);

        abort_unless(
            $secret !== ''
                && ctype_digit($timestamp)
                && abs(now()->getTimestamp() - (int) $timestamp) <= self::TOLERANCE_SECONDS
                && hash_equals($expected, $signature['v1'] ?? ''),
            400,
            'Invalid Pixelforge signature.',
        );

        return $next($request);
    }
}
