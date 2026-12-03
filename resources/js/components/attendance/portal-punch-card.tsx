import { router } from '@inertiajs/react';
import { LogIn, LogOut } from 'lucide-react';
import { useState } from 'react';
import PortalPunchController from '@/actions/App/Http/Controllers/Attendance/PortalPunchController';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatClockTime } from '@/lib/clock-time';
import { cn } from '@/lib/utils';

/** PortalPunch::card: sent only to people allowed to clock in from the portal. */
export type PortalPunch = {
    /** Today's attendance day, "Y-m-d". */
    date: string;
    /** Today's punch times, "H:i", oldest first (machine and portal). */
    punches: string[];
    /** An odd number of punches today means they are in: the button clocks out. */
    next: 'in' | 'out';
};

/**
 * Clock in / Clock out from the portal (Dashboard and My Attendance), for people who cannot use the attendance machine.
 * The server answers with a toast (success, or why it was refused) and the page reloads with today's punches.
 */
export function PortalPunchCard({
    punch,
    className,
}: {
    punch: PortalPunch;
    className?: string;
}) {
    const [busy, setBusy] = useState(false);
    const clockOut = punch.next === 'out';

    const submit = () => {
        router.post(
            PortalPunchController.store().url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section
            aria-labelledby="portal-punch-title"
            className={cn(
                'flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs sm:flex-row sm:items-center sm:justify-between',
                className,
            )}
        >
            <div className="grid gap-1">
                <h2 id="portal-punch-title" className="text-base font-semibold">
                    {clockOut ? 'You are clocked in' : 'Clock in from here'}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {punch.punches.length === 0
                        ? 'No punches yet today.'
                        : `Today: ${punch.punches.map((time) => formatClockTime(time)).join(', ')}`}
                </p>
            </div>
            <Button
                onClick={submit}
                disabled={busy}
                variant={clockOut ? 'outline' : 'default'}
                className="sm:min-w-32"
            >
                {busy ? <Spinner /> : clockOut ? <LogOut /> : <LogIn />}
                {clockOut ? 'Clock out' : 'Clock in'}
            </Button>
        </section>
    );
}
