<?php

use App\Jobs\CopyGenerationImage;
use App\Models\Generation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
});

it('keeps our own copy of the PNG', function () {
    $generation = Generation::factory()->succeeded()->create();
    Http::fake(['pixelforge.promptedit.dev/images/*' => Http::response('PNG bytes')]);

    (new CopyGenerationImage($generation->id))->handle();

    expect($generation->refresh()->image_path)->toBe("generations/{$generation->id}.png");
    Storage::assertExists($generation->image_path, 'PNG bytes');
});

it('lets the queue retry when the download fails', function () {
    $generation = Generation::factory()->succeeded()->create();
    Http::fake(['pixelforge.promptedit.dev/images/*' => Http::response('', 500)]);

    expect(fn () => (new CopyGenerationImage($generation->id))->handle())->toThrow(Exception::class);
    expect($generation->refresh()->image_path)->toBeNull();
});

it('does nothing once copied, or once the URL has expired', function (array $state) {
    $generation = Generation::factory()->succeeded()->create($state);

    (new CopyGenerationImage($generation->id))->handle();

    Http::assertNothingSent();
})->with([
    'already copied' => [['image_path' => 'generations/done.png']],
    'expired' => [['image_url_expires_at' => now()->subMinute()]],
]);
