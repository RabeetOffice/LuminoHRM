/**
 * The organization chart's freehand arrangement (Arrange mode). Pure functions, no DOM.
 *
 * The owner can drag cards anywhere; where a card was put is saved on the server (one shared company layout). The
 * automatic tree (org-layout.ts) still decides where everyone else goes:
 * - nothing saved: the automatic tree, unchanged;
 * - some saved: a saved card stays exactly where it was put, whatever happens to the reporting lines. A card with no
 *   saved spot (a new joiner, a branch opened for the first time) keeps its place in the automatic tree relative to
 *   its manager's card, so it turns up under its manager wherever the manager was put, nudged aside when that spot is
 *   taken by another card.
 *
 * Lines keep their tidy automatic shape (`hang`, `stack`) while the two cards they join still sit as the automatic
 * tree had them; once one of them is moved, the line becomes the plain curve from the manager's bottom to the top.
 */
import { CARD_H, CARD_W, COL_GAP, H_GAP } from '@/lib/org-layout';
import type { Layout, LayoutCard, LayoutEdge } from '@/lib/org-layout';

export type Pos = { x: number; y: number };

/** Cards snap to this grid when dropped or nudged. */
export const GRID = 16;

/** How far a line's two cards may drift from the automatic tree before the line becomes a plain curve. */
export const SHAPE_TOLERANCE = GRID * 1.5;

/** The space kept free around a card placed automatically among arranged cards. */
const MARGIN = 12;

export function snap(value: number, grid = GRID): number {
    return Math.round(value / grid) * grid;
}

export function snapPos(p: Pos, grid = GRID): Pos {
    return { x: snap(p.x, grid), y: snap(p.y, grid) };
}

export type Bounds = { x: number; y: number; width: number; height: number };

/** The rectangle around every card (0 x 0 at the origin when there are none). */
export function boundsOf(cards: ReadonlyArray<Pos>): Bounds {
    if (cards.length === 0) {
        return { x: 0, y: 0, width: 0, height: 0 };
    }

    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;

    for (const c of cards) {
        minX = Math.min(minX, c.x);
        minY = Math.min(minY, c.y);
        maxX = Math.max(maxX, c.x + CARD_W);
        maxY = Math.max(maxY, c.y + CARD_H);
    }

    return { x: minX, y: minY, width: maxX - minX, height: maxY - minY };
}

const overlaps = (a: Pos, b: Pos, margin = MARGIN): boolean =>
    a.x < b.x + CARD_W + margin &&
    b.x < a.x + CARD_W + margin &&
    a.y < b.y + CARD_H + margin &&
    b.y < a.y + CARD_H + margin;

/**
 * `wanted` when no card in `taken` is there, otherwise the nearest free spot on a card-sized grid around it (below and
 * to the sides first: under the manager reads best). Gives up after a wide search and returns `wanted`.
 */
export function freeSpot(wanted: Pos, taken: ReadonlyArray<Pos>): Pos {
    const free = (p: Pos) => !taken.some((t) => overlaps(p, t));

    if (free(wanted)) {
        return wanted;
    }

    const stepX = CARD_W + H_GAP;
    const stepY = CARD_H + COL_GAP;

    for (let ring = 1; ring <= 40; ring++) {
        const candidates: Array<Pos & { d: number }> = [];

        for (let i = -ring; i <= ring; i++) {
            for (let j = -ring; j <= ring; j++) {
                if (Math.max(Math.abs(i), Math.abs(j)) !== ring) {
                    continue;
                }

                // Above the wanted spot costs more than below it.
                const d = Math.hypot(i * stepX, j * stepY * (j < 0 ? 2 : 1));
                candidates.push({
                    x: wanted.x + i * stepX,
                    y: wanted.y + j * stepY,
                    d,
                });
            }
        }

        candidates.sort((a, b) => a.d - b.d);
        const hit = candidates.find(free);

        if (hit) {
            return { x: hit.x, y: hit.y };
        }
    }

    return wanted;
}

export type Arranged = {
    cards: LayoutCard[];
    edges: LayoutEdge[];
    /** At least one card on screen sits where it was saved (the automatic "No manager yet" box is not drawn). */
    arranged: boolean;
    bounds: Bounds;
};

/**
 * The cards of `layout` (the automatic tree of the people on screen) moved to their saved spots. A card without one
 * follows its manager's card (see the top of this file). Every card of the layout is returned, in the same order.
 */
