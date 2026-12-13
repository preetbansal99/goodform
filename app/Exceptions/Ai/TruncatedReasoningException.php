<?php

declare(strict_types=1);

namespace App\Exceptions\Ai;

use RuntimeException;

class TruncatedReasoningException extends RuntimeException
{
    public function __construct(string $message = 'Model output ended inside an unclosed <think> reasoning block.')
    {
        parent::__construct($message);
    }
}
