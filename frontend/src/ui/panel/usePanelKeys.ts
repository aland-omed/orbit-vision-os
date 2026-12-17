import { type RefObject, useEffect, useRef } from "react";

const FOCUSABLE = [
    "a[href]",
    "button:not([disabled])",
    "input:not([disabled]):not([type=hidden])",
    "select:not([disabled])",
    "textarea:not([disabled])",
    "summary",
    "[tabindex]:not([tabindex='-1'])",
].join(",");

export function focusableIn(root: HTMLElement): HTMLElement[] {
    return [...root.querySelectorAll<HTMLElement>(FOCUSABLE)].filter(
        (el) => !el.closest("[hidden],[inert]"),
    );
}

/**
 * Keyboard for the agent panel, a non-modal dialog (docs/UI-UX.md):
 *
 * - while focus is inside the panel, Escape calls `onEscape` and Tab / Shift+Tab wrap around;
 * - outside the panel nothing is captured: the office, the ledger and the top bar keep their keys;
 * - F6 (or Shift+F6) moves focus between the panel and the work area (`onLeave` picks the target);
 * - `focusRequest` moves focus into the panel (onto `initial`) each time it changes to a new
 *   non-zero value, so a user's open or role switch lands in the panel, a URL restore does not.
 */
export function usePanelKeys(
    ref: RefObject<HTMLElement | null>,
    {
        onEscape,
        onLeave,
        initial,
        focusRequest,
    }: {
        onEscape: () => void;
        onLeave: () => void;
        initial: RefObject<HTMLElement | null>;
        focusRequest: number;
    },
): void {
    const handlers = useRef({ onEscape, onLeave });
    useEffect(() => {
        handlers.current = { onEscape, onLeave };
    }, [onEscape, onLeave]);

    const enter = useRef(() => {
        const root = ref.current;
        if (root) (initial.current ?? focusableIn(root)[0] ?? root).focus();
    });

    useEffect(() => {
        if (focusRequest > 0) enter.current();
    }, [focusRequest]);

    useEffect(() => {
        const root = ref.current;
        if (!root) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                e.preventDefault();
                handlers.current.onEscape();
                return;
            }
            if (e.key !== "Tab") return;
            const items = focusableIn(root);
            const first = items[0];
            const last = items.at(-1);
            if (!first || !last) return;
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        };
        const onF6 = (e: KeyboardEvent) => {
            if (e.key !== "F6") return;
            e.preventDefault();
            const active = document.activeElement;
            if (active instanceof Node && root.contains(active))
                handlers.current.onLeave();
            else enter.current();
        };
        root.addEventListener("keydown", onKey);
        document.addEventListener("keydown", onF6);
        return () => {
            root.removeEventListener("keydown", onKey);
            document.removeEventListener("keydown", onF6);
        };
    }, [ref]);
}