export function arrange(
    layout: Pick<Layout, 'cards' | 'edges'>,
    saved: ReadonlyMap<number, Pos>,
): Arranged {
    const arranged = layout.cards.some((c) => saved.has(c.id));

    if (!arranged) {
        return {
            cards: layout.cards,
            edges: layout.edges,
            arranged,
            bounds: boundsOf(layout.cards),
        };
    }

    const auto = new Map(layout.cards.map((c) => [c.id, c]));
    const parent = new Map(layout.edges.map((e) => [e.target, e.source]));
    const final = new Map<number, Pos>();
    const taken: Pos[] = [];

    for (const c of layout.cards) {
        const p = saved.get(c.id);

        if (p) {
            final.set(c.id, { x: p.x, y: p.y });
            taken.push(p);
        }
    }

    const resolving = new Set<number>();

    const place = (id: number): Pos => {
        const done = final.get(id);

        if (done) {
            return done;
        }

        const own = auto.get(id)!;
        const up = parent.get(id);
        let wanted: Pos = { x: own.x, y: own.y };

        // Guarded against a loop in the edges (the layout never makes one).
        if (up !== undefined && auto.has(up) && !resolving.has(up)) {
            resolving.add(id);
            const boss = place(up);
            resolving.delete(id);
            const bossAuto = auto.get(up)!;
            wanted = {
                x: boss.x + (own.x - bossAuto.x),
                y: boss.y + (own.y - bossAuto.y),
            };
        }

        const spot = freeSpot(wanted, taken);
        final.set(id, spot);
        taken.push(spot);

        return spot;
    };

    for (const c of layout.cards) {
        place(c.id);
    }

    const cards = layout.cards.map((c) => ({ id: c.id, ...final.get(c.id)! }));

    const edges = layout.edges.map((e) => {
        if (e.kind === 'tree') {
            return e;
        }

        const [s, t] = [final.get(e.source), final.get(e.target)];
        const [as, at] = [auto.get(e.source), auto.get(e.target)];

        if (!s || !t || !as || !at) {
            return { ...e, kind: 'tree' as const };
        }

        const drift = Math.max(
            Math.abs(t.x - s.x - (at.x - as.x)),
            Math.abs(t.y - s.y - (at.y - as.y)),
        );

        return drift <= SHAPE_TOLERANCE ? e : { ...e, kind: 'tree' as const };
    });

    return { cards, edges, arranged, bounds: boundsOf(cards) };
}

/**
 * What to save after cards were moved: the moved cards (snapped), and every other card on screen that has no saved
 * spot yet at the place it is drawn now. Pinning those too means that once the owner starts arranging, nothing on
 * screen jumps when a reporting line changes later.
 */
export function placementsAfterMove(
    onScreen: ReadonlyArray<LayoutCard>,
    saved: ReadonlyMap<number, Pos>,
    moved: ReadonlyMap<number, Pos>,
): Map<number, Pos> {
    const out = new Map<number, Pos>();

    for (const c of onScreen) {
        const to = moved.get(c.id);

        if (to) {
            out.set(c.id, snapPos(to));
        } else if (!saved.has(c.id)) {
            out.set(c.id, { x: c.x, y: c.y });
        }
    }

    return out;
}

/** The cards `ids` (as drawn now) moved by dx, dy and snapped: the arrow keys. */
export function nudged(
    onScreen: ReadonlyArray<LayoutCard>,
    ids: ReadonlySet<number>,
    dx: number,
    dy: number,
): Map<number, Pos> {
    const out = new Map<number, Pos>();

    for (const c of onScreen) {
        if (ids.has(c.id)) {
            out.set(c.id, snapPos({ x: c.x + dx, y: c.y + dy }));
        }
    }

    return out;
}

/** For undo: each id's saved spot before a change, or null where it had none. */
export function savedBefore(
    saved: ReadonlyMap<number, Pos>,
    ids: Iterable<number>,
): Map<number, Pos | null> {
    const out = new Map<number, Pos | null>();

    for (const id of ids) {
        out.set(id, saved.get(id) ?? null);
    }

    return out;
}

/** The saved layout after `changes` (null removes a saved spot). The input is not changed. */
export function withPlacements(
    saved: ReadonlyMap<number, Pos>,
    changes: ReadonlyMap<number, Pos | null>,
): Map<number, Pos> {
    const next = new Map(saved);

    for (const [id, p] of changes) {
        if (p === null) {
            next.delete(id);
        } else {
            next.set(id, p);
        }
    }

    return next;
}
