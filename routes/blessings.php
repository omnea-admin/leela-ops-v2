<?php

use Illuminate\Support\Facades\Route;
use Leela\Ops\Blessings\Http\BlessingController;

// Public. Registered by OpsServiceProvider under config('leela-ops.blessings.prefix') when blessings are switched on.
Route::post('session', [BlessingController::class, 'session'])->middleware('throttle:20,1')->name('blessings.session');
Route::post('me', [BlessingController::class, 'me'])->middleware('throttle:60,1')->name('blessings.me');
Route::post('claim', [BlessingController::class, 'claim'])->middleware('throttle:60,1')->name('blessings.claim');
