import { Lock } from 'lucide-react';
import {
    useEffect,
    useEffectEvent,
    useImperativeHandle,
    useRef,
    useState,
} from 'react';
import type { KeyboardEvent, MouseEvent, Ref } from 'react';
import {
    SelectCellEditor,
    TextCellEditor,
} from '@/components/employees/sheet-cell-editor';
import type { Move } from '@/components/employees/sheet-cell-editor';
import {
    displayCell,
    formatCell,
    optionsFor,
    parseCell,
    rowProblems,
} from '@/lib/employee-sheet';
import type { ColumnDef, SheetContext, SheetRow } from '@/lib/employee-sheet';
import {
    clamp,
    effectiveValue,
    isInvalid,
    parseClipboard,
    pasteTargets,
    planFillDown,
    rangeOf,
    sameValue,
    toClipboard,
} from '@/lib/sheet-grid';
import type {
    CellValue,
    Change,
    Edits,
    Position,
    Range,
} from '@/lib/sheet-grid';
import { cn } from '@/lib/utils';

export const ROW_H = 36;
export const HEADER_H = 40;
const CODE_W = 96;
const NAME_W = 190;
const FROZEN_W = CODE_W + NAME_W;
const OVERSCAN = 8;

export type SheetGridHandle = {
    /** Selects a cell and scrolls it into view (used to jump to the first refused cell). */
    select: (r: number, c: number) => void;
};

type Props = {
    rows: SheetRow[];
    columns: ColumnDef[];
    context: SheetContext;
    edits: Edits;
    /** Refusals from the server: "id:field" => message. */
    errors: Record<string, string>;
    onChange: (changes: Change[]) => void;
    onUndo: () => void;
    ref?: Ref<SheetGridHandle>;
};

type Editing = { r: number; c: number; initial: string };

/**
 * The spreadsheet: a sticky header, the code and name frozen on the left, only the visible rows drawn (so 500 people
 * stay fast). Selection, keyboard, clipboard and fill follow Excel; what a cell may hold is lib/employee-sheet and the
 * server's rules. This component only turns gestures into cell changes (onChange) and never owns the data.
 */
