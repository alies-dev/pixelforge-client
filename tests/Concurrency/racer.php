<?php

/*
 * One racer for RaceTest: boots the app, waits for the shared start instant, then does its part, so
 * several PHP processes (several Postgres connections) hit the same rows at the same moment.
 */

use App\Generations\FillPixelforgeSlots;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
[, $race, $startAt] = $argv;

$start = static function () use ($startAt): void {
    usleep(max(0, (int) (((float) $startAt - microtime(true)) * 1_000_000)));
};

if ($race === 'webhook') {
    $kernel = $app->make(HttpKernel::class);
    $kernel->bootstrap();
    $request = Request::create('/webhooks/pixelforge', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => (string) getenv('RACE_SIGNATURE'),
    ], content: (string) getenv('RACE_BODY'));

    $start();
    echo $kernel->handle($request)->getStatusCode();
} else {
    $app->make(ConsoleKernel::class)->bootstrap();

    $start();
    echo $app->make(FillPixelforgeSlots::class)()->count();
}
