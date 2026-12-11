<?php

declare(strict_types=1);

namespace App\Http\Requests\Social;

use App\Domain\Identity\Support\Normalizer;
use App\Domain\Social\Enums\RoomRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SetMemberRoleRequest extends FormRequest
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
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        // El rol `owner` NO se asigna por esta via (transfer-ownership es su endpoint propio).
        $allowed = array_values(array_filter(
            RoomRole::values(),
            fn (string $v) => $v !== RoomRole::Owner->value,
        ));

        return [
            'username' => ['required', 'string', 'exists:users,username'],
            'role' => ['required', Rule::in($allowed)],
        ];
    }
}
