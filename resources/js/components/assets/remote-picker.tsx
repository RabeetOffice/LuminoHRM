import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Field, fieldAria } from '@/components/settings/settings-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const SEARCH_DELAY_MS = 250;

/** At most this many rows are drawn from the up-front list (typing narrows it). */
const SHOWN_MAX = 50;

/** GET a JSON answer; a non-2xx answer is an error. */
async function fetchJson<T>(url: string, signal: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        signal,
    });

    if (!response.ok) {
        throw new Error(`Request failed (${response.status})`);
    }

    return (await response.json()) as T;
}

/** What an options endpoint answers: the rows, and whether the up-front list was cut short. */
export type PickerAnswer<T> = { items: T[]; truncated: boolean };

type Props<T extends { id: number }> = {
    id: string;
    label: string;
    error?: string;
    /** The options endpoint: without a term the up-front list, with one the server's search. */
    url: (term?: string) => string;
    /** Turns the endpoint's JSON into rows. Keep it stable (defined outside the component): it is an effect dependency. */
    read: (json: unknown) => PickerAnswer<T>;
    /** Narrows the up-front list as you type (the server searches instead when that list was cut short). */
    filter: (items: T[], term: string) => T[];
    /** Rows never offered (the person who already holds the asset). */
    excludeId?: number;
    selectedId: number | null;
    onPick: (item: T) => void;
    /** One row of the list. */
    renderItem: (item: T) => ReactNode;
    /** "Chosen: ..." under the list. */
    chosenText: string | null;
    placeholder: string;
    listLabel: string;
    loadingText: string;
    emptyText: string;
    loadFailedText: string;
};

/**
 * A search box over a list fetched when it mounts (mount it only while its dialog is open). With a cut-short list the
 * server does the searching, a moment after typing stops. A failed load or search shows an error line with a retry,
 * never old results or the empty text. Used by the asset dialogs to choose a person (employee-options) or an available
 * asset (available-options).
 */
export function RemotePicker<T extends { id: number }>({
    id,
    label,
    error,
    url,
    read,
    filter,
    excludeId,
    selectedId,
    onPick,
    renderItem,
    chosenText,
    placeholder,
    listLabel,
    loadingText,
    emptyText,
    loadFailedText,
}: Props<T>) {
    const [term, setTerm] = useState('');
    // The up-front list, and whether loading it failed (retry bumps `loadTry`).
    const [list, setList] = useState<PickerAnswer<T> | null>(null);
    const [loadFailed, setLoadFailed] = useState(false);
    const [loadTry, setLoadTry] = useState(0);
    // Server search results are kept with the term they answer, so a result for an old term is never shown for a new one.
    const [found, setFound] = useState<{ term: string; items: T[] } | null>(
        null,
    );
    const [failedFor, setFailedFor] = useState<string | null>(null);
    const [searchTry, setSearchTry] = useState(0);
    const needle = term.trim();
    const listUrl = url();

    useEffect(() => {
        const controller = new AbortController();

        fetchJson<unknown>(listUrl, controller.signal)
            .then((json) => setList(read(json)))
            .catch(() => {
                if (!controller.signal.aborted) {
                    setLoadFailed(true);
                }
            });

        return () => controller.abort();
    }, [listUrl, read, loadTry]);

    const serverSearch = list?.truncated === true && needle !== '';
    const searchUrl = serverSearch ? url(needle) : null;

    useEffect(() => {
        if (searchUrl === null) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetchJson<unknown>(searchUrl, controller.signal)
                .then((json) =>
                    setFound({ term: needle, items: read(json).items }),
                )
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setFailedFor(needle);
                    }
                });
        }, SEARCH_DELAY_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [searchUrl, read, needle, searchTry]);

    const searchFailed = serverSearch && failedFor === needle;
    const searching = serverSearch && !searchFailed && found?.term !== needle;
    const shown = (
        !list
            ? []
            : serverSearch
              ? found?.term === needle
                  ? found.items
                  : []
              : filter(list.items, term).slice(0, SHOWN_MAX)
    ).filter((item) => item.id !== excludeId);

    const retryLoad = () => {
        setLoadFailed(false);
        setLoadTry((n) => n + 1);
    };

    const retrySearch = () => {
        setFailedFor(null);
        setSearchTry((n) => n + 1);
    };

    return (
        <Field id={id} label={label} error={error}>
            <Input
                {...fieldAria(id, error)}
                type="search"
                value={term}
                onChange={(e) => setTerm(e.target.value)}
                placeholder={placeholder}
                autoComplete="off"
            />
            <ul
                role="listbox"
                aria-label={listLabel}
                className="max-h-44 divide-y overflow-y-auto rounded-lg border"
            >
                {loadFailed || searchFailed ? (
                    <li
                        role="alert"
                        className="flex items-center justify-between gap-3 px-3 py-2 text-sm text-destructive"
                    >
                        <span>
                            {loadFailed ? loadFailedText : 'The search failed.'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={loadFailed ? retryLoad : retrySearch}
                        >
                            Try again
                        </Button>
                    </li>
                ) : list === null || searching ? (
                    <li className="px-3 py-2 text-sm text-muted-foreground">
                        {list === null ? loadingText : 'Searching…'}
                    </li>
                ) : shown.length === 0 ? (
                    <li className="px-3 py-2 text-sm text-muted-foreground">
                        {emptyText}
                    </li>
                ) : (
                    shown.map((item) => (
                        <li
                            key={item.id}
                            role="option"
                            aria-selected={selectedId === item.id}
                        >
                            <button
                                type="button"
                                onClick={() => onPick(item)}
                                className={cn(
                                    'flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-muted focus-visible:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset',
                                    selectedId === item.id &&
                                        'bg-muted font-medium',
                                )}
                            >
                                {renderItem(item)}
                            </button>
                        </li>
                    ))
                )}
            </ul>
            <p className="text-xs text-muted-foreground" aria-live="polite">
                {chosenText ?? 'Nothing chosen yet.'}
            </p>
        </Field>
    );
}
