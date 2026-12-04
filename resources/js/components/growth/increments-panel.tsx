import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { StatusPill } from '@/components/hrm/status-pill';
import { decisionPill, signedPercent } from '@/lib/increments';
import { formatMoney, monthLabel } from '@/lib/payroll';

/** One increment as the profile's Increments tab receives it. Amounts only for salary viewers; reasons only for HR. */
export type ProfileIncrementRow = {
    id: number;
    status: string;
    cycle_month: string;
    effective_month: string | null;
    rating_label: string | null;
    bp: number | null;
    old_basic?: number | null;
    new_basic?: number | null;
    reason?: string | null;
};

/** The Increments tab data, newest first; `url` (the person's Increments page) for HR and Admin only. */
export type ProfileIncrements = { items: ProfileIncrementRow[]; url?: string };

export function IncrementsPanel({
    increments,
}: {
    increments: ProfileIncrements;
}) {
    return (
        <div className="grid gap-4">
            {increments.items.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No increments yet.
                </p>
            ) : (
                <ul role="list" className="divide-y">
                    {increments.items.map((row) => {
                        const pill = decisionPill(row.status);

                        return (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center justify-between gap-2 py-3"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium">
                                        {row.status === 'skipped'
                                            ? `${monthLabel(row.cycle_month)} cycle skipped`
                                            : monthLabel(
                                                  row.effective_month ??
                                                      row.cycle_month,
                                              )}
                                        {row.bp !== null &&
                                            row.status !== 'skipped' && (
                                                <span className="ml-2 tabular-nums">
                                                    {signedPercent(row.bp)}
                                                </span>
                                            )}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {[
                                            row.rating_label,
                                            row.old_basic != null &&
                                                row.new_basic != null &&
                                                `${formatMoney(row.old_basic)} → ${formatMoney(row.new_basic)}`,
                                            row.reason,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                <StatusPill tone={pill.tone}>
                                    {pill.label}
                                </StatusPill>
                            </li>
                        );
                    })}
                </ul>
            )}
            {increments.url && (
                <Link
                    href={increments.url}
                    className="inline-flex items-center gap-1 text-sm font-medium text-brand-ink hover:underline"
                >
                    Open in Increments
                    <ArrowRight aria-hidden="true" className="size-3.5" />
                </Link>
            )}
        </div>
    );
}
