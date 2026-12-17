import type { RoleState } from "../api/schemas";

export type AmbientGesture =
    | "rest"
    | "coffee"
    | "stretch"
    | "ponder"
    | "typingA"
    | "typingB"
    | "frustrated";
export function identitySeed(key: string): number {
    let seed = 2166136261;
    for (const char of key)
        seed = Math.imul(seed ^ char.charCodeAt(0), 16777619);
    return seed >>> 0;
}
/** Cosmetic only. Never changes a role state or creates an office transition. */
export function gestureAt(
    key: string,
    state: RoleState,
    elapsedMs: number,
    observedWorkingMs = 0,
    paused = false,
): AmbientGesture {
    if (paused || state === "queued") return "rest";
    const seed = identitySeed(key);
    const phase = (elapsedMs + (seed % 23000)) % 23000;
    if (state === "blocked" || state === "failed")
        return phase < 4500 ? "frustrated" : "ponder";
    if (state === "working") {
        if (observedWorkingMs >= 120000 && phase < 2500) return "frustrated";
        return Math.floor(elapsedMs / 220 + seed) % 2 === 0
            ? "typingA"
            : "typingB";
    }
    if (phase < 4200) return "coffee";
    if (phase < 7000) return "stretch";
    if (phase < 10000) return "ponder";
    return "rest";
}
