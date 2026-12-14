<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PurchaseCreditsController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generations')->name('home');

Route::middleware('auth')->group(function () {
    Route::get('generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::post('generations', [GenerationController::class, 'store'])
        ->middleware('throttle:generations.store')
        ->name('generations.store');
    Route::post('generations/estimate', [GenerationController::class, 'estimate'])
        ->middleware('throttle:120,1')
        ->name('generations.estimate');
    Route::get('generations/{generation}/image', [GenerationController::class, 'image'])->name('generations.image');
    Route::get('admin/report', AdminReportController::class)
        ->can('view-admin-report')
        ->name('admin.report');
    Route::post('credits/purchases', PurchaseCreditsController::class)
        ->middleware('throttle:10,1,credits.purchase:')
        ->name('credits.purchase');
});

require __DIR__.'/settings.php';
