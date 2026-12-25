<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class PasswordResetController extends Controller
{
    public function show(Request $request, string $token): View
    {
        return view('auth.reset-password', ['token' => $token, 'email' => $request->query('email')]);
    }

    public function update(Request $request, AccountService $accounts): View|RedirectResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $input = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8), 'max:72'],
        ]);

        $status = Password::reset($input, function (User $user, string $password) use ($accounts) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $accounts->revokeAccess($user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            // One message for a bad token and an unknown email alike.
            return back()->withInput($request->only('email'))
                ->withErrors(['email' => 'This reset link is invalid or has expired. Request a new one in the app.']);
        }

        return view('auth.message', [
            'title' => 'Password changed',
            'message' => 'Sign in to Zing with your new password.',
        ]);
    }
}
