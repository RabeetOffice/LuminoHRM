import { Link } from '@inertiajs/react';
import { ArrowLeftRight, ArrowRight, HandHelping, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { AssetIcon } from '@/components/assets/asset-icon';
import { GiveAssetDialog } from '@/components/assets/give-asset-dialog';
import { ReturnDialog } from '@/components/assets/return-dialog';
import { TransferDialog } from '@/components/assets/transfer-dialog';
import { StatusPill } from '@/components/hrm/status-pill';
import { Button } from '@/components/ui/button';
import { assetConditionLabel } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';
import { formatMoney } from '@/lib/payroll';
import { index as assetsIndex, show } from '@/routes/assets';
import { assets as myAssets } from '@/routes/my';

/** The "My Assets" page (every signed-in user). */
export const MY_ASSETS_HREF = myAssets.url();

/** One asset on the profile's Assets tab. `cost` (paisa) is only sent with assets.assign. */
export type ProfileAsset = {
    /** The assignment row. */
    id: number;
    asset_id: number;
    code: string;
    name: string;
    category: string;
    assigned_on: string;
    condition_out: string;
    cost?: number | null;
    /** The asset's own condition now (the Return and Transfer dialogs). Only sent with assets.assign. */
    condition?: string;
    /** Only on history rows. */
    returned_on?: string;
    return_condition?: string | null;
};

/** The profile's Assets tab data: what the person holds and the assets given back (the latest 20). */
export type ProfileAssets = {
    holding: ProfileAsset[];
    history: ProfileAsset[];
    can_assign: boolean;
    /** The attendance day "Y-m-d" (assets.assign only). */
    today?: string;
    /** Retiring on a return is an Admin action (assets.assign only). */
    can_retire?: boolean;
};

/** What a held row's action dialog was opened for. */
type HeldAction = { kind: 'return' | 'transfer'; asset: ProfileAsset };

const linkClass =
    'inline-flex items-center gap-1 text-sm font-medium text-brand-ink hover:underline';

function AssetRow({
    asset,
    canOpen,
    date,
    onAction,
}: {
    asset: ProfileAsset;
    canOpen: boolean;
    date: (value: string) => string | null;
    /** Return and Transfer on a held row (assets.assign). */
    onAction?: (kind: HeldAction['kind']) => void;
}) {
    const returned = asset.returned_on !== undefined;

    return (
        <li className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5">
            <AssetIcon category={asset.category} name={asset.name} />
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 text-sm font-medium">
                    {canOpen ? (
                        <Link
                            href={show(asset.asset_id)}
                            className="truncate hover:underline"
                        >
                            {asset.name}
                        </Link>
                    ) : (
                        <span className="truncate">{asset.name}</span>
                    )}
                    <span className="rounded-md bg-blue-50 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                        {asset.code}
                    </span>
                </div>
                <div className="mt-0.5 text-xs text-muted-foreground">
                    {asset.category} · Given {date(asset.assigned_on)}
                    {returned && <> · Returned {date(asset.returned_on!)}</>}
                    {typeof asset.cost === 'number' && (
                        <> · {formatMoney(asset.cost)}</>
                    )}
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-1.5">
                <StatusPill tone="grey">
                    Out: {assetConditionLabel(asset.condition_out)}
                </StatusPill>
                {returned && asset.return_condition && (
                    <StatusPill tone="grey">
                        Back: {assetConditionLabel(asset.return_condition)}
                    </StatusPill>
                )}
                {onAction && (
                    <>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => onAction('transfer')}
                            aria-label={`Transfer ${asset.code}`}
                        >
                            <ArrowLeftRight />
                            Transfer
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => onAction('return')}
                            aria-label={`Return ${asset.code}`}
                        >
                            <Undo2 />
                            Return
                        </Button>
                    </>
                )}
            </div>
        </li>
    );
}

/**
 * The Assets tab: what the person holds and the last returned. With assets.assign: links to the asset pages, "Give an
 * asset" (an available one, to this person) and, per held asset, Return and Transfer, using the asset page's dialogs.
 */
