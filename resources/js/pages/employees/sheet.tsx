import { Head, router, useHttp } from '@inertiajs/react';
import { AlertCircle, ArrowLeft, Columns3, Save, Undo2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { SheetGrid } from '@/components/employees/sheet-grid';
import type { SheetGridHandle } from '@/components/employees/sheet-grid';
import { ConfirmDialog } from '@/components/hrm/confirm-dialog';
import { PageHeader } from '@/components/hrm/page-header';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { COLUMNS, buildContext, rowProblems } from '@/lib/employee-sheet';
import type { SheetOptions, SheetRow } from '@/lib/employee-sheet';
import { applyChanges, countEdits, pushUndo, undoLast } from '@/lib/sheet-grid';
import type { Change, Edits, Primitive, UndoStack } from '@/lib/sheet-grid';
import { index } from '@/routes/employees';
import { update } from '@/routes/employees/sheet';

type Props = {
    /** The columns this user may edit (the server decides). */
    fields: string[];
    rows: SheetRow[];
    total: number;
    max: number;
    options: SheetOptions;
    /** The list's filters, for the way back. */
    back: Record<string, string | number>;
};

type SaveResult = { data: { changed: number; warnings: string[] } };

const HIDDEN_KEY = 'lumino.employees-sheet.hidden';

const plural = (n: number, one: string, many: string) =>
    `${n} ${n === 1 ? one : many}`;

function readHidden(): string[] {
    try {
        const parsed: unknown = JSON.parse(
            localStorage.getItem(HIDDEN_KEY) ?? '[]',
        );

        return Array.isArray(parsed)
            ? parsed.filter((v): v is string => typeof v === 'string')
            : [];
    } catch {
        return [];
    }
}

export default function EmployeesSheet({
    fields,
    rows,
    total,
    max,
    options,
    back,
}: Props) {
    const context = buildContext(options);
    const grid = useRef<SheetGridHandle>(null);
    const [edits, setEdits] = useState<Edits>({});
    const [undo, setUndo] = useState<UndoStack>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const [hidden, setHidden] = useState<string[]>(readHidden);
    const [confirm, setConfirm] = useState<'discard' | 'leave' | null>(null);
    const [saving, setSaving] = useState(false);

    const http = useHttp<
        { edits: Record<number, Record<string, Primitive>> },
        SaveResult
    >({ edits: {} });

    const allowed = COLUMNS.filter((c) => fields.includes(c.field));
    const columns = allowed.filter((c) => !hidden.includes(c.field));
    const { cells, people } = countEdits(edits);

    const byId = new Map(rows.map((r) => [r.id, r]));
    const stored = (id: number, field: string): Primitive =>
        byId.get(id)?.values[field] ?? null;

    // Cells the sheet already knows are wrong (text that matched nothing ...): saving waits for them.
    const problems = Object.entries(edits).reduce((sum, [id, rowEdits]) => {
        const row = byId.get(Number(id));

        return row === undefined
            ? sum
            : sum + Object.keys(rowProblems(row, rowEdits, context)).length;
    }, 0);

    const change = (changes: Change[]) => {
        setEdits((current) => applyChanges(current, stored, changes));
        setUndo((current) => pushUndo(current, changes));
        // A cell edited again is no longer the refused one.
        setErrors((current) => {
            const next = { ...current };

            for (const c of changes) {
                delete next[`${c.id}:${c.field}`];
            }

            return next;
        });
        setNotice(null);
    };

    const undoLastChange = () => {
        const result = undoLast(undo, edits, stored);

        if (result) {
            setEdits(result.edits);
            setUndo(result.stack);
        }
    };

    const reset = () => {
        setEdits({});
        setUndo([]);
        setErrors({});
        setNotice(null);
    };

    const toggleColumn = (field: string, show: boolean) => {
        const next = show
            ? hidden.filter((f) => f !== field)
            : [...hidden, field];
        setHidden(next);

        try {
            localStorage.setItem(HIDDEN_KEY, JSON.stringify(next));
        } catch {
            // private mode: the choice lasts until the page closes
        }
    };

    const save = () => {
        const payload: Record<number, Record<string, Primitive>> = {};

        for (const [id, rowEdits] of Object.entries(edits)) {
            payload[Number(id)] = Object.fromEntries(
                Object.entries(rowEdits).map(([field, value]) => [
                    field,
                    value as Primitive,
                ]),
            );
        }

        setErrors({});
        setNotice(null);
        setSaving(true);
        http.transform(() => ({ edits: payload }));
        http.submit(update(), {
            onSuccess: (response) => {
                const { changed, warnings } = response.data;
                const saved = `${plural(changed, 'employee', 'employees')} updated.${warnings.length > 0 ? ` ${warnings.join(' ')}` : ''}`;

                // Reload the stored values (the server tidies some, such as a CNIC's dashes), then drop the edits.
                // The notice is set after the reset, which clears it: the warnings (leave overdrawn, days refunded)
                // must stay on screen.
                router.reload({
                    only: ['rows', 'total'],
                    onSuccess: () => {
                        reset();
                        setNotice(saved);
                    },
                });
                setNotice(saved);
            },
            onError: (bag) => {
                const cellErrors: Record<string, string> = {};
                let general: string | null = null;

                for (const [key, message] of Object.entries(
                    bag as Record<string, string>,
                )) {
                    const m = /^edits\.(\d+)\.(\w+)$/.exec(key);

                    if (m) {
                        cellErrors[`${m[1]}:${m[2]}`] = message;
                    } else {
                        general ??= message;
                    }
                }

                setErrors(cellErrors);
                setNotice(
                    general ??
                        `Nothing was saved: ${plural(Object.keys(cellErrors).length, 'cell was', 'cells were')} refused. Fix the red cells and save again; your other changes are kept.`,
                );

                // Take the user to the first refused cell (a hidden column is shown first).
                const firstKey = Object.keys(cellErrors)[0];

                if (firstKey !== undefined) {
                    const [id, field] = firstKey.split(':');
                    const r = rows.findIndex((row) => row.id === Number(id));
                    const c = columns.findIndex((col) => col.field === field);

                    if (r >= 0 && c >= 0) {
                        grid.current?.select(r, c);
                    }
                }
            },
        })
            .catch(() => {
                setNotice(
                    'The changes could not be saved. Check your connection and try again.',
                );
            })
            .finally(() => setSaving(false));
    };

    const leave = () => router.visit(index({ query: back }));
    const dirty = cells > 0;
    const refused = Object.keys(errors).length;

    return (
        <>
            <Head title="Edit employees as a sheet" />
            <div className="flex flex-1 flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="Edit as sheet"
                    subtitle={`${plural(rows.length, 'employee', 'employees')}. Change cells like in Excel; nothing is saved until you press Save changes.`}
                    actions={
                        <Button
                            variant="outline"
                            onClick={() =>
                                dirty ? setConfirm('leave') : leave()
                            }
                        >
                            <ArrowLeft />
                            Back to employees
                        </Button>
                    }
                />

                {total > rows.length && (
                    <div className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
                        <AlertCircle className="mt-0.5 size-4 shrink-0" />
                        <p>
                            {total} employees match; the sheet shows the first{' '}
                            {max}. Narrow the filters on the list to edit the
                            rest.
                        </p>
                    </div>
                )}

                {notice !== null && (
                    <div
                        role="status"
                        className={
                            refused > 0 || problems > 0
                                ? 'flex items-start gap-2 rounded-lg border border-destructive/40 bg-red-50 p-3 text-sm text-destructive dark:bg-red-500/10'
                                : 'flex items-start gap-2 rounded-lg border bg-muted/40 p-3 text-sm'
                        }
                    >
                        <AlertCircle className="mt-0.5 size-4 shrink-0" />
                        <p>{notice}</p>
                    </div>
                )}

                <div className="flex flex-wrap items-center gap-2">
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="outline" size="sm">
                                <Columns3 />
                                Columns
                                {hidden.length > 0 &&
                                    ` (${hidden.length} hidden)`}
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="start"
                            className="max-h-80 overflow-auto"
                        >
                            <DropdownMenuLabel>Show columns</DropdownMenuLabel>
                            <DropdownMenuSeparator />
                            {allowed.map((column) => (
                                <DropdownMenuCheckboxItem
                                    key={column.field}
                                    checked={!hidden.includes(column.field)}
                                    onSelect={(e) => e.preventDefault()}
                                    onCheckedChange={(on) =>
                                        toggleColumn(column.field, on === true)
                                    }
                                >
                                    {column.label}
                                </DropdownMenuCheckboxItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <Button
                        variant="outline"
                        size="sm"
                        onClick={undoLastChange}
                        disabled={undo.length === 0}
                    >
                        <Undo2 />
                        Undo
                    </Button>

                    <p
                        className="text-sm text-muted-foreground"
                        aria-live="polite"
                    >
                        {dirty
                            ? `${plural(cells, 'change', 'changes')} in ${plural(people, 'person', 'people')}`
                            : 'No changes yet'}
                        {problems > 0 &&
                            ` · ${plural(problems, 'cell needs', 'cells need')} fixing`}
                    </p>

                    <div className="ml-auto flex gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={!dirty || saving}
                            onClick={() => setConfirm('discard')}
                        >
                            Discard
                        </Button>
                        <Button
                            size="sm"
                            disabled={!dirty || saving || problems > 0}
                            onClick={save}
                        >
                            {saving ? <Spinner /> : <Save />}
                            Save changes
                        </Button>
                    </div>
                </div>

                <div
                    className="min-h-80"
                    style={{ height: 'calc(100dvh - 18rem)' }}
                >
                    {rows.length === 0 ? (
                        <p className="rounded-xl border p-6 text-sm text-muted-foreground">
                            No employees to show. Go back to the list and choose
                            some.
                        </p>
                    ) : columns.length === 0 ? (
                        <p className="rounded-xl border p-6 text-sm text-muted-foreground">
                            Every column is hidden. Use Columns to show some.
                        </p>
                    ) : (
                        <SheetGrid
                            ref={grid}
                            // A new set of columns starts a fresh selection.
                            key={columns.map((c) => c.field).join(',')}
                            rows={rows}
                            columns={columns}
                            context={context}
                            edits={edits}
                            errors={errors}
                            onChange={change}
                            onUndo={undoLastChange}
                        />
                    )}
                </div>

                <p className="text-xs text-muted-foreground">
                    Click a cell to select; arrows, Tab and Enter move; type, F2
                    or double-click to edit; Esc cancels. Drag or Shift+arrows
                    select a range. Ctrl+C copy, Ctrl+V paste from Excel, Ctrl+D
                    fill down, Delete clears, Ctrl+Z undo.
                </p>
            </div>

            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={
                    confirm === 'leave'
                        ? 'Leave without saving?'
                        : 'Discard all changes?'
                }
                description={`${plural(cells, 'change', 'changes')} in ${plural(people, 'person', 'people')} will be lost.`}
                confirmLabel={confirm === 'leave' ? 'Leave' : 'Discard'}
                onConfirm={() => {
                    if (confirm === 'leave') {
                        leave();
                    } else {
                        reset();
                    }

                    setConfirm(null);
                }}
            />
        </>
    );
}
