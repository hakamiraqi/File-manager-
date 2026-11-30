<?php

use App\Http\Controllers\InstallController;
use Illuminate\Support\Facades\Route;

// The browser installer (RedirectToInstaller keeps it reachable only before installation).
Route::prefix('install')->group(function () {
    Route::get('/', [InstallController::class, 'welcome']);
    Route::get('/database', [InstallController::class, 'database']);
    Route::post('/database', [InstallController::class, 'saveDatabase'])->middleware('throttle:20,1');
    Route::get('/admin', [InstallController::class, 'admin']);
    Route::post('/admin', [InstallController::class, 'finish'])->middleware('throttle:20,1');
});
