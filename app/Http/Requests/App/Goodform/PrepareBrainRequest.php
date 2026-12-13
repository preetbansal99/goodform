<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Goodform;

use App\Enums\BrainFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PrepareBrainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->user()->currentWorkspace);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'format' => ['required', Rule::enum(BrainFormat::class)],
            'niche' => ['required', 'string', 'max:200'],
            'voice' => ['required', 'string', 'max:1000'],
            'goal' => ['required', 'string', 'max:200'],
            'brief' => ['required', 'string', 'max:2500'],
            'channel_id' => ['nullable', 'uuid'],
            'source_id' => ['nullable', 'uuid', 'required_if:include_visual,1'],
            'include_visual' => ['sometimes', 'boolean'],
            'include_brand_profile' => ['sometimes', 'boolean'],
            'include_trends' => ['required', 'boolean'],
        ];
    }
}
