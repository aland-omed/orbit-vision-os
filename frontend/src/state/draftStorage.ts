/**
 * Director and approval drafts kept in sessionStorage, namespaced by user, so a reload or a
 * remount repeats the same write with the same Idempotency-Key, and nothing leaks to the next
 * person who signs in on the tab (as `askStorage` does for "Ask this role"):
 *
 * - `orbit.director.draft.<user>`: the message being written and its attachments;
 * - `orbit.director.pending.<user>`: the body and key of a send not yet answered with 2xx;
 * - `orbit.approval.pending.<user>.<approval>`: the decision body and key not yet answered;
 * - `orbit.approval.result.<user>.<approval>`: the recorded answer, shown after a reload.
 *
 * `clearDraftStorage()` runs on sign-out and when the session ends.
 */
const PREFIXES = ["orbit.director.", "orbit.approval."] as const;

export function draftKey(
    area: "director" | "approval",
    slot: string,
    user: string | number,
    id?: string,
): string {
    return `orbit.${area}.${slot}.${String(user)}${id === undefined ? "" : `.${id}`}`;
}

export function readDraft(key: string): unknown {
    try {
        const raw = window.sessionStorage.getItem(key);
        return raw === null ? null : (JSON.parse(raw) as unknown);
    } catch {
        return null;
    }
}

export function writeDraft(key: string, value: unknown): void {
    try {
        if (value === null) window.sessionStorage.removeItem(key);
        else window.sessionStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage unavailable: the state lasts as long as the component.
    }
}

export function clearDraftStorage(): void {
    try {
        const keys: string[] = [];
        for (let i = 0; i < window.sessionStorage.length; i++) {
            const key = window.sessionStorage.key(i);
            if (key && PREFIXES.some((p) => key.startsWith(p))) keys.push(key);
        }
        for (const key of keys) window.sessionStorage.removeItem(key);
    } catch {
        // Nothing stored.
    }
}

/**
 * The key for a write: the stored one when the body is the same as the unanswered send,
 * otherwise a new one, stored before the request so a reload repeats it.
 */
export function pendingKey(storageKey: string, body: string): string {
    const stored = readDraft(storageKey);
    if (
        typeof stored === "object" &&
        stored !== null &&
        "body" in stored &&
        "key" in stored &&
        stored.body === body &&
        typeof stored.key === "string"
    )
        return stored.key;
    const key = crypto.randomUUID();
    writeDraft(storageKey, { body, key });
    return key;
}
