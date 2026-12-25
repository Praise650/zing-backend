<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

abstract class ApiRequest extends FormRequest
{
    /** Emails are stored and compared in lower case. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    public function deviceName(): string
    {
        return $this->validated('device_name') ?? 'mobile';
    }
}
