import { router, useHttp } from '@inertiajs/react';
import { AlertCircle, ArrowLeft, ArrowRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { DesignationPicker } from '@/components/hrm/designation-picker';
import { ManagerPicker } from '@/components/hrm/manager-picker';
import type { ManagerOption } from '@/components/hrm/manager-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { formatClockRange } from '@/lib/clock-time';
import { designationsFor, explicitShiftChoices } from '@/lib/employee-form';
import { cn } from '@/lib/utils';
import { preview, update } from '@/routes/employees/bulk';

type Option = { id: number; name: string };

export type BulkOptions = {
    designations: { id: number; name: string; department_id: number }[];
    shifts: {
        id: number;
        name: string;
        start_time: string;
        end_time: string;
        is_default: boolean;
    }[];
    employmentTypes: string[];
    createDesignation: boolean;
};

/** Who the edit is for: the ticked rows, or every row matching the list's filters (the server applies them again). */
export type BulkSelection =
    | { all: false; ids: number[] }
    | { all: true; filters: Record<string, string | number | null> };

type Changes = Record<string, string | number | boolean | null>;

type Payload = {
    all?: boolean;
    ids?: number[];
    filters?: Record<string, string | number | null>;
    changes: Changes;
};

type Field =
    | 'department'
    | 'manager_id'
    | 'second_manager_id'
    | 'shift_id'
    | 'employment_type'
    | 'attendance_exempt'
    | 'portal_punch';

type PreviewRow = {
    id: number;
    name: string;
    code: string;
    changes: { field: string; label: string; old: string; new: string }[];
    errors: string[];
};

type Preview = {
    rows: PreviewRow[];
    total: number;
    changing: number;
    unchanged: number;
    blocked: number;
};

type Props = {
    selection: BulkSelection;
    /** How many people the selection holds (for the title). */
    count: number;
    departments: Option[];
    options: BulkOptions;
    onClose: () => void;
    /** After a save: the list reloads by itself; the page clears its selection. */
    onSaved: () => void;
};

const DEFAULT_SHIFT = 'default';

const TYPE_LABELS: Record<string, string> = {
    full_time: 'Full time',
    part_time: 'Part time',
    contract: 'Contract',
    intern: 'Intern',
};

const plural = (n: number, one: string, many: string) =>
    `${n} ${n === 1 ? one : many}`;

/** One field of the edit step: a "change this" checkbox, and the control once it is ticked. */
function FieldToggle({
    id,
    label,
    checked,
    onCheckedChange,
    hint,
    error,
    children,
}: {
    id: string;
    label: string;
    checked: boolean;
    onCheckedChange: (on: boolean) => void;
    hint?: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'grid gap-3 rounded-lg border p-3',
                checked && 'border-primary/40 bg-primary/5',
            )}
        >
            <div className="flex items-start gap-2">
                <Checkbox
                    id={`${id}-toggle`}
                    checked={checked}
                    onCheckedChange={(value) => onCheckedChange(value === true)}
                />
                <div className="grid gap-1">
                    <Label htmlFor={`${id}-toggle`}>Change {label}</Label>
                    {hint && (
                        <p className="text-xs text-muted-foreground">{hint}</p>
                    )}
                </div>
            </div>
            {checked && <div className="grid gap-2 pl-6">{children}</div>}
            {checked && error && (
                <p role="alert" className="pl-6 text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}

/**
 * Bulk edit on the employees list: tick the fields to change (the rest stay as they are), preview each person's
 * old and new values and anything that stops the change, then save everyone at once or nobody (the server checks
 * again with the single edit's rules). Mount it only while open so it starts fresh.
 */
export function BulkEditDialog({
    selection,
    count,
    departments,
    options,
    onClose,
    onSaved,
}: Props) {
    const [on, setOn] = useState<Record<Field, boolean>>({
        department: false,
        manager_id: false,
        second_manager_id: false,
        shift_id: false,
        employment_type: false,
        attendance_exempt: false,
        portal_punch: false,
    });
    const [departmentId, setDepartmentId] = useState('');
    const [designationId, setDesignationId] = useState('');
    const [designations, setDesignations] = useState(options.designations);
    const [manager, setManager] = useState<ManagerOption | null>(null);
    const [secondManager, setSecondManager] = useState<ManagerOption | null>(
        null,
    );
    const [shift, setShift] = useState(DEFAULT_SHIFT);
    const [employmentType, setEmploymentType] = useState(
        options.employmentTypes[0] ?? '',
    );
    const [exempt, setExempt] = useState('on');
    const [portal, setPortal] = useState('on');

    const [step, setStep] = useState<'edit' | 'preview'>('edit');
    const [result, setResult] = useState<Preview | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const http = useHttp<Payload, { data: Preview }>({ changes: {} });

    const toggle = (field: Field, value: boolean) => {
        setOn((current) => ({ ...current, [field]: value }));
        setErrors({});
    };

    const changes = (): Changes => {
        const out: Changes = {};

        if (on.department) {
            out.department_id =
                departmentId === '' ? null : Number(departmentId);
            out.designation_id =
                designationId === '' ? null : Number(designationId);
        }

        if (on.manager_id) {
            out.manager_id = manager?.id ?? null;
        }

        if (on.second_manager_id) {
            out.second_manager_id = secondManager?.id ?? null;
        }

        if (on.shift_id) {
            out.shift_id = shift === DEFAULT_SHIFT ? null : Number(shift);
        }

        if (on.employment_type) {
            out.employment_type = employmentType;
        }

        if (on.attendance_exempt) {
            out.attendance_exempt = exempt === 'on';
        }

        if (on.portal_punch) {
            out.portal_punch = portal === 'on';
        }

        return out;
    };

    const payload = (): Payload => ({
        ...(selection.all
            ? { all: true, filters: selection.filters }
            : { ids: selection.ids }),
        changes: changes(),
    });

    const anyField = Object.values(on).some(Boolean);

    const runPreview = () => {
        setErrors({});
        http.transform(() => payload());
        http.submit(preview(), {
            onSuccess: (response) => {
                setResult(response.data);
                setStep('preview');
            },
            onError: (bag) => setErrors(bag as Record<string, string>),
        }).catch(() => {
            setErrors((current) =>
                Object.keys(current).length > 0
                    ? current
                    : { form: 'The preview could not be loaded. Try again.' },
            );
        });
    };

    const save = () =>
        router.post(update.url(), payload(), {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            // A refusal comes back as errors instead (nothing was saved).
            onSuccess: () => onSaved(),
            onError: (bag) => {
                setErrors(bag);
                setStep(bag.bulk ? 'preview' : 'edit');
            },
        });

    const department =
        departments.find((d) => String(d.id) === departmentId) ?? null;
    const defaultShift = options.shifts.find((s) => s.is_default);
    const shiftChoices = explicitShiftChoices(options.shifts, null);

    // Errors about the people themselves (the selection), shown on either step.
    const selectionError = errors.ids ?? errors.all ?? errors.form;
    const fieldError = (key: string) => errors[`changes.${key}`];
    const generalChangesError = errors.changes;

    const blockedRows = result?.rows.filter((row) => row.errors.length > 0);
    const changingRows = result?.rows.filter(
        (row) => row.errors.length === 0 && row.changes.length > 0,
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="flex max-h-[90vh] flex-col sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        Edit {plural(count, 'employee', 'employees')}
                    </DialogTitle>
                    <DialogDescription>
                        {step === 'edit'
                            ? 'Tick the fields to change. Everything else stays as it is. You will see every change before anything is saved.'
                            : 'Check the changes. Saving changes everyone at once, or nobody.'}
                    </DialogDescription>
                </DialogHeader>

                {selectionError && (
                    <p role="alert" className="text-sm text-destructive">
                        {selectionError}
                    </p>
                )}

                {step === 'edit' ? (
                    <div className="-mx-1 grid gap-3 overflow-y-auto px-1">
                        <FieldToggle
                            id="bulk-department"
                            label="department and designation"
                            checked={on.department}
                            onCheckedChange={(v) => toggle('department', v)}
                            hint="A designation belongs to one department, so a new department needs one of its designations."
                            error={fieldError('department_id')}
                        >
                            <Label htmlFor="bulk-department">Department</Label>
                            <Select
                                value={departmentId}
                                onValueChange={(value) => {
                                    setDepartmentId(value);
                                    setDesignationId('');
                                }}
                            >
                                <SelectTrigger
                                    id="bulk-department"
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Select a department" />
                                </SelectTrigger>
                                <SelectContent>
                                    {departments.map((d) => (
                                        <SelectItem
                                            key={d.id}
                                            value={String(d.id)}
                                        >
                                            {d.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Label htmlFor="bulk-designation">
                                Designation
                            </Label>
                            <DesignationPicker
                                id="bulk-designation"
                                designations={designationsFor(
                                    designations,
                                    departmentId,
                                )}
                                value={designationId}
                                onChange={setDesignationId}
                                department={department}
                                canCreate={options.createDesignation}
                                onCreated={(created) =>
                                    setDesignations((current) =>
                                        current.some((d) => d.id === created.id)
                                            ? current
                                            : [...current, created],
                                    )
                                }
                                error={fieldError('designation_id')}
                            />
                            {fieldError('designation_id') && (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {fieldError('designation_id')}
                                </p>
                            )}
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-manager"
                            label="reports to"
                            checked={on.manager_id}
                            onCheckedChange={(v) => toggle('manager_id', v)}
                            hint="Leave it empty to remove the reporting manager."
                            error={fieldError('manager_id')}
                        >
                            <ManagerPicker
                                id="bulk-manager"
                                value={manager}
                                onChange={setManager}
                            />
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-second-manager"
                            label="also reports to"
                            checked={on.second_manager_id}
                            onCheckedChange={(v) =>
                                toggle('second_manager_id', v)
                            }
                            hint="Leave it empty to remove the second manager. A second manager needs a first one."
                            error={fieldError('second_manager_id')}
                        >
                            <ManagerPicker
                                id="bulk-second-manager"
                                value={secondManager}
                                onChange={setSecondManager}
                                hideIds={
                                    on.manager_id && manager ? [manager.id] : []
                                }
                                clearLabel="Remove the second manager"
                            />
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-shift"
                            label="shift"
                            checked={on.shift_id}
                            onCheckedChange={(v) => toggle('shift_id', v)}
                            hint="Their attendance from today is worked out again."
                            error={fieldError('shift_id')}
                        >
                            <Select value={shift} onValueChange={setShift}>
                                <SelectTrigger
                                    aria-label="Shift"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={DEFAULT_SHIFT}>
                                        {defaultShift
                                            ? `Company default (${defaultShift.name})`
                                            : 'Company default'}
                                    </SelectItem>
                                    {shiftChoices.map((s) => (
                                        <SelectItem
                                            key={s.id}
                                            value={String(s.id)}
                                        >
                                            {s.name}
                                            <span className="ml-1.5 text-muted-foreground">
                                                {formatClockRange(
                                                    s.start_time,
                                                    s.end_time,
                                                )}
                                            </span>
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-employment-type"
                            label="employment type"
                            checked={on.employment_type}
                            onCheckedChange={(v) =>
                                toggle('employment_type', v)
                            }
                            error={fieldError('employment_type')}
                        >
                            <Select
                                value={employmentType}
                                onValueChange={setEmploymentType}
                            >
                                <SelectTrigger
                                    aria-label="Employment type"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {options.employmentTypes.map((type) => (
                                        <SelectItem key={type} value={type}>
                                            {TYPE_LABELS[type] ?? type}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-attendance-exempt"
                            label="attendance exempt"
                            checked={on.attendance_exempt}
                            onCheckedChange={(v) =>
                                toggle('attendance_exempt', v)
                            }
                            hint="Exempt people are marked present on every working day. Their attendance from today is worked out again."
                            error={fieldError('attendance_exempt')}
                        >
                            <Select value={exempt} onValueChange={setExempt}>
                                <SelectTrigger
                                    aria-label="Attendance exempt"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="on">Exempt</SelectItem>
                                    <SelectItem value="off">
                                        Not exempt
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </FieldToggle>

                        <FieldToggle
                            id="bulk-portal-punch"
                            label="clock in from the portal"
                            checked={on.portal_punch}
                            onCheckedChange={(v) => toggle('portal_punch', v)}
                            error={fieldError('portal_punch')}
                        >
                            <Select value={portal} onValueChange={setPortal}>
                                <SelectTrigger
                                    aria-label="Clock in from the portal"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="on">
                                        Can clock in from the portal
                                    </SelectItem>
                                    <SelectItem value="off">
                                        Cannot clock in from the portal
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </FieldToggle>

                        {generalChangesError && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {generalChangesError}
                            </p>
                        )}
                    </div>
                ) : (
                    result && (
                        <div className="-mx-1 grid gap-3 overflow-y-auto px-1">
                            <p className="text-sm" aria-live="polite">
                                {plural(
                                    result.changing,
                                    'person changes',
                                    'people change',
                                )}
                                {result.unchanged > 0 &&
                                    ` · ${plural(result.unchanged, 'already has', 'already have')} these values`}
                                {result.blocked > 0 && (
                                    <span className="text-destructive">
                                        {' · '}
                                        {plural(
                                            result.blocked,
                                            'cannot',
                                            'cannot',
                                        )}{' '}
                                        take these changes
                                    </span>
                                )}
                            </p>

                            {errors.bulk && (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {errors.bulk}
                                </p>
                            )}

                            {result.blocked > 0 && (
                                <p className="flex items-start gap-2 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm">
                                    <AlertCircle className="mt-0.5 size-4 shrink-0 text-destructive" />
                                    Nothing can be saved while anyone below
                                    cannot take the changes. Go back and change
                                    the values, or close and untick those
                                    people.
                                </p>
                            )}

                            <ul
                                role="list"
                                className="divide-y rounded-lg border"
                            >
                                {[
                                    ...(blockedRows ?? []),
                                    ...(changingRows ?? []),
                                ].map((row) => (
                                    <li key={row.id} className="grid gap-1 p-3">
                                        <div className="flex items-baseline gap-2">
                                            <span className="font-medium">
                                                {row.name}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {row.code}
                                            </span>
                                        </div>
                                        {row.errors.map((message) => (
                                            <p
                                                key={message}
                                                className="text-sm text-destructive"
                                            >
                                                {message}
                                            </p>
                                        ))}
                                        {row.errors.length === 0 &&
                                            row.changes.map((change) => (
                                                <p
                                                    key={change.field}
                                                    className="flex flex-wrap items-center gap-1.5 text-sm"
                                                >
                                                    <span className="text-muted-foreground">
                                                        {change.label}:
                                                    </span>
                                                    <span className="line-through decoration-muted-foreground/60">
                                                        {change.old}
                                                    </span>
                                                    <ArrowRight
                                                        aria-label="to"
                                                        className="size-3.5 text-muted-foreground"
                                                    />
                                                    <span className="font-medium">
                                                        {change.new}
                                                    </span>
                                                </p>
                                            ))}
                                    </li>
                                ))}
                                {result.changing === 0 &&
                                    result.blocked === 0 && (
                                        <li className="p-3 text-sm text-muted-foreground">
                                            Everyone already has these values.
                                            Nothing to save.
                                        </li>
                                    )}
                            </ul>
                        </div>
                    )
                )}

                <DialogFooter>
                    {step === 'edit' ? (
                        <>
                            <Button variant="outline" onClick={onClose}>
                                Cancel
                            </Button>
                            <Button
                                onClick={runPreview}
                                disabled={!anyField || http.processing}
                            >
                                {http.processing && <Spinner />}
                                Preview changes
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setStep('edit');
                                    setErrors({});
                                }}
                                disabled={saving}
                            >
                                <ArrowLeft />
                                Back
                            </Button>
                            <Button
                                onClick={save}
                                disabled={
                                    saving ||
                                    result === null ||
                                    result.blocked > 0 ||
                                    result.changing === 0
                                }
                            >
                                {saving && <Spinner />}
                                {result && result.changing > 0
                                    ? `Save for ${plural(result.changing, 'person', 'people')}`
                                    : 'Save'}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
