<?php

namespace App\Providers;

use App\Services\Generation\HuggingFaceStudyModel;
use App\Services\Generation\StudyModel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(StudyModel::class, HuggingFaceStudyModel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Emailed links must never be built from a request's Host header.
        URL::useOrigin(config('app.url'));

        // General ceiling for the whole API; sensitive routes add stricter limits.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // Guessing and mail flooding: per account from one address, and per address.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by('email:'.Str::lower((string) $request->string('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        // Uploads are read during the request, which takes real work.
        RateLimiter::for('generate', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()->getAuthIdentifier()));

        // Signed-in actions that check a password or send mail.
        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()->getAuthIdentifier()));
    }
}
