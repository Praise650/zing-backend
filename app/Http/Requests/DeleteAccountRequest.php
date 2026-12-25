<?php

namespace App\Http\Requests;

class DeleteAccountRequest extends ApiRequest
{
    public function rules(): array
    {
        return ['password' => ['required', 'current_password:sanctum']];
    }
}
