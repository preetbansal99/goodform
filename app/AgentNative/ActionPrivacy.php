<?php

declare(strict_types=1);

namespace App\AgentNative;

final readonly class ActionPrivacy
{
    public function __construct(
        public bool $persistInChatHistory = true,
        public bool $persistInBrowser = true,
        public bool $requiresHumanReview = false,
    ) {}

    /**
     * @return array{
     *     persistInChatHistory: bool,
     *     persistInBrowser: bool,
     *     requiresHumanReview: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'persistInChatHistory' => $this->persistInChatHistory,
            'persistInBrowser' => $this->persistInBrowser,
            'requiresHumanReview' => $this->requiresHumanReview,
        ];
    }
}
