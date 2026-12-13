<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\BuildCarouselDeck;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\Models\CarouselTemplate;
use Illuminate\Support\Str;

final class GenerateCarouselDeckAction implements AgentNativeAction
{
    public function __construct(
        private readonly BuildCarouselDeck $builder,
    ) {}

    public function name(): string
    {
        return 'generate-carousel-deck';
    }

    public function description(): string
    {
        return 'Generate a brand-kit or custom-template carousel slide deck (9:16 Story, 4:5 Feed, or 1:1 Square) with optional auto-generated slide artwork.';
    }

    public function httpMethod(): string
    {
        return 'POST';
    }

    public function ability(): string
    {
        return 'view';
    }

    public function privacy(): ActionPrivacy
    {
        return new ActionPrivacy(
            persistInChatHistory: true,
            persistInBrowser: true,
            requiresHumanReview: false,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['topic'],
            'properties' => [
                'topic' => ['type' => 'string', 'maxLength' => 200],
                'points' => ['type' => 'array', 'items' => ['type' => 'string']],
                'cta' => ['type' => 'string', 'maxLength' => 200],
                'aspect_ratio' => ['type' => 'string', 'enum' => ['9:16', '4:5', '1:1']],
                'template_id' => ['type' => 'string', 'format' => 'uuid'],
                'auto_generate_images' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'topic' => ['required', 'string', 'max:200'],
            'points' => ['nullable', 'array', 'max:8'],
            'points.*' => ['string', 'max:400'],
            'cta' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'template_id' => ['nullable', 'uuid'],
            'auto_generate_images' => ['nullable', 'boolean'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $template = null;
        $templateId = $input['template_id'] ?? null;
        if (is_string($templateId) && Str::isUuid($templateId)) {
            $template = CarouselTemplate::query()
                ->where('workspace_id', $context->workspace->id)
                ->find($templateId);
        }

        return $this->builder->build(
            workspace: $context->workspace,
            topic: (string) $input['topic'],
            points: (array) ($input['points'] ?? []),
            cta: (string) ($input['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($input['aspect_ratio'] ?? ($template?->aspect_ratio ?? '4:5')),
            template: $template,
            autoGenerateImages: (bool) ($input['auto_generate_images'] ?? false),
        );
    }
}
