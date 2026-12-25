<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

class AuthController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create($request->safe()->only(['name', 'email', 'password']));

        // Sent after the response: a mail outage must not fail a finished sign-up.
        defer(fn () => $user->sendEmailVerificationNotification());

        return $this->signedIn($user, $request->deviceName())->setStatusCode(201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages(['email' => 'That email or password is incorrect.']);
        }

        return $this->signedIn($user, $request->deviceName());
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /** Answers the same way whether or not the account exists. */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        // Deferred so that response time does not reveal whether mail was sent.
        defer(fn () => Password::sendResetLink(['email' => $email]));

        return response()->json(['data' => [
            'message' => 'If that email has an account, a reset link is on its way.',
        ]]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasVerifiedEmail()) {
            defer(fn () => $user->sendEmailVerificationNotification());
        }

        return response()->json(['data' => [
            'message' => $user->hasVerifiedEmail()
                ? 'Your email address is already verified.'
                : 'We sent you a new verification link.',
        ]]);
    }

    private function signedIn(User $user, string $deviceName): JsonResponse
    {
        return response()->json(['data' => [
            'user' => new UserResource($user),
            ...$this->accounts->issueToken($user, $deviceName),
        ]]);
    }
}
