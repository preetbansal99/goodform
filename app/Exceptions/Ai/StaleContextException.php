<?php

declare(strict_types=1);

namespace App\Exceptions\Ai;

use Symfony\Component\HttpKernel\Exception\HttpException;

class StaleContextException extends HttpException
{
    public function __construct(
        public readonly string $errorCode = 'STALE_CONTEXT',
        string $message = 'Workspace context changed since this brief or agent run started. Rehydrate context before retrying.',
    ) {
        parent::__construct(409, $message);
    }
}
