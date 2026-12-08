<?php

use App\Http\Controllers\MinerController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('miners', [MinerController::class, 'index'])->name('miners.index');
    Route::post('miners', [MinerController::class, 'store'])->name('miners.store');

    Route::patch('miners/{miner}/pool', [MinerController::class, 'updatePool'])
        ->middleware('throttle:pool-updates')
        ->name('miners.pool.update');
});
