<?php

namespace App\Http\Requests;

use App\Models\Designation;
use App\Support\Names;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class DesignationRequest extends FormRequest
{
    /** Access is enforced by the can:org.manage route middleware. */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $description = $this->input('job_description');

        $this->merge([
            'name' => Names::normalise($this->input('name')),
            // Line breaks are kept (the page shows them as written); only the ends are trimmed, and blank means none.
            'job_description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
        ]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        /** @var Designation|null $designation */
        $designation = $this->route('designation');

        return [
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'job_description' => ['nullable', 'string', 'max:5000'],
            'name' => [
                'bail', 'required', 'string', 'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($designation): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $taken = Designation::query()
                        ->where('department_id', (int) (is_scalar($this->input('department_id')) ? $this->input('department_id') : 0))
                        ->whereRaw('LOWER(name) = ?', [Names::key($value)])
                        ->when($designation, fn ($q) => $q->whereKeyNot($designation->id))
                        ->exists();

                    if ($taken) {
                        $fail('This department already has a designation with this name.');
                    }
                },
            ],
        ];
    }
}
