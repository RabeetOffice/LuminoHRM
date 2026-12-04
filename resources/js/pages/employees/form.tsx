import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { ChangeStatusButton } from '@/components/employees/change-status-button';
import { DocumentsPanel } from '@/components/employees/documents-panel';
import type { EmployeeDocumentItem } from '@/components/employees/documents-panel';
import { PhotoControl } from '@/components/employees/photo-control';
import {
    STATUS_LABELS,
    STATUS_TONE,
} from '@/components/employees/status-dialog';
import { DesignationPicker } from '@/components/hrm/designation-picker';
import { FormTabs } from '@/components/hrm/form-tabs';
import { ManagerPicker } from '@/components/hrm/manager-picker';
import type { ManagerOption } from '@/components/hrm/manager-picker';
import { PageHeader } from '@/components/hrm/page-header';
import { StatusPill } from '@/components/hrm/status-pill';
import { Field, fieldAria } from '@/components/settings/settings-form';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes';
import { formatClockRange } from '@/lib/clock-time';
import {
    cleanIban,
    cleanWholeNumber,
    designationsFor,
    explicitShiftChoices,
    firstTabWithError,
    formatCnic,
    tabsWithErrors,
} from '@/lib/employee-form';
import type { FormTabKey } from '@/lib/employee-form';
import { create, index, show, store, update } from '@/routes/employees';

type EmployeeRecord = {
    id: number;
    code: string;
    first_name: string;
    last_name: string;
    name: string;
    photo_url: string | null;
    email: string;
    personal_email: string | null;
    father_name: string | null;
    phone: string | null;
    dob: string | null;
    gender: string | null;
    marital_status: string | null;
    cnic: string | null;
    department_id: number;
    designation_id: number;
    manager_id: number | null;
    second_manager_id: number | null;
    joining_date: string;
    probation_end_date: string | null;
    next_increment_month: string | null;
    sales_target: number | null;
    sales_target_currency: string | null;
    sales_target_note: string | null;
    employment_type: string;
    status: string;
    last_working_day: string | null;
    device_user_id: string | null;
    shift_id: number | null;
    attendance_exempt: boolean;
    portal_punch: boolean;
    role: string;
    has_login: boolean;
    login_active: boolean | null;
    address: string | null;
    emergency_name: string | null;
    emergency_phone: string | null;
    bank_name: string | null;
    account_title: string | null;
    account_number: string | null;
    iban: string | null;
};

type Props = {
    employee: EmployeeRecord | null;
    manager: ManagerOption | null;
    /** "Also reports to", if set. */
    secondManager: ManagerOption | null;
    departments: { id: number; name: string }[];
    designations: { id: number; name: string; department_id: number }[];
    genders: string[];
    maritalStatuses: string[];
    salesCurrencies: string[];
    employmentTypes: string[];
    statusOptions: string[];
    roleOptions: { value: string; label: string }[];
    roleLocked: boolean;
    /** The saved employee's documents (empty on the add form). */
    documents: EmployeeDocumentItem[];
    documentTypes: string[];
    can: { editCode: boolean; edit: boolean; createDesignation: boolean };
    /** Every shift, the default first. */
    shifts: ShiftOption[];
};

type ShiftOption = {
    id: number;
    name: string;
    start_time: string;
    end_time: string;
    is_default: boolean;
};

const NONE = 'none';
/** The shift select's value for "no shift of their own": the person works the default shift. */
const DEFAULT_SHIFT = 'default';

const LABELS: Record<string, string> = {
    male: 'Male',
    female: 'Female',
    other: 'Other',
    single: 'Single',
    married: 'Married',
    full_time: 'Full time',
    part_time: 'Part time',
    contract: 'Contract',
    intern: 'Intern',
};

const label = (value: string) => LABELS[value] ?? value;

/** A two-column grid of fields (one column on a phone). */
function Grid({ children }: { children: ReactNode }) {
    return <div className="grid gap-5 sm:grid-cols-2">{children}</div>;
}

