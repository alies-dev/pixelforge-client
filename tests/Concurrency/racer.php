<?php

/*
 * One racer for RaceTest: boots the app, waits for the shared start instant, then does its part, so
 * several PHP processes (several Postgres connections) hit the same rows at the same moment.
 */

use App\Credits\Credits;
use App\Generations\CreateGeneration;
use App\Generations\FillPixelforgeSlots;
use App\Models\User;
use App\Reports\UsageCheckBudget;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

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
} elseif ($race === 'usage-budget') {
    $app->make(ConsoleKernel::class)->bootstrap();
    // Connect before the start instant, so the racers reach the shared counter together.
    DB::connection()->getPdo();

    $start();
    echo $app->make(UsageCheckBudget::class)->reserve();
} elseif ($race === 'usage-pause') {
    $app->make(ConsoleKernel::class)->bootstrap();
    DB::connection()->getPdo();

    $start();
    $app->make(UsageCheckBudget::class)->pauseFor(30);
    echo 'returned';
} else {
    $app->make(ConsoleKernel::class)->bootstrap();

    if ($race === 'submit') {
        // Admission must choose Read Committed even when the connection default differs.
        DB::statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        Http::preventStrayRequests();
        Http::fake(['*/pricing' => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'))]);
        $user = User::query()->findOrFail((int) getenv('RACE_USER'));
        $create = $app->make(CreateGeneration::class);

        $start();
        try {
            $create($user, [
                'prompt' => str_repeat('a', 400),
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
            ], 467_343_750);
            echo 'accepted';
        } catch (ValidationException $exception) {
            echo implode(',', array_keys($exception->errors()));
        }

        return;
    }

    if ($race === 'purchase') {
        $user = User::query()->findOrFail((int) getenv('RACE_USER'));

        $start();
        $app->make(Credits::class)->purchase($user, (string) getenv('RACE_PURCHASE'), 5_000_000_000);
        echo 'purchased';

        return;
    }

    $start();
    echo $app->make(FillPixelforgeSlots::class)()->count();
}
