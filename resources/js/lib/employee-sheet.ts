/**
 * The columns of the employees sheet and how a cell's text becomes a value and back: what the user types, or pastes from
 * Excel, is matched to the options (by their visible label, any case) or read as a date, a month, a number or a yes / no.
 * Pure (no React); the rules for what is allowed stay on the server (EmployeeRules), this only turns text into values.
 */
import { isInvalid, labelKey, matchOption } from '@/lib/sheet-grid';
import type { CellValue, Option, Primitive } from '@/lib/sheet-grid';

export type SheetRow = {
    id: number;
    code: string;
    name: string;
    /** A login only an Admin may touch (the server refuses the edit): shown, not editable. */
    locked: boolean;
    values: Record<string, Primitive>;
};

export type SheetOptions = {
    departments: { id: number; name: string }[];
    designations: { id: number; name: string; department_id: number }[];
    people: { id: number; name: string; code: string }[];
    shifts: { id: number; name: string; is_default: boolean }[];
    employmentTypes: string[];
    maritalStatuses: string[];
    currencies: string[];
};

export type ColumnKind =
    | 'select'
    | 'text'
    | 'date'
    | 'month'
    | 'number'
    | 'boolean';

export type ColumnDef = {
    field: string;
    label: string;
    kind: ColumnKind;
    width: number;
    /** Cannot be emptied (Delete and an empty paste leave it alone). */
    required?: boolean;
    /** What an empty select means ("No one", "Company default"), offered as the first choice and shown in the cell. */
    emptyLabel?: string;
    /** Shown in the cell when empty (the shift's "Company default"). */
    showEmpty?: boolean;
    placeholder?: string;
};

/** In the order of the sheet; the server decides which of them this user gets (the `fields` prop). */
export const COLUMNS: ColumnDef[] = [
    {
        field: 'department_id',
        label: 'Department',
        kind: 'select',
        width: 170,
        required: true,
    },
    {
        field: 'designation_id',
        label: 'Designation',
        kind: 'select',
        width: 190,
        required: true,
    },
    {
        field: 'manager_id',
        label: 'Reports to',
        kind: 'select',
        width: 200,
        emptyLabel: 'No one',
    },
    {
        field: 'second_manager_id',
        label: 'Also reports to',
        kind: 'select',
        width: 200,
        emptyLabel: 'No one',
    },
    {
        field: 'shift_id',
        label: 'Shift',
        kind: 'select',
        width: 150,
        emptyLabel: 'Company default',
        showEmpty: true,
    },
    {
        field: 'employment_type',
        label: 'Employment type',
        kind: 'select',
        width: 140,
        required: true,
    },
    {
        field: 'joining_date',
        label: 'Joining date',
        kind: 'date',
        width: 120,
        required: true,
        placeholder: 'YYYY-MM-DD',
    },
    {
        field: 'probation_end_date',
        label: 'Probation ends',
        kind: 'date',
        width: 120,
        placeholder: 'YYYY-MM-DD',
    },
    { field: 'phone', label: 'Phone', kind: 'text', width: 140 },
    {
        field: 'personal_email',
        label: 'Personal email',
        kind: 'text',
        width: 220,
    },
    { field: 'father_name', label: "Father's name", kind: 'text', width: 170 },
    {
        field: 'marital_status',
        label: 'Marital status',
        kind: 'select',
        width: 130,
        emptyLabel: '—',
    },
    { field: 'cnic', label: 'CNIC', kind: 'text', width: 140 },
    {
        field: 'next_increment_month',
        label: 'Next increment',
        kind: 'month',
        width: 120,
        placeholder: 'YYYY-MM',
    },
    {
        field: 'sales_target',
        label: 'Sales target',
        kind: 'number',
        width: 120,
    },
    {
        field: 'sales_target_currency',
        label: 'Target currency',
        kind: 'select',
        width: 120,
        emptyLabel: '—',
    },
    {
        field: 'sales_target_note',
        label: 'Target note',
        kind: 'text',
        width: 200,
    },
    {
        field: 'portal_punch',
        label: 'Clock in from portal',
        kind: 'boolean',
        width: 150,
    },
    {
        field: 'attendance_exempt',
        label: 'Attendance exempt',
        kind: 'boolean',
        width: 150,
    },
];

export const TYPE_LABELS: Record<string, string> = {
    full_time: 'Full time',
    part_time: 'Part time',
    contract: 'Contract',
    intern: 'Intern',
};

const titleCase = (value: string) =>
    value.charAt(0).toUpperCase() + value.slice(1).replace(/_/g, ' ');

/** Everything the cells look up, built once from the page's options. */
export type SheetContext = {
    byField: Record<string, Option[]>;
    /** The designations of each department, for a designation cell. */
    designationsOf: Record<number, Option[]>;
    designationDepartment: Record<number, number>;
};

