import { describe, expect, it } from 'vitest';
import {
    GRID,
    arrange,
    boundsOf,
    freeSpot,
    nudged,
    placementsAfterMove,
    savedBefore,
    snap,
    snapPos,
    withPlacements,
} from '@/lib/org-arrange';
import type { Pos } from '@/lib/org-arrange';
import { CARD_H, CARD_W, layoutNodes } from '@/lib/org-layout';
import type { Layout } from '@/lib/org-layout';
import { positionsBody } from '@/lib/org-lines';
import type { OrgNode } from '@/lib/org-tree';

const person = (
    id: number,
    manager: number | null = null,
    extra: Partial<OrgNode> = {},
): OrgNode => ({
    id,
    name: `Person ${id}`,
    code: `E${id}`,
    designation: null,
    department: null,
    photo_url: null,
    manager_id: manager,
    second_manager_id: null,
    ...extra,
});

const at = (layout: Pick<Layout, 'cards'>, id: number): Pos => {
    const c = layout.cards.find((card) => card.id === id);

    if (!c) {
        throw new Error(`no card ${id}`);
    }

    return { x: c.x, y: c.y };
};

const overlap = (a: Pos, b: Pos) =>
    a.x < b.x + CARD_W &&
    b.x < a.x + CARD_W &&
    a.y < b.y + CARD_H &&
    b.y < a.y + CARD_H;

// Boss 1 with reports 2 and 3; 3 has report 4.
const company = [person(1), person(2, 1), person(3, 1), person(4, 3)];

describe('snapping', () => {
    it('rounds to the nearest grid line', () => {
        expect(GRID).toBe(16);
        expect(snap(7)).toBe(0);
        expect(snap(8)).toBe(16);
        expect(snap(-9)).toBe(-16);
        expect(snap(100, 10)).toBe(100);
        expect(snapPos({ x: 23, y: 41 })).toEqual({ x: 16, y: 48 });
    });
});

describe('arrange', () => {
    it('is the automatic layout when nothing is saved', () => {
        const layout = layoutNodes(company);
        const result = arrange(layout, new Map());

        expect(result.arranged).toBe(false);
        expect(result.cards).toBe(layout.cards);
        expect(result.edges).toBe(layout.edges);
    });

    it('keeps every saved card exactly where it was put', () => {
        const layout = layoutNodes(company);
        const saved = new Map<number, Pos>([
            [1, { x: 800, y: -96 }],
            [2, { x: -320, y: 640 }],
        ]);
        const result = arrange(layout, saved);

        expect(result.arranged).toBe(true);
        expect(at(result, 1)).toEqual({ x: 800, y: -96 });
        expect(at(result, 2)).toEqual({ x: -320, y: 640 });
        expect(result.cards.map((c) => c.id)).toEqual(
            layout.cards.map((c) => c.id),
        );
    });

    it('places people without a saved spot where the tree has them relative to their manager', () => {
        const layout = layoutNodes(company);
        const auto1 = at(layout, 1);
        const auto3 = at(layout, 3);
        const auto4 = at(layout, 4);
        const result = arrange(
            layout,
            new Map([[1, { x: auto1.x + 2000, y: auto1.y + 400 }]]),
        );

        // 3 has no spot: it follows 1; 4 follows 3.
        expect(at(result, 3)).toEqual({
            x: auto3.x + 2000,
            y: auto3.y + 400,
        });
        expect(at(result, 4)).toEqual({
            x: auto4.x + 2000,
            y: auto4.y + 400,
        });
    });

    it('puts a new joiner near their manager and never on top of a placed card', () => {
        const before = layoutNodes(company);
        // Everyone was arranged; then person 5 joins under 2.
        const saved = new Map(
            before.cards.map((c) => [c.id, { x: c.x, y: c.y }]),
        );
        const after = layoutNodes([...company, person(5, 2)]);
        const result = arrange(after, saved);

        for (const c of before.cards) {
            expect(at(result, c.id)).toEqual(saved.get(c.id));
        }

        const joiner = at(result, 5);
        const boss = at(result, 2);

        for (const c of result.cards) {
            if (c.id !== 5) {
                expect(overlap(joiner, c)).toBe(false);
            }
        }

        // Within a few card widths of the manager, and not above them.
        expect(Math.abs(joiner.x - boss.x)).toBeLessThan(CARD_W * 3);
        expect(joiner.y).toBeGreaterThanOrEqual(boss.y);
    });

    it('does not move placed cards when a reporting line changes', () => {
        const layout = layoutNodes(company);
        const saved = new Map(
            layout.cards.map((c) => [c.id, { x: c.x, y: c.y }]),
        );
        // 4 now reports to 2 instead of 3.
        const changed = layoutNodes([
            person(1),
            person(2, 1),
            person(3, 1),
            person(4, 2),
        ]);
        const result = arrange(changed, saved);

        for (const [id, p] of saved) {
            expect(at(result, id)).toEqual(p);
        }

        expect(result.edges).toContainEqual(
            expect.objectContaining({ source: 2, target: 4 }),
        );
    });

    it('keeps the tidy line shapes while cards sit as the tree had them, and curves the moved ones', () => {
        // Six loose reports stack in a column under 1 (hang lines).
        const big = [
            person(1),
            ...[2, 3, 4, 5, 6, 7].map((id) => person(id, 1)),
        ];
        const layout = layoutNodes(big);
        expect(layout.edges.every((e) => e.kind === 'hang')).toBe(true);

        const saved = new Map(
            layout.cards.map((c) => [c.id, { x: c.x, y: c.y }]),
        );
        saved.set(7, { x: 2000, y: 2000 });
        const result = arrange(layout, saved);

        expect(result.edges.find((e) => e.target === 2)?.kind).toBe('hang');
        expect(result.edges.find((e) => e.target === 7)?.kind).toBe('tree');
    });

    it('measures the arranged cards', () => {
        expect(
            boundsOf([
                { x: -100, y: 50 },
                { x: 300, y: -20 },
            ]),
        ).toEqual({
            x: -100,
            y: -20,
            width: 400 + CARD_W,
            height: 70 + CARD_H,
        });
        expect(boundsOf([])).toEqual({ x: 0, y: 0, width: 0, height: 0 });
    });
});

