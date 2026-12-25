<?php

use App\Http\Controllers\Web\EmailVerificationController;
use App\Http\Controllers\Web\PasswordResetController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Pages opened from emailed links (D14).
Route::middleware('throttle:10,1')->group(function () {
    Route::get('email/verify/{id}/{hash}', EmailVerificationController::class)
        ->middleware('signed')->name('verification.verify');
    Route::get('reset-password/{token}', [PasswordResetController::class, 'show'])->name('password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])->name('password.update');
});
