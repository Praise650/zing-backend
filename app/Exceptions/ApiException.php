<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** An HTTP error with its own stable code and a message safe to show the user. */
class ApiException extends HttpException
{
    public function __construct(
        int $status,
        public readonly string $errorCode,
        string $message,
        array $headers = [],
    ) {
        parent::__construct($status, $message, headers: $headers);
    }
}
