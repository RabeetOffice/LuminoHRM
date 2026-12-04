import { useForm } from '@inertiajs/react';
import { CheckField, NumberField } from '@/components/settings/fields';
import {
    type Editable,
    Field,
    fieldAria,
    SettingsCard,
    useSettingsSubmit,
} from '@/components/settings/settings-form';
import { Input } from '@/components/ui/input';
import { bpToPercent, percentToBp } from '@/lib/payroll';
import type { IncrementsValues } from '@/types/hrm-settings';

type Step = { label: string; bp: number | string };
type Data = Omit<Editable<IncrementsValues>, 'scale'> & { scale: Step[] };

/** A percentage typed as text, kept in the form as basis points (the text itself while it is not a valid percentage yet). */
function percentText(value: number | string): string {
    return typeof value === 'number' ? bpToPercent(value) : value;
}

function toBp(text: string): number | string {
    return percentToBp(text) ?? text;
}

export function IncrementsPanel({ values }: { values: IncrementsValues }) {
    const form = useForm<Data>(values);
    const { card } = useSettingsSubmit('increments', form);
    const { data, setData } = form;
    const errors: Record<string, string | undefined> = form.errors;

    const setStep = (index: number, change: Partial<Step>) =>
        setData(
            'scale',
            data.scale.map((step, i) =>
                i === index ? { ...step, ...change } : step,
            ),
        );

    return (
        <form
            onSubmit={(e) => e.preventDefault()}
            className="grid gap-6"
            noValidate
        >
            <SettingsCard
                title="Increment cycle"
                description="When each person's increment falls due. A month typed on the employee record (Next increment month) always wins; otherwise the due month is worked out from the joining month or the last increment."
                {...card(['cycle_months', 'remind_days', 'default_bp'])}
            >
                <NumberField
                    id="increments-cycle"
                    label="Increment every"
                    value={data.cycle_months}
                    onChange={(v) => setData('cycle_months', v)}
                    error={errors.cycle_months}
                    min={1}
                    max={24}
                    suffix="months"
                    hint="Counted from the joining month: with 6, someone who joined in March is due in September, then March again."
                />
                <NumberField
                    id="increments-remind"
                    label="Remind"
                    value={data.remind_days}
                    onChange={(v) => setData('remind_days', v)}
                    error={errors.remind_days}
                    min={0}
                    max={120}
                    suffix="days before the due month"
                    hint="The dashboard card and the reminder email list people from this many days before their month starts."
                />
                <Field
                    id="increments-default"
                    label="Default increment"
                    error={errors.default_bp}
                    hint="Proposed when no performance rating is picked."
                >
                    <div className="flex items-center gap-2">
                        <Input
                            {...fieldAria(
                                'increments-default',
                                errors.default_bp,
                                true,
                            )}
                            inputMode="decimal"
                            className="w-28"
                            value={percentText(data.default_bp)}
                            onChange={(e) =>
                                setData('default_bp', toBp(e.target.value))
                            }
                        />
                        <span className="text-sm text-muted-foreground">%</span>
                    </div>
                </Field>
            </SettingsCard>

            <SettingsCard
                title="Performance scale"
                description="The rating picked on a proposal suggests the increment next to it. HR can still change the amount on each proposal."
                {...card(['scale'])}
            >
                <div className="grid gap-3">
                    <div className="grid grid-cols-[3rem_1fr_7rem] gap-3 text-xs font-medium text-muted-foreground">
                        <span>Rating</span>
                        <span>Name</span>
                        <span>Suggested</span>
                    </div>
                    {data.scale.map((step, i) => (
                        <div
                            key={i}
                            className="grid grid-cols-[3rem_1fr_7rem] items-center gap-3"
                        >
                            <span className="text-sm font-semibold tabular-nums">
                                {i + 1}
                            </span>
                            <Input
                                aria-label={`Rating ${i + 1} name`}
                                maxLength={40}
                                value={step.label}
                                onChange={(e) =>
                                    setStep(i, { label: e.target.value })
                                }
                            />
                            <div className="flex items-center gap-2">
                                <Input
                                    aria-label={`Rating ${i + 1} suggested increment, percent`}
                                    inputMode="decimal"
                                    value={percentText(step.bp)}
                                    onChange={(e) =>
                                        setStep(i, { bp: toBp(e.target.value) })
                                    }
                                />
                                <span className="text-sm text-muted-foreground">
                                    %
                                </span>
                            </div>
                        </div>
                    ))}
                    {errors.scale && (
                        <p
                            role="alert"
                            className="text-sm text-red-600 dark:text-red-400"
                        >
                            {errors.scale}
                        </p>
                    )}
                </div>
            </SettingsCard>

            <SettingsCard
                title="What a proposal shows"
                description="Extra facts shown next to a proposal, to help decide the amount."
                {...card(['show_attendance', 'show_sales'])}
            >
                <CheckField
                    id="increments-attendance"
                    label="Attendance over the cycle"
                    hint="Late, absent, half days and leave days since the last cycle, from the attendance records."
                    checked={data.show_attendance}
                    onChange={(v) => setData('show_attendance', v)}
                    error={errors.show_attendance}
                />
                <CheckField
                    id="increments-sales"
                    label="Sales target and achievement"
                    hint="For people with a monthly sales target. The app records no sales, so HR types what was achieved."
                    checked={data.show_sales}
                    onChange={(v) => setData('show_sales', v)}
                    error={errors.show_sales}
                />
            </SettingsCard>
        </form>
    );
}