export function SheetGrid({
    rows,
    columns,
    context,
    edits,
    errors,
    onChange,
    onUndo,
    ref,
}: Props) {
    const scroller = useRef<HTMLDivElement>(null);
    const dragging = useRef(false);
    const [anchor, setAnchor] = useState<Position>({ r: 0, c: 0 });
    const [focus, setFocus] = useState<Position>({ r: 0, c: 0 });
    const [editing, setEditing] = useState<Editing | null>(null);
    const [scrollTop, setScrollTop] = useState(0);
    const [viewH, setViewH] = useState(600);

    const lastRow = rows.length - 1;
    const lastCol = columns.length - 1;
    const range: Range = rangeOf(anchor, focus);
    const lefts = columns.reduce<number[]>(
        (acc, col, i) => [
            ...acc,
            i === 0 ? FROZEN_W : acc[i - 1] + columns[i - 1].width,
        ],
        [],
    );
    const totalW = FROZEN_W + columns.reduce((sum, c) => sum + c.width, 0);

    const first = Math.max(0, Math.floor(scrollTop / ROW_H) - OVERSCAN);
    const last = Math.min(
        lastRow,
        Math.ceil((scrollTop + viewH) / ROW_H) + OVERSCAN,
    );

    useEffect(() => {
        const el = scroller.current;

        if (!el) {
            return;
        }

        const observer = new ResizeObserver(() => setViewH(el.clientHeight));
        observer.observe(el);

        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        const stop = () => {
            dragging.current = false;
        };

        window.addEventListener('mouseup', stop);

        return () => window.removeEventListener('mouseup', stop);
    }, []);

    // Keep the focused cell in view (under the sticky header, beside the frozen columns).
    useEffect(() => {
        const el = scroller.current;

        if (!el || rows.length === 0 || columns.length === 0) {
            return;
        }

        const top = HEADER_H + focus.r * ROW_H;

        if (top < el.scrollTop + HEADER_H) {
            el.scrollTop = top - HEADER_H;
        } else if (top + ROW_H > el.scrollTop + el.clientHeight) {
            el.scrollTop = top + ROW_H - el.clientHeight;
        }

        const left = lefts[focus.c];
        const right = left + columns[focus.c].width;

        if (left < el.scrollLeft + FROZEN_W) {
            el.scrollLeft = left - FROZEN_W;
        } else if (right > el.scrollLeft + el.clientWidth) {
            el.scrollLeft = right - el.clientWidth;
        }
        // lefts is derived from columns
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [focus.r, focus.c]);

    const select = (r: number, c: number) => {
        const at = { r: clamp(r, 0, lastRow), c: clamp(c, 0, lastCol) };
        setAnchor(at);
        setFocus(at);
        scroller.current?.focus({ preventScroll: true });
    };

    useImperativeHandle(ref, () => ({ select }));

    // ------------------------------------------------------------ values

    const storedOf = (row: SheetRow, field: string) =>
        row.values[field] ?? null;
    const valueAt = (r: number, c: number): CellValue =>
        effectiveValue(
            edits,
            rows[r].id,
            columns[c].field,
            storedOf(rows[r], columns[c].field),
        );
    const departmentOf = (r: number): CellValue =>
        effectiveValue(
            edits,
            rows[r].id,
            'department_id',
            storedOf(rows[r], 'department_id'),
        );

    /** The cells of $targets as changes, as if applied in order (a pasted department is seen by its designation). */
    const plan = (
        targets: {
            r: number;
            c: number;
            read: (dept: CellValue) => CellValue;
        }[],
    ): Change[] => {
        const working: Record<number, Record<string, CellValue>> = {};
        const changes: Change[] = [];

        for (const { r, c, read } of targets) {
            const row = rows[r];
            const column = columns[c];

            if (row.locked) {
                continue;
            }

            const dept =
                working[row.id] && 'department_id' in working[row.id]
                    ? working[row.id].department_id
                    : departmentOf(r);
            const next = read(dept);

            if (next === null && column.required) {
                continue; // a required cell is never emptied
            }

            const prev =
                working[row.id] && column.field in working[row.id]
                    ? working[row.id][column.field]
                    : valueAt(r, c);

            if (sameValue(prev, next)) {
                continue;
            }

            (working[row.id] ??= {})[column.field] = next;
            changes.push({
                id: row.id,
                field: column.field,
                prev: valueAt(r, c),
                next,
            });
        }

        return changes;
    };

    const commit = (changes: Change[]) => {
        if (changes.length > 0) {
            onChange(changes);
        }
    };

    // ------------------------------------------------------------ editing

    const startEdit = (r: number, c: number, typed?: string) => {
        const row = rows[r];
        const column = columns[c];

        if (row.locked) {
            return;
        }

        if (column.kind === 'boolean') {
            const next =
                typed === undefined || typed === ' '
                    ? valueAt(r, c) !== true
                    : parseCell(column, typed, context) === true;

            commit(plan([{ r, c, read: () => next }]));

            return;
        }

        setEditing({
            r,
            c,
            initial: typed ?? formatCell(column, valueAt(r, c), context),
        });
    };

    const step = (from: Position, move: Move): Position => {
        switch (move) {
            case 'down':
                return { r: Math.min(from.r + 1, lastRow), c: from.c };
            case 'up':
                return { r: Math.max(from.r - 1, 0), c: from.c };
            case 'right':
                return from.c < lastCol
                    ? { r: from.r, c: from.c + 1 }
                    : { r: Math.min(from.r + 1, lastRow), c: 0 };
            case 'left':
                return from.c > 0
                    ? { r: from.r, c: from.c - 1 }
                    : { r: Math.max(from.r - 1, 0), c: lastCol };
            default:
                return from;
        }
    };

    const endEdit = (r: number, c: number, move: Move) => {
        setEditing(null);

        // Escape and a click elsewhere leave the selection as it is.
        if (move !== null) {
            const to = step({ r, c }, move);
            setAnchor(to);
            setFocus(to);
        }

        scroller.current?.focus({ preventScroll: true });
    };

    const commitText = (r: number, c: number, text: string, move: Move) => {
        const column = columns[c];
        commit(
            plan([
                {
                    r,
                    c,
                    read: (dept) => parseCell(column, text, context, dept),
                },
            ]),
        );
        endEdit(r, c, move);
    };

    const commitChoice = (
        r: number,
        c: number,
        value: CellValue,
        move: Move,
    ) => {
        commit(plan([{ r, c, read: () => value }]));
        endEdit(r, c, move);
    };

    // ------------------------------------------------------------ range actions

    const cellsOf = (area: Range) => {
        const out: { r: number; c: number }[] = [];

        for (let r = area.r1; r <= area.r2; r++) {
            for (let c = area.c1; c <= area.c2; c++) {
                out.push({ r, c });
            }
        }

        return out;
    };

    const clear = () =>
        commit(
            plan(
                cellsOf(range).map(({ r, c }) => ({
                    r,
                    c,
                    read: () => (columns[c].kind === 'boolean' ? false : null),
                })),
            ),
        );

    const fillDown = () => {
        const cells = planFillDown(range, valueAt);
        commit(
            plan(cells.map(({ r, c, value }) => ({ r, c, read: () => value }))),
        );
    };

    const copy = (e: ClipboardEvent) => {
        const text = toClipboard(
            Array.from({ length: range.r2 - range.r1 + 1 }, (_, dr) =>
                Array.from({ length: range.c2 - range.c1 + 1 }, (_, dc) =>
                    formatCell(
                        columns[range.c1 + dc],
                        valueAt(range.r1 + dr, range.c1 + dc),
                        context,
                    ),
                ),
            ),
        );
        e.clipboardData?.setData('text/plain', text);
        e.preventDefault();
    };

    const paste = (e: ClipboardEvent) => {
        const block = parseClipboard(
            e.clipboardData?.getData('text/plain') ?? '',
        );
        e.preventDefault();

        const targets = pasteTargets(block, range, rows.length, columns.length);

        commit(
            plan(
                targets.map(({ r, c, text }) => ({
                    r,
                    c,
                    read: (dept: CellValue) =>
                        parseCell(columns[c], text, context, dept),
                })),
            ),
        );

        if (
            targets.length > 0 &&
            !(block.length === 1 && block[0].length === 1)
        ) {
            setAnchor({ r: range.r1, c: range.c1 });
            setFocus({
                r: Math.min(range.r1 + block.length - 1, lastRow),
                c: Math.min(
                    range.c1 + Math.max(...block.map((l) => l.length)) - 1,
                    lastCol,
                ),
            });
        }
    };

    // The clipboard events fire on the page, so they are listened for there, only while the grid has the focus.
    const onCopy = useEffectEvent((e: ClipboardEvent) => {
        if (
            editing === null &&
            scroller.current?.contains(document.activeElement) &&
            rows.length > 0
        ) {
            copy(e);
        }
    });
    const onPaste = useEffectEvent((e: ClipboardEvent) => {
        if (
            editing === null &&
            scroller.current?.contains(document.activeElement) &&
            rows.length > 0
        ) {
            paste(e);
        }
    });

    useEffect(() => {
        document.addEventListener('copy', onCopy);
        document.addEventListener('paste', onPaste);

        return () => {
            document.removeEventListener('copy', onCopy);
            document.removeEventListener('paste', onPaste);
        };
    }, []);

    // ------------------------------------------------------------ keyboard and mouse

    const moveBy = (dr: number, dc: number, extend: boolean, edge: boolean) => {
        const to = {
            r: clamp(
                edge && dr !== 0 ? (dr < 0 ? 0 : lastRow) : focus.r + dr,
                0,
                lastRow,
            ),
            c: clamp(
                edge && dc !== 0 ? (dc < 0 ? 0 : lastCol) : focus.c + dc,
                0,
                lastCol,
            ),
        };
        setFocus(to);

        if (!extend) {
            setAnchor(to);
        }
    };

    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        if (editing !== null || rows.length === 0 || columns.length === 0) {
            return;
        }

        const mod = e.ctrlKey || e.metaKey;
        const key = e.key;

        if (mod) {
            const lower = key.toLowerCase();

            if (lower === 'z') {
                e.preventDefault();
                onUndo();
            } else if (lower === 'd') {
                e.preventDefault();
                fillDown();
            } else if (lower === 'a') {
                e.preventDefault();
                setAnchor({ r: 0, c: 0 });
                setFocus({ r: lastRow, c: lastCol });
            } else if (key.startsWith('Arrow')) {
                e.preventDefault();
                moveBy(
                    key === 'ArrowUp' ? -1 : key === 'ArrowDown' ? 1 : 0,
                    key === 'ArrowLeft' ? -1 : key === 'ArrowRight' ? 1 : 0,
                    e.shiftKey,
                    true,
                );
            }

            return; // Ctrl+C and Ctrl+V are the clipboard events
        }

        const handled = (fn: () => void) => {
            e.preventDefault();
            fn();
        };

        switch (key) {
            case 'ArrowUp':
                return handled(() => moveBy(-1, 0, e.shiftKey, false));
            case 'ArrowDown':
                return handled(() => moveBy(1, 0, e.shiftKey, false));
            case 'ArrowLeft':
                return handled(() => moveBy(0, -1, e.shiftKey, false));
            case 'ArrowRight':
                return handled(() => moveBy(0, 1, e.shiftKey, false));
            case 'PageDown':
                return handled(() =>
                    moveBy(Math.floor(viewH / ROW_H) - 1, 0, e.shiftKey, false),
                );
            case 'PageUp':
                return handled(() =>
                    moveBy(
                        -(Math.floor(viewH / ROW_H) - 1),
                        0,
                        e.shiftKey,
                        false,
                    ),
                );
            case 'Home':
                return handled(() => moveBy(0, -1, e.shiftKey, true));
            case 'End':
                return handled(() => moveBy(0, 1, e.shiftKey, true));
            case 'Tab':
                return handled(() =>
                    select(
                        ...toPair(step(focus, e.shiftKey ? 'left' : 'right')),
                    ),
                );
            case 'Enter':
            case 'F2':
                return handled(() => startEdit(focus.r, focus.c));
            case 'Delete':
            case 'Backspace':
                return handled(clear);
            case 'Escape':
                return handled(() => setAnchor(focus));
            default:
                if (key.length === 1 && !e.altKey) {
                    handled(() => startEdit(focus.r, focus.c, key));
                }
        }
    };

    const onCellDown = (e: MouseEvent, r: number, c: number) => {
        if (e.button !== 0) {
            return;
        }

        const target = { r, c };

        // Taking the focus closes an open editor by its own blur (a text edit keeps its text).
        e.preventDefault();
        scroller.current?.focus({ preventScroll: true });

        dragging.current = true;
        setFocus(target);

        if (!e.shiftKey) {
            setAnchor(target);
        }
    };

    const onRowDown = (e: MouseEvent, r: number) => {
        e.preventDefault();
        scroller.current?.focus({ preventScroll: true });
        setEditing(null);
        setAnchor(e.shiftKey ? anchor : { r, c: 0 });
        setFocus({ r, c: lastCol });
    };

    const onColumnDown = (e: MouseEvent, c: number) => {
        e.preventDefault();
        scroller.current?.focus({ preventScroll: true });
        setEditing(null);
        setAnchor(e.shiftKey ? anchor : { r: 0, c });
        setFocus({ r: lastRow, c });
    };

    // ------------------------------------------------------------ render

    const visible = rows.slice(first, last + 1);

    return (
        <div
            ref={scroller}
            tabIndex={0}
            role="grid"
            aria-label="Employees sheet"
            aria-rowcount={rows.length}
            aria-colcount={columns.length + 2}
            onKeyDown={onKeyDown}
            onScroll={(e) => setScrollTop(e.currentTarget.scrollTop)}
            className="relative h-full overflow-auto rounded-xl border bg-card outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
        >
            <div
                className="relative"
                style={{
                    width: totalW,
                    height: HEADER_H + rows.length * ROW_H,
                }}
            >
                <div
                    role="row"
                    className="sticky top-0 z-30 flex border-b bg-muted text-xs font-medium text-muted-foreground"
                    style={{ width: totalW, height: HEADER_H }}
                >
                    <div
                        role="columnheader"
                        className="sticky left-0 z-40 flex shrink-0 items-center border-r bg-muted px-2"
                        style={{ width: CODE_W }}
                    >
                        ID
                    </div>
                    <div
                        role="columnheader"
                        className="sticky z-40 flex shrink-0 items-center border-r bg-muted px-2 shadow-[1px_0_0_var(--border)]"
                        style={{ width: NAME_W, left: CODE_W }}
                    >
                        Employee
                    </div>
                    {columns.map((column, c) => (
                        <div
                            key={column.field}
                            role="columnheader"
                            title={column.label}
                            onMouseDown={(e) => onColumnDown(e, c)}
                            className={cn(
                                'flex shrink-0 cursor-pointer items-center truncate border-r px-2 select-none',
                                c >= range.c1 &&
                                    c <= range.c2 &&
                                    'bg-primary/10 text-foreground',
                            )}
                            style={{ width: column.width }}
                        >
                            <span className="truncate">{column.label}</span>
                        </div>
                    ))}
                </div>

                {visible.map((row, i) => {
                    const r = first + i;
                    const rowEdits = edits[row.id];
                    const problems =
                        rowEdits === undefined
                            ? {}
                            : rowProblems(row, rowEdits, context);
                    const rowSelected = r >= range.r1 && r <= range.r2;

                    return (
                        <div
                            key={row.id}
                            role="row"
                            aria-rowindex={r + 1}
                            className={cn(
                                'absolute flex border-b text-sm',
                                row.locked && 'text-muted-foreground',
                            )}
                            style={{
                                top: HEADER_H + r * ROW_H,
                                height: ROW_H,
                                width: totalW,
                            }}
                        >
                            <div
                                role="rowheader"
                                onMouseDown={(e) => onRowDown(e, r)}
                                className={cn(
                                    'sticky left-0 z-20 flex shrink-0 cursor-pointer items-center border-r px-2 font-mono text-xs select-none',
                                    rowSelected ? 'bg-accent' : 'bg-card',
                                )}
                                style={{ width: CODE_W }}
                            >
                                {row.code}
                            </div>
                            <div
                                role="rowheader"
                                title={
                                    row.locked
                                        ? 'This login belongs to an Admin or HR account. Only an Admin may change this row.'
                                        : row.name
                                }
                                onMouseDown={(e) => onRowDown(e, r)}
                                className={cn(
                                    'sticky z-20 flex shrink-0 cursor-pointer items-center gap-1 border-r px-2 font-medium shadow-[1px_0_0_var(--border)] select-none',
                                    rowSelected ? 'bg-accent' : 'bg-card',
                                )}
                                style={{ width: NAME_W, left: CODE_W }}
                            >
                                <span className="truncate">{row.name}</span>
                                {row.locked && (
                                    <Lock
                                        className="size-3 shrink-0"
                                        aria-label="Locked"
                                    />
                                )}
                            </div>
                            {columns.map((column, c) => {
                                const field = column.field;
                                const changed =
                                    rowEdits !== undefined && field in rowEdits;
                                const message =
                                    errors[`${row.id}:${field}`] ??
                                    problems[field];
                                const inRange =
                                    r >= range.r1 &&
                                    r <= range.r2 &&
                                    c >= range.c1 &&
                                    c <= range.c2;
                                const isFocus = focus.r === r && focus.c === c;
                                const value = effectiveValue(
                                    edits,
                                    row.id,
                                    field,
                                    storedOf(row, field),
                                );
                                const shown = displayCell(
                                    column,
                                    value,
                                    context,
                                );
                                const isEditing =
                                    editing?.r === r && editing.c === c;

                                return (
                                    <div
                                        key={field}
                                        role="gridcell"
                                        aria-selected={inRange}
                                        aria-invalid={message !== undefined}
                                        title={
                                            message ?? (shown.text || undefined)
                                        }
                                        onMouseDown={(e) => onCellDown(e, r, c)}
                                        onMouseEnter={() => {
                                            if (dragging.current) {
                                                setFocus({ r, c });
                                            }
                                        }}
                                        onDoubleClick={() => startEdit(r, c)}
                                        className={cn(
                                            'relative flex shrink-0 items-center border-r px-2 select-none',
                                            changed &&
                                                'bg-amber-100 dark:bg-amber-400/15',
                                            inRange && 'bg-primary/10',
                                            inRange &&
                                                changed &&
                                                'bg-primary/20',
                                            message !== undefined &&
                                                'bg-red-50 outline-1 -outline-offset-1 outline-destructive dark:bg-red-500/15',
                                            isFocus &&
                                                'z-[1] outline-2 -outline-offset-2 outline-primary',
                                            row.locked && 'cursor-not-allowed',
                                        )}
                                        style={{ width: column.width }}
                                    >
                                        {isEditing && editing !== null ? (
                                            column.kind === 'select' ? (
                                                <SelectCellEditor
                                                    initial={editing.initial}
                                                    options={optionsFor(
                                                        column,
                                                        context,
                                                        departmentOf(r),
                                                    )}
                                                    emptyLabel={
                                                        column.required
                                                            ? undefined
                                                            : (column.emptyLabel ??
                                                              '—')
                                                    }
                                                    value={
                                                        isInvalid(value)
                                                            ? null
                                                            : (value as never)
                                                    }
                                                    onCommit={(v, move) =>
                                                        commitChoice(
                                                            r,
                                                            c,
                                                            v,
                                                            move,
                                                        )
                                                    }
                                                    onCancel={() =>
                                                        endEdit(r, c, null)
                                                    }
                                                />
                                            ) : (
                                                <TextCellEditor
                                                    initial={editing.initial}
                                                    placeholder={
                                                        column.placeholder
                                                    }
                                                    onCommit={(text, move) =>
                                                        commitText(
                                                            r,
                                                            c,
                                                            text,
                                                            move,
                                                        )
                                                    }
                                                    onCancel={() =>
                                                        endEdit(r, c, null)
                                                    }
                                                />
                                            )
                                        ) : (
                                            <span
                                                className={cn(
                                                    'truncate',
                                                    shown.muted &&
                                                        'text-muted-foreground',
                                                    column.kind === 'boolean' &&
                                                        value === false &&
                                                        'text-muted-foreground',
                                                    column.kind === 'number' &&
                                                        'ml-auto',
                                                )}
                                            >
                                                {shown.text}
                                            </span>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

const toPair = (p: Position): [number, number] => [p.r, p.c];
