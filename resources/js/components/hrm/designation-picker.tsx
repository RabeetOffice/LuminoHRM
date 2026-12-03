import { useHttp } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import DesignationController from '@/actions/App/Http/Controllers/DesignationController';
import { Input } from '@/components/ui/input';
import { searchDesignations } from '@/lib/designation-search';
import type { DesignationChoice } from '@/lib/designation-search';
import { cn } from '@/lib/utils';

export type CreatedDesignation = DesignationChoice & { department_id: number };

type Props = {
    id: string;
    /** The chosen department's designations (the picker never shows another department's). */
    designations: DesignationChoice[];
    /** The chosen designation's id, '' for none. */
    value: string;
    onChange: (designationId: string) => void;
    /** The chosen department; null while none is chosen (the field is then disabled). */
    department: { id: number; name: string } | null;
    /** Whether "Create ... in <department>" is offered (org.manage, as under Organization). */
    canCreate: boolean;
    /** Called with a designation just created (before onChange selects it), so the page can add it to its list. */
    onCreated: (designation: CreatedDesignation) => void;
    error?: string;
    'aria-describedby'?: string;
};

type Item =
    | { kind: 'designation'; designation: DesignationChoice }
    | { kind: 'create'; name: string };

/**
 * Searchable designation field of the employee form, in the look of the "Reports to" picker (ManagerPicker). Typing
 * filters the department's designations and also lists similar names (lib/designation-search). When none of them is
 * named exactly what was typed, a user who may manage designations gets "Create “<typed>” in <department>": it adds
 * the designation to that department (the Organization rules: a name unique per department, audited) and selects it.
 * Combobox pattern: arrow keys move through the list, Enter picks, Escape closes.
 */
export function DesignationPicker({
    id,
    designations,
    value,
    onChange,
    department,
    canCreate,
    onCreated,
    error,
    'aria-describedby': describedBy,
}: Props) {
    const listId = useId();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [createError, setCreateError] = useState<string | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const http = useHttp<
        { department_id: number; name: string },
        { data: CreatedDesignation }
    >({ department_id: 0, name: '' });

    const disabled = department === null;
    const chosen = designations.find((d) => String(d.id) === value) ?? null;
    const { matches, exact } = searchDesignations(designations, query);
    const typed = query.trim().replace(/\s+/g, ' ');
    const offerCreate =
        canCreate && department !== null && typed !== '' && exact === null;

    const items: Item[] = [
        ...matches.map((designation): Item => ({
            kind: 'designation',
            designation,
        })),
        ...(offerCreate ? [{ kind: 'create', name: typed } as Item] : []),
    ];

    const close = () => {
        setOpen(false);
        setQuery('');
        setActive(0);
    };

    const choose = (designation: DesignationChoice) => {
        onChange(String(designation.id));
        setCreateError(null);
        close();
    };

    const create = (name: string) => {
        if (department === null || http.processing) {
            return;
        }

        setCreateError(null);
        http.transform(() => ({ department_id: department.id, name }));
        http.submit(DesignationController.storeForPicker(), {
            onSuccess: (response) => {
                onCreated(response.data);
                choose(response.data);
            },
            onError: (errors) => {
                setCreateError(
                    errors.name ??
                        errors.department_id ??
                        'The designation could not be created.',
                );
            },
        }).catch(() => {
            // onError (validation) has already said why; anything else gets the general message.
            setCreateError(
                (current) => current ?? 'The designation could not be created.',
            );
        });
    };

    const pick = (item: Item | undefined) => {
        if (item?.kind === 'designation') {
            choose(item.designation);
        } else if (item?.kind === 'create') {
            create(item.name);
        }
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((i) => Math.min(i + 1, Math.max(items.length - 1, 0)));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
        } else if (event.key === 'Enter' && open) {
            event.preventDefault();
            pick(items[active]);
        } else if (event.key === 'Escape' && open) {
            event.preventDefault();
            close();
        }
    };

    const shown = open ? query : (chosen?.name ?? '');
    const optionId = (item: Item) =>
        item.kind === 'designation'
            ? `${listId}-${item.designation.id}`
            : `${listId}-create`;

    const status = http.processing
        ? 'Creating...'
        : items.length === 0
          ? designations.length === 0 && typed === ''
              ? 'This department has no designations yet.'
              : 'No designation found.'
          : '';

    return (
        <div
            ref={box}
            className="relative"
            onBlur={(event) => {
                if (
                    !box.current?.contains(event.relatedTarget as Node | null)
                ) {
                    close();
                }
            }}
        >
            <Input
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={
                    open && items[active] ? optionId(items[active]) : undefined
                }
                aria-invalid={error || createError ? true : undefined}
                aria-describedby={describedBy}
                autoComplete="off"
                disabled={disabled}
                placeholder={
                    chosen ? undefined : 'Search or pick a designation'
                }
                value={shown}
                onFocus={() => setOpen(true)}
                onClick={() => setOpen(true)}
                onChange={(event) => {
                    setOpen(true);
                    setActive(0);
                    setCreateError(null);
                    setQuery(event.target.value);
                }}
                onKeyDown={onKeyDown}
            />
            {open && !disabled && (
                <ul
                    id={listId}
                    role="listbox"
                    aria-label="Designations"
                    className="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-popover p-1 text-popover-foreground shadow-md"
                >
                    {items.map((item, index) => (
                        <li
                            key={optionId(item)}
                            id={optionId(item)}
                            role="option"
                            aria-selected={
                                item.kind === 'designation' &&
                                String(item.designation.id) === value
                            }
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={() => pick(item)}
                            onMouseEnter={() => setActive(index)}
                            className={cn(
                                'flex cursor-pointer items-center gap-2 rounded-sm px-2 py-1.5 text-sm',
                                index === active && 'bg-accent',
                                item.kind === 'create' &&
                                    'border-t font-medium text-primary',
                            )}
                        >
                            {item.kind === 'designation' ? (
                                item.designation.name
                            ) : (
                                <>
                                    <Plus className="size-4 shrink-0" />
                                    <span>
                                        Create “{item.name}” in{' '}
                                        {department?.name}
                                    </span>
                                </>
                            )}
                        </li>
                    ))}
                    {status !== '' && (
                        <li
                            role="presentation"
                            className="px-2 py-1.5 text-sm text-muted-foreground"
                        >
                            {status}
                        </li>
                    )}
                </ul>
            )}
            {createError && (
                <p className="mt-1 text-sm text-destructive" role="alert">
                    {createError}
                </p>
            )}
        </div>
    );
}
