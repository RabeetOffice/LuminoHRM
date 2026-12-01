<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Support\Names;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A signed-in user may change only their own name. The sign-in email is managed by an Admin, so only someone with
 * users.manage may change their own here, with their current password. For everyone else a posted "email" is ignored:
 * it is not validated and never reaches validated().
 */
class ProfileUpdateRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['name' => Names::normalise($this->input('name'))]);

        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = ['name' => $this->nameRules()];

        if ($this->changesEmail()) {
            $rules['email'] = ['bail', 'required', 'string', 'email', 'max:255', $this->emailIsFree()];
            $rules['current_password'] = $this->currentPasswordRules();
        }

        return $rules;
    }

    /** Whether a person allowed to change their own sign-in email posted a different one. */
    public function changesEmail(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->can('users.manage')
            && $this->has('email')
            && $this->input('email') !== $user->email;
    }

    /** Case-insensitive uniqueness, ignoring the person's own account. */
    private function emailIsFree(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $taken = User::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $value)])
                ->whereKeyNot($this->user()?->getKey())
                ->exists();

            if ($taken) {
                $fail('A user with this email already exists.');
            }
        };
    }
}
