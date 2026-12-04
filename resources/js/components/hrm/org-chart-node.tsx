import { Link } from '@inertiajs/react';
import {
    BaseEdge,
    EdgeLabelRenderer,
    Handle,
    Position,
    getBezierPath,
} from '@xyflow/react';
import type { EdgeProps, Node, NodeProps } from '@xyflow/react';
import { ChevronDown, X } from 'lucide-react';
import { createContext, memo, useContext } from 'react';
import type { CSSProperties } from 'react';
import { Avatar } from '@/components/hrm/avatar';
import { CARD_H, CARD_W, TRUNK, V_GAP } from '@/lib/org-layout';
import type { OrgNode } from '@/lib/org-tree';
import { cn } from '@/lib/utils';
import { show } from '@/routes/employees';

/** What every card and line of the chart needs from the page (one object, so the nodes themselves stay small). */
export type ChartContextValue = {
    /** Edit lines is on: handles show, cards can be dropped on each other, lines can be removed. */
    editing: boolean;
    /** Ids matching the search. */
    matches: ReadonlySet<number>;
    /** The card a dragged card is over right now. */
    dropTarget: number | null;
    onToggle: (id: number) => void;
    onRemove: (person: number, second: boolean) => void;
};

export const ChartContext = createContext<ChartContextValue>({
    editing: false,
    matches: new Set(),
    dropTarget: null,
    onToggle: () => {},
    onRemove: () => {},
});

/** "4 reports" / "1 report". */
export function reportsLabel(count: number): string {
    return `${count} ${count === 1 ? 'report' : 'reports'}`;
}

export type PersonData = {
    person: OrgNode;
    /** Direct reports (shown or hidden by a collapsed branch). */
    reports: number;
    open: boolean;
    colour: string;
};

export type PersonNodeType = Node<PersonData, 'person'>;

/** One person: department stripe, photo or initials, name, designation, department and the report count. */
export const PersonNode = memo(function PersonNode({
    data,
}: NodeProps<PersonNodeType>) {
    const { editing, matches, dropTarget, onToggle } = useContext(ChartContext);
    const { person, reports, open, colour } = data;
    const matched = matches.has(person.id);
    const target = dropTarget === person.id;

    const handle = cn(
        '!size-4 !border-2 !border-primary !bg-background !transition-transform hover:!scale-125',
        !editing && '!pointer-events-none !opacity-0',
    );

    return (
        <div
            data-node-id={person.id}
            data-match={matched ? 'true' : undefined}
            style={
                {
                    '--dept': colour,
                    width: CARD_W,
                    height: CARD_H,
                } as CSSProperties
            }
            className={cn(
                'relative flex flex-col justify-center gap-2 overflow-visible rounded-xl border bg-card py-2.5 pr-3 pl-5 text-left shadow-sm transition-[box-shadow,border-color] duration-200 hover:shadow-md',
                editing && 'cursor-grab',
                matched && 'border-primary shadow-md ring-4 ring-primary/25',
                target &&
                    'border-emerald-500 shadow-md ring-4 ring-emerald-500/30',
            )}
        >
            <div
                aria-hidden="true"
                className="absolute inset-y-0 left-0 w-1.5 rounded-l-xl bg-(--dept)"
            />
            <Handle
                type="target"
                position={Position.Top}
                isConnectable={editing}
                className={handle}
                title="Drop a line here to make someone this person's manager"
            />
            <div className="flex items-center gap-3">
                <div className="shrink-0 rounded-full p-0.5 ring-2 ring-(--dept)">
                    <Avatar
                        src={person.photo_url}
                        name={person.name}
                        size="md"
                    />
                </div>
                <div className="min-w-0 flex-1">
                    {editing ? (
                        <div
                            title={person.name}
                            className="truncate text-[15px] leading-tight font-semibold"
                        >
                            {person.name}
                        </div>
                    ) : (
                        <Link
                            href={show(person.id)}
                            title={person.name}
                            draggable={false}
                            className="nodrag block truncate rounded-sm text-[15px] leading-tight font-semibold text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {person.name}
                        </Link>
                    )}
                    <div
                        title={person.designation ?? undefined}
                        className="mt-0.5 truncate text-[13px] text-muted-foreground"
                    >
                        {person.designation ?? 'No designation'}
                    </div>
                </div>
            </div>
            <div className="flex items-center gap-2 text-xs">
                <span
                    aria-hidden="true"
                    className="size-2 shrink-0 rounded-full bg-(--dept)"
                />
                <span
                    title={person.department ?? undefined}
                    className="min-w-0 flex-1 truncate text-muted-foreground"
                >
                    {person.department ?? 'No department'}
                </span>
                {reports > 0 && (
                    <button
                        type="button"
                        onClick={() => onToggle(person.id)}
                        aria-expanded={open}
                        aria-label={`${open ? 'Hide' : 'Show'} ${reportsLabel(reports)} of ${person.name}`}
                        title={`${open ? 'Hide' : 'Show'} ${reportsLabel(reports)}`}
                        className={cn(
                            'nodrag nopan -my-0.5 inline-flex h-6 shrink-0 items-center gap-1 rounded-full border px-2 text-xs font-semibold tabular-nums transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            open
                                ? 'border-primary/40 text-primary'
                                : 'text-muted-foreground',
                        )}
                    >
                        {reports}
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-3.5 transition-transform duration-200',
                                open && 'rotate-180',
                            )}
                        />
                    </button>
                )}
            </div>
            <Handle
                type="source"
                position={Position.Bottom}
                isConnectable={editing}
                className={handle}
                title="Drag from here to a person's top dot, or onto their card, to make them report to this person"
            />
        </div>
    );
});