export function AssetsPanel({
    assets,
    person,
    date,
}: {
    assets: ProfileAssets;
    /** The person whose profile this is. */
    person: AssetPerson;
    date: (value: string) => string | null;
}) {
    const empty = assets.holding.length === 0 && assets.history.length === 0;
    const today = assets.can_assign ? assets.today : undefined;
    const [giving, setGiving] = useState(false);
    const [action, setAction] = useState<HeldAction | null>(null);
    // The Return and Transfer dialogs take the hand-over as the asset page sends it.
    const holder = action && {
        ...person,
        assignment_id: action.asset.id,
        assigned_on: action.asset.assigned_on,
    };
    const dialogAsset = action && {
        id: action.asset.asset_id,
        asset_code: action.asset.code,
        name: action.asset.name,
        condition: action.asset.condition ?? action.asset.condition_out,
    };

    return (
        <div className="grid gap-6">
            {today !== undefined && (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-muted-foreground">
                        Hand {person.name} a laptop, phone or anything else from
                        the register.
                    </p>
                    <Button onClick={() => setGiving(true)}>
                        <HandHelping />
                        Give an asset
                    </Button>
                </div>
            )}

            {empty ? (
                <p className="text-sm text-muted-foreground">
                    {today !== undefined
                        ? 'Nothing assigned yet. Use Give an asset to hand one over.'
                        : 'Nothing assigned yet.'}
                </p>
            ) : (
                <>
                    <section className="grid gap-3">
                        <h3 className="text-sm font-semibold">Holding now</h3>
                        {assets.holding.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Nothing held right now.
                            </p>
                        ) : (
                            <ul
                                role="list"
                                className="divide-y rounded-lg border"
                            >
                                {assets.holding.map((asset) => (
                                    <AssetRow
                                        key={asset.id}
                                        asset={asset}
                                        canOpen={assets.can_assign}
                                        date={date}
                                        onAction={
                                            today === undefined
                                                ? undefined
                                                : (kind) =>
                                                      setAction({
                                                          kind,
                                                          asset: { ...asset },
                                                      })
                                        }
                                    />
                                ))}
                            </ul>
                        )}
                    </section>

                    {assets.history.length > 0 && (
                        <section className="grid gap-3">
                            <h3 className="text-sm font-semibold">
                                Earlier assets
                            </h3>
                            <ul
                                role="list"
                                className="divide-y rounded-lg border"
                            >
                                {assets.history.map((asset) => (
                                    <AssetRow
                                        key={asset.id}
                                        asset={asset}
                                        canOpen={assets.can_assign}
                                        date={date}
                                    />
                                ))}
                            </ul>
                        </section>
                    )}
                </>
            )}

            {assets.can_assign && (
                <div>
                    <Link href={assetsIndex()} className={linkClass}>
                        All assets
                        <ArrowRight aria-hidden="true" className="size-3.5" />
                    </Link>
                </div>
            )}

            {giving && today !== undefined && (
                <GiveAssetDialog
                    person={person}
                    today={today}
                    onClose={() => setGiving(false)}
                />
            )}
            {action?.kind === 'return' &&
                holder &&
                dialogAsset &&
                today !== undefined && (
                    <ReturnDialog
                        key={`return-${holder.assignment_id}`}
                        asset={dialogAsset}
                        holder={holder}
                        today={today}
                        canRetire={assets.can_retire === true}
                        onClose={() => setAction(null)}
                    />
                )}
            {action?.kind === 'transfer' &&
                holder &&
                dialogAsset &&
                today !== undefined && (
                    <TransferDialog
                        key={`transfer-${holder.assignment_id}`}
                        asset={dialogAsset}
                        holder={holder}
                        today={today}
                        onClose={() => setAction(null)}
                    />
                )}
        </div>
    );
}

/** What the dashboard's "My assets" card receives. */
export type MyAssets = { count: number; names: string[]; more: number };

/** The dashboard card: how many assets the viewer holds and the first names. */
export function MyAssetsCard({ mine }: { mine: MyAssets }) {
    return (
        <div className="flex min-h-64 flex-col rounded-xl border bg-card shadow-xs">
            <div className="flex items-center justify-between gap-3 border-b px-5 py-4">
                <h3 className="text-base font-semibold">My assets</h3>
                <Link href={MY_ASSETS_HREF} className={linkClass}>
                    My Assets
                    <ArrowRight aria-hidden="true" className="size-3.5" />
                </Link>
            </div>
            {mine.count === 0 ? (
                <div className="flex flex-1 items-center justify-center p-6 text-center text-sm text-muted-foreground">
                    Nothing assigned to you.
                </div>
            ) : (
                <div className="p-5">
                    <p className="text-3xl font-semibold tabular-nums">
                        {mine.count}
                    </p>
                    <ul role="list" className="mt-3 grid gap-2 text-sm">
                        {mine.names.map((name, index) => (
                            <li
                                key={`${index}-${name}`}
                                className="flex min-w-0 items-center gap-2.5"
                            >
                                <AssetIcon
                                    category={null}
                                    name={name}
                                    size="sm"
                                />
                                <span className="truncate">{name}</span>
                            </li>
                        ))}
                    </ul>
                    {mine.more > 0 && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            and {mine.more} more
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
