<?php

declare(strict_types=1);

namespace App\Http\Requests\Social;

use App\Domain\Identity\Support\Normalizer;
use App\Domain\Social\Enums\ReportCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reported_username'))) {
            $this->merge(['reported_username' => Normalizer::username($this->input('reported_username'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reported_username' => ['required', 'string', 'exists:users,username'],
            'category' => ['required', Rule::in(ReportCategory::values())],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'evidence_message_id' => ['sometimes', 'nullable', 'uuid', 'exists:chat_messages,id'],
        ];
    }
}
