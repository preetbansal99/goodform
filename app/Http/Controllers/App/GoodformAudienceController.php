<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\RefreshInstagramAudience;
use App\Actions\Goodform\BuildInstagramAudience;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class GoodformAudienceController extends Controller
{
    public function index(Request $request): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);
        $request->validate(['channel' => ['sometimes', 'uuid']]);
        $channels = BuildInstagramAudience::channels($workspace)->get();
        $selected = $request->filled('channel') ? $channels->findOrFail($request->input('channel')) : $channels->first();

        return Inertia::render('goodform/Audience', [
            'channelOptions' => $channels->map(fn (SocialAccount $channel): array => [
                'id' => $channel->id, 'label' => $channel->handle_label ?: $channel->display_label,
            ]),
            'channelId' => $selected?->id,
            'audience' => $selected ? BuildInstagramAudience::summary($workspace, $selected) : null,
            'references' => $selected ? BuildInstagramAudience::references($workspace, $selected)
                ->latest('updated_at')->orderBy('id')->get(['id', 'kind', 'label', 'note']) : [],
            'canEdit' => $request->user()->can('update', $workspace),
        ]);
    }

    public function refresh(Request $request, string $channel, RefreshInstagramAudience $refresh): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);
        $selected = $this->channel($workspace, $channel);
        $refresh->execute($selected, $request->boolean('manual'));

        return to_route('goodform.audience.index', ['channel' => $selected->id], 303);
    }

    public function store(Request $request, string $channel): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        $selected = $this->channel($workspace, $channel);
        $isAccount = $request->input('kind') === 'account';
        $request->merge(['label' => Str::of($request->string('label'))->trim()->toString()]);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['account', 'highlight'])],
            'label' => $isAccount ? ['required', 'string', 'regex:/^@?[a-zA-Z0-9._]{1,30}$/D']
                : ['required', 'string', 'max:100'],
            'note' => [$isAccount ? 'nullable' : 'required', 'string', 'max:1500'],
        ], ['label.regex' => 'Enter the Instagram handle, such as @campusclub.']);
        $label = $isAccount ? Str::lower(ltrim($data['label'], '@')) : $data['label'];
        BuildInstagramAudience::references($workspace, $selected)->updateOrCreate([
            'workspace_id' => $workspace->id, 'social_account_id' => $selected->id,
            'kind' => $data['kind'], 'reference_key' => Str::lower($label),
        ], ['label' => $label, 'note' => data_get($data, 'note')]);

        return to_route('goodform.audience.index', ['channel' => $selected->id], 303);
    }

    public function destroy(Request $request, string $channel, string $reference): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        $selected = $this->channel($workspace, $channel);
        BuildInstagramAudience::references($workspace, $selected)->findOrFail($reference)->delete();

        return to_route('goodform.audience.index', ['channel' => $selected->id], 303);
    }

    private function channel(Workspace $workspace, string $id): SocialAccount
    {
        return BuildInstagramAudience::channels($workspace)->findOrFail($id);
    }
}
