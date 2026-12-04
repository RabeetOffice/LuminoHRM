<?php

namespace App\Http\Requests\Growth;

use Illuminate\Foundation\Http\FormRequest;

/** Skipping a cycle or rejecting a proposal: a reason is required (1 to 500 characters). Access is on the route. */
class IncrementReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim((string) $this->input('reason'))]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => 'Give a reason.'];
    }
}
