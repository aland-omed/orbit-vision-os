import { useEffect, useRef, useState, type KeyboardEvent } from "react";
import { ApiError } from "../api/http";

export const tabButton = "rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

export function useLoad<T>(load: (() => Promise<T>) | null, key: string, reload = 0) {
    const [state, setState] = useState<{ data: T | null; error: string | null }>({ data: null, error: null });
    useEffect(() => {
        if (!load) return;
        let cancelled = false;
        load()
            .then((data) => !cancelled && setState({ data, error: null }))
            .catch((err: unknown) => !cancelled && setState({ data: null, error: err instanceof ApiError ? err.message : String(err) }));
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, reload]);
    return state;
}

/** A WAI-ARIA tablist whose arrow keys follow the visual order (mirrored in RTL). */
export function Tabs<T extends string>({ label, ids, selected, onSelect, name }: { label: string; ids: readonly T[]; selected: T; onSelect: (id: T) => void; name: (id: T) => string }) {
    const refs = useRef<Partial<Record<T, HTMLButtonElement | null>>>({});
    const onKey = (e: KeyboardEvent, index: number) => {
        const step = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
        if (step === 0) return;
        e.preventDefault();
        const rtl = document.documentElement.dir === "rtl";
        const next = ids[(index + (rtl ? -step : step) + ids.length) % ids.length];
        if (next === undefined) return;
        onSelect(next);
        refs.current[next]?.focus();
    };
    return (
        <div role="tablist" aria-label={label} className="flex flex-wrap gap-2">
            {ids.map((id, i) => (
                <button
                    key={id}
                    ref={(el) => {
                        refs.current[id] = el;
                    }}
                    role="tab"
                    aria-selected={selected === id}
                    tabIndex={selected === id ? 0 : -1}
                    onClick={() => onSelect(id)}
                    onKeyDown={(e) => onKey(e, i)}
                    className={`${tabButton} ${selected === id ? "border-accent" : ""}`}
                >
                    {name(id)}
                </button>
            ))}
        </div>
    );
}

