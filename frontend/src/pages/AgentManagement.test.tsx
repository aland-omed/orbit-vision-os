import { render, screen, fireEvent, within } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { AgentManagement } from "./AgentManagement";

const mount = () => render(<I18nProvider><AuthProvider><MemoryRouter><AgentManagement /></MemoryRouter></AuthProvider></I18nProvider>);
const version = (v: number, prompt: string, status: string) => ({ version: v, label: `researcher@${v}`, status, activated_at: "2026-11-02T10:00:00.000000Z", retired_at: status === "retired" ? "2026-11-02T11:00:00.000000Z" : null, checksum: "x".repeat(64), system_prompt: prompt, tools: ["a", "b"], subagents: [{ key: "source_reader", model: "claude-haiku-4-5" }] });
const role = (over: Record<string, unknown> = {}) => ({ key: "researcher", name: "Researcher", department: "Research & Strategy", kind: "claude", default_model: "claude-sonnet-5-5", default_effort: "medium", active_version: 2,
    versions: [version(2, "Line one\nLine two changed\nLine three", "active"), version(1, "Line one\nLine two\nLine three", "retired")],
    budgets: [{ definition_key: "occasion_brief", definition_version: 2, step_key: "discover", model: "claude-sonnet-5-5", max_turns: 30, max_budget_usd: "4.00", image_budget_usd: "0.00" }], ...over });
const base = { "GET /auth/me": () => ({ data: OWNER }) };

describe("agent management", () => {
    it("shows roles, versions and budgets, and diffs two prompt versions line by line", async () => {
        installFakeApi({ ...base, "GET /roles": () => ({ data: { roles: [role()] } }) });
        mount();
        expect((await screen.findByTestId("active-prompt")).textContent).toBe("Active prompt: researcher@2");
        expect(screen.getAllByTestId("prompt-version")).toHaveLength(2);
        expect(within(screen.getByTestId("budget-row")).getByText("occasion_brief / discover")).toBeTruthy();
        expect(screen.getByTestId("diff-summary").textContent).toBe("1 lines added, 1 lines removed");
        const added = document.querySelector("[data-diff=added]");
        const removed = document.querySelector("[data-diff=removed]");
        expect(added?.textContent).toContain("Line two changed");
        expect(removed?.textContent).toContain("Line two");
        fireEvent.change(screen.getByLabelText("Older version"), { target: { value: "2" } });
        expect(screen.getByText("Pick two different versions to see a diff.")).toBeTruthy();
    });

    it("says a single-version role cannot be diffed and a role without workflows has no budget", async () => {
        installFakeApi({ ...base, "GET /roles": () => ({ data: { roles: [role({ versions: [version(1, "p", "active")], budgets: [] })] } }) });
        mount();
        expect(await screen.findByText(/only one/)).toBeTruthy();
        expect(screen.getByText(/No active workflow uses this role/)).toBeTruthy();
    });

    it("has an honest empty state when no roles are stored", async () => {
        installFakeApi({ ...base, "GET /roles": () => ({ data: { roles: [] } }) });
        mount();
        expect(await screen.findByText(/No roles are stored yet/)).toBeTruthy();
    });
});
