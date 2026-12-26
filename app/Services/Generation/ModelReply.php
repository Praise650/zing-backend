<?php

namespace App\Services\Generation;

final readonly class ModelReply
{
    public function __construct(
        public string $content,
        public string $finishReason,
        public int $inputTokens,
        public int $outputTokens,
    ) {}
}
