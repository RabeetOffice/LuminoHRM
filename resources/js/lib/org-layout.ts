/**
 * Where every card of the organization chart goes. Pure functions, no DOM.
 *
 * The layout is a compact top-down tree: a manager sits centred over a row of their reports, and the people below
 * stay narrow because any manager with more than STACK_AT reports (and everyone under a stacked manager) hangs their
 * reports in an indented column instead of one long row. People at the top with no manager and no reports are not
 * scattered as roots: they sit together in a labelled "No manager yet" box under the trees.
 *
 * Coordinates are the top-left corner of a card in canvas pixels. Edges come in three shapes (see `LayoutEdge`).
 */
import { buildTree } from '@/lib/org-tree';
import type { OrgNode, OrgTreeNode } from '@/lib/org-tree';

export const CARD_W = 264;
export const CARD_H = 92;
/** Horizontal gap between neighbouring branches in a row. */
export const H_GAP = 32;
/** Vertical gap between a manager and a row of reports. */
export const V_GAP = 64;
/** Vertical gap between cards in a column. */
export const COL_GAP = 24;
/** A manager with more reports than this stacks them in a column. */
export const STACK_AT = 4;
/** How far a column's cards are pushed right of the line they hang from. */
export const INDENT = 44;
/** The vertical line of a column runs this far inside its manager's left edge (INDENT / 2). */
export const TRUNK = INDENT / 2;
/** The most cards in one column of loose leaf reports (more start a new column). */
export const COLUMN_MAX = 6;
/** Room around the "No manager yet" cards, and the height of its title. */
export const BOX_PAD = 20;
export const BOX_TITLE = 40;
/** The gap between the trees and the "No manager yet" box. */
export const BOX_GAP = 72;

export type LayoutCard = { id: number; x: number; y: number };

/**
 * `tree`: the usual curve, manager's bottom to the report's top.
 * `hang`: down the manager's column line, then right into the report's left side.
 * `stack`: down from the manager, along a bus, then down a column line and into the left side (a loose group of leaves).
 */
export type LayoutEdge = {
    source: number;
    target: number;
    kind: 'tree' | 'hang' | 'stack';
};

export type LayoutBox = {
    label: string;
    count: number;
    x: number;
    y: number;
    width: number;
    height: number;
};

export type Layout = {
    cards: LayoutCard[];
    edges: LayoutEdge[];
    /** The "No manager yet" box, or null. */
    box: LayoutBox | null;
    width: number;
    height: number;
    /** Where each top person's card is centred (for the opening view). */
    rootCentres: number[];
};

type Block = {
    w: number;
    h: number;
    cards: LayoutCard[];
    edges: LayoutEdge[];
    /** The x of the top card's centre inside the block. */
    ax: number;
};

const hasKids = (n: OrgTreeNode, collapsed: ReadonlySet<number>): boolean =>
    n.children.length > 0 && !collapsed.has(n.id);

/** Reports with their own reports first (the structure reads first), the loose people after; each group keeps its order. */
function ordered(kids: OrgTreeNode[]): OrgTreeNode[] {
    return [
        ...kids.filter((k) => k.children.length > 0),
        ...kids.filter((k) => k.children.length === 0),
    ];
}

function shift(
    block: Block,
    dx: number,
    dy: number,
    into: { cards: LayoutCard[]; edges: LayoutEdge[] },
): void {
    for (const c of block.cards) {
        into.cards.push({ id: c.id, x: c.x + dx, y: c.y + dy });
    }

    into.edges.push(...block.edges);
}

