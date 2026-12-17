import type { Blocker } from "../../api/roles";

/**
 * What a blocker means to the owner. Test mode is a `policy` block whose detail says
 * `test_mode: true` (docs/PROTOCOLS.md section 6): the agent service has no Anthropic key, so no
 * session ran. Paused is the AI pause, not an error.
 */
export type BlockerKind =
    | "test_mode"
    | "workflow_unavailable"
    | "paused"
    | "budget"
    | "policy"
    | "recovery"
    | "human"
    | "other";

function detailObject(detail: unknown): Record<string, unknown> | null {
    return typeof detail === "object" &&
        detail !== null &&
        !Array.isArray(detail)
        ? (detail as Record<string, unknown>)
        : null;
}

export function blockerKind(blocker: Blocker): BlockerKind {
    const detail = detailObject(blocker.detail);
    if (blocker.reason_code === "policy" && detail?.error === "definition_missing") return "workflow_unavailable";
    if (detail?.test_mode === true || blocker.reason_code === "test_mode")
        return "test_mode";
    switch (blocker.reason_code) {
        case "paused":
        case "budget":
        case "policy":
        case "recovery":
        case "human":
            return blocker.reason_code;
        default:
            return "other";
    }
}

/** The blocker's own words, when it has any: a sentence, or `message`/`summary`/`reason` in an object. */
export function blockerDetailText(blocker: Blocker): string | null {
    const { detail } = blocker;
    if (typeof detail === "string") return detail.trim() === "" ? null : detail;
    const obj = detailObject(detail);
    if (!obj) return null;
    for (const field of ["message", "summary", "reason", "detail"]) {
        const v = obj[field];
        if (typeof v === "string" && v.trim() !== "") return v;
    }
    return null;
}
