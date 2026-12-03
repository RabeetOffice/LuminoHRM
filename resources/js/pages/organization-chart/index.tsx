import { Head } from '@inertiajs/react';
import {
    ChevronsDownUp,
    ChevronsUpDown,
    Hand,
    LocateFixed,
    Maximize,
    Minus,
    Network,
    Plus,
    Search,
    X,
} from 'lucide-react';
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ReactNode } from 'react';
import { OrgChartNode } from '@/components/hrm/org-chart-node';
import { PageHeader } from '@/components/hrm/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { usePanZoom } from '@/hooks/use-pan-zoom';
import {
    buildTree,
    defaultExpanded,
    findPath,
    flattenTree,
    matchNodes,
} from '@/lib/org-tree';
import type { OrgNode } from '@/lib/org-tree';
import { cn } from '@/lib/utils';
import { index } from '@/routes/organization-chart';

type Props = {
    /** Everyone the viewer may see (active and probation only), manager_id already pointing at a shown person or null. */
    nodes: OrgNode[];
};

const EMPTY = new Set<number>();

/** How far from the top of the canvas the top person sits on load. */
const TOP_GAP = 40;

export default function OrganizationChart({ nodes }: Props) {
    const roots = useMemo(() => buildTree(nodes), [nodes]);
    const everyone = useMemo(() => flattenTree(roots), [roots]);
    const initial = useMemo(() => defaultExpanded(roots), [roots]);
    const names = useMemo(
        () => new Map(nodes.map((n) => [n.id, n.name])),
        [nodes],
    );
    const withReports = useMemo(
        () =>
            new Set(
                everyone.filter((n) => n.children.length > 0).map((n) => n.id),
            ),
        [everyone],
    );

    const [open, setOpen] = useState<Set<number>>(initial);
    const [query, setQuery] = useState('');
    const {
        viewport,
        content,
        zoom,
        dragging,
        zoomBy,
        fit,
        focus,
        pin,
        onKeyDown,
    } = usePanZoom();

    // In reading order, so the first match is the one nearest the top.
    const matchIds = useMemo(
        () => matchNodes(everyone, query),
        [everyone, query],
    );
    const matches = useMemo(
        () => (matchIds.length > 0 ? new Set(matchIds) : EMPTY),
        [matchIds],
    );
    const searching = query.trim() !== '';

    const nodeElement = useCallback(
        (id: number) =>
            content.current?.querySelector<HTMLElement>(
                `[data-node-id="${id}"]`,
            ) ?? null,
        [content],
    );

    /** The first top person centred near the top of the canvas, at 100%. */
    const home = useCallback(
        (animate = true) => {
            const root =
                content.current?.querySelector<HTMLElement>(
                    '[data-root="true"]',
                );

            if (root) {
                focus(root, { k: 1, top: TOP_GAP, animate });
            }
        },
        [content, focus],
    );

    // After the next layout (branches opened or closed), run `then`.
    const afterLayout = useRef<(() => void) | null>(null);

    useLayoutEffect(() => {
        afterLayout.current?.();
        afterLayout.current = null;
    }, [open]);

    // The chart opens with the top person centred near the top.
    useLayoutEffect(() => home(false), [home]);

    // Searching opens the branches leading to every match; clearing the search goes back to the default view.
    const search = (value: string) => {
        setQuery(value);

        if (value.trim() === '') {
            setOpen(initial);
            afterLayout.current = () => home();

            return;
        }

        const next = new Set(initial);

        for (const id of matchNodes(everyone, value)) {
            for (const ancestor of findPath(roots, id).slice(0, -1)) {
                next.add(ancestor);
            }
        }

        setOpen(next);
    };

    const first = matchIds[0];

    // Glide to the first match once the branches above it have opened.
    useEffect(() => {
        if (first === undefined) {
            return;
        }

        const frame = requestAnimationFrame(() => {
            const el = nodeElement(first);

            if (el) {
                focus(el, { k: Math.max(zoom, 0.8) });
            }
        });

        return () => cancelAnimationFrame(frame);
        // Only when the first match changes, not on every zoom step.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [first]);

    // Opening or closing a branch keeps the clicked card where it is on screen (the tree re-centres around it).
    const toggle = useCallback(
        (id: number) => {
            const restore = pin(nodeElement(id));
            afterLayout.current = () => restore(nodeElement(id));
            setOpen((previous) => {
                const next = new Set(previous);

                if (next.has(id)) {
                    next.delete(id);
                } else {
                    next.add(id);
                }

                return next;
            });
        },
        [nodeElement, pin],
    );

    return (
        <>
            <Head title="Organization Chart" />
            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Organization Chart"
                    subtitle="Who reports to whom. Drag to move around, scroll or pinch to zoom."
                />

                <div className="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-xs">
                    <div className="flex flex-col gap-3 border-b p-3 sm:flex-row sm:items-center sm:p-4">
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
                                disabled={nodes.length === 0}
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
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={withReports.size === 0}
                                onClick={() => {
                                    setOpen(new Set(withReports));
                                    afterLayout.current = () => fit();
                                }}
                            >
                                <ChevronsUpDown />
                                Expand all
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={withReports.size === 0}
                                onClick={() => {
                                    setOpen(new Set());
                                    afterLayout.current = () => home();
                                }}
                            >
                                <ChevronsDownUp />
                                Collapse all
                            </Button>
                        </div>
                    </div>

                    {nodes.length === 0 ? (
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
                        // A canvas: it never scrolls; it pans (drag) and zooms (wheel, pinch, buttons, keys) instead.
                        <div className="relative">
                            <div
                                ref={viewport}
                                tabIndex={0}
                                role="region"
                                aria-label="Organization chart canvas. Drag or use the arrow keys to move, plus and minus to zoom, 0 to fit."
                                onKeyDown={onKeyDown}
                                className={cn(
                                    'relative h-[calc(100svh-16rem)] min-h-[28rem] touch-none overflow-hidden bg-muted/30 select-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset',
                                    'bg-[radial-gradient(circle,var(--color-border)_1px,transparent_1px)] bg-size-[24px_24px]',
                                    dragging
                                        ? 'cursor-grabbing'
                                        : 'cursor-grab',
                                )}
                            >
                                <div
                                    ref={content}
                                    className="absolute top-0 left-0 w-max origin-top-left p-8 will-change-transform"
                                >
                                    <ul
                                        role="tree"
                                        aria-label="Organization chart"
                                        className="flex items-start gap-10"
                                    >
                                        {roots.map((root) => (
                                            <OrgChartNode
                                                key={root.id}
                                                node={root}
                                                level={1}
                                                open={open}
                                                matches={matches}
                                                names={names}
                                                onToggle={toggle}
                                            />
                                        ))}
                                    </ul>
                                </div>
                            </div>

                            <div className="pointer-events-none absolute bottom-3 left-3 hidden items-center gap-1.5 rounded-full border bg-background/90 px-3 py-1 text-xs text-muted-foreground shadow-xs backdrop-blur sm:flex">
                                <Hand aria-hidden="true" className="size-3.5" />
                                Drag to move · scroll to zoom
                            </div>

                            <div
                                role="toolbar"
                                aria-label="Zoom"
                                className="absolute right-3 bottom-3 flex flex-col overflow-hidden rounded-xl border bg-background/95 shadow-md backdrop-blur"
                            >
                                <CanvasButton
                                    label="Zoom in"
                                    onClick={() => zoomBy(1.25)}
                                >
                                    <Plus className="size-4" />
                                </CanvasButton>
                                <button
                                    type="button"
                                    onClick={() => home()}
                                    title="Back to 100%"
                                    aria-label={`Zoom ${Math.round(zoom * 100)}%. Back to 100%`}
                                    className="h-7 border-y px-1 text-[11px] font-medium text-muted-foreground tabular-nums hover:bg-accent hover:text-accent-foreground focus-visible:bg-accent focus-visible:outline-none"
                                >
                                    {Math.round(zoom * 100)}%
                                </button>
                                <CanvasButton
                                    label="Zoom out"
                                    onClick={() => zoomBy(1 / 1.25)}
                                >
                                    <Minus className="size-4" />
                                </CanvasButton>
                                <CanvasButton
                                    label="Fit the whole chart"
                                    onClick={() => fit()}
                                    className="border-t"
                                >
                                    <Maximize className="size-4" />
                                </CanvasButton>
                                <CanvasButton
                                    label="Back to the top"
                                    onClick={() => home()}
                                    className="border-t"
                                >
                                    <LocateFixed className="size-4" />
                                </CanvasButton>
                            </div>
                        </div>
                    )}
                </div>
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
