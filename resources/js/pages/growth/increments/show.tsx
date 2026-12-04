import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, SkipForward } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import IncrementController from '@/actions/App/Http/Controllers/Growth/IncrementController';
import { ConfirmDialog } from '@/components/hrm/confirm-dialog';
import { PageHeader } from '@/components/hrm/page-header';
import { StatusPill } from '@/components/hrm/status-pill';
import { Field, fieldAria } from '@/components/settings/settings-form';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatDate } from '@/lib/format-date';
import {
    cycleText,
    decisionPill,
    duePill,
    dueWhen,
    percentBetween,
    raiseBy,
    signedPercent,
} from '@/lib/increments';
import {
    bpToPercent,
    formatMoney,
    monthLabel,
    percentToBp,
    rupeesToPaisa,
} from '@/lib/payroll';
import { show as employeeShow } from '@/routes/employees';
import { index, show } from '@/routes/growth/increments';

type Attendance = {
    from: string;
    to: string;
    late: number;
    absent: number;
    half_day: number;
    on_leave: number;
};

type IncrementRow = {
    id: number;
    status: string;
    cycle_month: string;
    effective_month: string | null;
    rating: number | null;
    rating_label: string | null;
    old_basic: number | null;
    new_basic: number | null;
    bp: number | null;
    strengths: string | null;
    improvements: string | null;
    attendance: Attendance | null;
    sales: {
        target: number;
        currency: string | null;
        achieved: number | null;
    } | null;
    reason: string | null;
    proposed_by: string | null;
    decided_by: string | null;
    decided_on: string | null;
    proposed_on: string | null;
};

type Step = { rating: number; label: string; bp: number };

type Props = {
    employee: {
        id: number;
        code: string;
        name: string;
        designation: string | null;
        department: string | null;
        joining_date: string;
        status: string;
    };
    salary: { basic: number; gross: number; effective_from: string } | null;
    due: { month: string; status: string; days: number; stored: boolean };
    attendance: Attendance | null;
    sales: { target: number; currency: string | null } | null;
    scale: Step[];
    defaultBp: number;
    cycleMonths: number;
    pending: IncrementRow | null;
    history: IncrementRow[];
    can: { propose: boolean; decide: boolean; skip: boolean };
};

export default function IncrementShow(props: Props) {
    const { employee, salary, due, pending, history, can, cycleMonths } = props;
    const dateFormat = usePage().props.app.dateFormat;
    const errors: Record<string, string | undefined> = usePage().props
        .errors as Record<string, string>;
    const [skipping, setSkipping] = useState(false);
    const pill = duePill(due.status);

    return (
        <>
            <Head title={`Increment: ${employee.name}`} />
            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <Link
                        href={index()}
                        className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                    >
                        <ArrowLeft aria-hidden="true" className="size-4" />
                        Increments
                    </Link>
                </div>
                <PageHeader
                    title={employee.name}
                    subtitle={[
                        employee.code,
                        employee.designation,
                        employee.department,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    actions={
                        <>
                            <Button asChild variant="outline">
                                <Link href={employeeShow(employee.id)}>
                                    Profile
                                </Link>
                            </Button>
                            {can.skip && (
                                <Button
                                    variant="outline"
                                    onClick={() => setSkipping(true)}
                                >
                                    <SkipForward aria-hidden="true" />
                                    Skip this cycle
                                </Button>
                            )}
                        </>
                    }
                />

                <section className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <Fact label="Basic salary">
                        {salary ? formatMoney(salary.basic) : '—'}
                        <Note>
                            {salary
                                ? `Gross ${formatMoney(salary.gross)}`
                                : 'No salary yet'}
                        </Note>
                    </Fact>
                    <Fact label="Joined">
                        {formatDate(employee.joining_date, dateFormat)}
                        <Note>{cycleText(cycleMonths)}</Note>
                    </Fact>
                    <Fact label="Next increment">
                        {monthLabel(due.month)}
                        <Note>
                            <StatusPill tone={pill.tone}>
                                {pill.label}
                            </StatusPill>{' '}
                            {due.status !== 'overdue' &&
                                due.status !== 'due_this_month' &&
                                dueWhen(due.status, due.days)}
                        </Note>
                    </Fact>
                    <Fact label="Last increment">{lastApproved(history)}</Fact>
                </section>

                {errors.increment && (
                    <p
                        role="alert"
                        className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {errors.increment}
                    </p>
                )}

                {pending ? (
                    <ProposalCard
                        row={pending}
                        canDecide={can.decide}
                        error={errors.effective_month}
                    />
                ) : salary === null ? (
                    <Card title="Propose an increment">
                        <p className="text-sm text-muted-foreground">
                            {employee.name} has no salary yet. Add one in
                            Payroll &gt; Salary Profiles first.
                        </p>
                    </Card>
                ) : can.propose ? (
                    <ProposeForm {...props} salary={salary} />
                ) : (
                    <Card title="Propose an increment">
                        <p className="text-sm text-muted-foreground">
                            You cannot propose your own increment.
                        </p>
                    </Card>
                )}

                <Card title="History">
                    {history.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No increments decided yet.
                        </p>
                    ) : (
                        <ul role="list" className="divide-y">
                            {history.map((row) => (
                                <HistoryItem key={row.id} row={row} />
                            ))}
                        </ul>
                    )}
                </Card>
            </div>

            {skipping && (
                <ReasonDialog
                    title={`Skip ${employee.name}'s ${monthLabel(due.month)} increment`}
                    description={`No increment this cycle. The next one moves to ${monthLabel(addMonths(due.month, cycleMonths))}.`}
                    label="Reason"
                    confirm="Skip cycle"
                    url={IncrementController.skip(employee.id)}
                    onClose={() => setSkipping(false)}
                />
            )}
        </>
    );
}

IncrementShow.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Increments', href: index() },
        { title: props.employee.name, href: show(props.employee.id) },
    ],
});

