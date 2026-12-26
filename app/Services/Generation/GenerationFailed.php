<?php

namespace App\Services\Generation;

use App\Enums\GenerationError;
use RuntimeException;

class GenerationFailed extends RuntimeException
{
    public function __construct(
        public readonly GenerationError $error,
        /** False when the provider certainly did not charge for the attempt. */
        public readonly bool $mayBeBilled = true,
    ) {
        parent::__construct($error->value);
    }
}
