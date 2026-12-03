import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AssignmentController from '@/actions/App/Http/Controllers/Assets/AssignmentController';
import { EmployeePicker } from '@/components/assets/pickers';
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
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { firstError } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';

type Props = {
    asset: { id: number; asset_code: string; name: string };
    /** The attendance day "Y-m-d": the default hand-over date and the latest one the server accepts. */
    today: string;
    onClose: () => void;
};

/**
 * Hand the asset to someone (assets.assign). Mount it only while open. The people are fetched when it opens (the first
 * 500 active and probation people; with more than that the picker searches on the server as you type; see
 * EmployeePicker). The server's refusals show in the dialog: why the asset cannot be assigned (key `asset`), why this
 * person cannot get it (`employee_id`) and the date rules (`assigned_on`).
 */
export function AssignDialog({ asset, today, onClose }: Props) {
    const form = useForm({ employee_id: '', assigned_on: today, note: '' });
    const { data, errors } = form;
    // Refusals for the whole action have no field of their own.
    const general = firstError(errors as Record<string, string | undefined>, [
        'asset',
    ]);
    const [picked, setPicked] = useState<AssetPerson | null>(null);

    const choose = (person: AssetPerson) => {
        setPicked(person);
        form.setData('employee_id', String(person.id));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(AssignmentController.assign(asset.id), {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-5" noValidate>
                    <DialogHeader>
                        <DialogTitle>Assign {asset.asset_code}</DialogTitle>
                        <DialogDescription>
                            {asset.name}. Choose who gets it and the day they
                            received it. Only active and probation employees can
                            be given an asset.
                        </DialogDescription>
                    </DialogHeader>

                    {general && (
                        <p
                            role="alert"
                            className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive"
                        >
                            {general}
                        </p>
                    )}

                    <EmployeePicker
                        id="assign-search"
                        error={errors.employee_id}
                        value={picked}
                        onChange={choose}
                    />

                    <Field
                        id="assign-date"
                        label="Handed over on"
                        error={errors.assigned_on}
                    >
                        <Input
                            {...fieldAria('assign-date', errors.assigned_on)}
                            type="date"
                            max={today}
                            value={data.assigned_on}
                            onChange={(e) =>
                                form.setData('assigned_on', e.target.value)
                            }
                            className="w-44"
                        />
                    </Field>

                    <Field
                        id="assign-note"
                        label="Note"
                        error={errors.note}
                        hint="Optional. For example: charger and bag included."
                    >
                        <Textarea
                            {...fieldAria('assign-note', errors.note, true)}
                            value={data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                            maxLength={500}
                            rows={2}
                        />
                    </Field>

                    <DialogFooter className="flex-col-reverse gap-2 sm:flex-row">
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
                            Assign
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
