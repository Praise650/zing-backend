<?php

use Illuminate\Support\Facades\Route;

// Every route here is served under /api/v1. See docs/api.md.
Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));