describe('freeSpot', () => {
    it('keeps a free spot and moves off a taken one', () => {
        expect(freeSpot({ x: 0, y: 0 }, [])).toEqual({ x: 0, y: 0 });

        const taken = [{ x: 0, y: 0 }];
        const spot = freeSpot({ x: 10, y: 10 }, taken);
        expect(overlap(spot, taken[0])).toBe(false);
        // Below or beside first, not above.
        expect(spot.y).toBeGreaterThanOrEqual(10);
    });
});

describe('saving moves', () => {
    const cards = [
        { id: 1, x: 0, y: 0 },
        { id: 2, x: 300, y: 200 },
        { id: 3, x: 600, y: 200 },
    ];

    it('saves the moved cards snapped and pins the others that had no spot', () => {
        const saved = new Map<number, Pos>([[3, { x: 600, y: 200 }]]);
        const out = placementsAfterMove(
            cards,
            saved,
            new Map([[2, { x: 333, y: 405 }]]),
        );

        expect(out).toEqual(
            new Map([
                [1, { x: 0, y: 0 }],
                [2, { x: 336, y: 400 }],
            ]),
        );
    });

    it('nudges the selected cards by a step', () => {
        expect(nudged(cards, new Set([1, 3]), GRID, 0)).toEqual(
            new Map([
                [1, { x: 16, y: 0 }],
                [3, { x: 624, y: 208 }],
            ]),
        );
    });

    it('remembers what undo puts back and applies changes without touching the input', () => {
        const saved = new Map<number, Pos>([[1, { x: 0, y: 0 }]]);
        const before = savedBefore(saved, [1, 2]);
        expect(before).toEqual(
            new Map([
                [1, { x: 0, y: 0 }],
                [2, null],
            ]),
        );

        const next = withPlacements(
            saved,
            new Map([
                [1, { x: 32, y: 32 }],
                [2, { x: 64, y: 64 }],
            ]),
        );
        expect(next.get(1)).toEqual({ x: 32, y: 32 });
        expect(saved.get(1)).toEqual({ x: 0, y: 0 });

        const undone = withPlacements(next, before);
        expect(undone).toEqual(saved);
    });

    it('sends null for a removed spot', () => {
        expect(
            positionsBody(
                new Map<number, Pos | null>([
                    [4, { x: 10.4, y: -3 }],
                    [5, null],
                ]),
            ),
        ).toEqual({
            positions: [
                { id: 4, x: 10, y: -3 },
                { id: 5, x: null, y: null },
            ],
        });
    });
});
