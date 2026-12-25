<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Laravel's own "verified" middleware has no error code the app can branch on. */
class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Please verify your email address first.',
                'code' => 'email_not_verified',
            ], 403);
        }

        return $next($request);
    }
}
