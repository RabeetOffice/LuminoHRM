/**
 * The pure part of the employees sheet ("Edit as sheet"): clipboard text, matching a typed or pasted label to an
 * option, fill down and the undo stack. No React here, so it is tested on its own (sheet-grid.test.ts).
 */

export type Primitive = string | number | boolean | null;

/** A pasted or typed value that matched nothing: kept as typed so the cell can show it in red. */
export type Invalid = { invalid: string };

export type CellValue = Primitive | Invalid;

export const isInvalid = (value: unknown): value is Invalid =>
    typeof value === 'object' && value !== null && 'invalid' in value;

/** The changed cells only: employee id => field => the new value. A cell set back to its stored value is removed. */
export type Edits = Record<number, Record<string, CellValue>>;

/** One cell change; `prev` is what the cell showed before (its edit, or its stored value). */
export type Change = {
    id: number;
    field: string;
    prev: CellValue;
    next: CellValue;
};

export const sameValue = (a: CellValue, b: CellValue): boolean =>
    isInvalid(a) || isInvalid(b)
        ? isInvalid(a) && isInvalid(b) && a.invalid === b.invalid
        : a === b;

/** The value a cell shows: its edit when it has one (even an empty one), else the stored value. */
export function effectiveValue(
    edits: Edits,
    id: number,
    field: string,
    stored: Primitive,
): CellValue {
    const row = edits[id];

    return row !== undefined && field in row ? row[field] : stored;
}

/**
 * The edits after $changes. A change that returns a cell to its stored value drops the edit (so the counter and the
 * highlight go away); an unchanged object is kept for rows the changes do not touch.
 */
export function applyChanges(
    edits: Edits,
    stored: (id: number, field: string) => Primitive,
    changes: Change[],
): Edits {
    const next: Edits = { ...edits };

    for (const { id, field, next: value } of changes) {
        const row = { ...next[id] };

        if (sameValue(value, stored(id, field))) {
            delete row[field];
        } else {
            row[field] = value;
        }

        if (Object.keys(row).length === 0) {
            delete next[id];
        } else {
            next[id] = row;
        }
    }

    return next;
}

export function countEdits(edits: Edits): { cells: number; people: number } {
    const people = Object.keys(edits);

    return {
        cells: people.reduce(
            (sum, id) => sum + Object.keys(edits[Number(id)]).length,
            0,
        ),
        people: people.length,
    };
}

// ---------------------------------------------------------------- undo

export type UndoStack = Change[][];

export const UNDO_LIMIT = 200;

/** Adds one user action (a typed cell, a paste, a fill) to the stack; an action that changed nothing is not added. */
export function pushUndo(
    stack: UndoStack,
    changes: Change[],
    limit = UNDO_LIMIT,
): UndoStack {
    const real = changes.filter((c) => !sameValue(c.prev, c.next));

    return real.length === 0 ? stack : [...stack, real].slice(-limit);
}

/** Takes the last action back: the stack without it, the edits as they were, and the cells that went back. */
export function undoLast(
    stack: UndoStack,
    edits: Edits,
    stored: (id: number, field: string) => Primitive,
): { stack: UndoStack; edits: Edits; restored: Change[] } | null {
    const last = stack[stack.length - 1];

    if (last === undefined) {
        return null;
    }

    const restored = [...last]
        .reverse()
        .map((c) => ({ ...c, prev: c.next, next: c.prev }));

    return {
        stack: stack.slice(0, -1),
        edits: applyChanges(edits, stored, restored),
        restored,
    };
}

// ---------------------------------------------------------------- clipboard

/**
 * Tab-separated text as Excel and Google Sheets copy it: rows by line break, cells by tab, a cell holding a tab, a line
 * break or a quote wrapped in quotes with inner quotes doubled. One line break at the very end is not a row.
 */
export function parseClipboard(text: string): string[][] {
    if (text === '') {
        return [];
    }

    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;
    let atStart = true; // at the start of a cell: a quote here opens a quoted cell

    for (let i = 0; i < text.length; i++) {
        const ch = text[i];

        if (quoted) {
            if (ch === '"') {
                if (text[i + 1] === '"') {
                    cell += '"';
                    i++;
                } else {
                    quoted = false;
                }
            } else {
                cell += ch;
            }

            continue;
        }

        if (ch === '"' && atStart) {
            quoted = true;
            atStart = false;
        } else if (ch === '\t') {
            row.push(cell);
            cell = '';
            atStart = true;
        } else if (ch === '\n' || ch === '\r') {
            if (ch === '\r' && text[i + 1] === '\n') {
                i++;
            }

            row.push(cell);
            rows.push(row);
            row = [];
            cell = '';
            atStart = true;
        } else {
            cell += ch;
            atStart = false;
        }
    }

    if (cell !== '' || row.length > 0 || !/[\r\n]$/.test(text)) {
        row.push(cell);
        rows.push(row);
    }

    return rows;
}

