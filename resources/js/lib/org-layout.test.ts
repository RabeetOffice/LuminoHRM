import { describe, expect, it } from 'vitest';
import {
    CARD_H,
    CARD_W,
    INDENT,
    MIN_OPEN_ZOOM,
    applyLine,
    departmentsOf,
    keepPeople,
    layoutNodes,
    lineProblem,
    openingView,
    undoFor,
    wouldLoop,
} from '@/lib/org-layout';
import type { Layout } from '@/lib/org-layout';
import type { OrgNode } from '@/lib/org-tree';

function person(
    id: number,
    manager_id: number | null = null,
    extra: Partial<OrgNode> = {},
): OrgNode {
    return {
        id,
        name: `Person ${String(id).padStart(3, '0')}`,
        code: `E${id}`,
        designation: null,
        department: null,
        photo_url: null,
        manager_id,
        ...extra,
    };
}

const pos = (layout: Layout, id: number) =>
    layout.cards.find((c) => c.id === id)!;

/** No two cards share any area. */
function overlaps(layout: Layout): boolean {
    for (const a of layout.cards) {
        for (const b of layout.cards) {
            if (
                a.id < b.id &&
                a.x < b.x + CARD_W &&
                b.x < a.x + CARD_W &&
                a.y < b.y + CARD_H &&
                b.y < a.y + CARD_H
            ) {
                return true;
            }
        }
    }

    return false;
}

describe('layoutNodes', () => {
    it('centres a manager over a short row of reports', () => {
        const l = layoutNodes([person(1), person(2, 1), person(3, 1)]);
        const [a, b, c] = [1, 2, 3].map((id) => pos(l, id));

        expect(b.y).toBe(c.y);
        expect(b.y).toBeGreaterThan(a.y);
        expect(a.x + CARD_W / 2).toBeCloseTo((b.x + c.x + CARD_W) / 2);
        expect(l.edges.every((e) => e.kind === 'tree')).toBe(true);
        expect(overlaps(l)).toBe(false);
    });

    it('stacks more than four reports in one indented column', () => {
        const nodes = [person(1)];

        for (let id = 2; id <= 9; id++) {
            nodes.push(person(id, 1));
        }

        const l = layoutNodes(nodes);
        const xs = new Set(l.cards.filter((c) => c.id !== 1).map((c) => c.x));

        expect(xs.size).toBe(1);
        expect(pos(l, 2).x).toBe(pos(l, 1).x + INDENT);
        expect(l.edges.every((e) => e.kind === 'hang')).toBe(true);
        // One card wide, not eight.
        expect(l.width).toBeLessThan(CARD_W * 2);
        expect(overlaps(l)).toBe(false);
    });

    it('keeps departments side by side under the top person and stacks their reports', () => {
        const nodes = [person(1)];
        let id = 2;

        for (let head = 0; head < 5; head++) {
            const headId = id++;
            nodes.push(person(headId, 1));

            for (let r = 0; r < 6; r++) {
                nodes.push(person(id++, headId));
            }
        }

        const l = layoutNodes(nodes);
        const heads = [2, 9, 16, 23, 30].map((h) => pos(l, h));

        expect(new Set(heads.map((h) => h.y)).size).toBe(1);
        expect(overlaps(l)).toBe(false);
        // 36 people: about one row of five columns, far from 36 cards across.
        expect(l.width).toBeLessThan(CARD_W * 7);
    });

    it('puts people with no manager and no reports in one labelled group under the trees', () => {
        const l = layoutNodes([
            person(1),
            person(2, 1),
            person(3),
            person(4),
            person(5),
        ]);

        expect(l.box?.label).toBe('No manager yet');
        expect(l.box?.count).toBe(3);
        expect(pos(l, 3).y).toBeGreaterThan(pos(l, 2).y);
        expect(l.edges).toHaveLength(1);
        expect(overlaps(l)).toBe(false);
    });

    it('draws loose people as plain trees when asked not to group them', () => {
        const l = layoutNodes([person(1), person(2)], new Set(), false);

        expect(l.box).toBeNull();
        expect(pos(l, 1).y).toBe(pos(l, 2).y);
    });

    it('hides the reports of a collapsed person', () => {
        const l = layoutNodes(
            [person(1), person(2, 1), person(3, 2)],
            new Set([2]),
        );

        expect(l.cards.map((c) => c.id).sort((a, b) => a - b)).toEqual([1, 2]);
    });
});

