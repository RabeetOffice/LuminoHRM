import { useForm } from '@inertiajs/react';
import { HandHelping, X } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AssetController from '@/actions/App/Http/Controllers/Assets/AssetController';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { assetConditionOptions, costFieldText, firstError } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';

/** The asset as the asset page sends it (only the fields the form edits). */
export type AssetFormValues = {
    id: number;
    name: string;
    asset_category_id: number;
    serial_number: string | null;
    /** "Y-m-d" or null. */
    purchase_date: string | null;
    /** Paisa, or null. */
    cost: number | null;
    condition: string;
    notes: string | null;
};

type Props = {
    /** The asset being edited, or null to add a new one. */
    asset: AssetFormValues | null;
    categories: { id: number; name: string }[];
    /**
     * The attendance day "Y-m-d". Given when adding, it offers the optional "Give to" section: the new asset is handed to
     * the chosen person in the same save (the default hand-over date and the latest the server accepts).
     */
    today?: string;
    onClose: () => void;
};

/**
 * Add / edit dialog (assets.store / assets.update). Mount it only while open, with a key, so the form starts fresh.
 * The cost is typed in whole rupees. The server's refusals (a taken serial number, a date in the future) show under
 * the field they belong to. Adding (with `today`) can also give the asset to someone straight away ("Give to": person,
 * date, note, the assign dialog's fields); a refused hand-over saves nothing, and its refusal shows on its field.
 */
