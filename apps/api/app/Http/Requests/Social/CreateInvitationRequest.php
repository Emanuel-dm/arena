<?php

declare(strict_types=1);

namespace App\Http\Requests\Social;

use App\Domain\Identity\Support\Normalizer;
use App\Domain\Social\Enums\InvitationKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateInvitationRequest extends FormRequest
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
        if (is_string($this->input('room_slug'))) {
            $this->merge(['room_slug' => strtolower(trim($this->input('room_slug')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(InvitationKind::values())],
            'recipient_username' => ['required', 'string', 'exists:users,username'],
            'room_slug' => ['nullable', 'string', 'exists:rooms,slug', 'required_if:kind,room'],
        ];
    }
}