/** One person and, unless collapsed, everything below. `hang` is passed down: under a column everyone hangs. */
function place(
    node: OrgTreeNode,
    hang: boolean,
    collapsed: ReadonlySet<number>,
    top: boolean,
): Block {
    if (!hasKids(node, collapsed)) {
        return {
            w: CARD_W,
            h: CARD_H,
            cards: [{ id: node.id, x: 0, y: 0 }],
            edges: [],
            ax: CARD_W / 2,
        };
    }

    const kids = ordered(node.children);
    const wide = kids.length > STACK_AT;
    const branches = kids.filter((k) => hasKids(k, collapsed));
    // The first level under a top person keeps its departments side by side; only their loose people stack.
    const spread = top && !hang && wide && branches.length >= 2;

    if (hang || (wide && !spread)) {
        const out = {
            cards: [{ id: node.id, x: 0, y: 0 }] as LayoutCard[],
            edges: [] as LayoutEdge[],
        };
        let y = CARD_H + COL_GAP;
        let w = CARD_W;

        for (const kid of kids) {
            const b = place(kid, true, collapsed, false);
            shift(b, INDENT, y, out);
            out.edges.push({ source: node.id, target: kid.id, kind: 'hang' });
            y += b.h + COL_GAP;
            w = Math.max(w, INDENT + b.w);
        }

        return { w, h: y - COL_GAP, ax: CARD_W / 2, ...out };
    }

    // A row of blocks, one per report. Loose leaves beyond STACK_AT join as one column block (spread only).
    const blocks: Array<{ block: Block; stackOf?: number[] }> = [];
    const leaves = kids.filter((k) => !hasKids(k, collapsed));

    if (spread && leaves.length > STACK_AT) {
        for (const k of branches) {
            blocks.push({ block: place(k, false, collapsed, false) });
        }

        blocks.push({
            block: columns(leaves),
            stackOf: leaves.map((l) => l.id),
        });
    } else {
        for (const k of kids) {
            blocks.push({ block: place(k, false, collapsed, false) });
        }
    }

    const out = { cards: [] as LayoutCard[], edges: [] as LayoutEdge[] };
    const offsets: number[] = [];
    let x = 0;

    for (const { block } of blocks) {
        offsets.push(x);
        shift(block, x, CARD_H + V_GAP, out);
        x += block.w + H_GAP;
    }

    const total = x - H_GAP;
    // Centred over the branches; a column of loose people hangs off the side of that span.
    const anchors = blocks
        .map((b, i) => (b.stackOf ? null : offsets[i] + b.block.ax))
        .filter((a): a is number => a !== null);
    const centre = (anchors[0] + anchors[anchors.length - 1]) / 2;

    for (const { block, stackOf } of blocks) {
        if (stackOf) {
            for (const id of stackOf) {
                out.edges.push({ source: node.id, target: id, kind: 'stack' });
            }
        } else {
            const target = block.cards[0].id;
            out.edges.push({ source: node.id, target, kind: 'tree' });
        }
    }

    return {
        w: Math.max(total, CARD_W),
        h: CARD_H + V_GAP + Math.max(...blocks.map((b) => b.block.h)),
        cards: [{ id: node.id, x: centre - CARD_W / 2, y: 0 }, ...out.cards],
        edges: out.edges,
        ax: centre,
    };
}

/** Loose people with no reports of their own: columns of COLUMN_MAX cards, each hung from its own line. */
function columns(people: OrgTreeNode[]): Block {
    const cards: LayoutCard[] = [];
    const per = COLUMN_MAX;
    const colWidth = INDENT + CARD_W;

    people.forEach((p, i) => {
        const col = Math.floor(i / per);
        const row = i % per;
        cards.push({
            id: p.id,
            x: col * (colWidth + H_GAP) + INDENT,
            y: row * (CARD_H + COL_GAP),
        });
    });

    const cols = Math.ceil(people.length / per);

    return {
        w: cols * colWidth + (cols - 1) * H_GAP,
        h: Math.min(people.length, per) * (CARD_H + COL_GAP) - COL_GAP,
        cards,
        edges: [],
        // The group's bus starts over the left line.
        ax: TRUNK,
    };
}

/**
 * The whole chart. `collapsed` holds the people whose reports are hidden. Roots with reports are drawn as trees side by
 * side; roots without any go to the "No manager yet" box (unless `groupLoose` is false, as when one department is shown).
 */
