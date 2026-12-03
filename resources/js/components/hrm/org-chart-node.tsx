import { Link } from '@inertiajs/react';
import { ChevronDown, CornerDownRight } from 'lucide-react';
import { memo } from 'react';
import type { CSSProperties } from 'react';
import { Avatar } from '@/components/hrm/avatar';
import { countReports, departmentColour } from '@/lib/org-tree';
import type { OrgTreeNode } from '@/lib/org-tree';
import { cn } from '@/lib/utils';
import { show } from '@/routes/employees';

type Props = {
    node: OrgTreeNode;
    /** 1 for a root. Sets aria-level and whether connector lines are drawn above the card. */
    level: number;
    /** Ids of the people whose reports are showing. */
    open: ReadonlySet<number>;
    /** Ids of the people matching the search (their cards are highlighted). */
    matches: ReadonlySet<number>;
    /** Everyone's name by id (for the "also reports to" note). */
    names: ReadonlyMap<number, string>;
    onToggle: (id: number) => void;
};

/** "4 reports" / "1 report". */
export function reportsLabel(count: number): string {
    return `${count} ${count === 1 ? 'report' : 'reports'}`;
}

/**
 * One person on the organization chart and, when open, their reports below. A closed branch is not mounted at all,
 * so a large company costs only what is on screen. Lines between a manager and their reports are CSS borders with
 * rounded elbows: the group draws the line down from the manager, and each report draws its half of the bar above it
 * plus the line down to its own card (the first and last report curve into their card instead of running on; an only
 * report gets a straight line).
 */
export const OrgChartNode = memo(function OrgChartNode({
    node,
    level,
    open,
    matches,
    names,
    onToggle,
}: Props) {
    const reports = countReports(node);
    const isOpen = reports > 0 && open.has(node.id);
    const matched = matches.has(node.id);
    const colour = departmentColour(node.department);
    const alsoReportsTo =
        node.second_manager_id != null
            ? names.get(node.second_manager_id)
            : undefined;

    return (
        <li
            role="treeitem"
            aria-level={level}
            aria-expanded={reports > 0 ? isOpen : undefined}
            className={cn(
                'relative flex flex-col items-center px-3',
                level > 1 &&
                    cn(
                        "pt-8 before:absolute before:top-0 before:right-1/2 before:h-8 before:w-1/2 before:border-t-[1.5px] before:content-[''] after:absolute after:top-0 after:left-1/2 after:h-8 after:w-1/2 after:border-t-[1.5px] after:border-l-[1.5px] after:content-['']",
                        'before:border-muted-foreground/35 after:border-muted-foreground/35',
                        // First report: no bar to its left, the line curves down into the card.
                        'first:before:border-t-0 first:after:rounded-tl-2xl',
                        // Last report: no bar to its right, its left half curves down into the card.
                        'last:before:rounded-tr-2xl last:before:border-r-[1.5px] last:after:border-0',
                        // Only report: one straight line down.
                        'only:before:hidden only:after:rounded-none only:after:border-t-0 only:after:border-l-[1.5px]',
                    ),
            )}
        >
            <div
                data-node-id={node.id}
                data-root={level === 1 ? 'true' : undefined}
                data-match={matched ? 'true' : undefined}
                style={{ '--dept': colour } as CSSProperties}
                className={cn(
                    'relative w-60 rounded-2xl border bg-card text-left shadow-sm transition-[box-shadow,border-color] duration-200 hover:shadow-md',
                    matched &&
                        'border-primary shadow-md ring-4 ring-primary/25',
                )}
            >
                {/* Department accent */}
                <div
                    aria-hidden="true"
                    className="h-1.5 rounded-t-2xl bg-(--dept)"
                />
                <div className="flex items-center gap-3 px-3.5 pt-3 pb-2.5">
                    <div className="shrink-0 rounded-full p-0.5 ring-2 ring-(--dept)">
                        <Avatar
                            src={node.photo_url}
                            name={node.name}
                            size="md"
                        />
                    </div>
                    <div className="min-w-0 flex-1">
                        <Link
                            href={show(node.id)}
                            title={node.name}
                            draggable={false}
                            className="block truncate rounded-sm text-sm leading-tight font-semibold text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {node.name}
                        </Link>
                        <div
                            title={node.designation ?? undefined}
                            className="mt-0.5 truncate text-xs text-muted-foreground"
                        >
                            {node.designation ?? 'No designation'}
                        </div>
                    </div>
                </div>
                <div className="flex items-center gap-2 border-t px-3.5 py-2 text-xs">
                    <span
                        aria-hidden="true"
                        className="size-2 shrink-0 rounded-full bg-(--dept)"
                    />
                    <span
                        title={node.department ?? undefined}
                        className="min-w-0 flex-1 truncate text-muted-foreground"
                    >
                        {node.department ?? 'No department'}
                    </span>
                    <span className="shrink-0 font-mono text-[10px] text-muted-foreground/80">
                        {node.code}
                    </span>
                </div>
                {alsoReportsTo && (
                    <div
                        title={`Also reports to ${alsoReportsTo}`}
                        className="flex items-center gap-1.5 border-t border-dashed px-3.5 py-1.5 text-[11px] text-muted-foreground"
                    >
                        <CornerDownRight
                            aria-hidden="true"
                            className="size-3 shrink-0"
                        />
                        <span className="truncate">
                            Also reports to {alsoReportsTo}
                        </span>
                    </div>
                )}
                {reports > 0 && (
                    <button
                        type="button"
                        onClick={() => onToggle(node.id)}
                        aria-expanded={isOpen}
                        aria-label={`${isOpen ? 'Hide' : 'Show'} ${reportsLabel(reports)} of ${node.name}`}
                        title={`${isOpen ? 'Hide' : 'Show'} ${reportsLabel(reports)}`}
                        className={cn(
                            'absolute -bottom-3.5 left-1/2 z-10 inline-flex h-7 -translate-x-1/2 items-center gap-1 rounded-full border bg-background px-2.5 text-xs font-semibold tabular-nums shadow-sm transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            isOpen
                                ? 'border-primary/40 text-primary'
                                : 'text-muted-foreground',
                        )}
                    >
                        {reports}
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-3.5 transition-transform duration-200',
                                isOpen && 'rotate-180',
                            )}
                        />
                    </button>
                )}
            </div>

            {isOpen && (
                <ul
                    role="group"
                    className={cn(
                        "relative flex animate-in pt-8 duration-300 fade-in-0 slide-in-from-top-2 before:absolute before:top-0 before:left-1/2 before:h-8 before:border-l-[1.5px] before:content-[''] motion-reduce:animate-none",
                        'before:border-muted-foreground/35',
                    )}
                >
                    {node.children.map((child) => (
                        <OrgChartNode
                            key={child.id}
                            node={child}
                            level={level + 1}
                            open={open}
                            matches={matches}
                            names={names}
                            onToggle={onToggle}
                        />
                    ))}
                </ul>
            )}
        </li>
    );
});
