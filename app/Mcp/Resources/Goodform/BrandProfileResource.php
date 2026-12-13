<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Goodform;

use App\Actions\Goodform\BrandProfile;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Workspace;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('goodform-brand-profile')]
#[Uri('workspace://goodform/brand-profile')]
#[MimeType('text/markdown')]
#[Description('Current workspace Goodform brand profile Markdown used to ground voice, audience, and editorial guidelines.')]
class BrandProfileResource extends Resource
{
    use AuthorizesMcpTool;

    public function handle(Request $request): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $profile = BrandProfile::read($workspace);

        return Response::text($profile['markdown'] ?? '');
    }
}
