<?php

namespace App\Services\Generation;

use App\Enums\GenerationError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HuggingFaceStudyModel implements StudyModel
{
    public function name(): string
    {
        return config('ai.huggingface.model').':'.config('ai.huggingface.provider');
    }

    public function configured(): bool
    {
        return filled(config('ai.huggingface.token'));
    }

    public function complete(array $messages, array $schema): ModelReply
    {
        try {
            $response = Http::withToken(config('ai.huggingface.token'))
                ->connectTimeout(10)
                ->timeout(config('ai.huggingface.timeout'))
                // Only refusals to start are retried; a timeout may already be billed.
                ->retry(2, 2000, fn ($e) => $e instanceof RequestException
                    && in_array($e->response->status(), [429, 503], true), throw: false)
                ->post(config('ai.huggingface.url'), [
                    'model' => $this->name(),
                    'messages' => $messages,
                    'max_tokens' => config('ai.huggingface.max_output_tokens'),
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'study_set', 'schema' => $schema, 'strict' => true],
                    ],
                ]);
        } catch (ConnectionException) {
            throw new GenerationFailed(GenerationError::Timeout);
        }

        if ($response->failed()) {
            // The status only: the body can echo the user's study material.
            Log::error('AI provider request failed', ['status' => $response->status()]);

            throw new GenerationFailed(
                in_array($response->status(), [429, 503], true) ? GenerationError::Busy : GenerationError::Provider,
                mayBeBilled: false,
            );
        }

        return new ModelReply(
            content: (string) $response->json('choices.0.message.content'),
            finishReason: (string) $response->json('choices.0.finish_reason'),
            inputTokens: (int) $response->json('usage.prompt_tokens'),
            outputTokens: (int) $response->json('usage.completion_tokens'),
        );
    }
}
