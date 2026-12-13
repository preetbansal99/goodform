<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Idea;

use App\Models\Idea;
use App\Services\ChatGptPlan;
use App\Support\AiPromptRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateIdeaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Idea::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $consentRequired = ($this->boolean('include_brand_profile') || $this->filled('channel_id'))
            && ! (ChatGptPlan::available() && app(ChatGptPlan::class)->connection($this->user()->currentWorkspace->id, $this->user()->id)?->allows('ideas'));
        $usesBrand = $this->boolean('include_brand_profile') && filled($this->user()->currentWorkspace->goodform_brand_profile);
        $answers = $usesBrand ? 'nullable' : 'required';

        return [
            'include_brand_profile' => ['sometimes', 'boolean'],
            'channel_id' => ['nullable', 'uuid'],
            'workspace_consent' => [Rule::when($consentRequired, ['required', 'accepted'])],
            'business' => [$answers, 'string', 'max:1000'],
            'audience' => [$answers, 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:'.AiPromptRules::PROMPT_MAX_LENGTH],
        ];
    }
}