export function AssetFormDialog({ asset, categories, today, onClose }: Props) {
    const form = useForm({
        name: asset?.name ?? '',
        asset_category_id: asset ? String(asset.asset_category_id) : '',
        serial_number: asset?.serial_number ?? '',
        purchase_date: asset?.purchase_date ?? '',
        cost_rupees: costFieldText(asset?.cost),
        condition: asset?.condition ?? 'new',
        notes: asset?.notes ?? '',
        employee_id: '',
        assigned_on: today ?? '',
        note: '',
    });
    const { data, errors } = form;
    const canGive = asset === null && today !== undefined;
    const [giving, setGiving] = useState(false);
    const [picked, setPicked] = useState<AssetPerson | null>(null);
    // A refusal of the hand-over as a whole (key `asset`) has no field of its own.
    const general = firstError(errors as Record<string, string | undefined>, [
        'asset',
    ]);

    const stopGiving = () => {
        setGiving(false);
        setPicked(null);
        form.setData('employee_id', '');
        form.clearErrors('employee_id', 'assigned_on', 'note');
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: () => onClose() };

        if (asset) {
            // An edit never sends the hand-over fields.
            form.transform((values) => ({
                name: values.name,
                asset_category_id: values.asset_category_id,
                serial_number: values.serial_number,
                purchase_date: values.purchase_date,
                cost_rupees: values.cost_rupees,
                condition: values.condition,
                notes: values.notes,
            }));
            form.submit(AssetController.update(asset.id), options);
        } else {
            form.transform((values) =>
                giving
                    ? values
                    : { ...values, employee_id: '', assigned_on: '', note: '' },
            );
            form.submit(AssetController.store(), options);
        }
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-5" noValidate>
                    <DialogHeader>
                        <DialogTitle>
                            {asset ? 'Edit asset' : 'Add asset'}
                        </DialogTitle>
                        <DialogDescription>
                            {asset
                                ? 'Change what is recorded about this asset. Who has it and its status are changed from the buttons on the asset page.'
                                : 'The asset code is made for you. A new asset starts as available, or give it to someone straight away.'}
                        </DialogDescription>
                    </DialogHeader>

                    <Field id="asset-name" label="Name" error={errors.name}>
                        <Input
                            {...fieldAria('asset-name', errors.name)}
                            value={data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            maxLength={120}
                            autoComplete="off"
                            placeholder="For example: Dell Latitude 5440"
                        />
                    </Field>

                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field
                            id="asset-category"
                            label="Category"
                            error={errors.asset_category_id}
                        >
                            <Select
                                value={data.asset_category_id}
                                onValueChange={(value) =>
                                    form.setData('asset_category_id', value)
                                }
                            >
                                <SelectTrigger
                                    {...fieldAria(
                                        'asset-category',
                                        errors.asset_category_id,
                                    )}
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Choose a category" />
                                </SelectTrigger>
                                <SelectContent>
                                    {categories.map((category) => (
                                        <SelectItem
                                            key={category.id}
                                            value={String(category.id)}
                                        >
                                            {category.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field
                            id="asset-condition"
                            label="Condition"
                            error={errors.condition}
                        >
                            <Select
                                value={data.condition}
                                onValueChange={(value) =>
                                    form.setData('condition', value)
                                }
                            >
                                <SelectTrigger
                                    {...fieldAria(
                                        'asset-condition',
                                        errors.condition,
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
                        <Field
                            id="asset-serial"
                            label="Serial number"
                            error={errors.serial_number}
                            hint="Optional. Two assets cannot share one."
                        >
                            <Input
                                {...fieldAria(
                                    'asset-serial',
                                    errors.serial_number,
                                    true,
                                )}
                                value={data.serial_number}
                                onChange={(e) =>
                                    form.setData(
                                        'serial_number',
                                        e.target.value,
                                    )
                                }
                                maxLength={100}
                                autoComplete="off"
                            />
                        </Field>
                        <Field
                            id="asset-purchase"
                            label="Purchase date"
                            error={errors.purchase_date}
                            hint="Optional."
                        >
                            <Input
                                {...fieldAria(
                                    'asset-purchase',
                                    errors.purchase_date,
                                    true,
                                )}
                                type="date"
                                value={data.purchase_date}
                                onChange={(e) =>
                                    form.setData(
                                        'purchase_date',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                    </div>

                    <Field
                        id="asset-cost"
                        label="Cost"
                        error={errors.cost_rupees}
                        hint="Optional. Whole rupees."
                    >
                        <div className="flex items-center gap-2">
                            <span className="text-sm text-muted-foreground">
                                Rs
                            </span>
                            <Input
                                {...fieldAria(
                                    'asset-cost',
                                    errors.cost_rupees,
                                    true,
                                )}
                                inputMode="numeric"
                                className="w-40"
                                value={data.cost_rupees}
                                onChange={(e) =>
                                    form.setData('cost_rupees', e.target.value)
                                }
                                autoComplete="off"
                            />
                        </div>
                    </Field>

                    <Field id="asset-notes" label="Notes" error={errors.notes}>
                        <Textarea
                            {...fieldAria('asset-notes', errors.notes)}
                            value={data.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                            maxLength={1000}
                            rows={3}
                        />
                    </Field>

                    {canGive && !giving && (
                        <Button
                            type="button"
                            variant="outline"
                            className="justify-start"
                            onClick={() => setGiving(true)}
                        >
                            <HandHelping />
                            Give it to someone now
                        </Button>
                    )}

                    {canGive && giving && (
                        <div
                            role="group"
                            aria-labelledby="asset-give-title"
                            className="grid gap-5 rounded-lg border p-4"
                        >
                            <div className="flex items-center justify-between gap-3">
                                <p
                                    id="asset-give-title"
                                    className="text-sm font-semibold"
                                >
                                    Give to
                                </p>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={stopGiving}
                                >
                                    <X />
                                    Don't give now
                                </Button>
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
                                id="asset-give-search"
                                error={errors.employee_id}
                                value={picked}
                                onChange={(person) => {
                                    setPicked(person);
                                    form.setData(
                                        'employee_id',
                                        String(person.id),
                                    );
                                }}
                            />

                            <Field
                                id="asset-give-date"
                                label="Handed over on"
                                error={errors.assigned_on}
                            >
                                <Input
                                    {...fieldAria(
                                        'asset-give-date',
                                        errors.assigned_on,
                                    )}
                                    type="date"
                                    max={today}
                                    value={data.assigned_on}
                                    onChange={(e) =>
                                        form.setData(
                                            'assigned_on',
                                            e.target.value,
                                        )
                                    }
                                    className="w-44"
                                />
                            </Field>

                            <Field
                                id="asset-give-note"
                                label="Note"
                                error={errors.note}
                                hint="Optional. For example: charger and bag included."
                            >
                                <Textarea
                                    {...fieldAria(
                                        'asset-give-note',
                                        errors.note,
                                        true,
                                    )}
                                    value={data.note}
                                    onChange={(e) =>
                                        form.setData('note', e.target.value)
                                    }
                                    maxLength={500}
                                    rows={2}
                                />
                            </Field>
                        </div>
                    )}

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
                            {asset
                                ? 'Save changes'
                                : giving
                                  ? 'Add and give'
                                  : 'Add asset'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
