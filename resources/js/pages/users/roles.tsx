import { Head, Link, router, useForm } from '@inertiajs/react';
import { Lock, Pencil, Plus, Trash2, Users as UsersIcon } from 'lucide-react';
import { Fragment, useState } from 'react';
import type { FormEvent } from 'react';
import { ConfirmDialog } from '@/components/hrm/confirm-dialog';
import { PageHeader } from '@/components/hrm/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { UsersNav } from '@/components/users/users-nav';
import { index as usersIndex } from '@/routes/users';
import {
    destroy,
    index,
    permissions as savePermissions,
    store,
    update,
} from '@/routes/users/roles';

/**
 * The generated role routes type {role} from the roles table's key: a number where the build can read the schema, a
 * string where it cannot (CI). The id is the same either way, so it is passed in whichever form the build expects.
 */
type RoleParam = Parameters<typeof update>[0];
const roleParam = (id: number): RoleParam => id as unknown as RoleParam;

type RoleRow = {
    id: number;
    name: string;
    label: string;
    built_in: boolean;
    is_admin: boolean;
    users_count: number;
    permissions: string[];
};

type PermissionRow = { name: string; label: string; description: string };

type Props = {
    roles: RoleRow[];
    groups: { group: string; permissions: PermissionRow[] }[];
    /** Permissions only the Admin role may hold. */
    adminOnly: string[];
    /** Only an Admin may change anything here. */
    canEdit: boolean;
};

const NONE = 'none';

