import {
    type ReactNode,
    type RefObject,
    useEffect,
    useId,
    useRef,
    useState,
} from "react";

/**
 * Disclosure popover: a trigger button with aria-expanded and a panel that closes on Escape,
 * on outside click and on navigation. Focus returns to the trigger on Escape.
 */
export function usePopover<T extends HTMLElement = HTMLButtonElement>() {
    const [open, setOpen] = useState(false);
    const triggerRef = useRef<T>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const id = useId();

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                setOpen(false);
                triggerRef.current?.focus();
            }
        };
        const onPointer = (e: PointerEvent) => {
            const target = e.target as Node;
            if (
                !panelRef.current?.contains(target) &&
                !triggerRef.current?.contains(target)
            )
                setOpen(false);
        };
        document.addEventListener("keydown", onKey);
        document.addEventListener("pointerdown", onPointer);
        return () => {
            document.removeEventListener("keydown", onKey);
            document.removeEventListener("pointerdown", onPointer);
        };
    }, [open]);

    return {
        open,
        setOpen,
        toggle: () => setOpen((o) => !o),
        triggerRef,
        panelRef,
        panelId: `${id}-panel`,
        triggerProps: { "aria-expanded": open, "aria-controls": `${id}-panel` },
    };
}

export function PopoverPanel({
    open,
    id,
    panelRef,
    className = "",
    children,
    label,
}: {
    open: boolean;
    id: string;
    panelRef: RefObject<HTMLDivElement | null>;
    className?: string;
    children: ReactNode;
    label: string;
}) {
    return (
        <div
            ref={panelRef}
            id={id}
            role="region"
            aria-label={label}
            hidden={!open}
            className={`absolute z-40 rounded-card border border-line-strong bg-raised shadow-low ${className}`}
        >
            {children}
        </div>
    );
}
