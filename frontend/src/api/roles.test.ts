import { describe, expect, it } from "vitest";
import { EMPTY_TABS, RESEARCHER } from "../test/fakeApi";
import {
    askAnswerSchema,
    askResultSchema,
    isPanelTab,
    PANEL_TABS,
    rolePanelSchema,
    roleStepPanelSchema,
    stopRunSchema,
} from "./roles";

const nowStep = {
    step_id: "s1",
    run_id: "r1",
    client_id: "c1",
    client_name: "Zagros Coffee",
    definition_key: "occasion_brief",
    step_key: "research",
    status: "blocked",
    attempt: 1,
    started_at: "2026-11-02T07:00:00Z",
    heartbeat_at: null,
    last_tool: {
        tool: "mcp__orbit__web_search",
        ok: true,
        at: "2026-11-02T07:01:00Z",
    },
    blocker: { reason_code: "policy", detail: { test_mode: true } },
    awaiting_approval_kind: null,
};

describe("agent panel schemas (docs/API-CONTRACTS.md, GET /roles/{key})", () => {
    it("accepts an empty answer for every tab: an empty tab is a real, empty list", () => {
        for (const tab of PANEL_TABS) {
            const parsed = rolePanelSchema(tab).safeParse({
                role: RESEARCHER,
                tab,
                data: EMPTY_TABS[tab],
            });
            expect(parsed.success, tab).toBe(true);
        }
    });

    it("reads a Now step with its last tool, blocker and owed approval", () => {
        const parsed = rolePanelSchema("now").parse({
            role: RESEARCHER,
            tab: "now",
            data: { steps: [nowStep] },
        });
        expect(parsed.data.steps[0]?.blocker).toEqual({
            reason_code: "policy",
            detail: { test_mode: true },
        });
        expect(parsed.data.steps[0]?.last_tool?.tool).toBe(
            "mcp__orbit__web_search",
        );
    });

    it("refuses a tab answer that does not match the requested tab", () => {
        expect(
            rolePanelSchema("now").safeParse({
                role: RESEARCHER,
                tab: "history",
                data: EMPTY_TABS.history,
            }).success,
        ).toBe(false);
        expect(
            rolePanelSchema("now").safeParse({
                role: RESEARCHER,
                tab: "now",
                data: { steps: [{ ...nowStep, attempt: "1" }] },
            }).success,
        ).toBe(false);
    });

    it("reads history with its cursor, and outputs with a truncation flag", () => {
        const history = rolePanelSchema("history").parse({
            role: RESEARCHER,
            tab: "history",
            data: {
                steps: [
                    {
                        step_id: "s0",
                        run_id: "r0",
                        client_name: null,
                        definition_key: "occasion_brief",
                        step_key: "research",
                        status: "completed",
                        attempt: 1,
                        started_at: null,
                        ended_at: "2026-11-01T07:00:00Z",
                        duration_s: 42,
                    },
                ],
                next_before: "s0",
            },
        });
        expect(history.data.next_before).toBe("s0");
        const outputs = rolePanelSchema("outputs").parse({
            role: RESEARCHER,
            tab: "outputs",
            data: {
                outputs: [
                    {
                        step_id: "s0",
                        run_id: "r0",
                        client_name: "Zagros Coffee",
                        step_key: "research",
                        completed_at: "2026-11-01T07:00:00Z",
                        summary_for_next_role: null,
                        output: '{"occasions": [{"na',
                        truncated: true,
                    },
                ],
            },
        });
        expect(outputs.data.outputs[0]?.truncated).toBe(true);
    });

    it("cost amounts are decimal strings, always estimates; PHP's empty map `[]` reads as {}", () => {
        const ok = rolePanelSchema("cost").parse({
            role: RESEARCHER,
            tab: "cost",
            data: EMPTY_TABS.cost,
        });
        expect(ok.data.by_model).toEqual({});
        expect(
            rolePanelSchema("cost").safeParse({
                role: RESEARCHER,
                tab: "cost",
                data: { ...(EMPTY_TABS.cost as object), month_usd: 1.5 },
            }).success,
        ).toBe(false);
        expect(
            rolePanelSchema("cost").safeParse({
                role: RESEARCHER,
                tab: "cost",
                data: { ...(EMPTY_TABS.cost as object), estimate: false },
            }).success,
        ).toBe(false);
    });

    it("interactions: direction is in or out only", () => {
        const handoff = {
            id: "h1",
            direction: "sideways",
            other_role: "strategist",
            step_id: "s1",
            run_id: "r1",
            client_id: "c1",
            client_name: "Zagros Coffee",
            from_step_key: "research",
            to_step_key: "strategy",
            summary: null,
            created_at: "2026-11-02T07:00:00Z",
        };
        expect(
            rolePanelSchema("interactions").safeParse({
                role: RESEARCHER,
                tab: "interactions",
                data: { handoffs: [handoff], consultations: [] },
            }).success,
        ).toBe(false);
        expect(
            rolePanelSchema("interactions").safeParse({
                role: RESEARCHER,
                tab: "interactions",
                data: {
                    handoffs: [{ ...handoff, direction: "in" }],
                    consultations: [],
                },
            }).success,
        ).toBe(true);
    });

    it("ask: 201 is {run_id, step_id}; an answer needs text, sources and a confidence", () => {
        expect(
            askResultSchema.safeParse({ run_id: "r", step_id: "s" }).success,
        ).toBe(true);
        expect(
            askAnswerSchema.safeParse({
                answer: "Newroz is on 21 March.",
                sources: [
                    {
                        kind: "url",
                        ref: "https://gov.krd",
                        fetched_at: "2026-11-02T07:00:00Z",
                    },
                    { kind: "fact", ref: "f-1" },
                ],
                confidence: "high",
            }).success,
        ).toBe(true);
        expect(
            askAnswerSchema.safeParse({
                answer: "",
                sources: [],
                confidence: "high",
            }).success,
        ).toBe(false);
        expect(
            askAnswerSchema.safeParse({
                answer: "x",
                sources: [{ kind: "rumour", ref: "?" }],
                confidence: "high",
            }).success,
        ).toBe(false);
        expect(askAnswerSchema.safeParse({ note: "office e2e" }).success).toBe(
            false,
        );
    });

    it("isPanelTab guards the URL value", () => {
        expect(isPanelTab("cost")).toBe(true);
        expect(isPanelTab("costs")).toBe(false);
        expect(isPanelTab(null)).toBe(false);
    });

    it("role.ask carries reason_code from the fixed list, test_mode and the agent's readiness", () => {
        const ok = (ask: unknown) =>
            rolePanelSchema("now").safeParse({
                role: { ...RESEARCHER, ask },
                tab: "now",
                data: EMPTY_TABS.now,
            }).success;
        expect(ok({ available: false, reason_code: "codex_role", reason: "x", test_mode: false, agent: "live" })).toBe(true);
        expect(ok({ available: true, reason_code: null, reason: null, test_mode: true, agent: "test_mode" })).toBe(true);
        expect(ok({ available: false, reason_code: "nope", reason: "x", test_mode: false, agent: "live" })).toBe(false);
        expect(ok({ available: true, reason_code: null, reason: null, test_mode: false, agent: "down" })).toBe(false);
    });

    it("tab=step: one step with its latest attempt; output null until completed", () => {
        const step = {
            step_id: "s1",
            run_id: "r1",
            client_id: "c1",
            client_name: "Zagros Coffee",
            definition_key: "ask_researcher",
            step_key: "answer",
            status: "queued",
            attempt: 1,
            started_at: null,
            heartbeat_at: null,
            ended_at: null,
            last_tool: null,
            blocker: null,
            awaiting_approval_kind: null,
            latest_attempt_step_id: "s1",
            summary_for_next_role: null,
            output: null,
            truncated: false,
        };
        expect(roleStepPanelSchema.safeParse({ role: RESEARCHER, tab: "step", data: { step } }).success).toBe(true);
        const { latest_attempt_step_id: _drop, ...missing } = step;
        expect(roleStepPanelSchema.safeParse({ role: RESEARCHER, tab: "step", data: { step: missing } }).success).toBe(false);
    });

    it("POST /runs/{id}/stop answers {run_id, status: cancelled, changed}", () => {
        expect(stopRunSchema.safeParse({ run_id: "r", status: "cancelled", changed: false }).success).toBe(true);
        expect(stopRunSchema.safeParse({ run_id: "r", status: "completed", changed: true }).success).toBe(false);
    });
});
