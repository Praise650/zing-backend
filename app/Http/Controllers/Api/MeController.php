<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteAccountRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;

use function Illuminate\Support\defer;

class MeController extends Controller
{
    public function show(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();
        $user->fill($request->safe()->only(['name', 'email']));
        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            // A reset link mailed to the old address must stop working.
            Password::deleteToken((clone $user)->forceFill(['email' => $user->getOriginal('email')]));
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            defer(fn () => $user->sendEmailVerificationNotification());
        }

        return new UserResource($user);
    }

    public function destroy(DeleteAccountRequest $request, AccountService $accounts): Response
    {
        $accounts->delete($request->user());

        return response()->noContent();
    }
}