/** "YYYY-MM" plus n months (text arithmetic, no Date). */
function addMonths(month: string, n: number): string {
    const [y, m] = month.split('-').map(Number);
    const i = y * 12 + (m - 1) + n;

    return `${Math.floor(i / 12)}-${String((i % 12) + 1).padStart(2, '0')}`;
}

function lastApproved(history: IncrementRow[]): ReactNode {
    const last = history.find((r) => r.status === 'approved');

    if (!last || !last.effective_month) {
        return 'None yet';
    }

    return (
        <>
            {monthLabel(last.effective_month)}
            {last.bp !== null && <Note>{signedPercent(last.bp)}</Note>}
        </>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0 rounded-xl border bg-card p-4 shadow-xs">
            <p className="text-sm text-muted-foreground">{label}</p>
            <div className="mt-1 text-lg font-semibold tabular-nums">
                {children}
            </div>
        </div>
    );
}

function Note({ children }: { children: ReactNode }) {
    return (
        <div className="mt-1 text-xs font-normal text-muted-foreground">
            {children}
        </div>
    );
}

function Card({
    title,
    action,
    children,
}: {
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="overflow-hidden rounded-xl border bg-card shadow-xs">
            <div className="flex items-center justify-between gap-3 border-b px-5 py-4">
                <h2 className="text-base font-semibold">{title}</h2>
                {action}
            </div>
            <div className="grid gap-5 px-5 py-5">{children}</div>
        </section>
    );
}

