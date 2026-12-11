<?php

declare(strict_types=1);

namespace App\Http\Requests\Social;

use App\Domain\Social\Enums\RoomVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('slug'))) {
            $this->merge(['slug' => strtolower(trim($this->input('slug')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:60'],
            'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{3,32}$/', 'unique:rooms,slug'],
            'visibility' => ['required', Rule::in(RoomVisibility::values())],
            'capacity' => ['required', 'integer', 'min:2', 'max:20'],
            'topic' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
