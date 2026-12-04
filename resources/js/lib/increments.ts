/**
 * Growth > Increments on the page. Money is integer paisa, percentages integer basis points (1000 = 10%), months
 * "YYYY-MM" text: the same rules as the server (App\Support\Growth\IncrementSchedule, App\Support\Payroll\Money).
 */
import type { StatusTone } from '@/components/hrm/status-pill';
import { bpToPercent } from '@/lib/payroll';

export type DueStatus =
    | 'overdue'
    | 'due_this_month'
    | 'due_next_month'
    | 'upcoming';

export type IncrementStatus = 'pending' | 'approved' | 'rejected' | 'skipped';

export const DUE_STATUSES: DueStatus[] = [
    'overdue',
    'due_this_month',
    'due_next_month',
    'upcoming',
];

const DUE: Record<DueStatus, { label: string; tone: StatusTone }> = {
    overdue: { label: 'Overdue', tone: 'red' },
    due_this_month: { label: 'Due this month', tone: 'amber' },
    due_next_month: { label: 'Due next month', tone: 'blue' },
    upcoming: { label: 'Upcoming', tone: 'grey' },
};

/** The pill of a due status; an unknown status reads as upcoming. */
export function duePill(status: string): { label: string; tone: StatusTone } {
    return DUE[status as DueStatus] ?? DUE.upcoming;
}

const DECISION: Record<IncrementStatus, { label: string; tone: StatusTone }> = {
    pending: { label: 'Waiting for approval', tone: 'amber' },
    approved: { label: 'Approved', tone: 'green' },
    rejected: { label: 'Rejected', tone: 'red' },
    skipped: { label: 'Skipped', tone: 'grey' },
};

export function decisionPill(status: string): {
    label: string;
    tone: StatusTone;
} {
    return DECISION[status as IncrementStatus] ?? DECISION.pending;
}

/** "Overdue", "This month", "Tomorrow" or "In 12 days": when the due month starts, from today. */
export function dueWhen(status: string, days: number): string {
    if (status === 'overdue') {
        return 'Overdue';
    }

    if (status === 'due_this_month' || days <= 0) {
        return 'This month';
    }

    return days === 1 ? 'Tomorrow' : `In ${days} days`;
}

/**
 * The new basic after a $bp increase, rounded half up to a whole rupee (Money::div): 6,000,000 paisa + 1000 bp ->
 * 6,600,000. Exact while old x (10000 + bp) stays below 2^53 (basics up to Rs 99,999,999 and bp up to 10000 do).
 */
export function raiseBy(oldPaisa: number, bp: number): number {
    const numerator = oldPaisa * (10_000 + bp);
    const unit = 10_000 * 100;
    const rupees = Math.floor(numerator / unit);
    const remainder = numerator - rupees * unit;

    return (2 * remainder >= unit ? rupees + 1 : rupees) * 100;
}

/** The change from $old to $new in basis points, rounded half up (away from zero for a cut); null without an old basic. */
export function percentBetween(
    oldPaisa: number,
    newPaisa: number,
): number | null {
    if (oldPaisa <= 0) {
        return null;
    }

    const diff = newPaisa - oldPaisa;
    const sign = diff < 0 ? -1 : 1;

    return (
        sign *
        Math.floor((Math.abs(diff) * 10_000 * 2 + oldPaisa) / (oldPaisa * 2))
    );
}

/** "+10%", "+8.5%", "-5%" or "0%". */
export function signedPercent(bp: number): string {
    if (bp === 0) {
        return '0%';
    }

    return `${bp > 0 ? '+' : '-'}${bpToPercent(Math.abs(bp))}%`;
}

/** "Every 6 months", "Every month". */
export function cycleText(months: number): string {
    return months === 1 ? 'Every month' : `Every ${months} months`;
}