export function layoutChart(
    roots: OrgTreeNode[],
    collapsed: ReadonlySet<number> = new Set(),
    groupLoose = true,
): Layout {
    const trees = roots.filter((r) => r.children.length > 0 || !groupLoose);
    const loose = groupLoose
        ? roots.filter((r) => r.children.length === 0)
        : [];

    const out = { cards: [] as LayoutCard[], edges: [] as LayoutEdge[] };
    const rootCentres: number[] = [];
    let x = 0;
    let height = 0;

    for (const root of trees) {
        const b = place(root, false, collapsed, true);
        shift(b, x, 0, out);
        rootCentres.push(x + b.ax);
        x += b.w + H_GAP * 2;
        height = Math.max(height, b.h);
    }

    let width = trees.length > 0 ? x - H_GAP * 2 : 0;
    let box: LayoutBox | null = null;

    if (loose.length > 0) {
        const colWidth = CARD_W + H_GAP;
        const cols = Math.max(
            2,
            Math.min(6, Math.floor((width + H_GAP) / colWidth)),
            Math.min(loose.length, 2),
        );
        const used = Math.min(cols, loose.length);
        const rows = Math.ceil(loose.length / cols);
        const innerW = used * CARD_W + (used - 1) * H_GAP;
        const innerH = rows * CARD_H + (rows - 1) * COL_GAP;
        const top = trees.length > 0 ? height + BOX_GAP : 0;

        loose.forEach((p, i) => {
            out.cards.push({
                id: p.id,
                x: BOX_PAD + (i % cols) * colWidth,
                y:
                    top +
                    BOX_TITLE +
                    BOX_PAD +
                    Math.floor(i / cols) * (CARD_H + COL_GAP),
            });
        });

        box = {
            label: 'No manager yet',
            count: loose.length,
            x: 0,
            y: top,
            width: innerW + BOX_PAD * 2,
            height: BOX_TITLE + BOX_PAD * 2 + innerH,
        };
        width = Math.max(width, box.width);
        height = top + box.height;

        if (trees.length === 0) {
            rootCentres.push(box.width / 2);
        }
    }

    return { ...out, box, width, height, rootCentres };
}

/** The layout of a flat list: builds the tree, then lays it out. */
export function layoutNodes(
    nodes: OrgNode[],
    collapsed: ReadonlySet<number> = new Set(),
    groupLoose = true,
): Layout {
    return layoutChart(buildTree(nodes), collapsed, groupLoose);
}

/** The most the opening view shrinks the chart. Below it the chart opens at this size, focused on the top. */
export const MIN_OPEN_ZOOM = 0.55;
export const MAX_OPEN_ZOOM = 1;

/**
 * The view the chart opens with: fitted to the viewport, never smaller than MIN_OPEN_ZOOM (nor bigger than 100%).
 * When the fit would be smaller than that, the top of the tree is kept in view: centred on the first top person and
 * `margin` from the top edge; otherwise the whole chart is centred.
 */
export function openingView(
    layout: Pick<Layout, 'width' | 'height' | 'rootCentres'>,
    viewportWidth: number,
    viewportHeight: number,
    margin = 32,
): { x: number; y: number; zoom: number } {
    const fit = Math.min(
        (viewportWidth - margin * 2) / Math.max(layout.width, 1),
        (viewportHeight - margin * 2) / Math.max(layout.height, 1),
    );
    const zoom = Math.min(MAX_OPEN_ZOOM, Math.max(MIN_OPEN_ZOOM, fit));

    if (fit >= MIN_OPEN_ZOOM) {
        return {
            zoom,
            x: (viewportWidth - layout.width * zoom) / 2,
            y: Math.max(margin, (viewportHeight - layout.height * zoom) / 2),
        };
    }

    const focus = layout.rootCentres[0] ?? layout.width / 2;

    return { zoom, x: viewportWidth / 2 - focus * zoom, y: margin };
}

/**
 * Keeps only the people for which `keep` is true. Each one's manager becomes the nearest kept person above them (or
 * none), the same rule the server uses for people it hides, so one department reads as its own tree.
 */
