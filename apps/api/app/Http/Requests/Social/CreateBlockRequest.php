<?php

declare(strict_types=1);

namespace App\Http\Requests\Social;

use App\Domain\Identity\Support\Normalizer;
use Illuminate\Foundation\Http\FormRequest;

final class CreateBlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            $this->merge(['username' => Normalizer::username($this->input('username'))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'exists:users,username'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:140'],
        ];
    }
}
