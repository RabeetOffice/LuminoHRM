import { Link } from '@inertiajs/react';
import { ArrowRight, TrendingUp } from 'lucide-react';
import { Avatar } from '@/components/hrm/avatar';
import { StatusPill } from '@/components/hrm/status-pill';
import { duePill, dueWhen } from '@/lib/increments';
import { monthLabel } from '@/lib/payroll';
import { cn } from '@/lib/utils';
import { index, show } from '@/routes/growth/increments';

/** What the dashboard's "Increments" card receives (App\Support\Growth\IncrementRoster::dashboard). No salary figure. */
export type DashboardIncrements = {
    window_days: number;
    due_count: number;
    upcoming_count: number;
    people: {
        id: number;
        name: string;
        designation: string | null;
        photo_url: string | null;
        due_month: string;
        status: string;
        days: number;
        /** A proposal is already waiting for approval. */
        proposed: boolean;
    }[];
};

const linkClass =
    'inline-flex items-center gap-1 text-sm font-medium text-brand-ink hover:underline';

/**
 * Who is due an increment this month (or overdue) and who comes up within the reminder window, soonest first. Shown to
 * increments.manage (Admin, HR); an empty state when nobody is due.
 */
export function IncrementsCard({
    increments,
}: {
    increments: DashboardIncrements;
}) {
    const { people, due_count, window_days } = increments;

    return (
        <div className="flex min-h-64 flex-col rounded-xl border bg-card shadow-xs">
            <div className="flex items-center justify-between gap-3 border-b px-5 py-4">
                <h3 className="text-base font-semibold">Increments</h3>
                <Link href={index.url()} className={linkClass}>
                    All increments
                    <ArrowRight aria-hidden="true" className="size-3.5" />
                </Link>
            </div>
            {people.length === 0 ? (
                <div className="flex flex-1 flex-col items-center justify-center gap-3 p-6 text-center">
                    <span className="flex size-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">
                        <TrendingUp aria-hidden="true" className="size-6" />
                    </span>
                    <div>
                        <p className="text-sm font-medium">No increments due</p>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Nobody is due this month or in the next{' '}
                            {window_days} days.
                        </p>
                    </div>
                </div>
            ) : (
                <>
                    <p className="px-5 pt-4 text-xs text-muted-foreground">
                        {due_count === 1
                            ? '1 due this month'
                            : `${due_count} due this month`}
                        {' · '}
                        {increments.upcoming_count} in the next {window_days}{' '}
                        days
                    </p>
                    <ul
                        role="list"
                        className="flex max-h-96 flex-col gap-1 overflow-y-auto p-2"
                    >
                        {people.map((person) => {
                            const pill = duePill(person.status);
                            const urgent =
                                person.status === 'overdue' ||
                                person.status === 'due_this_month';

                            return (
                                <li
                                    key={person.id}
                                    className={cn(
                                        'flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors hover:bg-muted/60',
                                        urgent &&
                                            'bg-amber-50/60 dark:bg-amber-500/10',
                                    )}
                                >
                                    <Avatar
                                        src={person.photo_url}
                                        name={person.name}
                                        size="md"
                                    />
                                    <div className="min-w-0 flex-1">
                                        <Link
                                            href={show(person.id)}
                                            className="block truncate text-sm font-medium hover:underline"
                                        >
                                            {person.name}
                                        </Link>
                                        <div className="truncate text-xs text-muted-foreground">
                                            {[
                                                person.designation,
                                                monthLabel(person.due_month),
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </div>
                                    <div className="shrink-0 text-right">
                                        {urgent ? (
                                            <StatusPill tone={pill.tone}>
                                                {person.status === 'overdue'
                                                    ? 'Overdue'
                                                    : 'This month'}
                                            </StatusPill>
                                        ) : (
                                            <div className="text-sm font-medium tabular-nums">
                                                {dueWhen(
                                                    person.status,
                                                    person.days,
                                                )}
                                            </div>
                                        )}
                                        {person.proposed && (
                                            <div className="mt-0.5 text-xs text-muted-foreground">
                                                Proposed
                                            </div>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </>
            )}
        </div>
    );
}