describe('openingView', () => {
    it('fits a small chart and centres it', () => {
        const v = openingView(
            { width: 600, height: 300, rootCentres: [300] },
            1200,
            700,
        );

        expect(v.zoom).toBe(1);
        expect(v.x).toBe(300);
    });

    it('never goes below the minimum zoom and keeps the top in view', () => {
        const v = openingView(
            { width: 6000, height: 800, rootCentres: [1000] },
            1200,
            700,
        );

        expect(v.zoom).toBe(MIN_OPEN_ZOOM);
        expect(v.y).toBe(32);
        expect(v.x + 1000 * v.zoom).toBeCloseTo(600);
    });
});

describe('keepPeople', () => {
    it('hangs a person under the nearest kept person above them', () => {
        const nodes = [
            person(1, null, { department: 'A' }),
            person(2, 1, { department: 'B' }),
            person(3, 2, { department: 'A' }),
            person(4, 2, { department: 'B', second_manager_id: 1 }),
        ];
        const a = keepPeople(nodes, (n) => n.department === 'A');

        expect(a.map((n) => [n.id, n.manager_id])).toEqual([
            [1, null],
            [3, 1],
        ]);

        const b = keepPeople(nodes, (n) => n.department === 'B');

        expect(b.map((n) => [n.id, n.manager_id])).toEqual([
            [2, null],
            [4, 2],
        ]);
        expect(b[1].second_manager_id).toBeNull();
    });

    it('survives a loop in the data', () => {
        const nodes = [person(1, 2), person(2, 1), person(3, 1)];

        expect(() => keepPeople(nodes, (n) => n.id === 3)).not.toThrow();
    });
});

describe('loops and line problems', () => {
    const nodes = [
        person(1),
        person(2, 1),
        person(3, 2),
        person(4, 1, { second_manager_id: 3 }),
    ];

    it('finds a loop through either manager', () => {
        expect(wouldLoop(nodes, 1, 3)).toBe(true);
        expect(wouldLoop(nodes, 1, 4)).toBe(true);
        expect(wouldLoop(nodes, 3, 3)).toBe(true);
        expect(wouldLoop(nodes, 3, 1)).toBe(false);
        expect(wouldLoop(nodes, 2, 4)).toBe(true); // 4 is below 3, below 2
        expect(wouldLoop(nodes, 4, 2)).toBe(false);
    });

    it('explains why a line is refused', () => {
        expect(lineProblem(nodes, 3, 3, false)).toMatch(/themselves/);
        expect(lineProblem(nodes, 1, 3, false)).toMatch(/loop/);
        expect(lineProblem(nodes, 1, 2, true)).toMatch(/reports to first|loop/);
        expect(lineProblem(nodes, 2, 3, true)).toMatch(/loop/);
        expect(lineProblem(nodes, 3, 1, false)).toBeNull();
        expect(lineProblem(nodes, 4, 2, true)).toBeNull();
        expect(lineProblem(nodes, 2, 1, true)).toMatch(/already/);
    });

    it('clears the second manager with the first, without changing the input', () => {
        const next = applyLine(nodes, 4, { manager_id: null });

        expect(next.find((n) => n.id === 4)).toMatchObject({
            manager_id: null,
            second_manager_id: null,
        });
        expect(nodes[3].manager_id).toBe(1);
        expect(
            applyLine(nodes, 3, { second_manager_id: 1 })[2].second_manager_id,
        ).toBe(1);
    });
});

describe('undoFor', () => {
    const p = (manager_id: number | null, second_manager_id: number | null) =>
        person(9, manager_id, { second_manager_id });

    it('sends back only the line the change touched', () => {
        // Adding a second manager: the first manager (drawn, maybe a stand-in for a hidden one) is never sent.
        expect(undoFor(p(2, null), { second_manager_id: 5 })).toEqual({
            second_manager_id: null,
        });
        // Moving the first manager leaves a second manager the chart does not show alone.
        expect(undoFor(p(2, null), { manager_id: 3 })).toEqual({
            manager_id: 2,
        });
    });

    it('restores the second manager too when the change cleared the first', () => {
        expect(undoFor(p(2, 4), { manager_id: null })).toEqual({
            manager_id: 2,
            second_manager_id: 4,
        });
        expect(undoFor(p(2, null), { manager_id: null })).toEqual({
            manager_id: 2,
        });
    });
});

describe('departmentsOf', () => {
    it('lists each department once, sorted', () => {
        expect(
            departmentsOf([
                person(1, null, { department: 'Sales' }),
                person(2, null, { department: 'HR' }),
                person(3, null, { department: 'Sales' }),
                person(4),
            ]),
        ).toEqual(['HR', 'Sales']);
    });
});
