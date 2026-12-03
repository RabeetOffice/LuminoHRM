import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AssignmentController from '@/actions/App/Http/Controllers/Assets/AssignmentController';
import { AvailableAssetPicker } from '@/components/assets/pickers';
import type { AvailableAsset } from '@/components/assets/pickers';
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
import { personLabel } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';

type Props = {
    /** Who gets the asset: the person whose profile this is. */
    person: AssetPerson;
    /** The attendance day "Y-m-d": the default hand-over date and the latest one the server accepts. */
    today: string;
    onClose: () => void;
};

/**
 * Give an asset to this person, from their profile (assets.assign): choose one of the available assets
 * (assets.available-options), the day and an optional note; it posts to the same assets.assign route as the asset
 * page, so every rule of an assign applies. The server's refusals show in the dialog: the asset (key `asset`, e.g.
 * someone else just took it), the person (`employee_id`) and the date (`assigned_on`).
 */
export function GiveAssetDialog({ person, today, onClose }: Props) {
    const form = useForm({
        employee_id: String(person.id),
        assigned_on: today,
        note: '',
    });
    const { data, errors } = form;
    const [picked, setPicked] = useState<AvailableAsset | null>(null);
    const [pickError, setPickError] = useState<string | undefined>();

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (!picked) {
            setPickError('Choose the asset to give.');

            return;
        }

        form.submit(AssignmentController.assign(picked.id), {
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
                        <DialogTitle>Give an asset</DialogTitle>
                        <DialogDescription>
                            Choose an available asset for {personLabel(person)}{' '}
                            and the day they received it.
                        </DialogDescription>
                    </DialogHeader>

                    {errors.employee_id && (
                        <p
                            role="alert"
                            className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive"
                        >
                            {errors.employee_id}
                        </p>
                    )}

                    <AvailableAssetPicker
                        id="give-asset"
                        error={
                            pickError ?? (errors as { asset?: string }).asset
                        }
                        value={picked}
                        onChange={(asset) => {
                            setPicked(asset);
                            setPickError(undefined);
                            form.clearErrors();
                        }}
                    />

                    <Field
                        id="give-date"
                        label="Handed over on"
                        error={errors.assigned_on}
                    >
                        <Input
                            {...fieldAria('give-date', errors.assigned_on)}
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
                        id="give-note"
                        label="Note"
                        error={errors.note}
                        hint="Optional. For example: charger and bag included."
                    >
                        <Textarea
                            {...fieldAria('give-note', errors.note, true)}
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
                            Give asset
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
