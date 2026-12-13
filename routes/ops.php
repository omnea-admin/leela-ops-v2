<?php

use Illuminate\Support\Facades\Route;
use Leela\Ops\Auth\Http\OpsAuthController;
use Leela\Ops\Auth\OpsPermissions;

// Registered by OpsServiceProvider under config('leela-ops.routes.prefix') with the web middleware group.
Route::get('login', [OpsAuthController::class, 'login'])->name('ops.login');
Route::get('auth/callback', [OpsAuthController::class, 'callback'])->name('ops.callback')->middleware('throttle:30,1');
Route::post('logout', [OpsAuthController::class, 'logout'])->name('ops.logout');

Route::middleware('ops.auth')->group(function () {
    Route::get('api/me', [OpsAuthController::class, 'me'])->name('ops.me');
});
Route::middleware('ops.auth:'.OpsPermissions::COSTS_VIEW)->group(function () {
    Route::get('api/cost-sheet', [OpsAuthController::class, 'costSheet'])->name('ops.cost-sheet');
});
