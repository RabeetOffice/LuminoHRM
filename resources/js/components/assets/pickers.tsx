import AssetController from '@/actions/App/Http/Controllers/Assets/AssetController';
import { AssetIcon } from '@/components/assets/asset-icon';
import { RemotePicker } from '@/components/assets/remote-picker';
import type { PickerAnswer } from '@/components/assets/remote-picker';
import { assetConditionLabel, filterPeople, personLabel } from '@/lib/assets';
import type { AssetPerson } from '@/lib/assets';

/** An asset that can be handed out now, as assets.available-options sends it. */
export type AvailableAsset = {
    id: number;
    code: string;
    name: string;
    category: string | null;
    serial_number: string | null;
    condition: string;
};

const readPeople = (json: unknown): PickerAnswer<AssetPerson> => {
    const answer = json as { employees: AssetPerson[]; truncated: boolean };

    return { items: answer.employees, truncated: answer.truncated };
};

const readAssets = (json: unknown): PickerAnswer<AvailableAsset> => {
    const answer = json as { assets: AvailableAsset[]; truncated: boolean };

    return { items: answer.assets, truncated: answer.truncated };
};

const peopleUrl = (term?: string) =>
    AssetController.employeeOptions(term ? { query: { q: term } } : undefined)
        .url;

const assetsUrl = (term?: string) =>
    AssetController.availableOptions(term ? { query: { q: term } } : undefined)
        .url;

/** Assets whose code, name, serial number or category contains the typed text (case-insensitive). */
function filterAssets(
    assets: AvailableAsset[],
    term: string,
): AvailableAsset[] {
    const needle = term.trim().replace(/\s+/g, ' ').toLowerCase();

    if (needle === '') {
        return assets;
    }

    return assets.filter((asset) =>
        [asset.code, asset.name, asset.serial_number, asset.category].some(
            (text) => text?.toLowerCase().includes(needle),
        ),
    );
}

/**
 * Choose a person to give an asset to: the active and probation people (assets.employee-options). `excludeId` keeps
 * the current holder off the list (a transfer).
 */
export function EmployeePicker({
    id,
    label = 'Employee',
    error,
    value,
    onChange,
    excludeId,
}: {
    id: string;
    label?: string;
    error?: string;
    value: AssetPerson | null;
    onChange: (person: AssetPerson) => void;
    excludeId?: number;
}) {
    return (
        <RemotePicker<AssetPerson>
            id={id}
            label={label}
            error={error}
            url={peopleUrl}
            read={readPeople}
            filter={filterPeople}
            excludeId={excludeId}
            selectedId={value?.id ?? null}
            onPick={onChange}
            chosenText={value ? `Chosen: ${personLabel(value)}` : null}
            placeholder="Search by name or employee ID"
            listLabel="Employees"
            loadingText="Loading people…"
            emptyText="No one matches."
            loadFailedText="The list of people could not be loaded."
            renderItem={(person) => (
                <>
                    <span className="truncate">{person.name}</span>
                    <span className="shrink-0 text-xs text-muted-foreground">
                        {person.code}
                    </span>
                </>
            )}
        />
    );
}

/** Choose an asset that can be handed out now (assets.available-options), each shown with its icon. */
export function AvailableAssetPicker({
    id,
    error,
    value,
    onChange,
}: {
    id: string;
    error?: string;
    value: AvailableAsset | null;
    onChange: (asset: AvailableAsset) => void;
}) {
    return (
        <RemotePicker<AvailableAsset>
            id={id}
            label="Asset"
            error={error}
            url={assetsUrl}
            read={readAssets}
            filter={filterAssets}
            selectedId={value?.id ?? null}
            onPick={onChange}
            chosenText={value ? `Chosen: ${value.name} (${value.code})` : null}
            placeholder="Search by asset ID, name or serial number"
            listLabel="Available assets"
            loadingText="Loading assets…"
            emptyText="No available asset matches. Add one on the Assets page first."
            loadFailedText="The list of assets could not be loaded."
            renderItem={(asset) => (
                <>
                    <span className="flex min-w-0 items-center gap-2.5">
                        <AssetIcon
                            category={asset.category}
                            name={asset.name}
                            size="sm"
                        />
                        <span className="grid min-w-0">
                            <span className="truncate">{asset.name}</span>
                            <span className="truncate text-xs font-normal text-muted-foreground">
                                {[
                                    asset.category,
                                    asset.serial_number,
                                    assetConditionLabel(asset.condition),
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                        </span>
                    </span>
                    <span className="shrink-0 text-xs text-muted-foreground">
                        {asset.code}
                    </span>
                </>
            )}
        />
    );
}
