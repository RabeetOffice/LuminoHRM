import { describe, expect, it } from 'vitest';
import {
    COLUMNS,
    buildContext,
    derivedError,
    displayCell,
    formatCell,
    parseCell,
    parseDate,
    parseMonth,
    rowProblems,
} from '@/lib/employee-sheet';
import type { SheetOptions } from '@/lib/employee-sheet';

const options: SheetOptions = {
    departments: [
        { id: 1, name: 'Production' },
        { id: 2, name: 'Sales' },
    ],
    designations: [
        { id: 10, name: 'Line Lead', department_id: 1 },
        { id: 20, name: 'Seller', department_id: 2 },
    ],
    people: [
        { id: 5, name: 'Sara Khan', code: 'LUM-005' },
        { id: 6, name: 'Bilal Ahmed', code: 'LUM-006' },
    ],
    shifts: [{ id: 3, name: 'Night', is_default: false }],
    employmentTypes: ['full_time', 'contract'],
    maritalStatuses: ['single', 'married'],
    currencies: ['USD', 'PKR'],
};
const context = buildContext(options);
const column = (field: string) => COLUMNS.find((c) => c.field === field)!;

describe('parseCell', () => {
    it('matches a select by its visible label, any case', () => {
        expect(parseCell(column('department_id'), ' sales ', context)).toBe(2);
        expect(parseCell(column('employment_type'), 'FULL TIME', context)).toBe(
            'full_time',
        );
        expect(
            parseCell(column('manager_id'), 'sara khan (lum-005)', context),
        ).toBe(5);
    });

    it('matches a person by code or by name', () => {
        expect(parseCell(column('manager_id'), 'LUM-006', context)).toBe(6);
        expect(parseCell(column('manager_id'), 'Bilal Ahmed', context)).toBe(6);
    });

    it('limits a designation to the row department', () => {
        expect(parseCell(column('designation_id'), 'Seller', context, 2)).toBe(
            20,
        );
        expect(
            parseCell(column('designation_id'), 'Seller', context, 1),
        ).toEqual({ invalid: 'Seller' });
        expect(
            parseCell(column('designation_id'), 'Seller', context, null),
        ).toEqual({ invalid: 'Seller' });
    });

    it('marks an unknown label as invalid, and reads blank or the empty label as null', () => {
        expect(parseCell(column('department_id'), 'Mars', context)).toEqual({
            invalid: 'Mars',
        });
        expect(parseCell(column('manager_id'), '', context)).toBeNull();
        expect(parseCell(column('manager_id'), 'No one', context)).toBeNull();
        expect(
            parseCell(column('shift_id'), 'company default', context),
        ).toBeNull();
        expect(parseCell(column('shift_id'), 'Night', context)).toBe(3);
    });

    it('reads yes and no', () => {
        expect(parseCell(column('portal_punch'), 'Yes', context)).toBe(true);
        expect(parseCell(column('portal_punch'), 'TRUE', context)).toBe(true);
        expect(parseCell(column('portal_punch'), 'no', context)).toBe(false);
        expect(parseCell(column('portal_punch'), '', context)).toBe(false);
        expect(parseCell(column('portal_punch'), 'maybe', context)).toEqual({
            invalid: 'maybe',
        });
    });

    it('reads numbers with separators and refuses the rest', () => {
        expect(parseCell(column('sales_target'), '1,250,000', context)).toBe(
            1250000,
        );
        expect(parseCell(column('sales_target'), '', context)).toBeNull();
        expect(parseCell(column('sales_target'), '12.5', context)).toEqual({
            invalid: '12.5',
        });
        expect(parseCell(column('sales_target'), '-3', context)).toEqual({
            invalid: '-3',
        });
    });

    it('cleans a CNIC and a personal email', () => {
        expect(parseCell(column('cnic'), '35202-1234567-1', context)).toBe(
            '3520212345671',
        );
        expect(parseCell(column('personal_email'), ' A@B.com ', context)).toBe(
            'a@b.com',
        );
    });
});