export type BoxData = { label: string; count: number };
export type BoxNodeType = Node<BoxData, 'box'>;

/** The dashed box behind the people who have no manager and no reports. */
export const BoxNode = memo(function BoxNode({
    data,
    width,
    height,
}: NodeProps<BoxNodeType>) {
    const { editing } = useContext(ChartContext);

    return (
        <div
            style={{ width, height }}
            className="pointer-events-none rounded-2xl border-2 border-dashed border-muted-foreground/30 bg-muted/40"
        >
            <div className="flex items-baseline gap-2 px-5 pt-3 text-sm font-semibold">
                {data.label}
                <span className="text-xs font-medium text-muted-foreground tabular-nums">
                    {data.count}
                </span>
                {editing && (
                    <span className="ml-1 text-xs font-normal text-muted-foreground">
                        Drag a line from a manager onto these people
                    </span>
                )}
            </div>
        </div>
    );
});

export type LineData = {
    /** The person the line points at (who reports) and whether it is the second line. */
    person: number;
    second: boolean;
    /** The line can be selected and removed. */
    editable: boolean;
};

/** A rounded corner of `radius` pixels from the current point towards (cx, cy) ending at (x, y). */
const corner = (cx: number, cy: number, x: number, y: number) =>
    ` Q ${cx} ${cy} ${x} ${y}`;

const RADIUS = 14;

const lineClass = (selected: boolean | undefined, second = false) =>
    cn(
        'fill-none stroke-[1.75] transition-colors',
        second
            ? 'stroke-amber-500 [stroke-dasharray:6_5]'
            : 'stroke-muted-foreground/70',
        selected && '!stroke-primary !stroke-[2.5]',
    );

/** The × on a selected line. */
function RemoveButton({
    x,
    y,
    data,
}: {
    x: number;
    y: number;
    data: LineData | undefined;
}) {
    const { onRemove } = useContext(ChartContext);

    if (!data) {
        return null;
    }

    return (
        <EdgeLabelRenderer>
            <button
                type="button"
                onClick={() => onRemove(data.person, data.second)}
                aria-label="Remove this line"
                title="Remove this line (Delete)"
                style={{
                    transform: `translate(-50%, -50%) translate(${x}px, ${y}px)`,
                }}
                className="nodrag nopan pointer-events-auto absolute flex size-6 items-center justify-center rounded-full border bg-background text-destructive shadow-md hover:bg-destructive hover:text-white focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <X className="size-3.5" />
            </button>
        </EdgeLabelRenderer>
    );
}

