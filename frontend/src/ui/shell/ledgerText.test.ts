import { describe, expect, it } from "vitest";
import type { EventRow } from "../../api/schemas";
import { en } from "../../i18n/en";
import { type Locale, translate } from "../../i18n/i18n";
import { ledgerLine, type LedgerNames } from "./ledgerText";

function row(type: string, extra: Partial<EventRow> = {}): EventRow {
    return {
        seq: 1,
        id: "x",
        type,
        occurred_at: "2026-11-02T07:00:00Z",
        run_id: null,
        step_id: null,
        role_key: null,
        client_id: null,
        actor: "system",
        summary: "server summary",
        payload: {},
        source: "laravel",
        ...extra,
    };
}

/** The line with the directional isolates around names removed, for comparison. */
const plain = (r: { text: string; localized: boolean }) => ({ ...r, text: r.text.replace(/[\u2068\u2069]/g, "") });

const names = (locale: Locale): LedgerNames => ({
    role: (key) => translate(locale, `role.${key}` as "role.researcher"),
    actor: (r) =>
        r.actor === "user:1"
            ? "Orbit Owner"
            : translate(locale, "ledger.actor.system"),
});

// docs/PROTOCOLS.md section 1: every event type the platform records.
const TYPES = [
    "run.created",
    "step.queued",
    "step.started",
    "tool.invoked",
    "tool.denied",
    "subagent.started",
    "subagent.completed",
    "consultation.requested",
    "consultation.answered",
    "artifact.created",
    "artifact.versioned",
    "handoff.created",
    "review.requested",
    "review.completed",
    "revision.started",
    "approval.requested",
    "approval.recorded",
    "step.blocked",
    "step.failed",
    "step.recovered",
    "step.awaiting_approval",
    "step.completed",
    "run.completed",
    "run.cancelled",
    "codex.task.started",
    "codex.task.completed",
    "codex.task.failed",
    "codex.file.changed",
    "render.completed",
    "publish.scheduled",
    "publish.completed",
    "publish.failed",
    "session.resumed",
    "system.ai_paused",
    "system.ai_resumed",
];

describe("ledgerLine", () => {
    it("writes a paused block as a pause, not as an error, and the approval-owed line", () => {
        for (const locale of ["en", "ckb", "ar"] as const) {
            const paused = plain(
                ledgerLine(
                    row("step.blocked", {
                        role_key: "researcher",
                        payload: { reason_code: "paused" },
                    }),
                    locale,
                    names(locale),
                ),
            );
            expect(paused.localized).toBe(true);
            expect(paused.text).toBe(
                translate(locale, "event.step.paused", {
                    role: translate(locale, "role.researcher"),
                }),
            );
            const blocked = plain(
                ledgerLine(
                    row("step.blocked", {
                        role_key: "researcher",
                        payload: { reason_code: "budget" },
                    }),
                    locale,
                    names(locale),
                ),
            );
            expect(blocked.text).not.toBe(paused.text);
            const owed = ledgerLine(
                row("step.awaiting_approval", { role_key: "writer" }),
                locale,
                names(locale),
            );
            expect(owed.localized).toBe(true);
        }
    });

    it("has a template for every event type in docs/PROTOCOLS.md", () => {
        for (const type of TYPES)
            expect(`event.${type}` in en, type).toBe(true);
    });

    it("writes the pause line in each locale from the type, not the server summary", () => {
        const r = row("system.ai_paused", {
            actor: "user:1",
            summary: "AI paused by Orbit Owner",
        });
        expect(plain(ledgerLine(r, "en", names("en")))).toEqual({
            text: "Orbit Owner paused AI work",
            localized: true,
        });
        expect(plain(ledgerLine(r, "ckb", names("ckb"))).text).toBe(
            "Orbit Owner کاری AI ـی ڕاگرت",
        );
        expect(plain(ledgerLine(r, "ar", names("ar"))).text).toBe(
            "أوقف Orbit Owner عمل الذكاء الاصطناعي مؤقتًا",
        );
    });

    it("uses the localized role name", () => {
        const r = row("step.started", {
            role_key: "researcher",
            actor: "system",
        });
        expect(plain(ledgerLine(r, "en", names("en"))).text).toBe(
            "Researcher started working",
        );
        expect(plain(ledgerLine(r, "ckb", names("ckb"))).text).toBe(
            "توێژەر دەستی بە کار کرد",
        );
        expect(plain(ledgerLine(r, "ar", names("ar"))).text).toBe("بدأ الباحث العمل");
    });

    it("names the workflow from the payload when it is known, and keeps an unknown key as is", () => {
        expect(
            plain(ledgerLine(
                row("run.created", { payload: { workflow: "occasion_brief" } }),
                "en",
                names("en"),
            )).text,
        ).toBe("Run started: occasion brief");
        expect(
            plain(ledgerLine(
                row("run.created", { payload: { workflow: "w9_custom" } }),
                "en",
                names("en"),
            )).text,
        ).toBe("Run started: w9_custom");
    });

    it("isolates names so a Latin name does not flip a right-to-left line", () => {
        const r = row("system.ai_paused", { actor: "user:1" });
        expect(ledgerLine(r, "ckb", names("ckb")).text.startsWith("\u2068Orbit Owner\u2069")).toBe(true);
    });

    it("falls back to the server summary for unknown types or missing values", () => {
        expect(ledgerLine(row("custom.thing"), "ar", names("ar"))).toEqual({
            text: "server summary",
            localized: false,
        });
        // step.started needs a role; without one the summary is used.
        expect(ledgerLine(row("step.started"), "en", names("en"))).toEqual({
            text: "server summary",
            localized: false,
        });
        // run.created needs a workflow.
        expect(
            ledgerLine(row("run.created"), "ckb", names("ckb")).localized,
        ).toBe(false);
    });
});
