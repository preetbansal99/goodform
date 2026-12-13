<?php

declare(strict_types=1);

namespace App\Exceptions\Ai;

use RuntimeException;

class CircuitOpenException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
    ) {
        parent::__construct("AI provider circuit breaker is open for [{$provider}/{$model}]. Retry later.");
    }
}
