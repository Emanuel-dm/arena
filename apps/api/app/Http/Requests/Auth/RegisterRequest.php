<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Domain\Identity\Support\Normalizer;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => is_string($this->input('email'))
                ? Normalizer::email($this->input('email'))
                : $this->input('email'),
            'username' => is_string($this->input('username'))
                ? Normalizer::username($this->input('username'))
                : $this->input('username'),
            'display_name' => is_string($this->input('display_name'))
                ? trim((string) $this->input('display_name'))
                : $this->input('display_name'),
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:190', 'unique:users,email'],
            'username' => ['required', 'string', 'regex:' . Normalizer::USERNAME_REGEX, 'unique:users,username'],
            'display_name' => ['required', 'string', 'min:1', 'max:60'],
            'password' => ['required', 'string', 'min:12', 'max:128'],
        ];
    }
}
