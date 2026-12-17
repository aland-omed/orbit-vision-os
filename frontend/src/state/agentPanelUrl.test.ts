import { describe, expect, it } from "vitest";
import type { EventRow } from "../api/schemas";
import { readPanel, writePanel } from "./agentPanelUrl";
import { touchesRole } from "./useEventTick";

describe("agent panel URL state", () => {
    it("reads ?role=&tab=, defaulting the tab to now", () => {
        expect(
            readPanel(new URLSearchParams("role=researcher&tab=cost")),
        ).toEqual({ role: "researcher", tab: "cost" });
        expect(readPanel(new URLSearchParams("role=researcher"))).toEqual({
            role: "researcher",
            tab: "now",
        });
        expect(
            readPanel(new URLSearchParams("role=researcher&tab=bogus")),
        ).toEqual({ role: "researcher", tab: "now" });
    });

    it("ignores a missing or malformed role", () => {
        expect(readPanel(new URLSearchParams(""))).toBeNull();
        expect(readPanel(new URLSearchParams("tab=now"))).toBeNull();
        expect(readPanel(new URLSearchParams("role=../etc"))).toBeNull();
        expect(readPanel(new URLSearchParams("role=Researcher"))).toBeNull();
    });

    it("writes the panel without touching other params, and removes it on close", () => {
        const base = new URLSearchParams("x=1");
        const open = writePanel(base, { role: "strategist", tab: "outputs" });
        expect(open.toString()).toBe("x=1&role=strategist&tab=outputs");
        expect(base.toString()).toBe("x=1");
        expect(writePanel(open, null).toString()).toBe("x=1");
    });
});

function row(type: string, extra: Partial<EventRow> = {}): EventRow {
    return {
        seq: 1,
        id: "e1",
        type,
        occurred_at: "2026-11-02T07:00:00Z",
        run_id: "r1",
        step_id: "s1",
        role_key: "researcher",
        client_id: null,
        actor: "role:researcher",
        summary: "",
        payload: {},
        source: "laravel",
        ...extra,
    };
}

describe("which events refresh a role's panel", () => {
    it("step.*, tool.invoked and handoff.created of that role", () => {
        expect(touchesRole(row("step.started"), "researcher")).toBe(true);
        expect(touchesRole(row("step.blocked"), "researcher")).toBe(true);
        expect(touchesRole(row("tool.invoked"), "researcher")).toBe(true);
        expect(touchesRole(row("handoff.created"), "researcher")).toBe(true);
    });

    it("not other roles' steps, and not unrelated types", () => {
        expect(touchesRole(row("step.started"), "strategist")).toBe(false);
        expect(touchesRole(row("artifact.created"), "researcher")).toBe(false);
        expect(
            touchesRole(
                row("system.ai_paused", { role_key: null }),
                "researcher",
            ),
        ).toBe(false);
    });

    it("a handoff also refreshes the receiving role", () => {
        expect(
            touchesRole(
                row("handoff.created", { payload: { to_role: "strategist" } }),
                "strategist",
            ),
        ).toBe(true);
    });
});
