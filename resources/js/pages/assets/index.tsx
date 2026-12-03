import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Download,
    Eye,
    HandHelping,
    Plus,
    Undo2,
    Upload,
} from 'lucide-react';
import { useState } from 'react';
import { AssetFormDialog } from '@/components/assets/asset-form-dialog';
import { AssetIcon } from '@/components/assets/asset-icon';
import { AssetStatusPill } from '@/components/assets/asset-status-pill';
import { AssignDialog } from '@/components/assets/assign-dialog';
import { ReturnDialog } from '@/components/assets/return-dialog';
import type { ReturnTarget } from '@/components/assets/return-dialog';
import { TransferDialog } from '@/components/assets/transfer-dialog';
import { Avatar } from '@/components/hrm/avatar';
import { DataTable } from '@/components/hrm/data-table';
import type {
    DataTableColumn,
    DataTablePagination,
} from '@/components/hrm/data-table';
import { PageHeader } from '@/components/hrm/page-header';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    assetConditionLabel,
    assetStatusLabel,
    personLabel,
} from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';
import { formatDate } from '@/lib/format-date';
import { formatMoney } from '@/lib/payroll';
import { nextTableUrl } from '@/lib/table-query';
import { index, show } from '@/routes/assets';

type AssetRow = {
    id: number;
    asset_code: string;
    name: string;
    category: string | null;
    serial_number: string | null;
    condition: string;
    status: string;
    holder: (AssetPerson & { photo_url: string | null }) | null;
    /** "Y-m-d". */
    held_since: string | null;
    /** The open hand-over (Return, Transfer). Only sent to people who may assign assets. */
    assignment_id?: number | null;
    /** Paisa. Only sent to people who may assign assets. */
    cost?: number | null;
};

type Props = {
    assets: DataTablePagination & { data: AssetRow[] };
    filters: {
        search: string;
        category: number | null;
        status: string;
        condition: string;
    };
    options: {
        categories: { id: number; name: string }[];
        statuses: string[];
        conditions: string[];
    };
    scope: 'all' | 'team';
    can: {
        create: boolean;
        import: boolean;
        export: boolean;
        /** The row actions: Assign, Transfer, Return (Admin, HR). */
        hand_over: boolean;
        /** Retiring on a return is an Admin action. */
        retire: boolean;
    };
    /** The attendance day "Y-m-d": the default hand-over date and the latest the server accepts. */
    today: string;
};

/** The row an action dialog was opened for, a copy taken at that moment (the list can reload under it). */
type RowAction =
    | { kind: 'assign'; row: AssetRow }
    | {
          kind: 'transfer' | 'return';
          row: AssetRow;
          holder: ReturnTarget & { photo_url: string | null };
      };

/** The holder of a row as the Return and Transfer dialogs take it, or null when the row has no open hand-over. */
function holderOf(row: AssetRow) {
    if (!row.holder || !row.held_since || !row.assignment_id) {
        return null;
    }

    return {
        ...row.holder,
        assignment_id: row.assignment_id,
        assigned_on: row.held_since,
    };
}

const ALL = 'all';

/** The import and export screens (Task 7) are plain pages and downloads, so they are linked by path. */
const IMPORT_HREF = '/assets/import';
const EXPORT_HREF = '/assets/export';

const BADGE =
    'inline-flex rounded-md bg-blue-50 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-blue-700 dark:bg-blue-500/15 dark:text-blue-300';

/** The asset code; a link to the asset page unless the viewer may not open it (the read-only team list). */
function CodeBadge({ code, id }: { code: string; id?: number }) {
    if (id === undefined) {
        return <span className={BADGE}>{code}</span>;
    }

    return (
        <Link
            href={show(id)}
            className={`${BADGE} hover:underline focus-visible:underline`}
        >
            {code}
        </Link>
    );
}

/**
 * A row's actions (Admin, HR): Available → Assign; Assigned → Transfer and Return; always View. The labels hide on a
 * phone (the icons stay, with the label for screen readers).
 */
function RowActions({
    row,
    onAction,
}: {
    row: AssetRow;
    onAction: (kind: 'assign' | 'transfer' | 'return') => void;
}) {
    const label = 'sr-only md:not-sr-only';
    const held = row.status === 'assigned' && holderOf(row) !== null;

    return (
        <div className="flex items-center justify-end gap-1.5">
            {row.status === 'available' && (
                <Button
                    size="sm"
                    onClick={() => onAction('assign')}
                    aria-label={`Assign ${row.asset_code}`}
                >
                    <HandHelping />
                    <span className={label}>Assign</span>
                </Button>
            )}
            {held && (
                <>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => onAction('transfer')}
                        aria-label={`Transfer ${row.asset_code}`}
                    >
                        <ArrowLeftRight />
                        <span className={label}>Transfer</span>
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => onAction('return')}
                        aria-label={`Return ${row.asset_code}`}
                    >
                        <Undo2 />
                        <span className={label}>Return</span>
                    </Button>
                </>
            )}
            <Button
                asChild
                size="sm"
                variant="ghost"
                aria-label={`View ${row.asset_code}`}
            >
                <Link href={show(row.id)}>
                    <Eye />
                </Link>
            </Button>
        </div>
    );
}

