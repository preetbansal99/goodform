<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Post;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ApprovePostRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('approve', $this->route('post'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'review_revision' => ['required', 'integer', 'min:1'],
            'checks' => ['required', 'array:evidence,voice,rights'],
            'checks.evidence' => ['required', 'boolean:strict', 'accepted'],
            'checks.voice' => ['required', 'boolean:strict', 'accepted'],
            'checks.rights' => ['required', 'boolean:strict', 'accepted'],
        ];
    }
}
