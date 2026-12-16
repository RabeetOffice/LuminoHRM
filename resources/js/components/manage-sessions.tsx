import { router } from '@inertiajs/react';
import { LogOut, Monitor, Smartphone } from 'lucide-react';
import { useState } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

export type ActiveSession = {
    key: string;
    browser: string;
    platform: string;
    is_mobile: boolean;
    ip_address: string | null;
    last_active: string;
    is_current: boolean;
};

export type Props = {
    canManageSessions?: boolean;
    sessions?: ActiveSession[];
};

function ConfirmSignOut({
    title,
    description,
    trigger,
    onConfirm,
}: {
    title: string;
    description: string;
    trigger: React.ReactNode;
    onConfirm: (done: () => void) => void;
}) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{description}</DialogDescription>
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        disabled={busy}
                        onClick={() => {
                            setBusy(true);
                            onConfirm(() => {
                                setBusy(false);
                                setOpen(false);
                            });
                        }}
                    >
                        Sign out
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function ManageSessions(props: Props) {
    if (!(props.canManageSessions ?? false)) {
        return null;
    }

    const sessions = props.sessions ?? [];
    const others = sessions.filter((s) => !s.is_current);

    const signOut = (key: string, done: () => void) => {
        router.delete(SecurityController.destroySession.url(key), {
            preserveScroll: true,
            onFinish: done,
        });
    };

    const signOutOthers = (done: () => void) => {
        router.delete(SecurityController.destroyOtherSessions.url(), {
            preserveScroll: true,
            onFinish: done,
        });
    };

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title="Where you're signed in"
                description="Every browser and device signed in to your account. Sign out any you don't recognise."
            />

            <div className="overflow-hidden rounded-lg border border-border">
                {sessions.map((session) => {
                    const Icon = session.is_mobile ? Smartphone : Monitor;

                    return (
                        <div
                            key={session.key}
                            className="flex items-center justify-between gap-4 border-b p-4 last:border-b-0"
                        >
                            <div className="flex items-center gap-4">
                                <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-muted">
                                    <Icon className="h-5 w-5 text-muted-foreground" />
                                </div>
                                <div className="space-y-1">
                                    <div className="flex items-center gap-2.5">
                                        <p className="font-medium tracking-tight">
                                            {session.browser} on{' '}
                                            {session.platform}
                                        </p>
                                        {session.is_current && (
                                            <span className="inline-flex items-center rounded-md bg-green-500/10 px-2 py-0.5 text-[11px] font-medium tracking-wide text-green-700 uppercase ring-1 ring-green-600/20 ring-inset dark:text-green-400">
                                                This device
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-sm text-muted-foreground">
                                        {session.ip_address ?? 'Unknown IP'}
                                        <span className="mx-1 text-muted-foreground/50">
                                            /
                                        </span>
                                        {session.is_current
                                            ? 'Active now'
                                            : `Last active ${session.last_active}`}
                                    </p>
                                </div>
                            </div>

                            {!session.is_current && (
                                <ConfirmSignOut
                                    title="Sign out this device"
                                    description={`${session.browser} on ${session.platform} will be signed out and must sign in again.`}
                                    onConfirm={(done) =>
                                        signOut(session.key, done)
                                    }
                                    trigger={
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                        >
                                            <LogOut className="h-4 w-4" />
                                            Sign out
                                        </Button>
                                    }
                                />
                            )}
                        </div>
                    );
                })}
            </div>

            {others.length > 0 && (
                <ConfirmSignOut
                    title="Sign out all other devices"
                    description={`${others.length} other ${others.length === 1 ? 'device' : 'devices'} will be signed out. This device stays signed in.`}
                    onConfirm={signOutOthers}
                    trigger={
                        <Button variant="outline">
                            <LogOut className="h-4 w-4" />
                            Sign out all other devices
                        </Button>
                    }
                />
            )}
        </div>
    );
}