export function buildContext(options: SheetOptions): SheetContext {
    // A name that two people share is not an alias for either of them.
    const nameCount: Record<string, number> = {};

    for (const p of options.people) {
        const key = labelKey(p.name);
        nameCount[key] = (nameCount[key] ?? 0) + 1;
    }

    const people: Option[] = options.people.map((p) => ({
        value: p.id,
        label: `${p.name} (${p.code})`,
        aliases:
            nameCount[labelKey(p.name)] === 1 ? [p.code, p.name] : [p.code],
    }));
    const designationsOf: Record<number, Option[]> = {};
    const designationDepartment: Record<number, number> = {};

    for (const d of options.designations) {
        (designationsOf[d.department_id] ??= []).push({
            value: d.id,
            label: d.name,
        });
        designationDepartment[d.id] = d.department_id;
    }

    return {
        byField: {
            department_id: options.departments.map((d) => ({
                value: d.id,
                label: d.name,
            })),
            manager_id: people,
            second_manager_id: people,
            shift_id: options.shifts.map((s) => ({
                value: s.id,
                label: s.name,
            })),
            employment_type: options.employmentTypes.map((t) => ({
                value: t,
                label: TYPE_LABELS[t] ?? titleCase(t),
                aliases: [t],
            })),
            marital_status: options.maritalStatuses.map((m) => ({
                value: m,
                label: titleCase(m),
            })),
            sales_target_currency: options.currencies.map((c) => ({
                value: c,
                label: c,
            })),
        },
        designationsOf,
        designationDepartment,
    };
}

/** The choices of a select cell; a designation cell offers only the row's department's. */
export function optionsFor(
    column: ColumnDef,
    context: SheetContext,
    departmentId: CellValue,
): Option[] {
    if (column.field === 'designation_id') {
        return typeof departmentId === 'number'
            ? (context.designationsOf[departmentId] ?? [])
            : [];
    }

    return context.byField[column.field] ?? [];
}

/** The text of a value: what Ctrl+C puts on the clipboard (an empty value is empty). */
export function formatCell(
    column: ColumnDef,
    value: CellValue,
    context: SheetContext,
): string {
    if (isInvalid(value)) {
        return value.invalid;
    }

    if (value === null || value === undefined) {
        return '';
    }

    if (column.kind === 'boolean') {
        return value === true ? 'Yes' : 'No';
    }

    if (column.kind === 'select') {
        const found =
            column.field === 'designation_id'
                ? Object.values(context.designationsOf)
                      .flat()
                      .find((o) => o.value === value)
                : context.byField[column.field]?.find((o) => o.value === value);

        return found?.label ?? String(value);
    }

    return String(value);
}

/** The text a cell shows: the value, or the muted "Company default" kind of text for an empty one that has a meaning. */
export function displayCell(
    column: ColumnDef,
    value: CellValue,
    context: SheetContext,
): { text: string; muted: boolean } {
    const text = formatCell(column, value, context);

    if (text === '' && column.showEmpty && column.emptyLabel !== undefined) {
        return { text: column.emptyLabel, muted: true };
    }

    if (column.kind === 'number' && typeof value === 'number') {
        return { text: value.toLocaleString('en-US'), muted: false };
    }

    return { text, muted: false };
}

// ---------------------------------------------------------------- reading text

const MONTHS = [
    'jan',
    'feb',
    'mar',
    'apr',
    'may',
    'jun',
    'jul',
    'aug',
    'sep',
    'oct',
    'nov',
    'dec',
];

const monthNumber = (word: string): number =>
    MONTHS.indexOf(word.slice(0, 3).toLowerCase()) + 1;

const pad = (n: number, size = 2) => String(n).padStart(size, '0');

function realDate(year: number, month: number, day: number): string | null {
    const d = new Date(Date.UTC(year, month - 1, day));

    return d.getUTCFullYear() === year &&
        d.getUTCMonth() === month - 1 &&
        d.getUTCDate() === day
        ? `${pad(year, 4)}-${pad(month)}-${pad(day)}`
        : null;
}

/**
 * A date as Y-m-d, from what Excel pastes: 2026-03-05, 2026/03/05, 5/3/2026, 5-3-2026, 5.3.2026 (day first, as in
 * Pakistan), 5 Mar 2026, March 5, 2026. Null when it is not a real date.
 */
export function parseDate(text: string): string | null {
    const t = text.trim();
    let m = /^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/.exec(t);

    if (m) {
        return realDate(Number(m[1]), Number(m[2]), Number(m[3]));
    }

    m = /^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/.exec(t);

    if (m) {
        return realDate(Number(m[3]), Number(m[2]), Number(m[1]));
    }

    m =
        /^(\d{1,2})(?:st|nd|rd|th)?[\s-]+([A-Za-z]{3,9})\.?,?[\s-]+(\d{4})$/.exec(
            t,
        );

    if (m && monthNumber(m[2]) > 0) {
        return realDate(Number(m[3]), monthNumber(m[2]), Number(m[1]));
    }

    m = /^([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})$/.exec(t);

    return m && monthNumber(m[1]) > 0
        ? realDate(Number(m[3]), monthNumber(m[1]), Number(m[2]))
        : null;
}

