import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import DepartmentController from '@/actions/App/Http/Controllers/DepartmentController';
import InputError from '@/components/input-error';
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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';

export type DepartmentRow = {
    id: number;
    name: string;
    parent_id: number | null;
    parent_name: string | null;
    children_count: number;
    designations_count: number;
    created_at: string | null;
};

/** A top-level department a department may be placed under. */
export type ParentOption = { id: number; name: string };

type Props = {
    /** The department being edited, or null to add a new one. */
    department: DepartmentRow | null;
    parents: ParentOption[];
    onClose: () => void;
};

const TOP_LEVEL = 'none';

/** Add / edit dialog. Mount it only while open (with a key) so the form starts fresh. */
export function DepartmentDialog({ department, parents, onClose }: Props) {
    const form = useForm({
        name: department?.name ?? '',
        parent_id: department?.parent_id ?? ('' as number | ''),
    });

    // One level only: a department with sub-departments stays at the top.
    const hasChildren = (department?.children_count ?? 0) > 0;
    const choices = parents.filter((p) => p.id !== department?.id);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = {
            preserveScroll: true,
            onSuccess: () => onClose(),
        };

        if (department) {
            form.submit(DepartmentController.update(department.id), options);
        } else {
            form.submit(DepartmentController.store(), options);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>
                            {department ? 'Edit department' : 'Add department'}
                        </DialogTitle>
                        <DialogDescription>
                            Departments group designations and employees. A
                            department can sit under another as a
                            sub-department.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="department-name">Name</Label>
                        <Input
                            id="department-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            maxLength={100}
                            autoFocus
                            autoComplete="off"
                            aria-invalid={form.errors.name ? true : undefined}
                            aria-describedby={
                                form.errors.name
                                    ? 'department-name-error'
                                    : undefined
                            }
                        />
                        <InputError
                            id="department-name-error"
                            role="alert"
                            message={form.errors.name}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="department-parent">
                            Parent department
                        </Label>
                        <Select
                            value={
                                form.data.parent_id === ''
                                    ? TOP_LEVEL
                                    : String(form.data.parent_id)
                            }
                            onValueChange={(value) =>
                                form.setData(
                                    'parent_id',
                                    value === TOP_LEVEL ? '' : Number(value),
                                )
                            }
                            disabled={hasChildren}
                        >
                            <SelectTrigger
                                id="department-parent"
                                className="w-full"
                                aria-invalid={
                                    form.errors.parent_id ? true : undefined
                                }
                                aria-describedby={
                                    hasChildren
                                        ? 'department-parent-hint'
                                        : undefined
                                }
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={TOP_LEVEL}>
                                    None (top-level department)
                                </SelectItem>
                                {choices.map((parent) => (
                                    <SelectItem
                                        key={parent.id}
                                        value={String(parent.id)}
                                    >
                                        {parent.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {hasChildren && (
                            <p
                                id="department-parent-hint"
                                className="text-sm text-muted-foreground"
                            >
                                This department has sub-departments, so it stays
                                at the top level.
                            </p>
                        )}
                        <InputError
                            role="alert"
                            message={form.errors.parent_id}
                        />
                    </div>

                    <DialogFooter>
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
                            {department ? 'Save changes' : 'Add department'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
