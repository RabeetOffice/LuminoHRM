import { router, usePage } from '@inertiajs/react';
import { LogIn, LogOut } from 'lucide-react';
import { useState } from 'react';
import PortalPunchController from '@/actions/App/Http/Controllers/Attendance/PortalPunchController';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatClockTime } from '@/lib/clock-time';
import { cn } from '@/lib/utils';

/**
 * Compact Clock in / Clock out for the top bar, shown only to people allowed to clock in from the portal (the shared
 * `punchClock` prop, PortalPunch::card; null for everyone else). Posts to the same route as the Dashboard card; the
 * server answers with a toast and the shared prop comes back with today's punches.
 */
export function HeaderPunchClock() {
    const { punchClock } = usePage().props;
    const [busy, setBusy] = useState(false);

    if (!punchClock) {
        return null;
    }

    const clockedIn = punchClock.next === 'out';
    const last = punchClock.punches.at(-1);
    const status = clockedIn
        ? `Clocked in ${formatClockTime(last)}`
        : last
          ? `Clocked out ${formatClockTime(last)}`
          : 'Not clocked in';

    const submit = () => {
        router.post(
            PortalPunchController.store().url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div
            data-test="header-punch-clock"
            className="flex items-center gap-2 rounded-full border border-glass-border bg-surface-control py-1 pr-1 pl-3 shadow-glass-xs"
        >
            <span
                aria-hidden="true"
                className={cn(
                    'size-2 shrink-0 rounded-full',
                    clockedIn
                        ? 'bg-emerald-500 shadow-[0_0_0_3px_color-mix(in_oklab,var(--color-emerald-500)_22%,transparent)]'
                        : 'bg-muted-foreground/50',
                )}
            />
            <span
                className="hidden text-xs font-medium whitespace-nowrap text-muted-foreground tabular-nums sm:inline"
                aria-live="polite"
            >
                {status}
            </span>
            <span className="sr-only sm:hidden">{status}</span>
            <Button
                size="sm"
                variant={clockedIn ? 'outline' : 'default'}
                onClick={submit}
                disabled={busy}
                className="h-7 rounded-full px-3 text-xs has-[>svg]:px-2.5"
            >
                {busy ? <Spinner /> : clockedIn ? <LogOut /> : <LogIn />}
                {clockedIn ? 'Clock out' : 'Clock in'}
            </Button>
        </div>
    );
}
