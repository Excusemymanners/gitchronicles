<?php

namespace App\Http\Requests;

use App\Support\GitHubUrl;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The "Request a repository" form of the public server: a GitHub link, the requester's email, an optional note
 * and a honeypot field ("website", hidden from people with CSS: only a bot fills it, see RequestController).
 */
class SubmitRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Bring the pasted link to its canonical form, like StoreRepositoryRequest does.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('url'))) {
            $this->merge(['url' => GitHubUrl::normalize($this->input('url'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:255', 'regex:'.GitHubUrl::PATTERN],
            'email' => ['required', 'string', 'max:190', 'email:rfc'],
            'note' => ['nullable', 'string', 'max:500'],
            'website' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'url.regex' => __('repositories.invalid_url'),
            'email.email' => __('requests.errors.invalid_email'),
        ];
    }

    /**
     * Whether the hidden field was filled in: a person never sees it, so a bot did.
     */
    public function isBot(): bool
    {
        return filled($this->input('website'));
    }
}
