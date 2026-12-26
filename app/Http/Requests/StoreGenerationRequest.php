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
            // Exactly one of the two.
            'text' => ['required_without:file', 'prohibits:file', 'string', 'max:'.config('ai.max_characters')],
            'file' => ['file', 'max:'.config('ai.files.max_kilobytes')],
        ];
    }

    public function messages(): array
    {
        $tooLarge = 'This file is too large. The limit is '.(config('ai.files.max_kilobytes') / 1024).' MB.';

        return [
            'text.required_without' => 'There is nothing to generate from. Please import the material again.',
            'text.prohibits' => 'Send either text or a file, not both.',
            'file.max' => $tooLarge,
            // PHP refused the upload, almost always for its size.
            'file.uploaded' => $tooLarge,
            'text.max' => 'This material is too long. The limit is '.number_format(config('ai.max_characters')).' characters.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }
}
