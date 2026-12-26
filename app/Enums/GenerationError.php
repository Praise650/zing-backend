<?php

namespace App\Enums;

/** Why a queued generation failed. The message is shown to the user. */
enum GenerationError: string
{
    case Timeout = 'timeout';
    case Busy = 'provider_busy';
    case Provider = 'provider_error';
    case Refused = 'refused';
    case TooLong = 'output_too_long';
    case InvalidOutput = 'invalid_output';
    case Abandoned = 'abandoned';

    public function message(): string
    {
        return match ($this) {
            self::Timeout => 'This took too long. Please try again.',
            self::Busy => 'The study generator is busy. Please try again in a few minutes.',
            self::Provider => 'We could not reach the study generator. Please try again.',
            self::Refused => 'A study set cannot be made from this material.',
            self::TooLong => 'This material produced too much to process. Try a shorter section.',
            self::InvalidOutput => 'We could not make a study set this time. Please try again.',
            self::Abandoned => 'Generation did not finish. Please try again.',
        };
    }
}