function AttendanceSummary({
    attendance,
    dateFormat,
}: {
    attendance: Attendance;
    dateFormat: string;
}) {
    const items: [string, number][] = [
        ['Late', attendance.late],
        ['Absent', attendance.absent],
        ['Half days', attendance.half_day],
        ['On leave', attendance.on_leave],
    ];

    return (
        <div className="grid gap-2">
            <p className="text-sm font-medium">
                Attendance, {formatDate(attendance.from, dateFormat)} to{' '}
                {formatDate(attendance.to, dateFormat)}
            </p>
            <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {items.map(([label, value]) => (
                    <div
                        key={label}
                        className="rounded-lg bg-muted/50 px-3 py-2"
                    >
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="text-lg font-semibold tabular-nums">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}

function salesText(
    target: number,
    currency: string | null,
    achieved: number | null,
): string {
    const money = (n: number) =>
        `${currency ?? ''} ${n.toLocaleString('en')}`.trim();
    const text = `Target ${money(target)} a month`;

    if (achieved === null) {
        return text;
    }

    const share = target > 0 ? Math.round((achieved / target) * 100) : null;

    return `${text} · achieved ${money(achieved)}${share === null ? '' : ` (${share}%)`}`;
}

function ProposeForm({
    employee,
    salary,
    due,
    attendance,
    sales,
    scale,
    defaultBp,
}: Props & { salary: NonNullable<Props['salary']> }) {
    const dateFormat = usePage().props.app.dateFormat;
    const [mode, setMode] = useState<'percent' | 'amount'>('percent');
    const [percent, setPercent] = useState(bpToPercent(defaultBp));
    const [amount, setAmount] = useState('');
    const form = useForm({
        rating: '' as string,
        strengths: '',
        improvements: '',
        effective_month: due.month,
        sales_achieved: '',
        new_basic: 0,
    });
    const { data, setData } = form;
    const errors: Record<string, string | undefined> = form.errors;

    const bp = percentToBp(percent);
    const newBasic =
        mode === 'percent'
            ? bp === null
                ? null
                : raiseBy(salary.basic, bp)
            : rupeesToPaisa(amount);
    const change = newBasic === null ? null : newBasic - salary.basic;
    const changeBp =
        newBasic === null ? null : percentBetween(salary.basic, newBasic);

    const pickRating = (value: string) => {
        setData('rating', value);
        const step = scale.find((s) => String(s.rating) === value);

        if (step) {
            setMode('percent');
            setPercent(bpToPercent(step.bp));
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((d) => ({
            ...d,
            rating: d.rating === '' ? null : Number(d.rating),
            sales_achieved:
                d.sales_achieved.trim() === ''
                    ? null
                    : d.sales_achieved.replace(/,/g, ''),
            new_basic: newBasic === null ? '' : newBasic / 100,
        }));
        form.submit(IncrementController.store(employee.id), {
            preserveScroll: true,
        });
    };

    return (
        <Card title="Propose an increment">
            <form onSubmit={submit} className="grid gap-5" noValidate>
                <div className="grid gap-5 md:grid-cols-2">
                    <Field
                        id="increment-rating"
                        label="Performance rating"
                        error={errors.rating}
                        hint="Picking a rating fills in its suggested increment (Increment settings)."
                    >
                        <Select value={data.rating} onValueChange={pickRating}>
                            <SelectTrigger
                                {...fieldAria(
                                    'increment-rating',
                                    errors.rating,
                                    true,
                                )}
                            >
                                <SelectValue placeholder="Choose a rating" />
                            </SelectTrigger>
                            <SelectContent>
                                {scale.map((step) => (
                                    <SelectItem
                                        key={step.rating}
                                        value={String(step.rating)}
                                    >
                                        {step.rating}. {step.label} (
                                        {bpToPercent(step.bp)}%)
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field
                        id="increment-month"
                        label="Effective month"
                        error={errors.effective_month}
                        hint="The new salary starts on the 1st of this month. Defaults to the due month."
                    >
                        <Input
                            {...fieldAria(
                                'increment-month',
                                errors.effective_month,
                                true,
                            )}
                            type="month"
                            value={data.effective_month}
                            onChange={(e) =>
                                setData('effective_month', e.target.value)
                            }
                            className="w-full sm:w-52"
                        />
                    </Field>
                </div>

                <div className="grid gap-5 md:grid-cols-2">
                    <Field
                        id="increment-strengths"
                        label="Strengths"
                        error={errors.strengths}
                    >
                        <Textarea
                            {...fieldAria(
                                'increment-strengths',
                                errors.strengths,
                            )}
                            rows={3}
                            maxLength={2000}
                            value={data.strengths}
                            onChange={(e) =>
                                setData('strengths', e.target.value)
                            }
                        />
                    </Field>
                    <Field
                        id="increment-improvements"
                        label="Areas to improve"
                        error={errors.improvements}
                    >
                        <Textarea
                            {...fieldAria(
                                'increment-improvements',
                                errors.improvements,
                            )}
                            rows={3}
                            maxLength={2000}
                            value={data.improvements}
                            onChange={(e) =>
                                setData('improvements', e.target.value)
                            }
                        />
                    </Field>
                </div>

                {attendance && (
                    <AttendanceSummary
                        attendance={attendance}
                        dateFormat={dateFormat}
                    />
                )}

                {sales && (
                    <Field
                        id="increment-sales"
                        label={`Sales achieved${sales.currency ? ` (${sales.currency} a month)` : ' (a month)'}`}
                        error={errors.sales_achieved}
                        hint={`${salesText(sales.target, sales.currency, null)}. The app records no sales, so type the average achieved over the cycle.`}
                    >
                        <Input
                            {...fieldAria(
                                'increment-sales',
                                errors.sales_achieved,
                                true,
                            )}
                            inputMode="numeric"
                            className="w-full sm:w-52"
                            value={data.sales_achieved}
                            onChange={(e) =>
                                setData('sales_achieved', e.target.value)
                            }
                        />
                    </Field>
                )}

                <div className="grid gap-5 rounded-lg border p-4 md:grid-cols-[12rem_1fr]">
                    <Field id="increment-mode" label="Increase by">
                        <Select
                            value={mode}
                            onValueChange={(v) =>
                                setMode(v as 'percent' | 'amount')
                            }
                        >
                            <SelectTrigger id="increment-mode">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="percent">
                                    Percentage
                                </SelectItem>
                                <SelectItem value="amount">
                                    New basic amount
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    {mode === 'percent' ? (
                        <Field
                            id="increment-percent"
                            label="Increment"
                            error={
                                bp === null
                                    ? 'Enter a percentage from 0 to 100, with at most two decimals.'
                                    : errors.new_basic
                            }
                        >
                            <div className="flex items-center gap-2">
                                <Input
                                    {...fieldAria(
                                        'increment-percent',
                                        bp === null
                                            ? 'invalid'
                                            : errors.new_basic,
                                    )}
                                    inputMode="decimal"
                                    className="w-28"
                                    value={percent}
                                    onChange={(e) => setPercent(e.target.value)}
                                />
                                <span className="text-sm text-muted-foreground">
                                    % of the basic
                                </span>
                            </div>
                        </Field>
                    ) : (
                        <Field
                            id="increment-amount"
                            label="New basic (Rs a month)"
                            error={errors.new_basic}
                        >
                            <Input
                                {...fieldAria(
                                    'increment-amount',
                                    errors.new_basic,
                                )}
                                inputMode="numeric"
                                className="w-full sm:w-52"
                                value={amount}
                                onChange={(e) => setAmount(e.target.value)}
                            />
                        </Field>
                    )}
                    <div className="md:col-span-2">
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                            <span className="tabular-nums">
                                {formatMoney(salary.basic)}
                            </span>
                            <ArrowRight
                                aria-label="becomes"
                                className="size-4 text-muted-foreground"
                            />
                            <span className="text-base font-semibold tabular-nums">
                                {newBasic === null
                                    ? '—'
                                    : formatMoney(newBasic)}
                            </span>
                            {change !== null && changeBp !== null && (
                                <span className="text-muted-foreground tabular-nums">
                                    ({change >= 0 ? '+' : ''}
                                    {formatMoney(change)},{' '}
                                    {signedPercent(changeBp)})
                                </span>
                            )}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Only the basic changes. Allowances, deductions and
                            the tax rule carry over to the new salary.
                        </p>
                    </div>
                </div>

                <div className="flex justify-end">
                    <Button
                        type="submit"
                        disabled={form.processing || newBasic === null}
                    >
                        {form.processing && <Spinner />}
                        Save proposal
                    </Button>
                </div>
            </form>
        </Card>
    );
}

function ProposalDetails({ row }: { row: IncrementRow }) {
    const dateFormat = usePage().props.app.dateFormat;

    return (
        <div className="grid gap-4">
            <dl className="grid gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt className="text-muted-foreground">Rating</dt>
                    <dd className="font-medium">
                        {row.rating_label
                            ? `${row.rating}. ${row.rating_label}`
                            : 'Not rated'}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Basic</dt>
                    <dd className="font-medium tabular-nums">
                        {row.old_basic !== null && formatMoney(row.old_basic)} →{' '}
                        {row.new_basic !== null && formatMoney(row.new_basic)}
                        {row.bp !== null && (
                            <span className="ml-1 text-muted-foreground">
                                ({signedPercent(row.bp)})
                            </span>
                        )}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Effective</dt>
                    <dd className="font-medium">
                        {row.effective_month &&
                            `1 ${monthLabel(row.effective_month)}`}
                    </dd>
                </div>
            </dl>
            {(row.strengths || row.improvements) && (
                <div className="grid gap-3 text-sm sm:grid-cols-2">
                    {row.strengths && (
                        <div>
                            <p className="text-muted-foreground">Strengths</p>
                            <p className="whitespace-pre-line">
                                {row.strengths}
                            </p>
                        </div>
                    )}
                    {row.improvements && (
                        <div>
                            <p className="text-muted-foreground">
                                Areas to improve
                            </p>
                            <p className="whitespace-pre-line">
                                {row.improvements}
                            </p>
                        </div>
                    )}
                </div>
            )}
            {row.attendance && (
                <AttendanceSummary
                    attendance={row.attendance}
                    dateFormat={dateFormat}
                />
            )}
            {row.sales && (
                <p className="text-sm">
                    <span className="text-muted-foreground">Sales: </span>
                    {salesText(
                        row.sales.target,
                        row.sales.currency,
                        row.sales.achieved,
                    )}
                </p>
            )}
        </div>
    );
}

function ProposalCard({
    row,
    canDecide,
    error,
}: {
    row: IncrementRow;
    canDecide: boolean;
    error?: string;
}) {
    const [approving, setApproving] = useState(false);
    const [rejecting, setRejecting] = useState(false);
    const [processing, setProcessing] = useState(false);

    const approve = () =>
        router.post(
            IncrementController.approve.url(row.id),
            {},
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => {
                    setProcessing(false);
                    setApproving(false);
                },
            },
        );

    return (
        <Card
            title="Proposal waiting for approval"
            action={
                <StatusPill tone={decisionPill('pending').tone}>
                    Proposed{row.proposed_by ? ` by ${row.proposed_by}` : ''}
                </StatusPill>
            }
        >
            <ProposalDetails row={row} />
            {error && (
                <p
                    role="alert"
                    className="text-sm text-red-600 dark:text-red-400"
                >
                    {error}
                </p>
            )}
            {canDecide ? (
                <div className="flex flex-wrap justify-end gap-2">
                    <Button
                        variant="outline"
                        onClick={() => setRejecting(true)}
                    >
                        Reject
                    </Button>
                    <Button onClick={() => setApproving(true)}>Approve</Button>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Waiting for someone who may approve increments.
                </p>
            )}

            <ConfirmDialog
                open={approving}
                onOpenChange={setApproving}
                title="Approve this increment?"
                description={`A new salary starting 1 ${row.effective_month ? monthLabel(row.effective_month) : ''} is saved with basic ${row.new_basic !== null ? formatMoney(row.new_basic) : ''}. The next increment moves on a cycle.`}
                onConfirm={approve}
                confirmLabel="Approve"
                destructive={false}
                processing={processing}
            />
            {rejecting && (
                <ReasonDialog
                    title="Reject this proposal"
                    description="The person stays due; you can propose again."
                    label="Reason"
                    confirm="Reject"
                    url={IncrementController.reject(row.id)}
                    onClose={() => setRejecting(false)}
                />
            )}
        </Card>
    );
}

function HistoryItem({ row }: { row: IncrementRow }) {
    const [open, setOpen] = useState(false);
    const pill = decisionPill(row.status);
    const detailed = row.status === 'approved' || row.status === 'rejected';

    return (
        <li className="py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-sm font-medium">
                        {row.status === 'skipped'
                            ? `${monthLabel(row.cycle_month)} cycle skipped`
                            : `${row.effective_month ? monthLabel(row.effective_month) : ''}${row.bp !== null ? ` · ${signedPercent(row.bp)}` : ''}`}
                        {row.new_basic !== null && row.status !== 'skipped' && (
                            <span className="ml-2 text-muted-foreground tabular-nums">
                                {formatMoney(row.new_basic)}
                            </span>
                        )}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {[
                            row.rating_label,
                            row.decided_by && `by ${row.decided_by}`,
                            row.reason,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <StatusPill tone={pill.tone}>{pill.label}</StatusPill>
                    {detailed && (
                        <Button
                            size="sm"
                            variant="ghost"
                            aria-expanded={open}
                            onClick={() => setOpen(!open)}
                        >
                            {open ? 'Hide' : 'Details'}
                        </Button>
                    )}
                </div>
            </div>
            {open && (
                <div className="mt-3 rounded-lg bg-muted/40 p-4">
                    <ProposalDetails row={row} />
                </div>
            )}
        </li>
    );
}

function ReasonDialog({
    title,
    description,
    label,
    confirm,
    url,
    onClose,
}: {
    title: string;
    description: string;
    label: string;
    confirm: string;
    url: { url: string; method: 'post' };
    onClose: () => void;
}) {
    const form = useForm({ reason: '' });
    const errors: Record<string, string | undefined> = form.errors;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(url, { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="grid gap-5" noValidate>
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{description}</DialogDescription>
                    </DialogHeader>
                    <Field
                        id="increment-reason"
                        label={label}
                        error={errors.reason}
                    >
                        <Textarea
                            {...fieldAria('increment-reason', errors.reason)}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            maxLength={500}
                            rows={3}
                        />
                    </Field>
                    {(errors.increment ?? errors.effective_month) && (
                        <p
                            role="alert"
                            className="text-sm text-red-600 dark:text-red-400"
                        >
                            {errors.increment ?? errors.effective_month}
                        </p>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={form.processing}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {confirm}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