/** The text Excel expects on the clipboard for a block of cells (the reverse of parseClipboard). */
export function toClipboard(rows: string[][]): string {
    return rows
        .map((row) =>
            row
                .map((cell) =>
                    /[\t\r\n"]/.test(cell)
                        ? `"${cell.replace(/"/g, '""')}"`
                        : cell,
                )
                .join('\t'),
        )
        .join('\n');
}

// ---------------------------------------------------------------- labels

export type Option<V = number | string | boolean | null> = {
    value: V;
    label: string;
    /** Other texts that mean this option (a code, a raw value). */
    aliases?: string[];
};

/** Lower case, single spaces, trimmed: how a typed or pasted label is compared. */
export const labelKey = (text: string): string =>
    text.trim().replace(/\s+/g, ' ').toLowerCase();

/** The option a typed or pasted text means: its label (any case), else an alias that only one option has. */
export function matchOption<V>(
    options: Option<V>[],
    text: string,
): Option<V> | null {
    const key = labelKey(text);

    if (key === '') {
        return null;
    }

    const byLabel = options.find((o) => labelKey(o.label) === key);

    if (byLabel !== undefined) {
        return byLabel;
    }

    const byAlias = options.filter((o) =>
        (o.aliases ?? []).some((alias) => labelKey(alias) === key),
    );

    return byAlias.length === 1 ? byAlias[0] : null;
}

/** The options a dropdown shows for what was typed: labels starting with it first, then those containing it. */
export function filterOptions<V>(
    options: Option<V>[],
    query: string,
    limit = 50,
): Option<V>[] {
    const key = labelKey(query);

    if (key === '') {
        return options.slice(0, limit);
    }

    const starts: Option<V>[] = [];
    const contains: Option<V>[] = [];

    for (const option of options) {
        const label = labelKey(option.label);

        if (label.startsWith(key)) {
            starts.push(option);
        } else if (
            label.includes(key) ||
            (option.aliases ?? []).some((a) => labelKey(a).includes(key))
        ) {
            contains.push(option);
        }
    }

    return [...starts, ...contains].slice(0, limit);
}

// ---------------------------------------------------------------- ranges and fill

export type Position = { r: number; c: number };
export type Range = { r1: number; c1: number; r2: number; c2: number };

/** The rectangle between two corners, whichever way it was dragged. */
export const rangeOf = (a: Position, b: Position): Range => ({
    r1: Math.min(a.r, b.r),
    c1: Math.min(a.c, b.c),
    r2: Math.max(a.r, b.r),
    c2: Math.max(a.c, b.c),
});

export const clamp = (n: number, low: number, high: number): number =>
    Math.max(low, Math.min(high, n));

/**
 * Ctrl+D: the top cell of each column of the range copied down it. A selection of one row copies the cell above it
 * (as Excel does). Returns the cells to set, not the cells that already hold the value.
 */
export function planFillDown(
    range: Range,
    valueAt: (r: number, c: number) => CellValue,
): { r: number; c: number; value: CellValue }[] {
    const out: { r: number; c: number; value: CellValue }[] = [];
    const single = range.r1 === range.r2;
    const sourceRow = single ? range.r1 - 1 : range.r1;

    if (sourceRow < 0) {
        return out;
    }

    for (let c = range.c1; c <= range.c2; c++) {
        const value = valueAt(sourceRow, c);

        for (let r = single ? range.r1 : range.r1 + 1; r <= range.r2; r++) {
            if (!sameValue(valueAt(r, c), value)) {
                out.push({ r, c, value });
            }
        }
    }

    return out;
}

/**
 * Where a pasted block lands: from the range's top-left cell, clipped to the grid. One pasted cell over a bigger
 * selection fills the whole selection (as Excel does).
 */
export function pasteTargets(
    block: string[][],
    range: Range,
    rows: number,
    cols: number,
): { r: number; c: number; text: string }[] {
    const out: { r: number; c: number; text: string }[] = [];

    if (block.length === 0) {
        return out;
    }

    if (block.length === 1 && block[0].length === 1) {
        for (let r = range.r1; r <= range.r2; r++) {
            for (let c = range.c1; c <= range.c2; c++) {
                out.push({ r, c, text: block[0][0] });
            }
        }

        return out;
    }

    block.forEach((line, dr) =>
        line.forEach((text, dc) => {
            const r = range.r1 + dr;
            const c = range.c1 + dc;

            if (r < rows && c < cols) {
                out.push({ r, c, text });
            }
        }),
    );

    return out;
}