export default function Assets({
    assets,
    filters,
    options,
    scope,
    can,
    today,
}: Props) {
    const { url, props } = usePage();
    const dateFormat = props.app.dateFormat;
    const team = scope === 'team';
    const [adding, setAdding] = useState(false);
    const [action, setAction] = useState<RowAction | null>(null);
    const closeAction = () => setAction(null);

    const filtering =
        filters.search !== '' ||
        filters.category !== null ||
        filters.status !== '' ||
        filters.condition !== '';

    const visit = (changes: Parameters<typeof nextTableUrl>[1]) =>
        router.get(
            nextTableUrl(url, { ...changes, page: null }),
            {},
            { preserveScroll: true, preserveState: true, replace: true },
        );

    // The export carries the list's filters: every matching row, not just this page.
    const exportQuery = new URLSearchParams(
        Object.entries({
            search: filters.search,
            category: filters.category === null ? '' : String(filters.category),
            status: filters.status,
            condition: filters.condition,
        }).filter(([, value]) => value !== ''),
    ).toString();

    const columns: DataTableColumn<AssetRow>[] = [
        {
            key: 'code',
            header: 'Asset ID',
            className: 'hidden whitespace-nowrap sm:table-cell',
            cell: (row) => (
                <CodeBadge
                    code={row.asset_code}
                    id={team ? undefined : row.id}
                />
            ),
        },
        {
            key: 'name',
            header: 'Name',
            className: 'font-medium sm:min-w-44',
            cell: (row) => (
                <div className="flex items-start gap-3">
                    <AssetIcon
                        category={row.category}
                        name={row.name}
                        className="mt-0.5"
                    />
                    <div className="grid min-w-0 gap-0.5">
                        {/* The ID column is hidden on a phone: the badge moves under the name. */}
                        <span className="sm:hidden">
                            <CodeBadge
                                code={row.asset_code}
                                id={team ? undefined : row.id}
                            />
                        </span>
                        {team ? (
                            <span>{row.name}</span>
                        ) : (
                            <Link
                                href={show(row.id)}
                                className="hover:underline focus-visible:underline"
                            >
                                {row.name}
                            </Link>
                        )}
                        {/* The columns hidden below xl (a laptop with the sidebar open has about 650px), stacked under the name. */}
                        <span className="text-xs font-normal text-muted-foreground xl:hidden">
                            {[
                                row.category,
                                row.serial_number,
                                assetConditionLabel(row.condition),
                                row.cost === null || row.cost === undefined
                                    ? null
                                    : formatMoney(row.cost),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                        {row.holder && (
                            <span className="text-xs font-normal text-muted-foreground lg:hidden">
                                Held by {personLabel(row.holder)}
                            </span>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'category',
            header: 'Category',
            className: 'hidden text-muted-foreground xl:table-cell',
            cell: (row) =>
                row.category ? (
                    <span className="inline-flex items-center rounded-md border bg-muted/40 px-2 py-0.5 text-xs font-medium text-foreground/80">
                        {row.category}
                    </span>
                ) : (
                    '–'
                ),
        },
        {
            key: 'serial',
            header: 'Serial number',
            className: 'hidden text-muted-foreground xl:table-cell',
            cell: (row) => row.serial_number ?? '–',
        },
        {
            key: 'condition',
            header: 'Condition',
            className: 'hidden xl:table-cell',
            cell: (row) => assetConditionLabel(row.condition),
        },
        {
            key: 'status',
            header: 'Status',
            cell: (row) => <AssetStatusPill status={row.status} />,
        },
        {
            key: 'holder',
            header: 'Held by',
            className: 'hidden min-w-44 lg:table-cell',
            cell: (row) =>
                row.holder ? (
                    <div className="flex items-center gap-2.5">
                        <Avatar
                            name={row.holder.name}
                            src={row.holder.photo_url}
                        />
                        <div className="grid min-w-0 gap-0.5">
                            <span className="truncate">{row.holder.name}</span>
                            <span className="text-xs text-muted-foreground">
                                {row.holder.code}
                                {row.held_since &&
                                    ` · since ${formatDate(row.held_since, dateFormat)}`}
                            </span>
                        </div>
                    </div>
                ) : (
                    <span className="text-muted-foreground">–</span>
                ),
        },
        ...(team
            ? []
            : [
                  {
                      key: 'cost',
                      header: 'Cost',
                      className:
                          'hidden text-right whitespace-nowrap tabular-nums xl:table-cell',
                      headerClassName: 'hidden text-right xl:table-cell',
                      cell: (row: AssetRow) =>
                          row.cost === null || row.cost === undefined
                              ? '–'
                              : formatMoney(row.cost),
                  },
              ]),
        ...(can.hand_over
            ? [
                  {
                      key: 'actions',
                      header: <span className="sr-only">Actions</span>,
                      className: 'text-right whitespace-nowrap',
                      cell: (row: AssetRow) => (
                          <RowActions
                              row={row}
                              onAction={(kind) => {
                                  const holder = holderOf(row);

                                  if (kind === 'assign') {
                                      setAction({ kind, row });
                                  } else if (holder) {
                                      setAction({ kind, row, holder });
                                  }
                              }}
                          />
                      ),
                  },
              ]
            : []),
    ];

    const filterSelect = (
        label: string,
        allLabel: string,
        value: string,
        choices: { value: string; label: string }[],
        onChange: (value: string | null) => void,
    ) => (
        <Select
            value={value === '' ? ALL : value}
            onValueChange={(next) => onChange(next === ALL ? null : next)}
        >
            <SelectTrigger className="w-full sm:w-44" aria-label={label}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ALL}>{allLabel}</SelectItem>
                {choices.map((choice) => (
                    <SelectItem key={choice.value} value={choice.value}>
                        {choice.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <>
            <Head title={team ? 'Team assets' : 'Assets'} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title={team ? 'Team assets' : 'Assets'}
                    subtitle={
                        team
                            ? 'Company assets held by you and the people who report to you. This list is read-only.'
                            : 'Every company asset, who has it and what state it is in.'
                    }
                    actions={
                        <>
                            {can.export && (
                                <Button asChild variant="outline">
                                    {/* A file download, not a page visit. */}
                                    <a
                                        href={
                                            exportQuery === ''
                                                ? EXPORT_HREF
                                                : `${EXPORT_HREF}?${exportQuery}`
                                        }
                                    >
                                        <Download />
                                        Export
                                    </a>
                                </Button>
                            )}
                            {can.import && (
                                <Button asChild variant="outline">
                                    <Link href={IMPORT_HREF}>
                                        <Upload />
                                        Import
                                    </Link>
                                </Button>
                            )}
                            {can.create && (
                                <Button onClick={() => setAdding(true)}>
                                    <Plus />
                                    Add asset
                                </Button>
                            )}
                        </>
                    }
                />

                <DataTable
                    label={team ? 'Team assets' : 'Assets'}
                    columns={columns}
                    rows={assets.data}
                    rowKey={(row) => row.id}
                    pagination={assets}
                    search={{
                        value: filters.search,
                        placeholder:
                            'Search by ID, name, serial number or holder',
                        label: 'Search assets',
                    }}
                    toolbar={
                        <>
                            {filterSelect(
                                'Filter by category',
                                'All categories',
                                filters.category === null
                                    ? ''
                                    : String(filters.category),
                                options.categories.map((c) => ({
                                    value: String(c.id),
                                    label: c.name,
                                })),
                                (value) => visit({ category: value }),
                            )}
                            {!team &&
                                filterSelect(
                                    'Filter by status',
                                    'All statuses',
                                    filters.status,
                                    options.statuses.map((value) => ({
                                        value,
                                        label: assetStatusLabel(value),
                                    })),
                                    (value) => visit({ status: value }),
                                )}
                            {!team &&
                                filterSelect(
                                    'Filter by condition',
                                    'All conditions',
                                    filters.condition,
                                    options.conditions.map((value) => ({
                                        value,
                                        label: assetConditionLabel(value),
                                    })),
                                    (value) => visit({ condition: value }),
                                )}
                        </>
                    }
                    emptyText={
                        filtering
                            ? 'No assets match these filters.'
                            : team
                              ? 'Nobody in your team holds a company asset right now.'
                              : 'No assets yet. Add your first asset to start tracking who has what.'
                    }
                    emptyAction={
                        !filtering && can.create ? (
                            <Button size="sm" onClick={() => setAdding(true)}>
                                <Plus />
                                Add asset
                            </Button>
                        ) : filtering ? (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    visit({
                                        search: null,
                                        category: null,
                                        status: null,
                                        condition: null,
                                    })
                                }
                            >
                                Clear filters
                            </Button>
                        ) : undefined
                    }
                />
            </div>

            {adding && (
                <AssetFormDialog
                    asset={null}
                    categories={options.categories}
                    today={today}
                    onClose={() => setAdding(false)}
                />
            )}
            {action?.kind === 'assign' && (
                <AssignDialog
                    key={`assign-${action.row.id}`}
                    asset={action.row}
                    today={today}
                    onClose={closeAction}
                />
            )}
            {action?.kind === 'transfer' && (
                <TransferDialog
                    key={`transfer-${action.holder.assignment_id}`}
                    asset={action.row}
                    holder={action.holder}
                    today={today}
                    onClose={closeAction}
                />
            )}
            {action?.kind === 'return' && (
                <ReturnDialog
                    key={`return-${action.holder.assignment_id}`}
                    asset={action.row}
                    holder={action.holder}
                    today={today}
                    canRetire={can.retire}
                    onClose={closeAction}
                />
            )}
        </>
    );
}

Assets.layout = {
    breadcrumbs: [{ title: 'Assets', href: index() }],
};
