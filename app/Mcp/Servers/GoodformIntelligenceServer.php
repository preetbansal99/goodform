<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Enums\Mcp\Method;
use App\Mcp\Methods\ListToolsWithSecuritySchemes;
use App\Mcp\Resources\Goodform\BrandProfileResource;
use App\Mcp\Resources\Goodform\LearningMemoryResource;
use App\Mcp\Resources\Goodform\TrendsLatestResource;
use App\Mcp\Tools\Goodform\CreateLearningExperimentTool;
use App\Mcp\Tools\Goodform\GetAudienceInsightsTool;
use App\Mcp\Tools\Goodform\GetBrandProfileTool;
use App\Mcp\Tools\Goodform\GetLearningJournalTool;
use App\Mcp\Tools\Goodform\PrepareBrainBriefTool;
use App\Mcp\Tools\Goodform\RefreshTrendsTool;
use App\Mcp\Tools\Goodform\RequestHumanReviewTool;
use App\Mcp\Tools\Goodform\SearchTrendItemsTool;
use App\Mcp\Tools\Goodform\UpdateBrandProfileTool;
use App\Mcp\Tools\Platform\ListContentTypesTool;
use App\Mcp\Tools\Post\CreatePostTool;
use App\Mcp\Tools\Post\GetPostTool;
use App\Mcp\Tools\Post\ListPostsTool;
use App\Mcp\Tools\Post\UpdatePostTool;
use App\Mcp\Tools\SocialAccount\ListSocialAccountsTool;
use App\Mcp\Tools\Workspace\GetWorkspaceTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Icon;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Goodform Intelligence')]
#[Version('1.0.0')]
#[Icon('apple-touch-icon.png', mimeType: 'image/png')]
#[Instructions('Goodform Intelligence is a focused creator research, strategy, and drafting MCP server. Read workspace://goodform/brand-profile, workspace://goodform/trends/latest, and workspace://goodform/learning/prospective-memory before drafting. Use search-trend-items-tool and refresh-trends-tool for public trend signals, get-audience-insights-tool for Instagram audience context, prepare-brain-brief-tool for grounded strategy briefs, and create-post-tool / update-post-tool to prepare drafts. Every post requires human review of its exact revision in the Goodform web workspace before scheduling or publishing: call request-human-review-tool to submit a draft and hand off the review_url to a human reviewer. Never attempt to self-approve posts.')]
class GoodformIntelligenceServer extends Server
{
    public int $defaultPaginationLength = 50;

    public int $maxPaginationLength = 100;

    protected array $tools = [
        GetWorkspaceTool::class,
        ListSocialAccountsTool::class,
        ListContentTypesTool::class,

        GetBrandProfileTool::class,
        UpdateBrandProfileTool::class,
        SearchTrendItemsTool::class,
        RefreshTrendsTool::class,
        GetLearningJournalTool::class,
        CreateLearningExperimentTool::class,
        GetAudienceInsightsTool::class,
        PrepareBrainBriefTool::class,

        ListPostsTool::class,
        GetPostTool::class,
        CreatePostTool::class,
        UpdatePostTool::class,
        RequestHumanReviewTool::class,
    ];

    protected array $resources = [
        BrandProfileResource::class,
        TrendsLatestResource::class,
        LearningMemoryResource::class,
    ];

    protected array $prompts = [];

    protected function boot(): void
    {
        $this->addMethod(Method::ToolsList->value, ListToolsWithSecuritySchemes::class);
    }
}
