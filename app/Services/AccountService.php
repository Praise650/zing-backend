<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

class AccountService
{
    /**
     * @return array{token: string, expires_at: string}
     */
    public function issueToken(User $user, string $deviceName): array
    {
        $expiresAt = now()->addDays(config('zing.token_lifetime_days'));

        return [
            'token' => $user->createToken($deviceName, ['*'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /** Signs the user out everywhere. */
    public function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->getKey())->delete();
    }

    /** Removes the account and everything stored about it. */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->revokeAccess($user);
            Password::deleteToken($user);
            $user->delete();
        });
    }
}
