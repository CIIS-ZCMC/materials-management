import { Check, ChevronDown } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';

// `detail` is a second, smaller line that is searched too.
type Supplier = {
    id: number;
    name: string;
    is_active: boolean;
    detail?: string;
};

type Props = {
    id: string;
    options: Supplier[];
    value: string; // the chosen supplier id, '' = none
    onChange: (value: string) => void;
    required?: boolean;
    placeholder?: string;
    emptyMessage?: string;
};

const tidy = (text: string) => text.toLowerCase().replace(/\s+/g, ' ').trim();

/**
 * Supplier picker of the PO form, also used to pick inspectors on a delivery. The whole list is already on the page, so it filters here.
 *  - Click or focus: every supplier shows. Type: names starting with the text first, then containing it.
 *  - Arrow Up / Down move the highlight, Enter picks it, Escape closes. Enter never submits the form.
 *  - Leaving without picking keeps the supplier chosen before.
 */
export default function SupplierSearchBox({
    id,
    options,
    value,
    onChange,
    required = true,
    placeholder = 'Type to search suppliers',
    emptyMessage = 'No supplier matches.',
}: Props) {
    const [query, setQuery] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const box = useRef<HTMLDivElement>(null);
    const listId = useId();

    const selected = options.find((s) => String(s.id) === value);
    const label = (s: Supplier) =>
        s.is_active ? s.name : `${s.name} (inactive)`;

    const term = tidy(query);
    const starts = options.filter((s) => tidy(s.name).startsWith(term));
    const contains = options.filter(
        (s) =>
            !tidy(s.name).startsWith(term) &&
            tidy(`${s.name} ${s.detail ?? ''}`).includes(term),
    );
    const hits = [...starts, ...contains];

    const show = () => {
        if (open) {
            return;
        }

        setQuery('');
        setActive(
            Math.max(
                options.findIndex((s) => String(s.id) === value),
                0,
            ),
        );
        setOpen(true);
    };

    const pick = (supplier: Supplier) => {
        onChange(String(supplier.id));
        setOpen(false);
    };

    // Close the list when you click somewhere else.
    useEffect(() => {
        const close = (event: MouseEvent) => {
            if (box.current && !box.current.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    // Keep the highlighted row visible.
    useEffect(() => {
        if (open) {
            document
                .getElementById(`${listId}-opt-${active}`)
                ?.scrollIntoView({ block: 'nearest' });
        }
    }, [active, open, listId]);

    const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();

            if (!open) {
                show();
            } else {
                const step = e.key === 'ArrowDown' ? 1 : -1;
                setActive((a) =>
                    Math.max(0, Math.min(a + step, hits.length - 1)),
                );
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();

            if (open && hits[active]) {
                pick(hits[active]);
            }
        } else if (e.key === 'Escape') {
            if (open) {
                e.preventDefault();
                setOpen(false);
            }
        } else if (e.key === 'Tab') {
            setOpen(false);
        }
    };

    return (
        <div ref={box} className="relative">
            <Input
                id={id}
                value={open ? query : selected ? label(selected) : ''}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setActive(0);
                    setOpen(true);
                }}
                onFocus={show}
                onClick={show}
                onKeyDown={onKeyDown}
                placeholder={
                    selected ? label(selected) : placeholder
                }
                required={required && !selected}
                autoComplete="off"
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={
                    open && hits[active] ? `${listId}-opt-${active}` : undefined
                }
                className="pr-8"
            />
            <ChevronDown className="pointer-events-none absolute top-2.5 right-2.5 size-4 text-muted-foreground" />

            {open && (
                <ul
                    id={listId}
                    role="listbox"
                    className="absolute z-20 mt-1 max-h-64 w-full overflow-x-hidden overflow-y-auto rounded-md border bg-popover p-1 text-sm shadow-md"
                >
                    {hits.length === 0 ? (
                        <li className="px-2 py-1.5 text-muted-foreground">
                            {emptyMessage}
                        </li>
                    ) : (
                        hits.map((s, index) => (
                            <li key={s.id} role="presentation">
                                <button
                                    id={`${listId}-opt-${index}`}
                                    type="button"
                                    tabIndex={-1}
                                    role="option"
                                    aria-selected={String(s.id) === value}
                                    className={`flex w-full items-center justify-between gap-2 rounded-sm px-2 py-1.5 text-left ${index === active ? 'bg-accent' : ''}`}
                                    onMouseMove={() => setActive(index)}
                                    onClick={() => pick(s)}
                                >
                                    <span className="break-words">
                                        {label(s)}
                                        {s.detail && (
                                            <span className="block text-xs text-muted-foreground">
                                                {s.detail}
                                            </span>
                                        )}
                                    </span>
                                    {String(s.id) === value && (
                                        <Check className="size-4 shrink-0" />
                                    )}
                                </button>
                            </li>
                        ))
                    )}
                </ul>
            )}
        </div>
    );
}
