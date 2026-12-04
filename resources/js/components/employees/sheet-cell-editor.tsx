import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { createPortal } from 'react-dom';
import { filterOptions } from '@/lib/sheet-grid';
import type { Option } from '@/lib/sheet-grid';
import { cn } from '@/lib/utils';

/** Which way Enter / Tab take the selection after the edit ends. */
export type Move = 'down' | 'up' | 'right' | 'left' | null;

type CommonProps = {
    /** What the field starts with: the typed key, or the cell's own text. */
    initial: string;
    onCancel: () => void;
};

type TextProps = CommonProps & {
    placeholder?: string;
    onCommit: (text: string, move: Move) => void;
};

/**
 * The in-cell editor of a text, date, month or number cell. Enter and Tab keep the text and move on, Escape drops it,
 * and so does nothing else: leaving the cell by clicking elsewhere keeps the text, as a sheet does.
 */
export function TextCellEditor({
    initial,
    placeholder,
    onCommit,
    onCancel,
}: TextProps) {
    const input = useRef<HTMLInputElement>(null);
    const done = useRef(false);
    const [text, setText] = useState(initial);

    useEffect(() => {
        const el = input.current;

        if (el) {
            el.focus();
            el.setSelectionRange(el.value.length, el.value.length);
        }
    }, []);

    const finish = (move: Move) => {
        if (!done.current) {
            done.current = true;
            onCommit(text, move);
        }
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        e.stopPropagation(); // the grid does not see keys typed into a cell

        if (e.key === 'Enter') {
            e.preventDefault();
            finish(e.shiftKey ? 'up' : 'down');
        } else if (e.key === 'Tab') {
            e.preventDefault();
            finish(e.shiftKey ? 'left' : 'right');
        } else if (e.key === 'Escape') {
            e.preventDefault();

            if (!done.current) {
                done.current = true;
                onCancel();
            }
        }
    };

    return (
        <input
            ref={input}
            value={text}
            placeholder={placeholder}
            onChange={(e) => setText(e.target.value)}
            onKeyDown={onKeyDown}
            onBlur={() => finish(null)}
            className="absolute inset-0 z-10 w-full bg-background px-2 text-sm text-foreground outline-2 -outline-offset-2 outline-primary"
            aria-label="Cell value"
        />
    );
}

type SelectProps = CommonProps & {
    options: Option[];
    /** The first choice, the empty value ("No one"), or undefined when the cell cannot be empty. */
    emptyLabel?: string;
    value: Option['value'];
    onCommit: (value: Option['value'], move: Move) => void;
};

const EMPTY = Symbol('empty');

/**
 * The in-cell editor of a select cell: a search field and a list under the cell (outside the grid, so the grid's own
 * scrolling does not cut it). Arrow keys move through the list, Enter or Tab choose, Escape closes without a change.
 */
export function SelectCellEditor({
    initial,
    options,
    emptyLabel,
    value,
    onCommit,
    onCancel,
}: SelectProps) {
    const input = useRef<HTMLInputElement>(null);
    const done = useRef(false);
    const [query, setQuery] = useState(initial);
    // With nothing typed, the list starts on the cell's current choice.
    const [active, setActive] = useState(() => {
        if (initial !== '') {
            return 0;
        }

        const offset = emptyLabel === undefined ? 0 : 1;

        if (value === null) {
            return 0;
        }

        const at = filterOptions(options, '').findIndex(
            (o) => o.value === value,
        );

        return at < 0 ? 0 : at + offset;
    });
    const [box, setBox] = useState<{
        left: number;
        top: number;
        width: number;
    } | null>(null);

    const matches = filterOptions(options, query);
    const choices: { key: string | symbol; option: Option | null }[] = [
        ...(emptyLabel !== undefined && query.trim() === ''
            ? [{ key: EMPTY, option: null }]
            : []),
        ...matches.map((option) => ({ key: String(option.value), option })),
    ];

    useEffect(() => {
        const el = input.current;

        if (el) {
            el.focus();
            el.setSelectionRange(el.value.length, el.value.length);
        }
    }, []);

    // The list sits under the cell, and follows it while the grid scrolls.
    useLayoutEffect(() => {
        const place = () => {
            const rect = input.current?.getBoundingClientRect();

            if (rect) {
                setBox({
                    left: rect.left,
                    top: rect.bottom,
                    width: Math.max(rect.width, 220),
                });
            }
        };

        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, []);

    const choose = (index: number, move: Move) => {
        const choice = choices[index];

        if (choice === undefined || done.current) {
            return;
        }

        done.current = true;
        onCommit(choice.option === null ? null : choice.option.value, move);
    };

    const cancel = () => {
        if (!done.current) {
            done.current = true;
            onCancel();
        }
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        e.stopPropagation();

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActive((a) => Math.min(a + 1, choices.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((a) => Math.max(a - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            choose(active, e.shiftKey ? 'up' : 'down');
        } else if (e.key === 'Tab') {
            e.preventDefault();
            choose(active, e.shiftKey ? 'left' : 'right');
        } else if (e.key === 'Escape') {
            e.preventDefault();
            cancel();
        }
    };

    return (
        <>
            <input
                ref={input}
                value={query}
                role="combobox"
                aria-expanded
                aria-autocomplete="list"
                onChange={(e) => {
                    setQuery(e.target.value);
                    setActive(0);
                }}
                onKeyDown={onKeyDown}
                onBlur={cancel}
                className="absolute inset-0 z-10 w-full bg-background px-2 text-sm text-foreground outline-2 -outline-offset-2 outline-primary"
                aria-label="Search the choices"
            />
            {box &&
                createPortal(
                    <ul
                        role="listbox"
                        // A click must not blur the field first (that would close the list before the click lands).
                        onMouseDown={(e) => e.preventDefault()}
                        style={{
                            left: box.left,
                            top: box.top,
                            minWidth: box.width,
                        }}
                        className="fixed z-50 max-h-56 overflow-auto rounded-md border bg-popover p-1 text-sm text-popover-foreground shadow-md"
                    >
                        {choices.length === 0 && (
                            <li className="px-2 py-1.5 text-muted-foreground">
                                No match
                            </li>
                        )}
                        {choices.map((choice, i) => (
                            <li
                                key={String(choice.key)}
                                role="option"
                                aria-selected={i === active}
                                ref={(el) => {
                                    if (el && i === active) {
                                        el.scrollIntoView({ block: 'nearest' });
                                    }
                                }}
                                onMouseEnter={() => setActive(i)}
                                onClick={() => choose(i, null)}
                                className={cn(
                                    'cursor-default rounded-sm px-2 py-1.5 whitespace-nowrap',
                                    i === active &&
                                        'bg-accent text-accent-foreground',
                                    choice.option === null &&
                                        'text-muted-foreground',
                                )}
                            >
                                {choice.option === null
                                    ? emptyLabel
                                    : choice.option.label}
                            </li>
                        ))}
                    </ul>,
                    document.body,
                )}
        </>
    );
}
