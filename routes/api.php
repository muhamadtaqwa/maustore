<?php

use App\Http\Controllers\BotSyncController;
use Illuminate\Support\Facades\Route;

// ==================== TELEGRAM BOT SYNC API (STATELESS) ====================
Route::prefix('bot')->middleware('throttle:120,1')->group(function () {
    Route::get('/catalog', [BotSyncController::class, 'catalog'])->name('bot.catalog');
    Route::post('/stock/deduct', [BotSyncController::class, 'deductStock'])->name('bot.stock.deduct');
    Route::post('/stock/restore', [BotSyncController::class, 'restoreStock'])->name('bot.stock.restore');
});
