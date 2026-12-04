import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import AccountPasswordController from '@/actions/App/Http/Controllers/AccountPasswordController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

type Props = {
    /** The account to give a new password, or null when the dialog is closed. */
    account: { id: number; name: string } | null;
    onClose: () => void;
};

type Result = {
    password: string;
    /** null: not asked to email it; false: sending failed. */
    emailed: boolean | null;
    must_change: boolean;
};

/** Laravel's XSRF-TOKEN cookie (URL-encoded), sent back as the X-XSRF-TOKEN header. */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * "Generate password": the server makes a strong password and returns it once. It is shown here with a Copy button
 * and is gone when the dialog closes (it is never put in the page's props, the URL or a flash message).
 */
export function GeneratePasswordDialog({ account, onClose }: Props) {
    return (
        <Dialog
            open={account !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                {account && (
                    <GeneratePasswordBody
                        key={account.id}
                        account={account}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function GeneratePasswordBody({
    account,
    onClose,
}: {
    account: { id: number; name: string };
    onClose: () => void;
}) {
    const [mustChange, setMustChange] = useState(true);
    const [email, setEmail] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<Result | null>(null);
    const [copied, setCopied] = useState(false);

    const generate = async () => {
        setBusy(true);
        setError(null);

        try {
            const response = await fetch(
                AccountPasswordController.store(account.id).url,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ must_change: mustChange, email }),
                },
            );
            const body: unknown = await response.json().catch(() => null);

            if (!response.ok) {
                const message =
                    body && typeof body === 'object' && 'message' in body
                        ? String((body as { message: unknown }).message)
                        : '';
                setError(
                    response.status === 429
                        ? 'Too many tries. Wait a minute and try again.'
                        : message || 'The password could not be set.',
                );

                return;
            }

            setResult(body as Result);
        } catch {
            setError('Could not reach the server. Nothing was changed.');
        } finally {
            setBusy(false);
        }
    };

    const copy = async () => {
        if (!result) {
            return;
        }

        try {
            await navigator.clipboard.writeText(result.password);
            setCopied(true);
        } catch {
            setError('Copy did not work. Select the password and copy it.');
        }
    };

    if (result) {
        return (
            <>
                <DialogHeader>
                    <DialogTitle>New password for {account.name}</DialogTitle>
                    <DialogDescription>
                        Share it with them now. It is shown only once and is not
                        saved anywhere you can see it again.
                    </DialogDescription>
                </DialogHeader>
                <div className="flex items-center gap-2">
                    <code
                        className="flex-1 rounded-md border bg-muted px-3 py-2 font-mono text-lg tracking-wider select-all"
                        aria-label="Generated password"
                    >
                        {result.password}
                    </code>
                    <Button type="button" variant="outline" onClick={copy}>
                        {copied ? <Check /> : <Copy />}
                        {copied ? 'Copied' : 'Copy'}
                    </Button>
                </div>
                <ul className="grid gap-1 text-sm text-muted-foreground">
                    {result.emailed === true && (
                        <li>The password was emailed to them.</li>
                    )}
                    {result.emailed === false && (
                        <li role="alert" className="text-destructive">
                            The email could not be sent. Share the password
                            another way.
                        </li>
                    )}
                    <li>
                        {result.must_change
                            ? 'They will choose their own password when they sign in.'
                            : 'They can keep this password.'}
                    </li>
                    <li>Any open sessions of this account were ended.</li>
                </ul>
                <InputError role="alert" message={error ?? undefined} />
                <DialogFooter>
                    <Button type="button" onClick={onClose}>
                        Done
                    </Button>
                </DialogFooter>
            </>
        );
    }

    return (
        <>
            <DialogHeader>
                <DialogTitle>Generate a password</DialogTitle>
                <DialogDescription>
                    For {account.name}, when the set-password email does not
                    reach them. Their current password stops working at once.
                </DialogDescription>
            </DialogHeader>
            <div className="grid gap-3">
                <div className="flex items-start gap-3">
                    <Checkbox
                        id="generate-must-change"
                        checked={mustChange}
                        onCheckedChange={(value) =>
                            setMustChange(value === true)
                        }
                    />
                    <Label
                        htmlFor="generate-must-change"
                        className="leading-snug"
                    >
                        Ask them to change it at their first sign-in
                    </Label>
                </div>
                <div className="flex items-start gap-3">
                    <Checkbox
                        id="generate-email"
                        checked={email}
                        onCheckedChange={(value) => setEmail(value === true)}
                    />
                    <Label htmlFor="generate-email" className="leading-snug">
                        Email it to them with the sign-in address
                    </Label>
                </div>
            </div>
            <InputError role="alert" message={error ?? undefined} />
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    Cancel
                </Button>
                <Button type="button" onClick={generate} disabled={busy}>
                    {busy && <Spinner />}
                    Generate password
                </Button>
            </DialogFooter>
        </>
    );
}
