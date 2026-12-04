import { describe, expect, it } from 'vitest';
import {
    applyChanges,
    countEdits,
    filterOptions,
    matchOption,
    parseClipboard,
    pasteTargets,
    planFillDown,
    pushUndo,
    rangeOf,
    toClipboard,
    undoLast,
} from '@/lib/sheet-grid';
import type { Change, Edits, Primitive } from '@/lib/sheet-grid';

const stored =
    (data: Record<string, Primitive>) =>
    (id: number, field: string): Primitive =>
        data[`${id}:${field}`] ?? null;

describe('parseClipboard', () => {
    it('reads rows and cells as Excel copies them', () => {
        expect(parseClipboard('a\tb\r\nc\td\r\n')).toEqual([
            ['a', 'b'],
            ['c', 'd'],
        ]);
    });

    it('keeps a single cell and empty cells', () => {
        expect(parseClipboard('x')).toEqual([['x']]);
        expect(parseClipboard('a\t\tc')).toEqual([['a', '', 'c']]);
        expect(parseClipboard('a\t')).toEqual([['a', '']]);
        expect(parseClipboard('')).toEqual([]);
    });

    it('reads quoted cells with tabs, line breaks and doubled quotes', () => {
        expect(parseClipboard('"line one\nline two"\t"say ""hi"""\nz')).toEqual(
            [['line one\nline two', 'say "hi"'], ['z']],
        );
    });

    it('round-trips through toClipboard', () => {
        const rows = [
            ['plain', 'with\ttab'],
            ['with "quote"', 'multi\nline'],
        ];

        expect(parseClipboard(toClipboard(rows))).toEqual(rows);
    });
});

describe('matchOption', () => {
    const options = [
        {
            value: 1,
            label: 'Sara Khan (LUM-001)',
            aliases: ['LUM-001', 'Sara Khan'],
        },
        { value: 2, label: 'Full time', aliases: ['full_time'] },
        { value: 3, label: 'Sara Khan (LUM-002)', aliases: ['LUM-002'] },
    ];

    it('matches the visible label in any case, ignoring extra spaces', () => {
        expect(matchOption(options, '  full   TIME ')?.value).toBe(2);
        expect(matchOption(options, 'sara khan (lum-001)')?.value).toBe(1);
    });

    it('matches an alias only when it names one option', () => {
        expect(matchOption(options, 'lum-002')?.value).toBe(3);
        expect(matchOption(options, 'full_time')?.value).toBe(2);
        expect(
            matchOption(
                [...options, { value: 4, label: 'x', aliases: ['full_time'] }],
                'full_time',
            ),
        ).toBeNull(); // two options claim it
    });

    it('returns null for an unknown or empty label', () => {
        expect(matchOption(options, 'Part time')).toBeNull();
        expect(matchOption(options, '   ')).toBeNull();
    });
});

describe('filterOptions', () => {
    const options = [
        { value: 1, label: 'Senior Developer' },
        { value: 2, label: 'Developer' },
        { value: 3, label: 'Designer' },
    ];

    it('lists labels starting with the text before those containing it', () => {
        expect(filterOptions(options, 'dev').map((o) => o.value)).toEqual([
            2, 1,
        ]);
    });

    it('lists everything for an empty query, up to the limit', () => {
        expect(filterOptions(options, '', 2)).toHaveLength(2);
    });
});

describe('planFillDown', () => {
    const grid = [
        ['a', 'x'],
        ['b', 'y'],
        ['c', 'x'],
    ];
    const valueAt = (r: number, c: number) => grid[r][c];

    it('copies the top cell of every column down the range', () => {
        expect(
            planFillDown(rangeOf({ r: 0, c: 0 }, { r: 2, c: 1 }), valueAt),
        ).toEqual([
            { r: 1, c: 0, value: 'a' },
            { r: 2, c: 0, value: 'a' },
            { r: 1, c: 1, value: 'x' },
        ]);
    });

    it('copies the cell above when one row is selected', () => {
        expect(
            planFillDown(rangeOf({ r: 1, c: 0 }, { r: 1, c: 0 }), valueAt),
        ).toEqual([{ r: 1, c: 0, value: 'a' }]);
    });

    it('does nothing on the first row alone', () => {
        expect(
            planFillDown(rangeOf({ r: 0, c: 0 }, { r: 0, c: 1 }), valueAt),
        ).toEqual([]);
    });
});

describe('pasteTargets', () => {
    const range = rangeOf({ r: 1, c: 1 }, { r: 1, c: 1 });

    it('lands a block from the top-left cell and clips it to the grid', () => {
        const block = [
            ['a', 'b'],
            ['c', 'd'],
        ];

        expect(pasteTargets(block, range, 3, 2)).toEqual([
            { r: 1, c: 1, text: 'a' },
            { r: 2, c: 1, text: 'c' },
        ]);
    });

    it('fills a whole selection with one pasted cell', () => {
        const selection = rangeOf({ r: 0, c: 0 }, { r: 1, c: 1 });

        expect(pasteTargets([['z']], selection, 5, 5)).toHaveLength(4);
    });
});

describe('edits and undo', () => {
    const original = stored({ '1:phone': '111', '2:phone': '222' });
    const change = (id: number, next: string, prev: Primitive): Change => ({
        id,
        field: 'phone',
        prev,
        next,
    });

    it('records a changed cell and counts it', () => {
        const edits = applyChanges({}, original, [
            change(1, '999', '111'),
            change(2, '888', '222'),
        ]);

        expect(edits).toEqual({ 1: { phone: '999' }, 2: { phone: '888' } });
        expect(countEdits(edits)).toEqual({ cells: 2, people: 2 });
    });

    it('drops the edit when the value goes back to the stored one', () => {
        const edits = applyChanges({ 1: { phone: '999' } }, original, [
            change(1, '111', '999'),
        ]);

        expect(edits).toEqual({});
    });

    it('undoes the last action as a whole, newest first', () => {
        let edits: Edits = {};
        let stack = pushUndo([], [change(1, '999', '111')]);
        edits = applyChanges(edits, original, [change(1, '999', '111')]);

        const second = [change(1, '555', '999'), change(2, '444', '222')];
        stack = pushUndo(stack, second);
        edits = applyChanges(edits, original, second);

        const first = undoLast(stack, edits, original);

        expect(first?.edits).toEqual({ 1: { phone: '999' } });
        expect(first?.stack).toHaveLength(1);

        const again = undoLast(first!.stack, first!.edits, original);

        expect(again?.edits).toEqual({});
        expect(undoLast(again!.stack, again!.edits, original)).toBeNull();
    });

    it('does not stack an action that changed nothing, and keeps a limit', () => {
        expect(pushUndo([], [change(1, '111', '111')])).toEqual([]);

        let stack = pushUndo([], [change(1, 'a', 'b')], 2);
        stack = pushUndo(stack, [change(1, 'c', 'a')], 2);
        stack = pushUndo(stack, [change(1, 'd', 'c')], 2);

        expect(stack).toHaveLength(2);
    });

    it('restores an invalid pasted value too', () => {
        const edits = applyChanges({}, original, [
            { id: 1, field: 'phone', prev: '111', next: { invalid: 'bad' } },
        ]);

        expect(edits).toEqual({ 1: { phone: { invalid: 'bad' } } });

        const undone = undoLast(
            [
                [
                    {
                        id: 1,
                        field: 'phone',
                        prev: '111',
                        next: { invalid: 'bad' },
                    },
                ],
            ],
            edits,
            original,
        );

        expect(undone?.edits).toEqual({});
    });
});
