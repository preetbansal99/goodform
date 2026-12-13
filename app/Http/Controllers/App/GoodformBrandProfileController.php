<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class GoodformBrandProfileController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        $request->validate([
            'brand_file' => ['nullable', 'required_without:brand_markdown', 'prohibits:brand_markdown', 'file', 'extensions:md', 'max:24'],
            'brand_markdown' => ['nullable', 'required_without:brand_file', 'prohibits:brand_file', 'string', 'max:24576'],
        ], [
            'brand_file.extensions' => 'Choose a Markdown file ending in .md.',
            'brand_file.max' => 'Choose a Markdown file that is 24 KB or smaller.',
        ]);

        $input = $request->hasFile('brand_file') ? 'brand_file' : 'brand_markdown';
        $markdown = $request->file('brand_file')?->get() ?? $request->input('brand_markdown');
        if (is_string($markdown) && strlen($markdown) > 24 * 1024) {
            throw ValidationException::withMessages([$input => 'Use a Markdown profile of 24 KB or smaller.']);
        }
        if (is_string($markdown) && str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }
        if (! is_string($markdown) || ! mb_check_encoding($markdown, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $markdown)
            || ! preg_match('/[^\s\p{Z}]/u', $markdown)) {
            throw ValidationException::withMessages([$input => 'Enter non-empty UTF-8 Markdown.']);
        }

        $workspace->forceFill(['goodform_brand_profile' => $markdown])->save();

        return back(303, [], route('goodform.brain.index', absolute: false));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        $workspace->forceFill(['goodform_brand_profile' => null])->save();

        return back(303, [], route('goodform.brain.index', absolute: false));
    }
}
