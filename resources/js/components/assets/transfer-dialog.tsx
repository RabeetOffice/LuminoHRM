import { useForm, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AssignmentController from '@/actions/App/Http/Controllers/Assets/AssignmentController';
import { EmployeePicker } from '@/components/assets/pickers';
import type { ReturnTarget } from '@/components/assets/return-dialog';
import { Avatar } from '@/components/hrm/avatar';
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
import { assetConditionOptions, firstError } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';
import { formatDate } from '@/lib/format-date';

type Props = {
    asset: { id: number; asset_code: string; name: string; condition: string };
    /** Who has it and since when, as it was when the dialog opened (it does not follow the page afterwards). */
    holder: ReturnTarget & { photo_url?: string | null };
    /** The attendance day "Y-m-d": the default date and the latest the server accepts. */
    today: string;
    onClose: () => void;
};

/**
 * Give the asset to someone else (assets.transfer): it comes back from the holder and goes to the new person on the
 * same day, in one step. Mount it only while open, from a snapshot of the hand-over: the server refuses the move when
 * the asset changed hands since (`assignment_id` is sent). The server's refusals show in the dialog: the asset (key
 * `asset`), the person (`employee_id`: the same person, not active, settled), the date (`transferred_on`), the
 * condition and the notes.
 */
export function TransferDialog({ asset, holder, today, onClose }: Props) {
    const dateFormat = usePage().props.app.dateFormat;
    const form = useForm({
        employee_id: '',
        transferred_on: today,
        return_condition: asset.condition,
        return_note: '',
        note: '',
        assignment_id: holder.assignment_id,
    });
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
        form.submit(AssignmentController.transfer(asset.id), {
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
                        <DialogTitle>Transfer to someone else</DialogTitle>
                        <DialogDescription>
                            {asset.name} ({asset.asset_code}) comes back from
                            its holder and goes to the person you choose, on the
                            same day.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex items-center gap-3 rounded-lg border bg-muted/40 px-3 py-2.5">
                        <Avatar
                            name={holder.name}
                            src={holder.photo_url}
                            size="sm"
                        />
                        <div className="grid min-w-0 flex-1 text-sm">
                            <span className="text-xs text-muted-foreground">
                                With now
                            </span>
                            <span className="truncate font-medium">
                                {holder.name}{' '}
                                <span className="font-normal text-muted-foreground">
                                    {holder.code}
                                </span>
                            </span>
                            <span className="text-xs text-muted-foreground">
                                since{' '}
                                {formatDate(holder.assigned_on, dateFormat)}
                            </span>
                        </div>
                        <ArrowRight
                            aria-hidden="true"
                            className="size-4 text-muted-foreground"
                        />
                        <span className="max-w-32 truncate text-sm font-medium">
                            {picked ? picked.name : 'Someone else'}
                        </span>
                    </div>

                    {general && (
                        <p
                            role="alert"
                            className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive"
                        >
                            {general}
                        </p>
                    )}

                    <EmployeePicker
                        id="transfer-search"
                        label="Give it to"
                        error={errors.employee_id}
                        value={picked}
                        onChange={choose}
                        excludeId={holder.id}
                    />

                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field
                            id="transfer-date"
                            label="Transfer date"
                            error={errors.transferred_on}
                        >
                            <Input
                                {...fieldAria(
                                    'transfer-date',
                                    errors.transferred_on,
                                )}
                                type="date"
                                min={holder.assigned_on}
                                max={today}
                                value={data.transferred_on}
                                onChange={(e) =>
                                    form.setData(
                                        'transferred_on',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field
                            id="transfer-condition"
                            label="Condition"
                            error={errors.return_condition}
                        >
                            <Select
                                value={data.return_condition}
                                onValueChange={(value) =>
                                    form.setData('return_condition', value)
                                }
                            >
                                <SelectTrigger
                                    {...fieldAria(
                                        'transfer-condition',
                                        errors.return_condition,
                                    )}
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {assetConditionOptions().map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    </div>

                    <Field
                        id="transfer-return-note"
                        label="Note on the return"
                        error={errors.return_note}
                        hint="Optional. For example: screen scratched."
                    >
                        <Textarea
                            {...fieldAria(
                                'transfer-return-note',
                                errors.return_note,
                                true,
                            )}
                            value={data.return_note}
                            onChange={(e) =>
                                form.setData('return_note', e.target.value)
                            }
                            maxLength={500}
                            rows={2}
                        />
                    </Field>

                    <Field
                        id="transfer-note"
                        label="Note for the new holder"
                        error={errors.note}
                        hint="Optional. For example: charger and bag included."
                    >
                        <Textarea
                            {...fieldAria('transfer-note', errors.note, true)}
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
                            Transfer
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