describe('dates and months', () => {
    it('reads the formats Excel pastes, day first', () => {
        expect(parseDate('2026-03-05')).toBe('2026-03-05');
        expect(parseDate('5/3/2026')).toBe('2026-03-05');
        expect(parseDate('05-03-2026')).toBe('2026-03-05');
        expect(parseDate('5.3.2026')).toBe('2026-03-05');
        expect(parseDate('5 Mar 2026')).toBe('2026-03-05');
        expect(parseDate('March 5, 2026')).toBe('2026-03-05');
    });

    it('refuses what is not a real date', () => {
        expect(parseDate('31/02/2026')).toBeNull();
        expect(parseDate('soon')).toBeNull();
        expect(
            parseCell(column('joining_date'), '31/02/2026', context),
        ).toEqual({ invalid: '31/02/2026' });
    });

    it('reads months', () => {
        expect(parseMonth('2026-3')).toBe('2026-03');
        expect(parseMonth('03/2026')).toBe('2026-03');
        expect(parseMonth('Mar 2026')).toBe('2026-03');
        expect(parseMonth('13/2026')).toBeNull();
    });
});

describe('formatCell and displayCell', () => {
    it('writes labels back, for copying', () => {
        expect(formatCell(column('department_id'), 2, context)).toBe('Sales');
        expect(formatCell(column('designation_id'), 10, context)).toBe(
            'Line Lead',
        );
        expect(formatCell(column('employment_type'), 'contract', context)).toBe(
            'Contract',
        );
        expect(formatCell(column('portal_punch'), true, context)).toBe('Yes');
        expect(formatCell(column('manager_id'), null, context)).toBe('');
        expect(formatCell(column('phone'), { invalid: 'x' }, context)).toBe(
            'x',
        );
    });

    it('shows what an empty shift means', () => {
        expect(displayCell(column('shift_id'), null, context)).toEqual({
            text: 'Company default',
            muted: true,
        });
        expect(displayCell(column('sales_target'), 12000, context).text).toBe(
            '12,000',
        );
    });
});

describe('derivedError', () => {
    const values =
        (data: Record<string, number | string | null>) => (field: string) =>
            data[field] ?? null;

    it('flags a designation outside the department', () => {
        expect(
            derivedError(
                'designation_id',
                values({ department_id: 1, designation_id: 20 }),
                context,
                9,
            ),
        ).toMatch(/department/);
        expect(
            derivedError(
                'designation_id',
                values({ department_id: 2, designation_id: 20 }),
                context,
                9,
            ),
        ).toBeNull();
    });

    it('flags a probation end before the joining date and a self-report', () => {
        expect(
            derivedError(
                'probation_end_date',
                values({
                    joining_date: '2026-05-01',
                    probation_end_date: '2026-04-01',
                }),
                context,
                9,
            ),
        ).toMatch(/after/);
        expect(
            derivedError('manager_id', values({ manager_id: 9 }), context, 9),
        ).toMatch(/themselves/);
    });

    it('wants a first manager before a second', () => {
        expect(
            derivedError(
                'second_manager_id',
                values({ second_manager_id: 5 }),
                context,
                9,
            ),
        ).toMatch(/first/);
        expect(
            derivedError(
                'second_manager_id',
                values({ manager_id: 5, second_manager_id: 5 }),
                context,
                9,
            ),
        ).toMatch(/other than/);
    });
});

describe('rowProblems', () => {
    const row = {
        id: 9,
        code: 'LUM-009',
        name: 'Test',
        locked: false,
        values: {
            department_id: 1,
            designation_id: 10,
            joining_date: '2026-01-01',
        },
    };

    it('lists unrecognised text and designation mismatches, for the edited row only', () => {
        expect(rowProblems(row, { department_id: 2 }, context)).toEqual({
            designation_id:
                'This designation does not belong to the chosen department.',
        });
        expect(
            rowProblems(row, { manager_id: { invalid: 'Mars' } }, context),
        ).toEqual({
            manager_id: '"Mars" is not a valid reports to.',
        });
        expect(rowProblems(row, { phone: '0300' }, context)).toEqual({});
    });
});
