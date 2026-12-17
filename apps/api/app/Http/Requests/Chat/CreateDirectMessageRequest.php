<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Domain\Identity\Support\Normalizer;
use Illuminate\Foundation\Http\FormRequest;

final class CreateDirectMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('recipient_username'))) {
            $this->merge(['recipient_username' => Normalizer::username($this->input('recipient_username'))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'recipient_username' => ['required', 'string', 'exists:users,username'],
            'body' => ['required', 'string', 'min:1', 'max:500'],
        ];
    }
}
