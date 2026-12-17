/**
 * "Ask this role" state kept in sessionStorage, namespaced by user and role, so it survives a
 * reload or a remount of the panel but never leaks to the next person who signs in on the tab:
 *
 * - `orbit.ask.followed.<user>.<role>`: the question that was accepted (run and step ids);
 * - `orbit.ask.pending.<user>.<role>`: the body and Idempotency-Key of a send that has not been
 *   answered with 201, so a resend after a lost answer or a remount repeats the same write;
 * - `orbit.ask.draft.<user>.<role>`: the question being written and the chosen client.
 *
 * `clearAskStorage()` runs on sign-out and when the session ends.
 */
const PREFIX = "orbit.ask.";

export type AskSlot = "followed" | "pending" | "draft";

export function askKey(slot: AskSlot, user: string | number, role: string) {
    return `${PREFIX}${slot}.${String(user)}.${role}`;
}

export function readAsk(
    slot: AskSlot,
    user: string | number,
    role: string,
): unknown {
    try {
        const raw = window.sessionStorage.getItem(askKey(slot, user, role));
        return raw === null ? null : (JSON.parse(raw) as unknown);
    } catch {
        return null;
    }
}

export function writeAsk(
    slot: AskSlot,
    user: string | number,
    role: string,
    value: unknown,
): void {
    try {
        if (value === null)
            window.sessionStorage.removeItem(askKey(slot, user, role));
        else
            window.sessionStorage.setItem(
                askKey(slot, user, role),
                JSON.stringify(value),
            );
    } catch {
        // Storage unavailable: the state lasts as long as the component.
    }
}

export function clearAskStorage(): void {
    try {
        const keys: string[] = [];
        for (let i = 0; i < window.sessionStorage.length; i++) {
            const key = window.sessionStorage.key(i);
            if (key?.startsWith(PREFIX)) keys.push(key);
        }
        for (const key of keys) window.sessionStorage.removeItem(key);
    } catch {
        // Nothing stored.
    }
}
