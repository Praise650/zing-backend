<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;

class EmailVerificationController extends Controller
{
    /** The signed link is the proof; the browser needs no session. */
    public function __invoke(string $id, string $hash): View
    {
        $user = User::findOrFail($id);

        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return view('auth.message', [
            'title' => 'Email verified',
            'message' => 'Thank you. You can return to Zing now.',
        ]);
    }
}
