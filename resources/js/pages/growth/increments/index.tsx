import { Head, Link, router, usePage } from '@inertiajs/react';
import { Settings } from 'lucide-react';
import { DataTable } from '@/components/hrm/data-table';
import type { DataTableColumn } from '@/components/hrm/data-table';
import { PageHeader } from '@/components/hrm/page-header';
import { StatusPill } from '@/components/hrm/status-pill';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDate } from '@/lib/format-date';
import {
    DUE_STATUSES,
    cycleText,
    duePill,
    dueWhen,
    signedPercent,
} from '@/lib/increments';
import type { DueStatus } from '@/lib/increments';
import { formatMoney, monthLabel, shortMonthLabel } from '@/lib/payroll';
import { nextTableUrl } from '@/lib/table-query';
import type { QueryChanges } from '@/lib/table-query';
import { cn } from '@/lib/utils';
import { index, show } from '@/routes/growth/increments';

type Row = {
    id: number;
    code: string;
    name: string;
    designation: string | null;
    department: string | null;
    joining_date: string;
    /** The salary in force today (else the first upcoming one), paisa; null without any. */
    salary: { basic: number; gross: number } | null;
    /** The last approved increment: its effective month and percentage (basis points). */
    last: { month: string; bp: number | null } | null;
    due_month: string;
    status: DueStatus;
    days: number;
    /** A proposal is waiting for approval. */
    pending: boolean;
};

type Props = {
    rows: Row[];
    counts: Record<DueStatus, number>;
    filters: {
        search: string;
        department: number | null;
        status: DueStatus | null;
    };
    departments: { id: number; name: string }[];
    cycleMonths: number;
};

const ALL = 'all';

export default function Increments({
    rows,
    counts,
    filters,
    departments,
    cycleMonths,
}: Props) {
    const { url, props } = usePage();
    const dateFormat = props.app.dateFormat;

    const visit = (changes: QueryChanges) =>
        router.get(
            nextTableUrl(url, changes),
            {},
            { preserveScroll: true, preserveState: true },
        );

    const columns: DataTableColumn<Row>[] = [
        {
            key: 'employee',
            header: 'Employee',
            className: 'min-w-48',
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={show(row.id)}
                        className="block truncate font-medium hover:underline"
                    >
                        {row.name}
                    </Link>
                    <p className="truncate text-xs text-muted-foreground">
                        {[row.code, row.designation, row.department]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
            ),
        },
        {
            key: 'joined',
            header: 'Joined',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (row) => formatDate(row.joining_date, dateFormat),
        },
        {
            key: 'salary',
            header: 'Basic',
            className: 'whitespace-nowrap text-right',
            headerClassName: 'text-right',
            cell: (row) =>
                row.salary ? (
                    <span className="tabular-nums">
                        {formatMoney(row.salary.basic)}
                    </span>
                ) : (
                    <StatusPill tone="amber">No salary</StatusPill>
                ),
        },
        {
            key: 'last',
            header: 'Last increment',
            className: 'hidden whitespace-nowrap xl:table-cell',
            cell: (row) =>
                row.last ? (
                    <span>
                        {shortMonthLabel(row.last.month)}
                        {row.last.bp !== null && (
                            <span className="ml-1.5 text-xs text-muted-foreground tabular-nums">
                                {signedPercent(row.last.bp)}
                            </span>
                        )}
                    </span>
                ) : (
                    <span className="text-muted-foreground">None yet</span>
                ),
        },
        {
            key: 'due',
            header: 'Next due',
            className: 'whitespace-nowrap',
            cell: (row) => (
                <div>
                    <div className="font-medium">
                        {monthLabel(row.due_month)}
                    </div>
                    <div className="text-xs text-muted-foreground">
                        {dueWhen(row.status, row.days)}
                    </div>
                </div>
            ),
        },
        {
            key: 'status',
            header: 'Status',
            className: 'whitespace-nowrap',
            cell: (row) => {
                const pill = duePill(row.status);

                return (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <StatusPill tone={pill.tone}>{pill.label}</StatusPill>
                        {row.pending && (
                            <StatusPill tone="violet">Proposed</StatusPill>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'action',
            header: <span className="sr-only">Action</span>,
            className: 'whitespace-nowrap text-right',
            cell: (row) => (
                <Button asChild size="sm" variant="outline">
                    <Link href={show(row.id)}>
                        {row.pending ? 'Review proposal' : 'Propose increment'}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title="Increments" />
            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Increments"
                    subtitle={`${cycleText(cycleMonths)} from joining. Propose an increment with a performance rating, then approve it to save the new salary.`}
                    actions={
                        <Button asChild variant="outline">
                            <Link href="/hrm-settings?group=increments">
                                <Settings aria-hidden="true" />
                                Increment settings
                            </Link>
                        </Button>
                    }
                />

                <section
                    aria-label="Increments by status"
                    className="grid grid-cols-2 gap-3 md:grid-cols-4"
                >
                    {DUE_STATUSES.map((status) => {
                        const pill = duePill(status);
                        const active = filters.status === status;

                        return (
                            <button
                                key={status}
                                type="button"
                                aria-pressed={active}
                                onClick={() =>
                                    visit({ status: active ? null : status })
                                }
                                className={cn(
                                    'rounded-xl border bg-card p-4 text-left shadow-xs transition-shadow hover:shadow-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                    active && 'ring-2 ring-ring',
                                )}
                            >
                                <StatusPill tone={pill.tone}>
                                    {pill.label}
                                </StatusPill>
                                <p className="mt-2 text-2xl font-semibold tabular-nums">
                                    {counts[status]}
                                </p>
                            </button>
                        );
                    })}
                </section>

                <DataTable
                    label="Increments"
                    columns={columns}
                    rows={rows}
                    rowKey={(row) => row.id}
                    search={{
                        value: filters.search,
                        placeholder: 'Search by name or ID',
                        label: 'Search employees',
                    }}
                    toolbar={
                        <>
                            <Select
                                value={
                                    filters.department === null
                                        ? ALL
                                        : String(filters.department)
                                }
                                onValueChange={(value) =>
                                    visit({
                                        department:
                                            value === ALL ? null : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-full sm:w-48"
                                    aria-label="Filter by department"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        All Departments
                                    </SelectItem>
                                    {departments.map((option) => (
                                        <SelectItem
                                            key={option.id}
                                            value={String(option.id)}
                                        >
                                            {option.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={filters.status ?? ALL}
                                onValueChange={(value) =>
                                    visit({
                                        status: value === ALL ? null : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-full sm:w-44"
                                    aria-label="Filter by status"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        All statuses
                                    </SelectItem>
                                    {DUE_STATUSES.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {duePill(status).label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </>
                    }
                    emptyText={
                        filters.search !== '' ||
                        filters.department !== null ||
                        filters.status !== null
                            ? 'Nobody matches these filters.'
                            : 'No active employees yet.'
                    }
                />
            </div>
        </>
    );
}

Increments.layout = {
    breadcrumbs: [{ title: 'Increments', href: index() }],
};
