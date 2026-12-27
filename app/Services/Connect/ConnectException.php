<?php

namespace App\Services\Connect;

use RuntimeException;
use Throwable;

class ConnectException extends RuntimeException
{
    public function __construct(string $message = '', public readonly int $status = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