export function keepPeople(
    nodes: OrgNode[],
    keep: (n: OrgNode) => boolean,
): OrgNode[] {
    const byId = new Map(nodes.map((n) => [n.id, n]));
    const kept = new Set(nodes.filter(keep).map((n) => n.id));

    const nearest = (start: number | null, self: number): number | null => {
        const seen = new Set<number>([self]);
        let current = start;

        while (current !== null && !seen.has(current)) {
            if (kept.has(current)) {
                return current;
            }

            seen.add(current);
            current = byId.get(current)?.manager_id ?? null;
        }

        return null;
    };

    return nodes
        .filter((n) => kept.has(n.id))
        .map((n) => ({
            ...n,
            manager_id: nearest(n.manager_id, n.id),
            second_manager_id:
                n.second_manager_id != null && kept.has(n.second_manager_id)
                    ? n.second_manager_id
                    : null,
        }));
}

/**
 * Would making `managerId` a manager (first or second) of `personId` put the person above themselves? Walks up from
 * the proposed manager through both managers of each person, like the server's check (App\Support\ManagerLoop).
 */
export function wouldLoop(
    nodes: OrgNode[],
    personId: number,
    managerId: number,
): boolean {
    if (managerId === personId) {
        return true;
    }

    const byId = new Map(nodes.map((n) => [n.id, n]));
    const seen = new Set<number>();
    const stack = [managerId];

    while (stack.length > 0) {
        const id = stack.pop()!;

        if (id === personId) {
            return true;
        }

        if (seen.has(id)) {
            continue;
        }

        seen.add(id);
        const n = byId.get(id);

        for (const up of [n?.manager_id, n?.second_manager_id]) {
            if (up != null) {
                stack.push(up);
            }
        }
    }

    return false;
}

export type LineChange = {
    manager_id?: number | null;
    second_manager_id?: number | null;
};

/**
 * The people after one person's lines change. Clearing the first manager clears the second too (the server does the
 * same: a second manager cannot stand alone). The input is not changed.
 */
export function applyLine(
    nodes: OrgNode[],
    personId: number,
    change: LineChange,
): OrgNode[] {
    return nodes.map((n) => {
        if (n.id !== personId) {
            return n;
        }

        const next = { ...n, ...change };

        if ('manager_id' in change && change.manager_id === null) {
            next.second_manager_id = null;
        }

        return next;
    });
}

/**
 * What undoing `change` on `node` sends back: only the lines the change touched (plus the second manager when the
 * change clears the first, which clears the second too). A line it did not touch is never sent: the chart draws the
 * nearest shown manager, which is not always the stored one, so sending it back would change the record.
 */
export function undoFor(node: OrgNode, change: LineChange): LineChange {
    const before: LineChange = {};

    if ('manager_id' in change) {
        before.manager_id = node.manager_id;

        if (change.manager_id === null && node.second_manager_id != null) {
            before.second_manager_id = node.second_manager_id;
        }
    }

    if ('second_manager_id' in change) {
        before.second_manager_id = node.second_manager_id ?? null;
    }

    return before;
}

/**
 * Why `managerId` cannot be set as the manager (or second manager) of `personId`, in words, or null when it can.
 */
export function lineProblem(
    nodes: OrgNode[],
    personId: number,
    managerId: number,
    second: boolean,
): string | null {
    const name = (id: number) =>
        nodes.find((n) => n.id === id)?.name ?? 'this person';
    const person = nodes.find((n) => n.id === personId);

    if (managerId === personId) {
        return 'A person cannot report to themselves.';
    }

    if (wouldLoop(nodes, personId, managerId)) {
        return `${name(managerId)} already reports to ${name(personId)} (directly or through others), so this would make a loop.`;
    }

    if (second) {
        if (person?.manager_id == null) {
            return `Choose who ${name(personId)} reports to first, then a second manager.`;
        }

        if (person.manager_id === managerId) {
            return `${name(managerId)} is already the manager of ${name(personId)}.`;
        }
    } else if (person?.manager_id === managerId) {
        return `${name(managerId)} is already the manager of ${name(personId)}.`;
    } else if (person?.second_manager_id === managerId) {
        return `${name(managerId)} is already the second manager of ${name(personId)}. Remove that line first.`;
    }

    return null;
}

/** The departments present, sorted, for the filter. */
export function departmentsOf(nodes: OrgNode[]): string[] {
    return [
        ...new Set(
            nodes.map((n) => n.department).filter((d): d is string => !!d),
        ),
    ].sort((a, b) => a.localeCompare(b, 'en', { numeric: true }));
}
