import { Head } from '@inertiajs/react';
import {
    MiniMap,
    Panel,
    ReactFlow,
    ReactFlowProvider,
    useReactFlow,
    useViewport,
} from '@xyflow/react';
import type {
    Connection,
    Edge,
    EdgeTypes,
    NodeTypes,
    OnNodeDrag,
    OnNodesChange,
    SelectionDragHandler,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import {
    ChevronsDownUp,
    ChevronsUpDown,
    LocateFixed,
    Maximize,
    Minus,
    Move,
    Network,
    Plus,
    Search,
    Undo2,
    WandSparkles,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import {
    BoxNode,
    ChartContext,
    HangEdge,
    PersonNode,
    SecondEdge,
    StackEdge,
    TreeEdge,
} from '@/components/hrm/org-chart-node';
import type {
    BoxNodeType,
    LineData,
    PersonNodeType,
} from '@/components/hrm/org-chart-node';
import { PageHeader } from '@/components/hrm/page-header';
import { ConfirmDialog } from '@/components/hrm/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    GRID,
    arrange,
    nudged,
    placementsAfterMove,
    savedBefore,
    withPlacements,
} from '@/lib/org-arrange';
import type { Pos } from '@/lib/org-arrange';
import {
    CARD_H,
    CARD_W,
    applyLine,
    departmentsOf,
    keepPeople,
    layoutChart,
    lineProblem,
    openingView,
    undoFor,
} from '@/lib/org-layout';
import type { LineChange } from '@/lib/org-layout';
import { resetPositions, saveLine, savePositions } from '@/lib/org-lines';
import {
    buildTree,
    departmentColour,
    findPath,
    flattenTree,
    matchNodes,
} from '@/lib/org-tree';
import type { OrgNode, OrgTreeNode } from '@/lib/org-tree';
import { cn } from '@/lib/utils';
import { index } from '@/routes/organization-chart';

type Props = {
    /** Everyone the viewer may see (active and probation only), manager_id already pointing at a shown person or null. */
    nodes: OrgNode[];
    /** The shared saved layout: where cards were put in Arrange (people without one are placed automatically). */
    positions: Array<{ id: number; x: number; y: number }>;
    /** May arrange the chart and change reporting lines (the employee edit's permission). Others get a read-only chart. */
    canEdit: boolean;
};

const nodeTypes: NodeTypes = { person: PersonNode, box: BoxNode };
const edgeTypes: EdgeTypes = {
    tree: TreeEdge,
    hang: HangEdge,
    stack: StackEdge,
    second: SecondEdge,
};

const EMPTY = new Set<number>();

/** A big company opens with everything from the third level down folded (the cards stay readable). */
const FOLD_ABOVE = 150;

/** One step Undo takes back: a reporting line, or card moves (each card's saved spot before, null: none). */
type Undo =
    | { kind: 'line'; person: number; before: LineChange }
    | { kind: 'move'; before: Map<number, Pos | null> };

type SaveState = 'idle' | 'saving' | 'saved' | 'failed';

/** How long after the last move the layout is saved. */
const SAVE_AFTER_MS = 700;

const toMap = (list: Props['positions']): Map<number, Pos> =>
    new Map(list.map((p) => [p.id, { x: p.x, y: p.y }]));
type Pending = { person: number; manager: number; x: number; y: number };

/** The people to fold when a big company opens: everyone with reports from the third level down. */
function foldedAtStart(nodes: OrgNode[]): Set<number> {
    const fold = new Set<number>();

    if (nodes.length <= FOLD_ABOVE) {
        return fold;
    }

    const walk = (level: OrgTreeNode[], depth: number) => {
        for (const n of level) {
            if (depth >= 2 && n.children.length > 0) {
                fold.add(n.id);
            }

            walk(n.children, depth + 1);
        }
    };
    walk(buildTree(nodes), 0);

    return fold;
}

export default function OrganizationChart(props: Props) {
    return (
        <ReactFlowProvider>
            <Chart {...props} />
        </ReactFlowProvider>
    );
}

function Chart({
    nodes: serverNodes,
    positions: serverPositions,
    canEdit,
}: Props) {
    const flow = useReactFlow();
    const wrap = useRef<HTMLDivElement>(null);

    // The people on screen. A change shows at once and is saved in the background; a fresh server list replaces it.
    const [people, setPeople] = useState(serverNodes);
    const [seen, setSeen] = useState(serverNodes);

    if (seen !== serverNodes) {
        setSeen(serverNodes);
        setPeople(serverNodes);
    }

    // The saved layout on screen, kept the same way (a move shows at once and is saved shortly after).
    const [saved, setSaved] = useState(() => toMap(serverPositions));
    const [seenPositions, setSeenPositions] = useState(serverPositions);

    if (seenPositions !== serverPositions) {
        setSeenPositions(serverPositions);
        setSaved(toMap(serverPositions));
    }

    const [department, setDepartment] = useState('');
    const [query, setQuery] = useState('');
    const [editMode, setEditMode] = useState(false);
    const [undo, setUndo] = useState<Undo[]>([]);
    const [selectedLine, setSelectedLine] = useState<string | null>(null);
    const [pending, setPending] = useState<Pending | null>(null);
    // Where the cards being dragged are right now (the drop saves them).
    const [dragging, setDragging] = useState<Map<string, Pos> | null>(null);
    const [selected, setSelected] = useState<ReadonlySet<number>>(EMPTY);
    const [saveState, setSaveState] = useState<SaveState>('idle');
    const [confirmReset, setConfirmReset] = useState(false);
    const [collapsed, setCollapsed] = useState<Set<number>>(() =>
        foldedAtStart(serverNodes),
    );

    const filtered = department !== '';
    // Arranging and lines happen on the whole chart only: in one department a drawn line can skip a hidden manager,
    // and the cards around the department's people are not on screen.
    const editing = canEdit && editMode && !filtered;

    const shown = useMemo(
        () =>
            filtered
                ? keepPeople(people, (n) => n.department === department)
                : people,
        [people, department, filtered],
    );
    const roots = useMemo(() => buildTree(shown), [shown]);
    const everyone = useMemo(() => flattenTree(roots), [roots]);
    const departments = useMemo(() => departmentsOf(people), [people]);

    const layout = useMemo(
        () => layoutChart(roots, collapsed, !filtered),
        [roots, collapsed, filtered],
    );
    // The automatic tree with every saved card moved to its saved spot (org-arrange.ts).
    const arranged = useMemo(() => arrange(layout, saved), [layout, saved]);
    const byId = useMemo(
        () => new Map(everyone.map((n) => [n.id, n])),
        [everyone],
    );
    const cardAt = useMemo(
        () => new Map(arranged.cards.map((c) => [c.id, c])),
        [arranged],
    );

    // What the opening view frames: the automatic tree (from 0, 0), or the rectangle around the arranged cards.
    const frame = useMemo(() => {
        if (!arranged.arranged) {
            return {
                x: 0,
                y: 0,
                width: layout.width,
                height: layout.height,
                rootCentres: layout.rootCentres,
            };
        }

        const b = arranged.bounds;
        const top = roots[0] ? cardAt.get(roots[0].id) : undefined;

        return {
            ...b,
            rootCentres: top ? [top.x + CARD_W / 2 - b.x] : [],
        };
    }, [arranged, layout, roots, cardAt]);
    const withReports = useMemo(
        () =>
            new Set(
                everyone.filter((n) => n.children.length > 0).map((n) => n.id),
            ),
        [everyone],
    );

    const matchIds = useMemo(
        () => matchNodes(everyone, query),
        [everyone, query],
    );
    const matches = useMemo(
        () => (matchIds.length > 0 ? new Set(matchIds) : EMPTY),
        [matchIds],
    );
    const searching = query.trim() !== '';

    // The opening view: fitted, never below 55%, focused on the top of the tree.
    const layoutRef = useRef(frame);
    const homeAfterLayout = useRef(false);
    const goHome = useCallback(
        (animate = true) => {
            const box = wrap.current;

            if (!box) {
                return;
            }

            const f = layoutRef.current;
            const view = openingView(f, box.clientWidth, box.clientHeight);
            void flow.setViewport(
                {
                    zoom: view.zoom,
                    x: view.x - f.x * view.zoom,
                    y: view.y - f.y * view.zoom,
                },
                { duration: animate ? 400 : 0 },
            );
        },
        [flow],
    );

    // A drop: the cards are already where they land, so nothing glides and the lines stay.
    const quiet = useRef(false);

    useEffect(() => {
        layoutRef.current = frame;

        if (homeAfterLayout.current) {
            homeAfterLayout.current = false;
            goHome();
        }

        if (quiet.current) {
            quiet.current = false;

            return;
        }

        // The cards glide to their new places; the lines (drawn at once) wait for them and fade back in.
        const box = wrap.current;
        const timer = window.setTimeout(
            () => box?.classList.remove('org-flow--moving'),
            380,
        );
        box?.classList.add('org-flow--moving');

        // A drop right after a glide must not leave the lines hidden.
        return () => {
            window.clearTimeout(timer);
            box?.classList.remove('org-flow--moving');
        };
    }, [arranged, frame, goHome]);

    // ------------------------------------------------------------ saving the layout

    // Moves wait SAVE_AFTER_MS for the next one, then go in one request. A failed save keeps them for the next try.
    const unsaved = useRef(new Map<number, Pos | null>());
    const saveTimer = useRef<number | null>(null);

    const flush = useCallback(() => {
        saveTimer.current = null;
        const batch = unsaved.current;
        unsaved.current = new Map();

        if (batch.size === 0) {
            return;
        }

        savePositions(batch)
            .then(() => {
                if (unsaved.current.size === 0 && saveTimer.current === null) {
                    setSaveState('saved');
                }
            })
            .catch((error: unknown) => {
                for (const [id, p] of batch) {
                    if (!unsaved.current.has(id)) {
                        unsaved.current.set(id, p);
                    }
                }

                setSaveState('failed');
                toast.error(
                    error instanceof Error
                        ? `${error.message} Your last moves are not saved yet; the next move tries again.`
                        : 'Could not save the layout.',
                );
            });
    }, []);

    const queueSave = useCallback(
        (changes: ReadonlyMap<number, Pos | null>) => {
            for (const [id, p] of changes) {
                unsaved.current.set(id, p);
            }

            setSaveState('saving');

            if (saveTimer.current !== null) {
                window.clearTimeout(saveTimer.current);
            }

            saveTimer.current = window.setTimeout(flush, SAVE_AFTER_MS);
        },
        [flush],
    );

    // Leaving the page sends what is still waiting.
    useEffect(
        () => () => {
            if (saveTimer.current !== null) {
                window.clearTimeout(saveTimer.current);
                flush();
            }
        },
        [flush],
    );

    /** Cards moved (or put back by Undo): shown at once, saved shortly after. */
    const place = useCallback(
        (changes: ReadonlyMap<number, Pos | null>, record = true) => {
            if (changes.size === 0) {
                return;
            }

            const before = savedBefore(saved, changes.keys());
            setSaved((s) => withPlacements(s, changes));

            if (record) {
                setUndo((stack) => [...stack, { kind: 'move', before }]);
            }

            queueSave(changes);
        },
        [saved, queueSave],
    );

    /** "Auto arrange": clears the shared layout (Undo puts it back). */
    const autoArrange = useCallback(() => {
        setConfirmReset(false);

        if (saveTimer.current !== null) {
            window.clearTimeout(saveTimer.current);
            saveTimer.current = null;
        }

        unsaved.current = new Map();
        const before = new Map<number, Pos | null>(saved);
        setSaved(new Map());
        setSelected(EMPTY);
        homeAfterLayout.current = true;
        setSaveState('saving');

        resetPositions()
            .then(() => {
                setUndo((stack) => [...stack, { kind: 'move', before }]);
                setSaveState('saved');
            })
            .catch((error: unknown) => {
                setSaved((s) => withPlacements(s, before));
                setSaveState('failed');
                toast.error(
                    error instanceof Error
                        ? error.message
                        : 'Could not reset the layout.',
                );
            });
    }, [saved]);

    // ------------------------------------------------------------ saving a line

    const setLine = useCallback(
        (person: number, change: LineChange, record = true) => {
            const current = people.find((n) => n.id === person);

            if (!current) {
                return;
            }

            const before = undoFor(current, change);
            setPeople((all) => applyLine(all, person, change));

            const entry: Undo = { kind: 'line', person, before };

            if (record) {
                setUndo((stack) => [...stack, entry]);
            }

            saveLine(person, change).catch((error: unknown) => {
                setPeople((all) => applyLine(all, person, before));
                setUndo((stack) => stack.filter((u) => u !== entry));
                toast.error(
                    error instanceof Error
                        ? error.message
                        : 'Could not save the change.',
                );
            });
        },
        [people],
    );

    /** A dropped line or card: `manager` becomes the first (or second) manager of `person`, unless that breaks a rule. */
    const connect = useCallback(
        (
            person: number,
            manager: number,
            second: boolean,
            at?: { x: number; y: number },
        ) => {
            const problem = lineProblem(people, person, manager, second);

            if (problem) {
                toast.error(problem);

                return;
            }

            const current = people.find((n) => n.id === person);

            // Someone who already has a manager: is this their manager now, or an extra one?
            if (!second && current?.manager_id != null && at) {
                setPending({ person, manager, x: at.x, y: at.y });

                return;
            }

            setLine(
                person,
                second
                    ? { second_manager_id: manager }
                    : { manager_id: manager },
            );
        },
        [people, setLine],
    );

    const undoLast = useCallback(() => {
        const last = undo[undo.length - 1];

        if (!last) {
            return;
        }

        setUndo((stack) => stack.slice(0, -1));

        if (last.kind === 'line') {
            setLine(last.person, last.before, false);
        } else {
            place(last.before, false);
        }
    }, [undo, setLine, place]);

    const removeLine = useCallback(
        (person: number, second: boolean) => {
            setSelectedLine(null);
            setLine(
                person,
                second ? { second_manager_id: null } : { manager_id: null },
            );
        },
        [setLine],
    );

    // Shift (held while dropping) makes it the second manager; the last pointer position places the choice popover.
    const shift = useRef(false);
    const pointer = useRef({ x: 0, y: 0 });

    useEffect(() => {
        const keys = (e: KeyboardEvent) => {
            shift.current = e.shiftKey;
        };
        const up = (e: PointerEvent) => {
            pointer.current = { x: e.clientX, y: e.clientY };
        };
        window.addEventListener('keydown', keys);
        window.addEventListener('keyup', keys);
        window.addEventListener('pointerup', up, true);

        return () => {
            window.removeEventListener('keydown', keys);
            window.removeEventListener('keyup', keys);
            window.removeEventListener('pointerup', up, true);
        };
    }, []);

    useEffect(() => {
        if (!editing) {
            return;
        }

        const onKey = (e: KeyboardEvent) => {
            const typing =
                e.target instanceof HTMLElement &&
                (e.target.isContentEditable ||
                    /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName));

            if (typing) {
                return;
            }

            const arrows: Record<string, [number, number]> = {
                ArrowLeft: [-1, 0],
                ArrowRight: [1, 0],
                ArrowUp: [0, -1],
                ArrowDown: [0, 1],
            };
            const arrow = arrows[e.key];

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
                e.preventDefault();
                undoLast();
            } else if (arrow && selected.size > 0) {
                // One grid step; with Shift, four.
                e.preventDefault();
                const step = e.shiftKey ? GRID * 4 : GRID;
                place(
                    placementsAfterMove(
                        arranged.cards,
                        saved,
                        nudged(
                            arranged.cards,
                            selected,
                            arrow[0] * step,
                            arrow[1] * step,
                        ),
                    ),
                );
            } else if (
                (e.key === 'Delete' || e.key === 'Backspace') &&
                selectedLine
            ) {
                e.preventDefault();
                const [kind, , person] = selectedLine.split('-');
                removeLine(Number(person), kind === 's');
            } else if (e.key === 'Escape') {
                setSelectedLine(null);
                setPending(null);
                setSelected(EMPTY);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [
        editing,
        undoLast,
        removeLine,
        selectedLine,
        selected,
        place,
        arranged,
        saved,
    ]);

    // ------------------------------------------------------------ the nodes and lines

    const flowNodes = useMemo(() => {
        const out: Array<PersonNodeType | BoxNodeType> = [];

        // The "No manager yet" box frames the automatic spots only.
        if (layout.box && !arranged.arranged) {
            out.push({
                id: 'box',
                type: 'box',
                position: { x: layout.box.x, y: layout.box.y },
                width: layout.box.width,
                height: layout.box.height,
                data: { label: layout.box.label, count: layout.box.count },
                draggable: false,
                selectable: false,
                focusable: false,
                connectable: false,
                zIndex: -1,
            });
        }

        for (const c of arranged.cards) {
            const person = byId.get(c.id);

            if (!person) {
                continue;
            }

            const drag = dragging?.get(String(c.id));

            out.push({
                id: String(c.id),
                type: 'person',
                position: { x: drag?.x ?? c.x, y: drag?.y ?? c.y },
                width: CARD_W,
                height: CARD_H,
                data: {
                    person,
                    reports: person.children.length,
                    open: person.children.length > 0 && !collapsed.has(c.id),
                    colour: departmentColour(person.department),
                },
                draggable: editing,
                selectable: editing,
                selected: editing && selected.has(c.id),
                deletable: false,
                connectable: editing,
                zIndex: drag ? 10 : 0,
            });
        }

        return out;
    }, [layout, arranged, byId, collapsed, editing, dragging, selected]);

    const flowEdges = useMemo(() => {
        // Edge ids: "m-<manager>-<person>" (first line) or "s-<manager>-<person>" (second line).
        const out: Edge[] = arranged.edges.map((e) => {
            const id = `m-${e.source}-${e.target}`;

            return {
                id,
                source: String(e.source),
                target: String(e.target),
                type: e.kind,
                selectable: editing,
                focusable: false,
                selected: selectedLine === id,
                data: {
                    person: e.target,
                    second: false,
                    editable: editing,
                } satisfies LineData,
            };
        });

        for (const n of shown) {
            const second = n.second_manager_id;

            if (second != null && cardAt.has(second) && cardAt.has(n.id)) {
                const id = `s-${second}-${n.id}`;
                out.push({
                    id,
                    source: String(second),
                    target: String(n.id),
                    type: 'second',
                    selectable: editing,
                    focusable: false,
                    selected: selectedLine === id,
                    data: {
                        person: n.id,
                        second: true,
                        editable: editing,
                    } satisfies LineData,
                });
            }
        }

        return out;
    }, [arranged, shown, cardAt, editing, selectedLine]);

    // ------------------------------------------------------------ canvas events

    const onNodesChange: OnNodesChange<PersonNodeType | BoxNodeType> =
        useCallback((changes) => {
            let moving: Map<string, Pos> | null = null;
            let picked: Map<number, boolean> | null = null;

            for (const change of changes) {
                if (
                    change.type === 'position' &&
                    change.dragging &&
                    change.position
                ) {
                    moving ??= new Map();
                    moving.set(change.id, change.position);
                } else if (change.type === 'select' && change.id !== 'box') {
                    picked ??= new Map();
                    picked.set(Number(change.id), change.selected);
                }
            }

            if (moving) {
                const m = moving;
                setDragging((d) => new Map([...(d ?? []), ...m]));
            }

            if (picked) {
                const p = picked;
                setSelected((current) => {
                    const next = new Set(current);

                    for (const [id, on] of p) {
                        if (on) {
                            next.add(id);
                        } else {
                            next.delete(id);
                        }
                    }

                    return next;
                });
            }
        }, []);

    // A drop saves where the cards landed (snapped), and pins every other card on screen that had no saved spot yet.
    // Moving a card never changes a reporting line.
    const drop = useCallback(
        (dropped: Array<{ id: string; position: Pos }>) => {
            const moved = new Map<number, Pos>();

            for (const n of dropped) {
                if (n.id !== 'box') {
                    moved.set(Number(n.id), n.position);
                }
            }

            setDragging(null);
            const changed = [...moved].some(([id, p]) => {
                const now = cardAt.get(id);

                return !now || now.x !== p.x || now.y !== p.y;
            });

            if (!changed) {
                return;
            }

            quiet.current = true;
            place(placementsAfterMove(arranged.cards, saved, moved));
        },
        [cardAt, place, arranged, saved],
    );

    const onNodeDragStop: OnNodeDrag = useCallback(
        (_event, _node, nodes) => drop(nodes),
        [drop],
    );
    const onSelectionDragStop: SelectionDragHandler = useCallback(
        (_event, nodes) => drop(nodes),
        [drop],
    );

    // Dragged from the manager's bottom dot (source) to the person's top dot (target).
    const onConnect = useCallback(
        (c: Connection) =>
            connect(
                Number(c.target),
                Number(c.source),
                shift.current,
                pointer.current,
            ),
        [connect],
    );

    // Searching opens the branches above every match; clearing the search goes back to the opening view.
    const search = (value: string) => {
        setQuery(value);

        if (value.trim() === '') {
            homeAfterLayout.current = true;
            setCollapsed((c) => new Set(c));

            return;
        }

        const next = new Set(collapsed);

        for (const id of matchNodes(everyone, value)) {
            for (const ancestor of findPath(roots, id).slice(0, -1)) {
                next.delete(ancestor);
            }
        }

        setCollapsed(next);
    };

    const first = matchIds[0];

    // Glide to the first match.
    useEffect(() => {
        const card = first === undefined ? undefined : cardAt.get(first);

        if (card) {
            void flow.setCenter(card.x + CARD_W / 2, card.y + CARD_H / 2, {
                zoom: Math.max(flow.getZoom(), 0.9),
                duration: 500,
            });
        }
        // Only when the first match changes, not on every layout.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [first]);

    const toggle = useCallback((id: number) => {
        setCollapsed((c) => {
            const next = new Set(c);

            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    }, []);

    const context = useMemo(
        () => ({
            editing,
            matches,
            onToggle: toggle,
            onRemove: removeLine,
        }),
        [editing, matches, toggle, removeLine],
    );

    const chooseDepartment = (value: string) => {
        setDepartment(value);
        setSelectedLine(null);
        homeAfterLayout.current = true;
    };

    const nameOf = (id: number) =>
        people.find((n) => n.id === id)?.name ?? 'this person';

    return (
        <>
            <Head title="Organization Chart" />
            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Organization Chart"
                    subtitle={
                        canEdit
                            ? 'Who reports to whom. Turn on Arrange to move cards where you like and change reporting lines.'
                            : 'Who reports to whom. Drag to move around, scroll or pinch to zoom.'
                    }
                />

                <div className="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-xs">
                    <div className="flex flex-col gap-3 border-b p-3 sm:flex-row sm:flex-wrap sm:items-center sm:p-4">
                        <div className="relative w-full sm:max-w-xs">
                            <Search
                                aria-hidden="true"
                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            />
                            <Input
                                type="search"
                                value={query}
                                onChange={(e) => search(e.target.value)}
                                placeholder="Find a person"
                                aria-label="Find a person"
                                disabled={serverNodes.length === 0}
                                className="px-9 [&::-webkit-search-cancel-button]:hidden"
                            />
                            {query !== '' && (
                                <button
                                    type="button"
                                    onClick={() => search('')}
                                    aria-label="Clear search"
                                    className="absolute top-1/2 right-2 flex size-6 -translate-y-1/2 items-center justify-center rounded-sm text-muted-foreground hover:text-foreground"
                                >
                                    <X className="size-4" />
                                </button>
                            )}
                        </div>
                        <select
                            value={department}
                            onChange={(e) => chooseDepartment(e.target.value)}
                            aria-label="Department"
                            disabled={departments.length === 0}
                            className="h-9 max-w-56 rounded-md border border-input bg-surface-control px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        >
                            <option value="">All departments</option>
                            {departments.map((d) => (
                                <option key={d} value={d}>
                                    {d}
                                </option>
                            ))}
                        </select>
                        <p
                            aria-live="polite"
                            className="text-sm text-muted-foreground"
                        >
                            {searching &&
                                (matchIds.length === 0
                                    ? 'No one matches.'
                                    : `${matchIds.length} ${matchIds.length === 1 ? 'match' : 'matches'}`)}
                        </p>
                        <div className="flex flex-wrap items-center gap-2 sm:ml-auto">
                            {canEdit && (
                                <>
                                    <Button
                                        variant={
                                            editing ? 'default' : 'outline'
                                        }
                                        size="sm"
                                        aria-pressed={editing}
                                        disabled={filtered}
                                        title={
                                            filtered
                                                ? 'Show all departments to arrange the chart'
                                                : 'Move cards anywhere and change who reports to whom'
                                        }
                                        onClick={() => {
                                            setEditMode((on) => !on);
                                            setSelectedLine(null);
                                            setPending(null);
                                            setSelected(EMPTY);
                                        }}
                                    >
                                        <Move />
                                        Arrange
                                    </Button>
                                    {editing && (
                                        <>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={undo.length === 0}
                                                onClick={undoLast}
                                                title="Undo the last move or line change (Ctrl+Z)"
                                            >
                                                <Undo2 />
                                                Undo
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={saved.size === 0}
                                                onClick={() =>
                                                    setConfirmReset(true)
                                                }
                                                title="Forget where cards were put and lay the chart out automatically"
                                            >
                                                <WandSparkles />
                                                Auto arrange
                                            </Button>
                                        </>
                                    )}
                                    {editing && saveState !== 'idle' && (
                                        <span
                                            aria-live="polite"
                                            className={cn(
                                                'text-xs text-muted-foreground',
                                                saveState === 'failed' &&
                                                    'text-destructive',
                                            )}
                                        >
                                            {saveState === 'saving'
                                                ? 'Saving…'
                                                : saveState === 'saved'
                                                  ? 'Saved'
                                                  : 'Not saved'}
                                        </span>
                                    )}
                                </>
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={withReports.size === 0}
                                onClick={() => setCollapsed(new Set())}
                            >
                                <ChevronsUpDown />
                                Expand all
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={withReports.size === 0}
                                onClick={() => {
                                    homeAfterLayout.current = true;
                                    setCollapsed(new Set(withReports));
                                }}
                            >
                                <ChevronsDownUp />
                                Collapse all
                            </Button>
                        </div>
                    </div>

                    {serverNodes.length === 0 ? (
                        <div className="px-4 py-16 text-center">
                            <Network
                                aria-hidden="true"
                                className="mx-auto mb-2 size-8 text-muted-foreground/60"
                            />
                            <p className="text-sm text-muted-foreground">
                                No employees yet.
                            </p>
                        </div>
                    ) : (
                        <ChartContext.Provider value={context}>
                            <div
                                ref={wrap}
                                className={cn(
                                    'org-flow h-[calc(100svh-16rem)] min-h-[28rem] bg-muted/30',
                                    !dragging && 'org-flow--glide',
                                )}
                            >
                                <ReactFlow
                                    nodes={flowNodes}
                                    edges={flowEdges}
                                    nodeTypes={nodeTypes}
                                    edgeTypes={edgeTypes}
                                    onInit={() => goHome(false)}
                                    onNodesChange={onNodesChange}
                                    onNodeDragStop={onNodeDragStop}
                                    onSelectionDragStop={onSelectionDragStop}
                                    onConnect={onConnect}
                                    onEdgeClick={(_e, edge) => {
                                        if (editing) {
                                            setSelectedLine(edge.id);
                                        }
                                    }}
                                    onPaneClick={() => {
                                        setSelectedLine(null);
                                        setPending(null);
                                        setSelected(EMPTY);
                                    }}
                                    nodesDraggable={editing}
                                    nodesConnectable={editing}
                                    elementsSelectable={editing}
                                    // Arrange: Shift-click adds a card to the selection, Shift-drag on the canvas
                                    // draws a selection box; the arrow keys are handled above (one grid step).
                                    snapToGrid={editing}
                                    snapGrid={[GRID, GRID]}
                                    selectionKeyCode={editing ? 'Shift' : null}
                                    multiSelectionKeyCode={
                                        editing ? 'Shift' : null
                                    }
                                    disableKeyboardA11y={editing}
                                    deleteKeyCode={null}
                                    connectionRadius={36}
                                    minZoom={0.1}
                                    maxZoom={1.6}
                                    zoomOnDoubleClick={false}
                                    onlyRenderVisibleElements={
                                        everyone.length > 200
                                    }
                                    attributionPosition="bottom-left"
                                    aria-label="Organization chart canvas"
                                >
                                    <Panel
                                        position="top-right"
                                        className="!m-3"
                                    >
                                        <ZoomBar onHome={() => goHome()} />
                                    </Panel>
                                    {editing && (
                                        <Panel
                                            position="top-left"
                                            className="!m-3"
                                        >
                                            <EditHint />
                                        </Panel>
                                    )}
                                    <MiniMap
                                        pannable
                                        zoomable
                                        position="bottom-right"
                                        nodeStrokeWidth={0}
                                        nodeBorderRadius={4}
                                        nodeColor={(n) =>
                                            n.type === 'person'
                                                ? ((
                                                      n.data as {
                                                          colour?: string;
                                                      }
                                                  ).colour ?? '#94a3b8')
                                                : 'transparent'
                                        }
                                        className="!hidden sm:!block"
                                    />
                                </ReactFlow>
                            </div>
                        </ChartContext.Provider>
                    )}
                </div>
            </div>

            {pending && (
                <ChoicePopover
                    pending={pending}
                    manager={nameOf(pending.manager)}
                    person={nameOf(pending.person)}
                    onChoose={(second) => {
                        const p = pending;
                        setPending(null);
                        const problem = lineProblem(
                            people,
                            p.person,
                            p.manager,
                            second,
                        );

                        if (problem) {
                            toast.error(problem);

                            return;
                        }

                        setLine(
                            p.person,
                            second
                                ? { second_manager_id: p.manager }
                                : { manager_id: p.manager },
                        );
                    }}
                    onClose={() => setPending(null)}
                />
            )}

            <ConfirmDialog
                open={confirmReset}
                onOpenChange={setConfirmReset}
                title="Arrange automatically?"
                description="Every card goes back to the automatic tree, for everyone who opens the chart. Reporting lines do not change. Undo puts your arrangement back."
                confirmLabel="Auto arrange"
                destructive={false}
                onConfirm={autoArrange}
            />
        </>
    );
}

function EditHint() {
    return (
        <div className="max-w-xs space-y-1 rounded-lg border bg-background/95 px-3 py-2 text-xs text-muted-foreground shadow-sm backdrop-blur">
            <p>
                Drag a card to move it; it stays where you drop it. Shift-click
                or Shift-drag to pick several, arrow keys to nudge. Moving never
                changes who reports to whom.
            </p>
            <p>
                To change a line, drag from a manager's bottom dot to a person's
                top dot (hold Shift for an "also reports to" line). Click a line
                to remove it.
            </p>
        </div>
    );
}

function ZoomBar({ onHome }: { onHome: () => void }) {
    const { zoomIn, zoomOut, fitView } = useReactFlow();
    const { zoom } = useViewport();

    return (
        <div
            role="toolbar"
            aria-label="Zoom"
            className="flex flex-col overflow-hidden rounded-xl border bg-background/95 shadow-md backdrop-blur"
        >
            <CanvasButton
                label="Zoom in"
                onClick={() => void zoomIn({ duration: 200 })}
            >
                <Plus className="size-4" />
            </CanvasButton>
            <button
                type="button"
                onClick={onHome}
                title="Back to the top"
                aria-label={`Zoom ${Math.round(zoom * 100)}%. Back to the top`}
                className="h-7 border-y px-1 text-[11px] font-medium text-muted-foreground tabular-nums hover:bg-accent hover:text-accent-foreground focus-visible:bg-accent focus-visible:outline-none"
            >
                {Math.round(zoom * 100)}%
            </button>
            <CanvasButton
                label="Zoom out"
                onClick={() => void zoomOut({ duration: 200 })}
            >
                <Minus className="size-4" />
            </CanvasButton>
            <CanvasButton
                label="Fit the whole chart"
                onClick={() => void fitView({ padding: 0.08, duration: 400 })}
                className="border-t"
            >
                <Maximize className="size-4" />
            </CanvasButton>
            <CanvasButton
                label="Back to the top"
                onClick={onHome}
                className="border-t"
            >
                <LocateFixed className="size-4" />
            </CanvasButton>
        </div>
    );
}

/** After a drop on someone who already has a manager: is this their manager now, or an extra one? */
function ChoicePopover({
    pending,
    manager,
    person,
    onChoose,
    onClose,
}: {
    pending: Pending;
    manager: string;
    person: string;
    onChoose: (second: boolean) => void;
    onClose: () => void;
}) {
    const left = Math.max(
        8,
        Math.min(pending.x - 130, window.innerWidth - 268),
    );
    const top = Math.max(8, Math.min(pending.y + 12, window.innerHeight - 160));

    return (
        <>
            <div
                className="fixed inset-0 z-40"
                onPointerDown={onClose}
                aria-hidden="true"
            />
            <div
                role="dialog"
                aria-label="Choose the kind of line"
                style={{ left, top }}
                className="fixed z-50 w-64 rounded-xl border bg-popover p-2 text-popover-foreground shadow-lg"
            >
                <p className="px-2 pt-1 pb-2 text-xs text-muted-foreground">
                    {person} and {manager}
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    className="w-full justify-start"
                    onClick={() => onChoose(false)}
                    autoFocus
                >
                    Reports to {manager}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    className="mt-1.5 w-full justify-start"
                    onClick={() => onChoose(true)}
                >
                    Also reports to {manager}
                </Button>
            </div>
        </>
    );
}

/** One square button of the floating zoom toolbar. */
function CanvasButton({
    label,
    onClick,
    className,
    children,
}: {
    label: string;
    onClick: () => void;
    className?: string;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            title={label}
            aria-label={label}
            className={cn(
                'flex size-9 items-center justify-center text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:bg-accent focus-visible:text-accent-foreground focus-visible:outline-none',
                className,
            )}
        >
            {children}
        </button>
    );
}

OrganizationChart.layout = {
    breadcrumbs: [
        {
            title: 'Organization Chart',
            href: index(),
        },
    ],
};