/** Users & Roles > Roles & permissions: who may do what, one column per role. */
export default function Roles({ roles, groups, adminOnly, canEdit }: Props) {
    // Unsaved edits only, by role id; a column without an entry shows what is saved.
    const [drafts, setDrafts] = useState<Record<number, string[]>>({});
    const [saving, setSaving] = useState<number | null>(null);
    const [creating, setCreating] = useState(false);
    const [renaming, setRenaming] = useState<RoleRow | null>(null);
    const [deleting, setDeleting] = useState<RoleRow | null>(null);
    const [busy, setBusy] = useState(false);

    const held = (role: RoleRow) => drafts[role.id] ?? role.permissions;
    const dirty = (role: RoleRow) => {
        const draft = drafts[role.id];

        if (!draft) {
            return false;
        }

        return (
            draft.length !== role.permissions.length ||
            draft.some((name) => !role.permissions.includes(name))
        );
    };

    const toggle = (role: RoleRow, permission: string, on: boolean) => {
        const current = held(role);
        const next = on
            ? [...current, permission]
            : current.filter((name) => name !== permission);
        setDrafts((all) => ({ ...all, [role.id]: next }));
    };

    const reset = (role: RoleRow) =>
        setDrafts((all) => {
            const next = { ...all };
            delete next[role.id];

            return next;
        });

    const save = (role: RoleRow) => {
        router.put(
            savePermissions(roleParam(role.id)).url,
            { permissions: held(role) },
            {
                preserveScroll: true,
                onStart: () => setSaving(role.id),
                onSuccess: () => reset(role),
                onFinish: () => setSaving(null),
            },
        );
    };

    const confirmDelete = () => {
        if (!deleting) {
            return;
        }

        router.delete(destroy(roleParam(deleting.id)).url, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setDeleting(null);
            },
        });
    };

    const editable = (role: RoleRow, permission: string) =>
        canEdit && !role.is_admin && !adminOnly.includes(permission);

    return (
        <>
            <Head title="Roles & permissions" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Users & Roles"
                    subtitle="Choose what each role may do. Admin always has every permission."
                    actions={
                        canEdit && (
                            <Button onClick={() => setCreating(true)}>
                                <Plus />
                                New role
                            </Button>
                        )
                    }
                />

                <UsersNav current="roles" />

                {!canEdit && (
                    <p className="flex items-center gap-2 rounded-lg border bg-muted/40 px-4 py-3 text-sm text-muted-foreground">
                        <Lock aria-hidden="true" className="size-4 shrink-0" />
                        Only an Admin can change roles and permissions.
                    </p>
                )}

                <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    {roles.map((role) => (
                        <li
                            key={role.id}
                            className="flex items-start justify-between gap-3 rounded-xl border bg-card p-4 shadow-xs"
                        >
                            <div className="min-w-0">
                                <div className="flex items-center gap-2">
                                    <span className="truncate font-medium">
                                        {role.label}
                                    </span>
                                    {role.built_in && (
                                        <Badge variant="outline">
                                            Built-in
                                        </Badge>
                                    )}
                                </div>
                                <Link
                                    href={usersIndex({
                                        query: { role: role.name },
                                    })}
                                    className="mt-1 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground hover:underline"
                                >
                                    <UsersIcon
                                        aria-hidden="true"
                                        className="size-3.5"
                                    />
                                    {role.users_count === 1
                                        ? '1 user'
                                        : `${role.users_count} users`}
                                </Link>
                            </div>
                            {canEdit && !role.built_in && (
                                <div className="flex shrink-0 gap-1">
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-8"
                                        aria-label={`Rename ${role.label}`}
                                        title="Rename"
                                        onClick={() => setRenaming(role)}
                                    >
                                        <Pencil />
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-8 text-destructive hover:text-destructive"
                                        aria-label={`Delete ${role.label}`}
                                        title={
                                            role.users_count > 0
                                                ? 'Give its users another role first'
                                                : 'Delete'
                                        }
                                        disabled={role.users_count > 0}
                                        onClick={() => setDeleting(role)}
                                    >
                                        <Trash2 />
                                    </Button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>

                <div className="overflow-x-auto rounded-xl border bg-card shadow-xs">
                    <table className="w-full min-w-[40rem] border-collapse text-sm">
                        <caption className="sr-only">
                            Permissions of each role
                        </caption>
                        <thead>
                            <tr className="border-b align-bottom">
                                <th
                                    scope="col"
                                    className="sticky left-0 z-10 bg-card px-4 py-3 text-left font-medium"
                                >
                                    Permission
                                </th>
                                {roles.map((role) => (
                                    <th
                                        key={role.id}
                                        scope="col"
                                        className="w-32 px-2 py-3 text-center font-medium"
                                    >
                                        <div>{role.label}</div>
                                        {dirty(role) && (
                                            <div className="mt-2 flex flex-col items-center gap-1">
                                                <Button
                                                    size="sm"
                                                    onClick={() => save(role)}
                                                    disabled={saving !== null}
                                                >
                                                    {saving === role.id && (
                                                        <Spinner />
                                                    )}
                                                    Save
                                                </Button>
                                                <button
                                                    type="button"
                                                    className="text-xs text-muted-foreground hover:underline"
                                                    onClick={() => reset(role)}
                                                >
                                                    Undo changes
                                                </button>
                                            </div>
                                        )}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {groups.map((group) => (
                                <Fragment key={group.group}>
                                    <tr className="border-b bg-muted/40">
                                        <th
                                            scope="colgroup"
                                            colSpan={roles.length + 1}
                                            className="sticky left-0 px-4 py-2 text-left text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                        >
                                            {group.group}
                                        </th>
                                    </tr>
                                    {group.permissions.map((permission) => (
                                        <tr
                                            key={permission.name}
                                            className="border-b last:border-b-0"
                                        >
                                            <th
                                                scope="row"
                                                className="sticky left-0 z-10 bg-card px-4 py-3 text-left font-normal"
                                            >
                                                <div className="font-medium">
                                                    {permission.label}
                                                </div>
                                                {permission.description && (
                                                    <div className="text-xs text-muted-foreground">
                                                        {permission.description}
                                                    </div>
                                                )}
                                                <div className="font-mono text-[11px] text-muted-foreground/80">
                                                    {permission.name}
                                                </div>
                                            </th>
                                            {roles.map((role) => {
                                                const on = role.is_admin
                                                    ? true
                                                    : held(role).includes(
                                                          permission.name,
                                                      );

                                                return (
                                                    <td
                                                        key={role.id}
                                                        className="px-2 py-3 text-center"
                                                    >
                                                        <Checkbox
                                                            checked={on}
                                                            disabled={
                                                                !editable(
                                                                    role,
                                                                    permission.name,
                                                                ) ||
                                                                saving !== null
                                                            }
                                                            aria-label={`${role.label}: ${permission.label}`}
                                                            onCheckedChange={(
                                                                value,
                                                            ) =>
                                                                toggle(
                                                                    role,
                                                                    permission.name,
                                                                    value ===
                                                                        true,
                                                                )
                                                            }
                                                        />
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    ))}
                                </Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="text-xs text-muted-foreground">
                    Changes apply at the next page a person opens. Users and
                    roles stays with Admin only, so nobody else can give
                    themselves more access.
                </p>
            </div>

            {creating && (
                <RoleNameDialog
                    mode="create"
                    roles={roles}
                    onClose={() => setCreating(false)}
                />
            )}
            {renaming && (
                <RoleNameDialog
                    key={renaming.id}
                    mode="rename"
                    role={renaming}
                    roles={roles}
                    onClose={() => setRenaming(null)}
                />
            )}

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title="Delete role?"
                description={
                    deleting
                        ? `The role "${deleting.label}" will be removed. No user holds it.`
                        : ''
                }
                confirmLabel="Delete"
                processing={busy}
                onConfirm={confirmDelete}
            />
        </>
    );
}

function RoleNameDialog({
    mode,
    role,
    roles,
    onClose,
}: {
    mode: 'create' | 'rename';
    role?: RoleRow;
    roles: RoleRow[];
    onClose: () => void;
}) {
    const form = useForm({
        name: role?.name ?? '',
        copy_from: NONE,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onClose() };

        if (mode === 'rename' && role) {
            form.transform((data) => ({ name: data.name }));
            form.patch(update(roleParam(role.id)).url, options);
        } else {
            form.transform((data) => ({
                name: data.name,
                copy_from:
                    data.copy_from === NONE ? null : Number(data.copy_from),
            }));
            form.post(store().url, options);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>
                            {mode === 'create' ? 'New role' : 'Rename role'}
                        </DialogTitle>
                        <DialogDescription>
                            {mode === 'create'
                                ? 'Give it a name, and start from the permissions of an existing role if you like. You can change them afterwards.'
                                : 'Users who hold this role keep it under the new name.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="role-name">Name</Label>
                        <Input
                            id="role-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            maxLength={40}
                            autoFocus
                            autoComplete="off"
                            aria-invalid={form.errors.name ? true : undefined}
                            aria-describedby={
                                form.errors.name ? 'role-name-error' : undefined
                            }
                        />
                        <InputError
                            id="role-name-error"
                            role="alert"
                            message={form.errors.name}
                        />
                    </div>

                    {mode === 'create' && (
                        <div className="grid gap-2">
                            <Label htmlFor="role-copy">
                                Copy permissions from
                            </Label>
                            <Select
                                value={form.data.copy_from}
                                onValueChange={(value) =>
                                    form.setData('copy_from', value)
                                }
                            >
                                <SelectTrigger id="role-copy">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>
                                        Nothing (start empty)
                                    </SelectItem>
                                    {roles
                                        .filter((option) => !option.is_admin)
                                        .map((option) => (
                                            <SelectItem
                                                key={option.id}
                                                value={String(option.id)}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                </SelectContent>
                            </Select>
                            <InputError message={form.errors.copy_from} />
                        </div>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {mode === 'create' ? 'Create role' : 'Save'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Roles.layout = {
    breadcrumbs: [
        { title: 'Users & Roles', href: usersIndex() },
        { title: 'Roles & permissions', href: index() },
    ],
};
