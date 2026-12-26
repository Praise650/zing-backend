<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GenerationController;
use App\Http\Controllers\Api\MeController;
use Illuminate\Support\Facades\Route;

// Every route here is served under /api/v1. See docs/api.md.
Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));

Route::prefix('auth')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:account');
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('generations', [GenerationController::class, 'store'])->middleware(['verified.api', 'throttle:generate']);
    Route::get('generations/{id}', [GenerationController::class, 'show'])->whereUuid('id');

    Route::get('me', [MeController::class, 'show']);
    Route::patch('me', [MeController::class, 'update'])->middleware('throttle:account');
    Route::delete('me', [MeController::class, 'destroy'])->middleware('throttle:account');
});
