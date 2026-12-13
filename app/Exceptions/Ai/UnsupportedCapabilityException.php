<?php

declare(strict_types=1);

namespace App\Exceptions\Ai;

use RuntimeException;

class UnsupportedCapabilityException extends RuntimeException
{
    /**
     * @param  list<string>  $missingCapabilities
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly array $missingCapabilities,
    ) {
        parent::__construct(sprintf(
            'Model [%s/%s] does not support required capabilities: %s.',
            $provider,
            $model,
            implode(', ', $missingCapabilities),
        ));
    }
}
