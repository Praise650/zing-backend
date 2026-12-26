<?php

namespace App\Services\Generation;

/** The AI provider. Tests replace it with a fake. */
interface StudyModel
{
    public function name(): string;

    public function configured(): bool;

    /**
     * @param  list<array{role: string, content: string|array}>  $messages
     * @param  array<string, mixed>  $schema  JSON schema the reply must follow
     *
     * @throws GenerationFailed
     */
    public function complete(array $messages, array $schema): ModelReply;
}
