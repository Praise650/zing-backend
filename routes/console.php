<?php

use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:clear-resets')->daily();

// D19: drop delivered or expired content, and close runs that never finished.
Artisan::command('generations:purge', function () {
    Generation::where('expires_at', '<=', now())->where(fn ($query) => $query
        ->whereNotNull('input')->orWhereNotNull('result'))
        ->update(['input' => null, 'result' => null]);

    Generation::whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
        ->where('queued_at', '<=', now()->subMinutes(config('ai.abandoned_after_minutes')))
        ->get()->each->abandon();
})->purpose('Purge study content and close abandoned generations');

Schedule::command('generations:purge')->everyFiveMinutes();
