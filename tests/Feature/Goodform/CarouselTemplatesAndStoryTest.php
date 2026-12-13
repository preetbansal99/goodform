<?php

declare(strict_types=1);

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\BuildCarouselDeck;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionRegistry;
use App\Models\CarouselTemplate;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

function makeCarouselWorkspace(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();

    return [$user, $workspace];
}

it('preserves 3-argument BuildCarouselDeck backwards compatibility', function (): void {
    [, $workspace] = makeCarouselWorkspace();

    $deck = app(BuildCarouselDeck::class)->build(
        $workspace,
        'Backwards Compatible Topic',
        ['Point one', 'Point two'],
    );

    expect($deck['aspect_ratio'])->toBe('4:5')
        ->and($deck['dimensions'])->toBe(['width' => 1080, 'height' => 1350])
        ->and($deck['slides'])->toHaveCount(4);
});

it('builds 9:16 Instagram Story decks with safe-zone HTML and fixes light-on-light contrast', function (): void {
    [, $workspace] = makeCarouselWorkspace();

    BrandProfile::update($workspace, "## Colors\n- #FFFFFF\n- #F8FAFC\n- #38BDF8\n");

    $builder = app(BuildCarouselDeck::class);
    $deck = $builder->build(
        workspace: $workspace,
        topic: 'IITR Ghost Mode Story',
        points: ['Poll: True or False?', 'Your invites still count in Ghost Mode.'],
        cta: 'Forward to an IITR friend',
        aspectRatio: '9:16',
        autoGenerateImages: true,
        allowNetwork: false,
    );

    expect($deck['aspect_ratio'])->toBe('9:16')
        ->and($deck['dimensions'])->toBe(['width' => 1080, 'height' => 1920])
        ->and($deck['theme']['bg'])->toBe('#FFFFFF')
        ->and($deck['theme']['fg'])->toBe('#0F172A')
        ->and($deck['slides'][0]['image_data_uri'])->toStartWith('data:image/svg+xml;base64,')
        ->and($deck['slides'][0]['image_source'])->toBe('svg');

    $html = $builder->renderHtml($deck);
    expect($html)
        ->toContain('1080px 1920px')
        ->toContain('220px 84px 280px 84px');
});

it('creates, lists, streams, and applies custom carousel templates via API', function (): void {
    Storage::fake('local');
    [$user, $workspace] = makeCarouselWorkspace();
    Passport::actingAs($user);

    $upload = UploadedFile::fake()->image('story-bg.png', 1080, 1920);

    $createRes = $this->post('/api/v1/goodform/carousel-templates', [
        'name' => 'IITR Frosted Story',
        'aspect_ratio' => '9:16',
        'layout_style' => 'frosted_card',
        'bg_color' => '#DCE8F7',
        'fg_color' => '#0F172A',
        'accent_color' => '#2563EB',
        'background_image' => $upload,
    ], ['Accept' => 'application/json']);

    $createRes->assertCreated();
    $templateId = $createRes->json('data.id');

    $this->getJson('/api/v1/goodform/carousel-templates')
        ->assertOk()
        ->assertJsonPath('data.templates.0.id', $templateId)
        ->assertJsonCount(3, 'data.presets');

    $this->get("/api/v1/goodform/carousel-templates/{$templateId}/image")
        ->assertOk();

    $deckRes = $this->postJson('/api/v1/goodform/carousels/generate', [
        'topic' => 'Story with Custom Template',
        'points' => ['First slide'],
        'aspect_ratio' => '9:16',
        'template_id' => $templateId,
        'auto_generate_images' => true,
    ]);

    $deckRes->assertOk()
        ->assertJsonPath('data.aspect_ratio', '9:16')
        ->assertJsonPath('data.layout_style', 'frosted_card')
        ->assertJsonPath('data.template.id', $templateId)
        ->assertJsonPath('data.theme.bg', '#DCE8F7');
});

it('regenerates slide images on demand and supports Shared Action 9:16 parity', function (): void {
    [$user, $workspace] = makeCarouselWorkspace();
    Passport::actingAs($user);

    $this->postJson('/api/v1/goodform/carousels/images', [
        'topic' => 'Campus Launch',
        'aspect_ratio' => '9:16',
        'theme' => ['bg' => '#141619', 'fg' => '#F8FAFC', 'accent' => '#ECA477'],
        'slides' => ['Slide 1', 'Slide 2'],
    ])
        ->assertOk()
        ->assertJsonCount(2, 'data.images');

    $template = CarouselTemplate::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'name' => 'Action Template',
        'aspect_ratio' => '9:16',
        'layout_style' => 'editorial',
        'bg_color' => '#111827',
        'fg_color' => '#F9FAFB',
        'accent_color' => '#F59E0B',
    ]);

    $result = app(ActionRegistry::class)->execute(
        'generate-carousel-deck',
        [
            'topic' => 'Action Deck',
            'points' => ['One', 'Two'],
            'aspect_ratio' => '9:16',
            'template_id' => $template->id,
            'auto_generate_images' => true,
        ],
        new ActionContext($workspace, $user, 'cli'),
    );

    expect($result['aspect_ratio'])->toBe('9:16')
        ->and($result['layout_style'])->toBe('editorial')
        ->and($result['slides'][0]['image_data_uri'])->toStartWith('data:image/svg+xml;base64,');
});
