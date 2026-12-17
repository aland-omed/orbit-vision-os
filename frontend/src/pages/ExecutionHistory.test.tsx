import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { installFakeApi, OWNER, CLIENT } from "../test/fakeApi";
import { ExecutionHistory } from "./ExecutionHistory";

const mount = () => render(<I18nProvider><AuthProvider><ClientsProvider><MemoryRouter><ExecutionHistory /></MemoryRouter></ClientsProvider></AuthProvider></I18nProvider>);
const rid = (n: number) => `r0000000-0000-4000-8000-00000000000${n}`;
const run = (n: number, over: Record<string, unknown> = {}) => ({ id: rid(n), client_id: CLIENT.id, client_name: "Zagros Coffee", definition_key: "occasion_brief", definition_version: 2, status: "completed", outcome: null, created_at: "2026-11-02T10:00:00.000000Z", started_at: null, finished_at: null, step_count: 2, budget_usd: "8.000000", cost_usd: "0.720000", ...over });
const detail = (over: Record<string, unknown> = {}) => ({
    run: { ...run(1), trigger: { kind: "director" } },
    steps: [{ id: "s1", key: "discover", role_key: "researcher", status: "completed", attempt: 1, started_at: "2026-11-02T10:00:00.000000Z", finished_at: null, turns: 3, prompt_version: "researcher@1", accounting_status: "recorded", awaiting_approval_kind: null, parallel_group: null, error: null, cost_usd: "0.420000", max_budget_usd: "4.000000", context_pack: { version: 0, token_estimate: 120, included_refs: [{ kind: "fact", id: "f1234567-aaaa" }] } },
        { id: "s2", key: "assess", role_key: "strategist", status: "pending", attempt: 1, started_at: null, finished_at: null, turns: 0, prompt_version: null, accounting_status: null, awaiting_approval_kind: null, parallel_group: null, error: null, cost_usd: "0.000000", max_budget_usd: null, context_pack: null }],
    tool_executions: [{ seq: 1, step_id: "s1", role_key: "researcher", tool: "mcp__orbit__web_fetch", ok: true, denied: false, duration_ms: 120, reason: null, occurred_at: "2026-11-02T10:00:01.000000Z" }, { seq: 2, step_id: "s1", role_key: "researcher", tool: "mcp__orbit__x", ok: false, denied: true, duration_ms: null, reason: "scope", occurred_at: "2026-11-02T10:00:02.000000Z" }],
    events: [{ seq: 1, type: "run.created", occurred_at: "2026-11-02T10:00:00.000000Z", step_id: null, role_key: null, actor: "system", summary: "Run created" }],
    events_truncated: false,
    consultations: [{ id: "c1", asking_step_id: "s1", consulted_step_id: "s9", from_role: "researcher", to_role: "strategist", question: "Is Newroz relevant?", answer: "Yes.", status: "answered", cost_usd: "0.100000", created_at: null, answered_at: null }],
    costs: { estimate: true, total_usd: "0.420000", by_model: [], entries: [{ occurred_at: "2026-11-02T10:00:05.000000Z", step_id: "s1", model: "claude-sonnet-5-5", operation: "step", usd_estimate: "0.420000" }] },
    ...over,
});
const base = { "GET /auth/me": () => ({ data: OWNER }), "GET /clients": () => ({ data: [CLIENT] }) };
beforeEach(() => { localStorage.clear(); });

describe("execution history", () => {
    it("says honestly when there are no runs", async () => {
        installFakeApi({ ...base, "GET /runs": () => ({ data: { runs: [], next_before: null } }) });
        mount();
        expect((await screen.findByText(/No runs yet/)).textContent).toContain("A run appears here");
        expect(screen.queryByRole("table")).toBeNull();
        expect(screen.getByTestId("run-inspector").textContent).toContain("Select a run");
    });

    it("lists runs, sends filters to the API, pages with the cursor, and opens the inspector", async () => {
        const fake = installFakeApi({ ...base,
            "GET /runs": (req) => ({ data: { runs: req.query.get("before") ? [run(2)] : [run(1)], next_before: req.query.get("before") ? null : rid(1) } }),
            [`GET /runs/${rid(1)}`]: () => ({ data: detail() }) });
        mount();
        const rows = await screen.findAllByTestId("run-row");
        expect(within(rows[0]!).getByText("Completed")).toBeTruthy();
        fireEvent.change(screen.getByLabelText("Status"), { target: { value: "blocked" } });
        await waitFor(() => expect(fake.calls.some((c) => c.path === "/runs" && c.query.get("status") === "blocked")).toBe(true));
        fireEvent.click(screen.getByRole("button", { name: "Clear filters" }));
        await screen.findAllByTestId("run-row");
        fireEvent.click(screen.getByRole("button", { name: "Load older runs" }));
        await waitFor(() => expect(screen.getAllByTestId("run-row")).toHaveLength(2));
        expect(fake.calls.find((c) => c.query.get("before"))?.query.get("before")).toBe(rid(1));

        fireEvent.click(screen.getAllByRole("button", { name: "Open: occasion_brief" })[0]!);
        const steps = await screen.findAllByTestId("inspector-step");
        expect(steps).toHaveLength(2);
        expect(within(steps[0]!).getByText("Researcher")).toBeTruthy();
        const packs = screen.getAllByTestId("inspector-pack");
        expect(packs[0]!.textContent).toContain("1 included, about 120 tokens");
        expect(packs[1]!.textContent).toContain("this step has not started");
        const tools = screen.getAllByTestId("inspector-tool");
        expect(tools[0]!.textContent).toContain("ok");
        expect(tools[1]!.textContent).toContain("denied");
        expect(screen.getByTestId("inspector-event").textContent).toContain("run.created");
        expect(screen.getByTestId("inspector-cost-total").textContent).toContain("0.42");
        expect(screen.getByTestId("inspector-consultation").textContent).toContain("Is Newroz relevant?");
    });

    it("says costs are hidden when the API withholds them, and shows empty sections as empty", async () => {
        installFakeApi({ ...base, "GET /runs": () => ({ data: { runs: [run(1, { cost_usd: null, budget_usd: null })], next_before: null } }),
            [`GET /runs/${rid(1)}`]: () => ({ data: detail({ tool_executions: [], consultations: [], costs: null }) }) });
        mount();
        fireEvent.click(await screen.findByRole("button", { name: "Open: occasion_brief" }));
        expect(await screen.findByText("No tool calls recorded for this run.")).toBeTruthy();
        expect(screen.getByText("No consultations in this run.")).toBeTruthy();
        expect(screen.getByText(/Costs are hidden/)).toBeTruthy();
    });

    it("shows a no-access state without the permission", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: { ...OWNER, permissions: [] } }), "GET /clients": () => ({ data: [] }) });
        mount();
        expect(await screen.findByText(/needs permission to view the office/)).toBeTruthy();
    });
});
