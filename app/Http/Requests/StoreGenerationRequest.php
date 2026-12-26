<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenerationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'type' => ['required', Rule::in(['pdf', 'note', 'scan', 'pastedText'])],
            'file_name' => ['required', 'string', 'max:255'],
            'text' => ['required', 'string', 'max:'.config('ai.max_characters')],
        ];
    }

    public function messages(): array
    {
        return [
            'text.required' => 'There is no text to generate from. Please import the material again.',
            'text.max' => 'This material is too long. The limit is '.number_format(config('ai.max_characters')).' characters.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }
}
