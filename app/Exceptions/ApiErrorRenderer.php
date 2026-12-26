<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every API error as {"message", "code", "errors"?}. The Flutter app
 * shows "message" to the user, so it never carries exception details.
 */
class ApiErrorRenderer
{
    private const ERRORS = [
        400 => ['bad_request', 'The request could not be understood.'],
        401 => ['unauthenticated', 'Please sign in to continue.'],
        403 => ['forbidden', 'You are not allowed to do that.'],
        404 => ['not_found', 'We could not find what you were looking for.'],
        405 => ['method_not_allowed', 'That action is not supported.'],
        409 => ['conflict', 'That conflicts with an earlier request.'],
        413 => ['payload_too_large', 'That is too large to upload.'],
        415 => ['unsupported_media_type', 'That type of content is not supported.'],
        429 => ['too_many_requests', 'Too many requests. Please wait a moment and try again.'],
        500 => ['server_error', 'Something went wrong on our side. Please try again.'],
        503 => ['service_unavailable', 'The service is temporarily unavailable. Please try again shortly.'],
    ];

    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        // Returning null leaves the exception to Laravel's default handling.
        if (! $request->is('api/*') || $e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof ValidationException) {
            return response()->json([
                'message' => $e->validator->errors()->first(),
                'code' => 'validation_failed',
                'errors' => $e->errors(),
            ], $e->status);
        }

        if ($e instanceof ApiException) {
            return response()->json(
                ['message' => $e->getMessage(), 'code' => $e->errorCode],
                $e->getStatusCode(),
                $e->getHeaders(),
            );
        }

        [$status, $headers] = match (true) {
            $e instanceof AuthenticationException => [401, []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $e->getHeaders()],
            default => [500, []],
        };

        [$code, $message] = self::ERRORS[$status]
            ?? ($status < 500 ? ['request_failed', 'The request could not be completed.'] : self::ERRORS[500]);

        return response()->json(['message' => $message, 'code' => $code], $status, $headers);
    }
}
