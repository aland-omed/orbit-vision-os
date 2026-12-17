import type { Point } from "./layout";

/** docs/UI-UX.md motion tokens. */
export const OFFICE_TRANSITION_MS = 400;
/** Movement transitions (walk, consultation line, brief, approval, celebration) last 900 ms (p5.movement). */
export const OFFICE_MOVE_MS = 900;
export const ORBIT_EASING: [number, number, number, number] = [
    0.2, 0.8, 0.2, 1,
];

/**
 * CSS-style cubic-bezier easing: x(t) is solved for the input progress with Newton steps and a
 * bisection fallback, then y(t) is returned. Same curve as `cubic-bezier(0.2, 0.8, 0.2, 1)`.
 */
export function cubicBezier(
    x1: number,
    y1: number,
    x2: number,
    y2: number,
): (p: number) => number {
    const cx = 3 * x1;
    const bx = 3 * (x2 - x1) - cx;
    const ax = 1 - cx - bx;
    const cy = 3 * y1;
    const by = 3 * (y2 - y1) - cy;
    const ay = 1 - cy - by;
    const x = (t: number) => ((ax * t + bx) * t + cx) * t;
    const y = (t: number) => ((ay * t + by) * t + cy) * t;
    const dx = (t: number) => (3 * ax * t + 2 * bx) * t + cx;
    return (p: number) => {
        if (p <= 0) return 0;
        if (p >= 1) return 1;
        let t = p;
        for (let i = 0; i < 6; i++) {
            const err = x(t) - p;
            if (Math.abs(err) < 1e-5) return y(t);
            const d = dx(t);
            if (Math.abs(d) < 1e-6) break;
            t -= err / d;
        }
        let lo = 0;
        let hi = 1;
        t = p;
        for (let i = 0; i < 30; i++) {
            const v = x(t);
            if (Math.abs(v - p) < 1e-5) break;
            if (v < p) lo = t;
            else hi = t;
            t = (lo + hi) / 2;
        }
        return y(t);
    };
}

export const orbitEase = cubicBezier(...ORBIT_EASING);

/** Dossier position at `elapsed` ms: eased along the straight line with a small lift in the middle. */
export function dossierAt(
    from: Point,
    to: Point,
    elapsed: number,
    duration = OFFICE_TRANSITION_MS,
): Point & { done: boolean } {
    const p = Math.max(0, Math.min(1, elapsed / duration));
    const e = orbitEase(p);
    const lift = Math.sin(Math.PI * e) * 22;
    return {
        x: from.x + (to.x - from.x) * e,
        y: from.y + (to.y - from.y) * e - lift,
        done: p >= 1,
    };
}

/** `prefers-reduced-motion: reduce`, read now. */
export function prefersReducedMotion(): boolean {
    return (
        typeof window !== "undefined" &&
        typeof window.matchMedia === "function" &&
        window.matchMedia("(prefers-reduced-motion: reduce)").matches
    );
}
