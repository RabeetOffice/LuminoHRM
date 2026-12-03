<?php

namespace App\Http\Requests;

use App\Models\Department;
use App\Support\Names;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class DepartmentRequest extends FormRequest
{
    /** Access is enforced by the can:org.manage route middleware. */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => Names::normalise($this->input('name'))]);

        // The select sends an empty value for "None". Left out entirely, the parent is not changed.
        if ($this->input('parent_id') === '') {
            $this->merge(['parent_id' => null]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        /** @var Department|null $department */
        $department = $this->route('department');

        return [
            'name' => [
                'bail', 'required', 'string', 'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($department): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $taken = Department::query()
                        ->whereRaw('LOWER(name) = ?', [Names::key($value)])
                        ->when($department, fn ($q) => $q->whereKeyNot($department->id))
                        ->exists();

                    if ($taken) {
                        $fail('A department with this name already exists.');
                    }
                },
            ],
            'parent_id' => ['bail', 'nullable', 'integer', 'exists:departments,id', $this->oneLevelOnly($department)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['parent_id' => 'parent department'];
    }

    /** Sub-departments go one level deep: the parent must be top level, and a department with sub-departments stays top level. */
    private function oneLevelOnly(?Department $department): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($department): void {
            $parent = Department::query()->whereKey($value)->first();

            if ($parent === null) {
                return; // the exists rule reports it
            }

            if ($department !== null && $parent->id === $department->id) {
                $fail('A department cannot sit under itself.');
            } elseif ($parent->parent_id !== null) {
                $fail('Choose a top-level department: a sub-department cannot have sub-departments of its own.');
            } elseif ($department !== null && $department->children()->exists()) {
                $fail('This department has sub-departments, so it cannot be placed under another department.');
            }
        };
    }
}