/** The usual manager-to-report curve (a soft S from the bottom dot to the top dot, like n8n). */
export function TreeEdge({
    sourceX,
    sourceY,
    targetX,
    targetY,
    selected,
    data,
}: EdgeProps) {
    const [path, labelX, labelY] = getBezierPath({
        sourceX,
        sourceY,
        sourcePosition: Position.Bottom,
        targetX,
        targetY,
        targetPosition: Position.Top,
        curvature: 0.4,
    });

    return (
        <>
            <BaseEdge
                path={path}
                className={lineClass(selected)}
                interactionWidth={20}
            />
            {selected && (
                <RemoveButton x={labelX} y={labelY} data={data as LineData} />
            )}
        </>
    );
}

/** The dashed "also reports to" curve. */
export function SecondEdge({
    sourceX,
    sourceY,
    targetX,
    targetY,
    selected,
    data,
}: EdgeProps) {
    const [path, labelX, labelY] = getBezierPath({
        sourceX,
        sourceY,
        sourcePosition: Position.Bottom,
        targetX,
        targetY,
        targetPosition: Position.Top,
        curvature: 0.5,
    });

    return (
        <>
            <BaseEdge
                path={path}
                className={lineClass(selected, true)}
                interactionWidth={20}
            />
            {selected && (
                <RemoveButton x={labelX} y={labelY} data={data as LineData} />
            )}
        </>
    );
}

/**
 * Down a manager's column line, then right into the report's left side. The line sits TRUNK inside the manager's left
 * edge (the report is indented by twice that).
 */
export function HangEdge({
    sourceY,
    targetX,
    targetY,
    selected,
    data,
}: EdgeProps) {
    const left = targetX - CARD_W / 2;
    const mid = targetY + CARD_H / 2;
    const trunk = left - TRUNK;
    const path = `M ${trunk} ${sourceY} V ${mid - RADIUS}${corner(trunk, mid, trunk + RADIUS, mid)} H ${left}`;

    return (
        <>
            <BaseEdge
                path={path}
                className={lineClass(selected)}
                interactionWidth={20}
            />
            {selected && (
                <RemoveButton x={left - 12} y={mid} data={data as LineData} />
            )}
        </>
    );
}

/** Down from the manager, along a bus, then down a column line into the report's left side. */
export function StackEdge({
    sourceX,
    sourceY,
    targetX,
    targetY,
    selected,
    data,
}: EdgeProps) {
    const left = targetX - CARD_W / 2;
    const mid = targetY + CARD_H / 2;
    const trunk = left - TRUNK;
    const bus = sourceY + V_GAP / 2;
    const dx = trunk - sourceX;
    const dir = Math.sign(dx);
    let path: string;

    if (Math.abs(dx) < RADIUS * 2) {
        path = `M ${sourceX} ${sourceY} V ${bus} H ${trunk} V ${mid - RADIUS}`;
    } else {
        path =
            `M ${sourceX} ${sourceY} V ${bus - RADIUS}` +
            corner(sourceX, bus, sourceX + dir * RADIUS, bus) +
            ` H ${trunk - dir * RADIUS}` +
            corner(trunk, bus, trunk, bus + RADIUS) +
            ` V ${mid - RADIUS}`;
    }

    path += corner(trunk, mid, trunk + RADIUS, mid) + ` H ${left}`;

    return (
        <>
            <BaseEdge
                path={path}
                className={lineClass(selected)}
                interactionWidth={20}
            />
            {selected && (
                <RemoveButton x={left - 12} y={mid} data={data as LineData} />
            )}
        </>
    );
}