function EmployeeFormPage({
    employee,
    manager: initialManager,
    secondManager: initialSecondManager,
    departments,
    designations: initialDesignations,
    genders,
    maritalStatuses,
    salesCurrencies,
    employmentTypes,
    statusOptions,
    roleOptions,
    roleLocked,
    documents: documentItems,
    documentTypes,
    can,
    shifts,
}: Props) {
    const editing = employee !== null;

    const form = useForm({
        first_name: employee?.first_name ?? '',
        last_name: employee?.last_name ?? '',
        employee_code: employee?.code ?? '',
        email: employee?.email ?? '',
        personal_email: employee?.personal_email ?? '',
        father_name: employee?.father_name ?? '',
        phone: employee?.phone ?? '',
        dob: employee?.dob ?? '',
        gender: employee?.gender ?? '',
        marital_status: employee?.marital_status ?? '',
        cnic: formatCnic(employee?.cnic ?? ''),
        department_id: employee ? String(employee.department_id) : '',
        designation_id: employee ? String(employee.designation_id) : '',
        manager_id: employee?.manager_id ? String(employee.manager_id) : '',
        second_manager_id: employee?.second_manager_id
            ? String(employee.second_manager_id)
            : '',
        joining_date: employee?.joining_date ?? '',
        probation_end_date: employee?.probation_end_date ?? '',
        next_increment_month: employee?.next_increment_month ?? '',
        sales_target:
            employee?.sales_target === null ||
            employee?.sales_target === undefined
                ? ''
                : String(employee.sales_target),
        sales_target_currency: employee?.sales_target_currency ?? '',
        sales_target_note: employee?.sales_target_note ?? '',
        employment_type: employee?.employment_type ?? 'full_time',
        status: employee?.status ?? 'active',
        device_user_id: employee?.device_user_id ?? '',
        shift_id: employee?.shift_id ? String(employee.shift_id) : '',
        attendance_exempt: employee?.attendance_exempt ?? false,
        portal_punch: employee?.portal_punch ?? false,
        role: employee?.role ?? 'employee',
        address: employee?.address ?? '',
        emergency_name: employee?.emergency_name ?? '',
        emergency_phone: employee?.emergency_phone ?? '',
        bank_name: employee?.bank_name ?? '',
        account_title: employee?.account_title ?? '',
        account_number: employee?.account_number ?? '',
        iban: employee?.iban ?? '',
    });

    // True while a photo or document request is in flight: Save waits, so it cannot cancel or race the upload.
    const [photoBusy, setPhotoBusy] = useState(false);
    const [documentsBusy, setDocumentsBusy] = useState(false);
    const [tab, setTab] = useState<FormTabKey>('basic');
    const [manager, setManager] = useState<ManagerOption | null>(
        initialManager,
    );
    const [secondManager, setSecondManager] = useState<ManagerOption | null>(
        initialSecondManager,
    );
    // The page's designations plus any created from the picker on this visit.
    const [designations, setDesignations] = useState(initialDesignations);
    const { data, errors } = form;

    useUnsavedChangesGuard(form.isDirty);

    // Every field but the two attendance checkboxes holds text.
    type TextKey = Exclude<
        keyof typeof data,
        'attendance_exempt' | 'portal_punch'
    >;

    const set = (key: TextKey, value: string) =>
        form.setData((current) => ({ ...current, [key]: value }));

    const text = (key: TextKey, hint?: boolean) => ({
        ...fieldAria(`employee-${key}`, errors[key], hint),
        value: data[key],
        onChange: (e: { target: { value: string } }) =>
            set(key, e.target.value),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((values) => {
            const body: Record<string, string | boolean> = { ...values };

            // These are read-only here: the status has its own control, the code is Admin only, and a locked role is
            // never sent (the server would answer 403 to a change; sending nothing means "keep it").
            if (editing) {
                delete body.status;
            }
            if (!can.editCode) {
                delete body.employee_code;
            }
            if (roleLocked) {
                delete body.role;
            }

            return body;
        });

        const options = {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
            onError: (formErrors: Record<string, string>) => {
                const target = firstTabWithError(formErrors);

                if (target) {
                    setTab(target);
                }
            },
        };

        if (editing) {
            form.submit(update(employee.id), options);
        } else {
            form.submit(store(), options);
        }
    };

    const departmentDesignations = designationsFor(
        designations,
        data.department_id,
    );

    const defaultShift = shifts.find((shift) => shift.is_default);
    // "Company default (...)" already stands for the default shift; it is listed by name only for someone pinned to it.
    const shiftChoices = explicitShiftChoices(shifts, employee?.shift_id);

    const withErrors = tabsWithErrors(errors);

    const fullName = `${data.first_name} ${data.last_name}`.trim();

    const basic = (
        <div className="grid gap-5">
            <PhotoControl
                employeeId={employee?.id ?? null}
                name={fullName}
                photoUrl={employee?.photo_url ?? null}
                canEdit={can.edit}
                onBusyChange={setPhotoBusy}
            />
            <Grid>
                <Field
                    id="employee-first_name"
                    label="First name"
                    error={errors.first_name}
                >
                    <Input
                        {...text('first_name')}
                        maxLength={100}
                        autoComplete="off"
                    />
                </Field>
                <Field
                    id="employee-last_name"
                    label="Last name"
                    error={errors.last_name}
                >
                    <Input
                        {...text('last_name')}
                        maxLength={100}
                        autoComplete="off"
                    />
                </Field>
                <Field
                    id="employee-employee_code"
                    label="Employee ID"
                    error={errors.employee_code}
                    hint={
                        can.editCode
                            ? editing
                                ? 'Format LUM-045. Changing it affects reports.'
                                : 'Leave empty to assign the next one automatically.'
                            : editing
                              ? 'Assigned automatically. Only an Admin can change it.'
                              : 'Assigned automatically when you save.'
                    }
                >
                    {can.editCode ? (
                        <Input
                            {...fieldAria(
                                'employee-employee_code',
                                errors.employee_code,
                                true,
                            )}
                            value={data.employee_code}
                            placeholder={editing ? undefined : 'LUM-045'}
                            onChange={(e) =>
                                set('employee_code', e.target.value)
                            }
                            maxLength={20}
                            autoComplete="off"
                        />
                    ) : (
                        <Input
                            {...fieldAria(
                                'employee-employee_code',
                                errors.employee_code,
                                true,
                            )}
                            value={employee?.code ?? ''}
                            placeholder="Automatic"
                            readOnly
                        />
                    )}
                </Field>
                <Field
                    id="employee-email"
                    label="Work email"
                    error={errors.email}
                    hint="This is also the login. A link to set a password is emailed when the account is created."
                >
                    <Input
                        {...fieldAria('employee-email', errors.email, true)}
                        type="email"
                        value={data.email}
                        onChange={(e) => set('email', e.target.value)}
                        maxLength={255}
                        autoComplete="off"
                    />
                </Field>
                <Field id="employee-phone" label="Phone" error={errors.phone}>
                    <Input
                        {...text('phone')}
                        type="tel"
                        maxLength={30}
                        autoComplete="off"
                    />
                </Field>
                <Field
                    id="employee-dob"
                    label="Date of birth"
                    error={errors.dob}
                >
                    <Input {...text('dob')} type="date" />
                </Field>
                <Field
                    id="employee-gender"
                    label="Gender"
                    error={errors.gender}
                >
                    <Select
                        value={data.gender === '' ? NONE : data.gender}
                        onValueChange={(value) =>
                            set('gender', value === NONE ? '' : value)
                        }
                    >
                        <SelectTrigger
                            {...fieldAria('employee-gender', errors.gender)}
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NONE}>Not specified</SelectItem>
                            {genders.map((gender) => (
                                <SelectItem key={gender} value={gender}>
                                    {label(gender)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <Field
                    id="employee-father_name"
                    label="Father's name"
                    error={errors.father_name}
                >
                    <Input
                        {...text('father_name')}
                        maxLength={100}
                        autoComplete="off"
                    />
                </Field>
                <Field
                    id="employee-marital_status"
                    label="Marital status"
                    error={errors.marital_status}
                >
                    <Select
                        value={
                            data.marital_status === ''
                                ? NONE
                                : data.marital_status
                        }
                        onValueChange={(value) =>
                            set('marital_status', value === NONE ? '' : value)
                        }
                    >
                        <SelectTrigger
                            {...fieldAria(
                                'employee-marital_status',
                                errors.marital_status,
                            )}
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NONE}>Not specified</SelectItem>
                            {maritalStatuses.map((status) => (
                                <SelectItem key={status} value={status}>
                                    {label(status)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <Field
                    id="employee-cnic"
                    label="CNIC"
                    error={errors.cnic}
                    hint="13 digits. Dashes are added for you."
                >
                    <Input
                        {...fieldAria('employee-cnic', errors.cnic, true)}
                        inputMode="numeric"
                        value={data.cnic}
                        onChange={(e) =>
                            set('cnic', formatCnic(e.target.value))
                        }
                        maxLength={15}
                        placeholder="12345-1234567-1"
                        autoComplete="off"
                    />
                </Field>
            </Grid>
        </div>
    );

    const employment = (
        <Grid>
            <Field
                id="employee-department_id"
                label="Department"
                error={errors.department_id}
            >
                <Select
                    value={data.department_id}
                    onValueChange={(value) => {
                        form.setData((current) => ({
                            ...current,
                            department_id: value,
                            // A designation belongs to one department.
                            designation_id: designationsFor(
                                designations,
                                value,
                            ).some(
                                (d) => String(d.id) === current.designation_id,
                            )
                                ? current.designation_id
                                : '',
                        }));
                    }}
                >
                    <SelectTrigger
                        {...fieldAria(
                            'employee-department_id',
                            errors.department_id,
                        )}
                        className="w-full"
                    >
                        <SelectValue placeholder="Select a department" />
                    </SelectTrigger>
                    <SelectContent>
                        {departments.map((department) => (
                            <SelectItem
                                key={department.id}
                                value={String(department.id)}
                            >
                                {department.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <Field
                id="employee-designation_id"
                label="Designation"
                error={errors.designation_id}
                hint={
                    data.department_id === ''
                        ? 'Choose a department first.'
                        : undefined
                }
            >
                <DesignationPicker
                    id="employee-designation_id"
                    designations={departmentDesignations}
                    value={data.designation_id}
                    onChange={(value) => set('designation_id', value)}
                    department={
                        departments.find(
                            (d) => String(d.id) === data.department_id,
                        ) ?? null
                    }
                    canCreate={can.createDesignation}
                    onCreated={(created) =>
                        setDesignations((current) =>
                            current.some((d) => d.id === created.id)
                                ? current
                                : [...current, created],
                        )
                    }
                    error={errors.designation_id}
                    aria-describedby={
                        [
                            data.department_id === ''
                                ? 'employee-designation_id-hint'
                                : null,
                            errors.designation_id
                                ? 'employee-designation_id-error'
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' ') || undefined
                    }
                />
            </Field>
            <Field
                id="employee-manager_id"
                label="Reports to"
                error={errors.manager_id}
                hint="Type to search. People below this employee are not offered."
            >
                <ManagerPicker
                    id="employee-manager_id"
                    value={manager}
                    excludeId={employee?.id ?? null}
                    error={errors.manager_id}
                    aria-describedby={
                        errors.manager_id
                            ? 'employee-manager_id-hint employee-manager_id-error'
                            : 'employee-manager_id-hint'
                    }
                    onChange={(picked) => {
                        setManager(picked);
                        set('manager_id', picked ? String(picked.id) : '');
                    }}
                />
            </Field>
            <Field
                id="employee-second_manager_id"
                label="Also reports to (optional)"
                error={errors.second_manager_id}
                hint="A second manager. Either manager can approve leave and attendance corrections; the performance review stays with the first."
            >
                <ManagerPicker
                    id="employee-second_manager_id"
                    value={secondManager}
                    excludeId={employee?.id ?? null}
                    error={errors.second_manager_id}
                    clearLabel="Remove the second manager"
                    hideIds={manager ? [manager.id] : []}
                    aria-describedby={
                        errors.second_manager_id
                            ? 'employee-second_manager_id-hint employee-second_manager_id-error'
                            : 'employee-second_manager_id-hint'
                    }
                    onChange={(picked) => {
                        setSecondManager(picked);
                        set(
                            'second_manager_id',
                            picked ? String(picked.id) : '',
                        );
                    }}
                />
            </Field>
            <Field
                id="employee-employment_type"
                label="Employment type"
                error={errors.employment_type}
            >
                <Select
                    value={data.employment_type}
                    onValueChange={(value) => set('employment_type', value)}
                >
                    <SelectTrigger
                        {...fieldAria(
                            'employee-employment_type',
                            errors.employment_type,
                        )}
                        className="w-full"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {employmentTypes.map((type) => (
                            <SelectItem key={type} value={type}>
                                {label(type)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <Field
                id="employee-joining_date"
                label="Joining date"
                error={errors.joining_date}
            >
                <Input {...text('joining_date')} type="date" />
            </Field>
            <Field
                id="employee-probation_end_date"
                label="Probation end date"
                error={errors.probation_end_date}
            >
                <Input
                    {...text('probation_end_date')}
                    type="date"
                    min={data.joining_date || undefined}
                />
            </Field>
            <Field
                id="employee-next_increment_month"
                label="Next increment month"
                error={errors.next_increment_month}
                hint="A reminder for HR. It does not change the salary."
            >
                <Input
                    {...fieldAria(
                        'employee-next_increment_month',
                        errors.next_increment_month,
                        true,
                    )}
                    type="month"
                    value={data.next_increment_month}
                    onChange={(e) =>
                        set('next_increment_month', e.target.value)
                    }
                />
            </Field>
            {editing ? (
                <div className="grid content-start gap-2">
                    <span className="text-sm leading-none font-medium">
                        Status
                    </span>
                    <div className="flex flex-wrap items-center gap-3">
                        <StatusPill
                            tone={STATUS_TONE[employee.status] ?? 'grey'}
                        >
                            {STATUS_LABELS[employee.status] ?? employee.status}
                        </StatusPill>
                        <ChangeStatusButton
                            employee={employee}
                            statuses={statusOptions}
                            disabled={!can.edit}
                        />
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {employee.has_login
                            ? employee.login_active
                                ? 'Login is on.'
                                : 'Login is off.'
                            : 'No login account yet. Saving this form creates one.'}
                        {employee.last_working_day &&
                            ` Last working day ${employee.last_working_day}.`}
                    </p>
                </div>
            ) : (
                <Field
                    id="employee-status"
                    label="Status"
                    error={errors.status}
                >
                    <Select
                        value={data.status}
                        onValueChange={(value) => set('status', value)}
                    >
                        <SelectTrigger
                            {...fieldAria('employee-status', errors.status)}
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {statusOptions.map((status) => (
                                <SelectItem key={status} value={status}>
                                    {STATUS_LABELS[status] ?? status}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
            )}
            <Field
                id="employee-device_user_id"
                label="Machine user ID"
                error={errors.device_user_id}
                hint="The ID the attendance machine knows this person by."
            >
                <Input
                    {...text('device_user_id', true)}
                    maxLength={20}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-shift_id"
                label="Shift"
                error={errors.shift_id}
                hint="The company default follows whichever shift is the default."
            >
                <Select
                    value={data.shift_id === '' ? DEFAULT_SHIFT : data.shift_id}
                    onValueChange={(value) =>
                        set('shift_id', value === DEFAULT_SHIFT ? '' : value)
                    }
                >
                    <SelectTrigger
                        {...fieldAria(
                            'employee-shift_id',
                            errors.shift_id,
                            true,
                        )}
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
                        {shiftChoices.map((shift) => (
                            <SelectItem key={shift.id} value={String(shift.id)}>
                                {shift.name}
                                <span className="ml-1.5 text-muted-foreground">
                                    {formatClockRange(
                                        shift.start_time,
                                        shift.end_time,
                                    )}
                                </span>
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <div className="grid content-start gap-2">
                <span className="text-sm leading-none font-medium">
                    Attendance
                </span>
                <div className="flex items-start gap-2 pt-1">
                    <Checkbox
                        id="employee-attendance_exempt"
                        checked={data.attendance_exempt}
                        onCheckedChange={(value) =>
                            form.setData('attendance_exempt', value === true)
                        }
                        aria-describedby="employee-attendance_exempt-hint"
                        aria-invalid={
                            errors.attendance_exempt ? true : undefined
                        }
                    />
                    <div className="grid gap-1">
                        <Label
                            htmlFor="employee-attendance_exempt"
                            className="font-normal"
                        >
                            Attendance exempt
                        </Label>
                        <p
                            id="employee-attendance_exempt-hint"
                            className="text-xs text-muted-foreground"
                        >
                            Marked present on every working day, never late or
                            absent. Punches are still recorded.
                        </p>
                    </div>
                </div>
                {errors.attendance_exempt && (
                    <p role="alert" className="text-sm text-destructive">
                        {errors.attendance_exempt}
                    </p>
                )}
                <div className="flex items-start gap-2 pt-1">
                    <Checkbox
                        id="employee-portal_punch"
                        checked={data.portal_punch}
                        onCheckedChange={(value) =>
                            form.setData('portal_punch', value === true)
                        }
                        aria-describedby="employee-portal_punch-hint"
                        aria-invalid={errors.portal_punch ? true : undefined}
                    />
                    <div className="grid gap-1">
                        <Label
                            htmlFor="employee-portal_punch"
                            className="font-normal"
                        >
                            Can clock in from the portal
                        </Label>
                        <p
                            id="employee-portal_punch-hint"
                            className="text-xs text-muted-foreground"
                        >
                            For people who cannot use the attendance machine
                            (work from home, another office).
                        </p>
                    </div>
                </div>
                {errors.portal_punch && (
                    <p role="alert" className="text-sm text-destructive">
                        {errors.portal_punch}
                    </p>
                )}
            </div>
            <Field
                id="employee-role"
                label="Role"
                error={errors.role}
                hint={
                    roleLocked
                        ? 'This role cannot be changed here: only an Admin can change an Admin or HR role, and nobody changes their own.'
                        : 'What this person can do after signing in.'
                }
            >
                <Select
                    value={data.role}
                    onValueChange={(value) => set('role', value)}
                    disabled={roleLocked}
                >
                    <SelectTrigger
                        {...fieldAria('employee-role', errors.role, true)}
                        className="w-full"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {roleOptions.map((role) => (
                            <SelectItem key={role.value} value={role.value}>
                                {role.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <fieldset className="grid gap-5 rounded-lg border p-4 sm:col-span-2 sm:grid-cols-2">
                <legend className="px-1 text-sm font-medium">
                    Sales target
                </legend>
                <p className="text-xs text-muted-foreground sm:col-span-2">
                    For people who sell: the target for one month. Leave it
                    empty for everyone else.
                </p>
                <Field
                    id="employee-sales_target"
                    label="Amount per month"
                    error={errors.sales_target}
                >
                    <Input
                        {...text('sales_target')}
                        inputMode="numeric"
                        onChange={(e) =>
                            set(
                                'sales_target',
                                cleanWholeNumber(e.target.value),
                            )
                        }
                        placeholder="15000"
                        autoComplete="off"
                    />
                </Field>
                <Field
                    id="employee-sales_target_currency"
                    label="Currency"
                    error={errors.sales_target_currency}
                >
                    <Select
                        value={
                            data.sales_target_currency === ''
                                ? NONE
                                : data.sales_target_currency
                        }
                        onValueChange={(value) =>
                            set(
                                'sales_target_currency',
                                value === NONE ? '' : value,
                            )
                        }
                    >
                        <SelectTrigger
                            {...fieldAria(
                                'employee-sales_target_currency',
                                errors.sales_target_currency,
                            )}
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NONE}>Not specified</SelectItem>
                            {salesCurrencies.map((currency) => (
                                <SelectItem key={currency} value={currency}>
                                    {currency}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <Field
                    id="employee-sales_target_note"
                    label="Note"
                    error={errors.sales_target_note}
                    className="grid content-start gap-2 sm:col-span-2"
                >
                    <Input
                        {...text('sales_target_note')}
                        maxLength={255}
                        autoComplete="off"
                    />
                </Field>
            </fieldset>
        </Grid>
    );

    const contact = (
        <Grid>
            <Field
                id="employee-personal_email"
                label="Personal email (contact only)"
                error={errors.personal_email}
                hint="For reaching the person outside work. It is not the login."
                className="grid content-start gap-2 sm:col-span-2"
            >
                <Input
                    {...fieldAria(
                        'employee-personal_email',
                        errors.personal_email,
                        true,
                    )}
                    type="email"
                    value={data.personal_email}
                    onChange={(e) => set('personal_email', e.target.value)}
                    maxLength={255}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-address"
                label="Address"
                error={errors.address}
                className="grid content-start gap-2 sm:col-span-2"
            >
                <Textarea {...text('address')} maxLength={1000} rows={3} />
            </Field>
            <Field
                id="employee-emergency_name"
                label="Emergency contact name"
                error={errors.emergency_name}
            >
                <Input
                    {...text('emergency_name')}
                    maxLength={100}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-emergency_phone"
                label="Emergency contact phone"
                error={errors.emergency_phone}
            >
                <Input
                    {...text('emergency_phone')}
                    type="tel"
                    maxLength={30}
                    autoComplete="off"
                />
            </Field>
        </Grid>
    );

    const banking = (
        <Grid>
            <Field
                id="employee-bank_name"
                label="Bank name"
                error={errors.bank_name}
            >
                <Input
                    {...text('bank_name')}
                    maxLength={100}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-account_title"
                label="Account title"
                error={errors.account_title}
            >
                <Input
                    {...text('account_title')}
                    maxLength={100}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-account_number"
                label="Account number"
                error={errors.account_number}
            >
                <Input
                    {...text('account_number')}
                    maxLength={50}
                    autoComplete="off"
                />
            </Field>
            <Field
                id="employee-iban"
                label="IBAN"
                error={errors.iban}
                hint="Spaces are removed and letters made capital. Example: PK36MEZN0000001234567890"
                className="grid content-start gap-2 sm:col-span-2"
            >
                <Input
                    {...fieldAria('employee-iban', errors.iban, true)}
                    value={data.iban}
                    onChange={(e) => set('iban', cleanIban(e.target.value))}
                    maxLength={34}
                    autoComplete="off"
                    spellCheck={false}
                />
            </Field>
        </Grid>
    );

    const documents = editing ? (
        <DocumentsPanel
            employeeId={employee.id}
            documents={documentItems}
            types={documentTypes}
            canManage={can.edit}
            onBusyChange={setDocumentsBusy}
        />
    ) : (
        <p className="text-sm text-muted-foreground">
            You can add documents after the employee is saved.
        </p>
    );

    return (
        <>
            <Head title={editing ? 'Edit Employee' : 'Add Employee'} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title={editing ? employee.name : 'Add Employee'}
                    subtitle={
                        editing
                            ? `Employee ID ${employee.code}`
                            : 'Fill in the tabs, then save once. The new employee gets a login.'
                    }
                    actions={
                        editing ? (
                            <Button variant="outline" asChild>
                                <Link href={show(employee.id)}>
                                    View profile
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {!can.edit && (
                    <div
                        role="note"
                        className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
                    >
                        This person has an Admin or HR login, so only an Admin
                        can edit this record. That includes your own record if
                        you are HR.
                    </div>
                )}

                <form
                    onSubmit={submit}
                    noValidate
                    className="overflow-hidden rounded-xl border bg-card shadow-xs"
                >
                    <FormTabs
                        label="Employee details"
                        idPrefix="employee-form"
                        value={tab}
                        onChange={(key) => setTab(key as FormTabKey)}
                        tabs={[
                            {
                                key: 'basic',
                                label: 'Basic',
                                hasError: withErrors.includes('basic'),
                                content: basic,
                            },
                            {
                                key: 'employment',
                                label: 'Employment',
                                hasError: withErrors.includes('employment'),
                                content: employment,
                            },
                            {
                                key: 'contact',
                                label: 'Contact',
                                hasError: withErrors.includes('contact'),
                                content: contact,
                            },
                            {
                                key: 'banking',
                                label: 'Banking',
                                hasError: withErrors.includes('banking'),
                                content: banking,
                            },
                            {
                                key: 'documents',
                                label: 'Documents',
                                content: documents,
                            },
                        ]}
                    />
                    <div className="flex items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3">
                        {form.isDirty && !form.processing && (
                            <span className="mr-auto text-sm text-muted-foreground">
                                Unsaved changes
                            </span>
                        )}
                        <Button variant="outline" asChild>
                            <Link href={index()}>Cancel</Link>
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                !can.edit ||
                                photoBusy ||
                                documentsBusy
                            }
                        >
                            {form.processing && <Spinner />}
                            {editing ? 'Save Changes' : 'Add Employee'}
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}

/** Remounts when the page moves from "add" to the saved employee's edit page, so the form starts from the saved record. */
export default function EmployeeForm(props: Props) {
    return <EmployeeFormPage key={props.employee?.id ?? 'new'} {...props} />;
}

EmployeeForm.layout = {
    breadcrumbs: [
        { title: 'Employees', href: index() },
        { title: 'Employee details', href: create() },
    ],
};