/** A month as Y-m: 2026-03, 2026/3, 3/2026, 03-2026, Mar 2026, March 2026. Null when it is not a month. */
export function parseMonth(text: string): string | null {
    const t = text.trim();
    const valid = (y: number, mo: number) =>
        mo >= 1 && mo <= 12 ? `${pad(y, 4)}-${pad(mo)}` : null;
    let m = /^(\d{4})[-/.](\d{1,2})$/.exec(t);

    if (m) {
        return valid(Number(m[1]), Number(m[2]));
    }

    m = /^(\d{1,2})[-/.](\d{4})$/.exec(t);

    if (m) {
        return valid(Number(m[2]), Number(m[1]));
    }

    m = /^([A-Za-z]{3,9})\.?[\s-]+(\d{4})$/.exec(t);

    return m && monthNumber(m[1]) > 0
        ? valid(Number(m[2]), monthNumber(m[1]))
        : null;
}

const YES = ['yes', 'y', 'true', '1', 'on', 'x', '✓'];
const NO = ['no', 'n', 'false', '0', 'off', ''];

/**
 * A cell's value from typed or pasted text. Blank is null (false for a yes / no cell). Text that matches nothing is
 * `{invalid: text}`, which the cell shows in red until it is fixed.
 */
export function parseCell(
    column: ColumnDef,
    text: string,
    context: SheetContext,
    departmentId: CellValue = null,
): CellValue {
    const t = text.trim();
    const invalid = { invalid: t };

    switch (column.kind) {
        case 'boolean': {
            const key = labelKey(t);

            return YES.includes(key)
                ? true
                : NO.includes(key)
                  ? false
                  : invalid;
        }
        case 'select': {
            if (t === '') {
                return null;
            }

            if (
                column.emptyLabel !== undefined &&
                labelKey(t) === labelKey(column.emptyLabel)
            ) {
                return null;
            }

            return (
                matchOption(optionsFor(column, context, departmentId), t)
                    ?.value ?? invalid
            );
        }
        case 'date':
            return t === '' ? null : (parseDate(t) ?? invalid);
        case 'month':
            return t === '' ? null : (parseMonth(t) ?? invalid);
        case 'number': {
            if (t === '') {
                return null;
            }

            const n = Number(t.replace(/[,\s]/g, ''));

            return Number.isInteger(n) && n >= 0 ? n : invalid;
        }
        default: {
            if (t === '') {
                return null;
            }

            if (column.field === 'cnic') {
                return t.replace(/[\s-]+/g, '');
            }

            return column.field === 'personal_email' ? t.toLowerCase() : t;
        }
    }
}

/** What is wrong with a row as it stands now, before the server says: shown on the cell. */
export function derivedError(
    field: string,
    value: (field: string) => CellValue,
    context: SheetContext,
    rowId: number,
): string | null {
    const department = value('department_id');
    const designation = value('designation_id');

    if (
        field === 'designation_id' &&
        typeof designation === 'number' &&
        typeof department === 'number' &&
        context.designationDepartment[designation] !== department
    ) {
        return 'This designation does not belong to the chosen department.';
    }

    const joining = value('joining_date');
    const probation = value('probation_end_date');

    if (
        field === 'probation_end_date' &&
        typeof probation === 'string' &&
        typeof joining === 'string' &&
        probation <= joining
    ) {
        return 'The probation end date must be after the joining date.';
    }

    const first = value('manager_id');
    const second = value('second_manager_id');

    if (
        (field === 'manager_id' && first === rowId) ||
        (field === 'second_manager_id' && second === rowId)
    ) {
        return 'An employee cannot report to themselves.';
    }

    if (field === 'second_manager_id' && typeof second === 'number') {
        if (first === null) {
            return 'Choose who this person reports to first, then a second manager.';
        }

        if (first === second) {
            return 'The second manager must be someone other than the first.';
        }
    }

    return null;
}

/**
 * Cells of one edited row the sheet already knows are wrong, field => message: text that matched nothing (a pasted label
 * that is not an option) and the checks that need no server (derivedError). They block saving.
 */
export function rowProblems(
    row: SheetRow,
    rowEdits: Record<string, CellValue>,
    context: SheetContext,
): Record<string, string> {
    const value = (field: string): CellValue =>
        field in rowEdits ? rowEdits[field] : (row.values[field] ?? null);
    const out: Record<string, string> = {};

    for (const column of COLUMNS) {
        const current = value(column.field);

        if (isInvalid(current)) {
            out[column.field] =
                current.invalid === ''
                    ? 'This value is not valid.'
                    : `"${current.invalid}" is not a valid ${column.label.toLowerCase()}.`;

            continue;
        }

        const message = derivedError(column.field, value, context, row.id);

        if (message !== null) {
            out[column.field] = message;
        }
    }

    return out;
}
