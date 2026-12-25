<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends ApiRequest
{
    public function rules(): array
    {
        $changesEmail = $this->has('email') && $this->input('email') !== $this->user()->email;

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($this->user())],
            // A borrowed token alone must not be able to take over the account.
            'current_password' => $changesEmail ? ['required', 'current_password:sanctum'] : ['nullable'],
        ];
    }
}
