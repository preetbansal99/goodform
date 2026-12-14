<?php

declare(strict_types=1);

use App\Actions\Goodform\DesignVibeSkill;
use App\Actions\Goodform\GenerateSlideImages;

it('compiles distinct anti-slop prompts for all four design vibes and injects brand palette', function (string $vibe, string $expectedCue): void {
    $skill = new DesignVibeSkill;
    $brand = "# Goodform Studio\nTone: sharp editorial\nPalette: #F4EFE6 #181614 #C84B31";

    $briefs = $skill->buildBriefs(
        concept: 'Ship faster without breaking human review.',
        vibe: $vibe,
        aspectRatio: '4:5',
        count: 3,
        brandMarkdown: $brand,
    );

    expect($briefs)->toHaveCount(3)
        ->and($briefs[0]['angle'])->toBe('hero_object')
        ->and($briefs[1]['angle'])->toBe('environmental_context')
        ->and($briefs[2]['angle'])->toBe('overhead_orthogonal')
        ->and($briefs[0]['prompt'])->toContain($expectedCue)
        ->and($briefs[0]['prompt'])->toContain('#C84B31')
        ->and($briefs[0]['prompt'])->toContain('STRICTLY AVOID:');
})->with([
    'editorial' => ['editorial', 'Editorial'],
    'cult_brand' => ['cult_brand', 'Cult Brand'],
    'swiss_grid' => ['swiss_grid', 'Swiss Grid'],
    'frosted_story' => ['frosted_story', 'Frosted Story'],
]);

it('falls back cleanly to brand-locked SVG plates when offline for both post visuals and carousel slides', function (): void {
    $generator = new GenerateSlideImages;

    $postResult = $generator->generateForPost(
        concept: 'Offline safe editorial visual',
        vibe: 'frosted_story',
        aspectRatio: '9:16',
        count: 2,
        connection: null,
        brandMarkdown: "# Studio\nPalette: #EEF2F6 #0F172A #3B82F6",
        allowNetwork: false,
    );

    expect($postResult['provider'])->toBe('svg')
        ->and($postResult['images'])->toHaveCount(2)
        ->and($postResult['images'][0]['width'])->toBe(1080)
        ->and($postResult['images'][0]['height'])->toBe(1920)
        ->and($postResult['images'][0]['image_data_uri'])->toStartWith('data:image/svg+xml;base64,');

    $slideResult = $generator->generateForSlides(
        slides: [
            ['index' => 1, 'kind' => 'cover', 'headline' => 'Launch day', 'body' => 'Zero fluff.'],
            ['index' => 2, 'kind' => 'body', 'headline' => 'Why it matters', 'body' => 'Clear craft.'],
        ],
        theme: ['bg' => '#0F172A', 'fg' => '#F8FAFC', 'accent' => '#38BDF8'],
        aspectRatio: '9:16',
        allowNetwork: false,
        topic: 'Launch day',
    );

    expect($slideResult)->toHaveCount(2)
        ->and($slideResult[0]['width'])->toBe(1080)
        ->and($slideResult[0]['height'])->toBe(1920)
        ->and($slideResult[0]['image_source'])->toBe('svg')
        ->and($slideResult[0]['prompt'])->toContain('STRICTLY AVOID:');
});

it('injects template fidelity, character consistency, and anti-slop rules for full AI carousel slides', function (): void {
    $skill = new DesignVibeSkill;

    $prompt = $skill->compileSinglePrompt(
        concept: 'IITR Connect has four modes: Friends, Casual Dating, Serious, Open To All.',
        angleIndex: 0,
        vibe: DesignVibeSkill::VIBE_FROSTED_STORY,
        aspectRatio: '9:16',
        characterDescription: 'Minimalist 3D clay campus mascot wearing a blue hoodie',
        hasTemplateReference: true,
        hasCharacterReference: true,
        renderTextInImage: true,
    );

    expect($prompt)
        ->toContain('TEMPLATE FIDELITY:')
        ->toContain('CHARACTER CONSISTENCY:')
        ->toContain('Reference image 2 is the brand character.')
        ->toContain('Minimalist 3D clay campus mascot wearing a blue hoodie')
        ->toContain('TYPOGRAPHY & LAYOUT:')
        ->toContain('STRICTLY AVOID:')
        ->toContain('uncanny AI plastic skin');
});
