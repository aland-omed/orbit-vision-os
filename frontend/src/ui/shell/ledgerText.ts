import type { EventRow } from "../../api/schemas";
import { en, type MessageKey } from "../../i18n/en";
import { type Locale, translate } from "../../i18n/i18n";

export interface LedgerNames {
    /** Localized role name for a role key. */
    role: (key: string) => string;
    /** Display name for the actor (`user:<id>`, `system`, `codex`, `role:<key>`). */
    actor: (row: EventRow) => string;
}

function stringField(
    payload: Record<string, unknown>,
    ...keys: string[]
): string | null {
    for (const k of keys) {
        const v = payload[k];
        if (typeof v === "string" && v !== "") return v;
    }
    return null;
}

/**
 * A ledger line in the reader's language, built from the event type and the row's own fields.
 * When the type has no template, or a value the template needs is missing, the server's summary
 * is used as written (`localized: false`).
 */
export function ledgerLine(
    row: EventRow,
    locale: Locale,
    names: LedgerNames,
): { text: string; localized: boolean } {
    // A block for the AI pause is not an error: it gets its own line (reason `paused`).
    const key =
        row.type === "step.blocked" && row.payload.reason_code === "paused"
            ? "event.step.paused"
            : `event.${row.type}`;
    if (!(key in en)) return { text: row.summary, localized: false };
    const template = en[key as MessageKey];

    const roleKey =
        row.role_key ??
        (row.actor.startsWith("role:") ? row.actor.slice(5) : null);
    const workflowKey = stringField(row.payload, "workflow", "definition_key");
    const values: Record<string, string> = {};
    if (roleKey) values.role = names.role(roleKey);
    values.actor = names.actor(row);
    if (workflowKey) {
        const wk = `workflow.${workflowKey}`;
        values.workflow =
            wk in en ? translate(locale, wk as MessageKey) : workflowKey;
    }

    // Names keep their own direction inside the sentence (first-strong isolate), so a Latin name
    // at the start of a Sorani or Arabic line does not flip the line to left-to-right.
    for (const k of Object.keys(values)) values[k] = `\u2068${values[k]}\u2069`;

    const needed = [...template.matchAll(/\{(\w+)\}/g)].map((m) => m[1] ?? "");
    if (needed.some((n) => values[n] === undefined))
        return { text: row.summary, localized: false };
    return {
        text: translate(locale, key as MessageKey, values),
        localized: true,
    };
}
