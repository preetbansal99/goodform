<?php

declare(strict_types=1);

return [
    'provider' => env('GOODFORM_BRAIN_PROVIDER') ?: env('AI_TEXT_PROVIDER') ?: 'openai',
    'model' => env('GOODFORM_BRAIN_MODEL'),
    'chatgpt_plan' => env('GOODFORM_CHATGPT_PLAN', true),
];
