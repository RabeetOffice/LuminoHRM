<?php

namespace App\Http\Requests\Settings;

use Closure;

/**
 * Settings > Increments (Growth > Increment settings): how often an increment is due, how early HR and Admin are
 * reminded, the default increment and the performance scale a proposal suggests from. Percentages arrive as basis points
 * (the page converts "8.5" to 850). Read at runtime by App\Support\Growth\IncrementSchedule, so a change applies at once
 * to every due month that is worked out (a stored next_increment_month is not moved). Authorised by increments.manage
 * (config('hrm.settings_groups.increments')): Admin and HR.
 *
 *   cycle_months     1 to 24
 *   remind_days      0 to 120
 *   default_bp       0 to 10000 (0% to 100%)
 *   scale            exactly 5 steps, rating 1 first: label 1-40 characters, bp 0 to 10000
 *   show_attendance, show_sales   booleans
 */
class IncrementsRequest extends SettingsGroupRequest
{
    public const STEPS = 5;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'cycle_months' => ['required', 'integer', 'min:1', 'max:'.(int) config('hrm.increments.max_cycle_months')],
            'remind_days' => ['required', 'integer', 'min:0', 'max:'.(int) config('hrm.increments.max_remind_days')],
            'default_bp' => ['required', 'integer', 'min:0', 'max:10000'],
            'scale' => [
                'bail', 'required', 'array', 'size:'.self::STEPS,
                function (string $attribute, mixed $value, Closure $fail): void {
                    foreach (array_values((array) $value) as $i => $step) {
                        $label = is_array($step) && is_string($step['label'] ?? null) ? trim($step['label']) : '';
                        $bp = is_array($step) ? ($step['bp'] ?? null) : null;

                        if ($label === '' || mb_strlen($label) > 40) {
                            $fail('Rating '.($i + 1).' needs a name of 1 to 40 characters.');

                            return;
                        }

                        if (filter_var($bp, FILTER_VALIDATE_INT) === false || (int) $bp < 0 || (int) $bp > 10000) {
                            $fail('Rating '.($i + 1).' needs an increment from 0% to 100%.');

                            return;
                        }
                    }
                },
            ],
            'show_attendance' => ['required', 'boolean'],
            'show_sales' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'default_bp.*' => 'Enter a default increment from 0% to 100%, with at most two decimals.',
            'scale.size' => 'The scale has exactly five ratings.',
        ];
    }

    /**
     * The scale is saved as a plain list: trimmed labels and integer basis points.
     *
     * @return array<string, mixed>
     */
    public function settingsValues(): array
    {
        $values = $this->validated();
        $values['scale'] = array_map(fn (array $step) => [
            'label' => trim((string) $step['label']),
            'bp' => (int) $step['bp'],
        ], array_values($values['scale']));

        return $values;
    }
}
