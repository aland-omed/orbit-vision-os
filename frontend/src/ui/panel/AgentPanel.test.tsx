import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";
import { createMemoryRouter, RouterProvider } from "react-router";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { EventRow } from "../../api/schemas";
import { AuthProvider } from "../../auth/auth";
import { I18nProvider, type Locale } from "../../i18n/i18n";
import { CommandCenter } from "../../pages/CommandCenter";
import type { OfficeChannelHandlers } from "../../realtime/officeChannel";
import { ClientsProvider } from "../../state/clients";
import { EventsProvider } from "../../state/EventsProvider";
import {
    CLIENT,
    EMPTY_TABS,
    type FakeRequest,
    installFakeApi,
    OWNER,
    panel,
    PRODUCER,
    RESEARCHER,
} from "../../test/fakeApi";

const channel = vi.hoisted(() => ({
    handlers: null as OfficeChannelHandlers | null,
}));
vi.mock("../../realtime/officeChannel", () => ({
    reverbConfig: () => ({ key: "k", host: "h", port: 1, tls: false }),
    connectOfficeChannel: (
        _config: unknown,
        handlers: OfficeChannelHandlers,
    ) => {
        channel.handlers = handlers;
        return () => undefined;
    },
    // The Director pane's own channel (its tests live in src/ui/director/).
    connectPrivateChannel: () => () => undefined,
}));

const SNAPSHOT = {
    roles: [
        {
            key: "director",
            name: "Agency Director",
            department: "Management",
            state: "idle",
            active_steps: 0,
            since_seq: null,
        },
        {
            key: "researcher",
            name: "Researcher",
            department: "Research & Strategy",
            state: "working",
            active_steps: 1,
            since_seq: 12,
        },
        {
            key: "strategist",
            name: "Strategist",
            department: "Research & Strategy",
            state: "idle",
            active_steps: 0,
            since_seq: null,
        },
    ],
    active_runs: [],
    pending_approvals: [],
    last_seq: 20,
};

const STEP = {
    step_id: "5e000000-0000-4000-8000-0000000000a1",
    run_id: "7a000000-0000-4000-8000-0000000000b1",
    client_id: CLIENT.id,
    client_name: CLIENT.name,
    definition_key: "occasion_brief",
    step_key: "research",
    status: "running",
    attempt: 1,
    started_at: "2026-11-02T07:00:00Z",
    heartbeat_at: "2026-11-02T07:02:00Z",
    last_tool: {
        tool: "mcp__orbit__web_search",
        ok: true,
        at: "2026-11-02T07:01:00Z",
    },
    blocker: null,
    awaiting_approval_kind: null,
};

type Tabs = Record<string, unknown>;
let tabs: Tabs;
/** Rows for `tab=step&step=<id>`; a missing id answers 404 like the API. */
let stepRows: Record<string, Record<string, unknown>>;
let me: typeof OWNER;
let api: ReturnType<typeof installFakeApi>;
let rolesReply: (req: FakeRequest) =>
    | {
          status?: number;
          data?: unknown;
          error?: { code: string; message: string };
      }
    | undefined;

function defaultRoles(req: FakeRequest) {
    const tab = req.query.get("tab") ?? "now";
    if (tab === "step") {
        const row = stepRows[req.query.get("step") ?? ""];
        return row
            ? panel("step", { step: row })
            : {
                  status: 404,
                  error: { code: "not_found", message: "Not found." },
              };
    }
    return panel(tab, tabs[tab]);
}

function routes() {
    return {
        "GET /auth/me": () => ({ data: me }),
        "GET /clients": () => ({ data: [CLIENT] }),
        "GET /office/snapshot": () => ({ data: SNAPSHOT }),
        "GET /office/events": () => ({
            data: { events: [], last_seq: 20, has_more: false },
        }),
        "GET /roles/researcher": (req: FakeRequest) => rolesReply(req),
        "GET /roles/strategist": (req: FakeRequest) => {
            const tab = req.query.get("tab") ?? "now";
            return panel(tab, EMPTY_TABS[tab], {
                ...RESEARCHER,
                key: "strategist",
                name: "Strategist",
                state: "idle",
            });
        },
        "GET /roles/director": (req: FakeRequest) => {
            const tab = req.query.get("tab") ?? "now";
            return panel(tab, EMPTY_TABS[tab], {
                ...RESEARCHER,
                key: "director",
                name: "Agency Director",
                department: "Management",
                state: "idle",
            });
        },
    };
}

function renderApp(url = "/", locale: Locale = "en") {
    const router = createMemoryRouter(
        [
            {
                path: "/",
                element: (
                    <EventsProvider>
                        <ClientsProvider>
                            <CommandCenter />
                        </ClientsProvider>
                    </EventsProvider>
                ),
            },
        ],
        { initialEntries: [url] },
    );
    render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <RouterProvider router={router} />
            </AuthProvider>
        </I18nProvider>,
    );
    return router;
}

const roleCalls = (tab?: string) =>
    api.calls.filter(
        (c) =>
            c.path === "/roles/researcher" &&
            c.method === "GET" &&
            (tab === undefined || c.query.get("tab") === tab),
    );

let seq = 20;
function live(type: string, extra: Partial<EventRow> = {}) {
    seq += 1;
    act(() =>
        channel.handlers?.onEvent({
            seq,
            id: `e-${seq}`,
            type,
            occurred_at: "2026-11-02T07:05:00Z",
            run_id: STEP.run_id,
            step_id: STEP.step_id,
            role_key: "researcher",
            client_id: CLIENT.id,
            actor: "role:researcher",
            summary: type,
            payload: {},
            source: "laravel",
            ...extra,
        }),
    );
}

beforeEach(() => {
    window.sessionStorage.clear();
    window.localStorage.clear();
    vi.stubGlobal("matchMedia", (query: string) => ({
        matches: false,
        media: query,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
    }));
    me = OWNER;
    seq = 20;
    tabs = { ...EMPTY_TABS, now: { steps: [STEP] } };
    stepRows = {};
    rolesReply = defaultRoles;
    api = installFakeApi(routes());
});
afterEach(() => {
    vi.unstubAllGlobals();
    channel.handlers = null;
});

async function goLive() {
    await screen.findByTestId("role-researcher");
    act(() => channel.handlers?.onSubscribed());
    // The subscription starts a backfill round from the cursor; live rows apply once it is done.
    await waitFor(() =>
        expect(
            api.calls.filter((c) => c.path === "/office/events").length,
        ).toBeGreaterThan(0),
    );
}

async function openFromRoster(key = "researcher") {
    const tile = await screen.findByTestId(`role-${key}`);
    tile.focus();
    fireEvent.keyDown(tile, { key: "Enter" });
    return screen.findByRole("dialog");
}

describe("agent panel: opening, URL and focus", () => {
    it("Enter on a roster role opens a labelled dialog and writes ?role=&tab= to the URL", async () => {
        const router = renderApp();
        const dialog = await openFromRoster();
        // A non-modal dialog: the office and the Director stay usable beside it.
        expect(dialog.hasAttribute("aria-modal")).toBe(false);
        const title = document.getElementById(
            dialog.getAttribute("aria-labelledby") ?? "",
        );
        expect(title?.textContent).toBe("Researcher");
        expect(router.state.location.search).toBe("?role=researcher&tab=now");
        // Focus moved into the dialog, onto the selected tab.
        expect(document.activeElement).toBe(
            within(dialog).getByTestId("agent-panel-tab-now"),
        );
        await within(dialog).findByTestId("panel-now-steps");
    });

    it("traps Tab inside the dialog, and Escape closes it with focus back on the role", async () => {
        const router = renderApp();
        const dialog = await openFromRoster();
        await within(dialog).findByTestId("panel-now-steps");
        const close = within(dialog).getByTestId("agent-panel-close");
        const last = within(dialog).getByTestId("ask-toggle");
        last.focus();
        fireEvent.keyDown(last, { key: "Tab" });
        expect(document.activeElement).toBe(close);
        fireEvent.keyDown(close, { key: "Tab", shiftKey: true });
        expect(document.activeElement).toBe(last);
        fireEvent.keyDown(last, { key: "Escape" });
        await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
        expect(document.activeElement).toBe(
            screen.getByTestId("role-researcher"),
        );
        expect(router.state.location.search).toBe("");
    });

    it("non-modal: keys outside the panel are not captured; F6 moves between the panel and the role", async () => {
        renderApp();
        const dialog = await openFromRoster();
        await within(dialog).findByTestId("panel-now-steps");
        const outside = screen.getByTestId("role-strategist");
        outside.focus();
        // Escape and Tab outside belong to whatever has focus there.
        expect(fireEvent.keyDown(outside, { key: "Escape" })).toBe(true);
        expect(fireEvent.keyDown(outside, { key: "Tab" })).toBe(true);
        expect(screen.queryByRole("dialog")).not.toBeNull();
        expect(document.activeElement).toBe(outside);
        // F6 from the work area enters the panel; F6 inside returns to the role it shows.
        fireEvent.keyDown(outside, { key: "F6" });
        expect(document.activeElement).toBe(
            within(dialog).getByTestId("agent-panel-tab-now"),
        );
        fireEvent.keyDown(document.activeElement ?? document.body, {
            key: "F6",
        });
        expect(document.activeElement).toBe(
            screen.getByTestId("role-researcher"),
        );
    });

    it("motion and focus answer the user: a URL restore neither slides in nor takes focus; a role switch keeps the panel", async () => {
        renderApp("/?role=researcher&tab=now");
        const dialog = await screen.findByRole("dialog");
        expect(dialog.getAttribute("data-animated")).toBeNull();
        expect(dialog.contains(document.activeElement)).toBe(false);
        // The header is seeded from the office snapshot before the panel's own read lands.
        expect(
            within(dialog).getByTestId("agent-panel-title").textContent,
        ).toBe("Researcher");
        const strategist = screen.getByTestId("role-strategist");
        strategist.focus();
        fireEvent.keyDown(strategist, { key: "Enter" });
        await waitFor(() =>
            expect(dialog.getAttribute("data-role")).toBe("strategist"),
        );
        // Same element (not remounted, so no second slide-in), focus moved in for the user's open.
        expect(screen.getByRole("dialog")).toBe(dialog);
        expect(dialog.getAttribute("data-animated")).toBeNull();
        expect(dialog.contains(document.activeElement)).toBe(true);
    });

    it("opening from closed slides in once", async () => {
        renderApp();
        const dialog = await openFromRoster();
        expect(dialog.getAttribute("data-animated")).toBe("true");
        expect(dialog.className).toContain("drawer-enter");
    });

    it("a click on a canvas name tag opens the panel; closing returns focus to that role's list entry", async () => {
        renderApp();
        const tagEl = await screen.findByTestId("office-tag-strategist");
        fireEvent.click(tagEl);
        const dialog = await screen.findByRole("dialog");
        expect(dialog.getAttribute("data-role")).toBe("strategist");
        fireEvent.click(within(dialog).getByTestId("agent-panel-close"));
        await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
        expect(document.activeElement).toBe(
            screen.getByTestId("role-strategist"),
        );
    });

    it("a reload restores the panel and tab from the URL; tabs switch with the URL", async () => {
        tabs.outputs = {
            outputs: [
                {
                    step_id: "s-out",
                    run_id: "r-out",
                    client_name: CLIENT.name,
                    step_key: "research",
                    completed_at: "2026-11-02T06:00:00Z",
                    summary_for_next_role: "Three occasions found",
                    output: {
                        occasions: [{ name: "Newroz", date: "2026-03-21" }],
                        confidence: 0.7,
                    },
                    truncated: false,
                },
                {
                    step_id: "s-cut",
                    run_id: "r-out",
                    client_name: CLIENT.name,
                    step_key: "research",
                    completed_at: "2026-11-02T05:00:00Z",
                    summary_for_next_role: null,
                    output: '{"occasions": [{"name": "Yald',
                    truncated: true,
                },
            ],
        };
        const router = renderApp("/?role=researcher&tab=outputs");
        const dialog = await screen.findByRole("dialog");
        const outputs = await within(dialog).findByTestId("panel-outputs");
        // Readable fields, with the raw JSON collapsed.
        expect(within(outputs).getByText("Occasions")).toBeTruthy();
        expect(within(outputs).getByText("Newroz")).toBeTruthy();
        expect(
            within(outputs).getByTestId("output-raw").closest("details")?.open,
        ).toBe(false);
        // A cut output is a string: shown as the text it is, with the marker, never parsed.
        expect(within(outputs).getAllByTestId("output-truncated")).toHaveLength(
            1,
        );
        expect(
            within(outputs).getByTestId("output-truncated").textContent,
        ).toContain("20 KB");
        expect(
            within(outputs).getByTestId("output-cut-text").textContent,
        ).toContain('{"occasions": [{"name": "Yald');
        expect(roleCalls("outputs").at(-1)?.query.get("client")).toBeNull();

        fireEvent.click(within(dialog).getByTestId("agent-panel-tab-history"));
        await within(dialog).findByText(
            "No finished steps from this role yet.",
        );
        expect(router.state.location.search).toBe(
            "?role=researcher&tab=history",
        );
        // Arrow keys move between tabs too.
        const historyTab = within(dialog).getByTestId(
            "agent-panel-tab-history",
        );
        fireEvent.keyDown(historyTab, { key: "ArrowRight" });
        expect(router.state.location.search).toBe(
            "?role=researcher&tab=outputs",
        );
    });
});

describe("agent panel: tabs from real queries", () => {
    it("Now shows status, client, step, last tool, blocker and owed approval", async () => {
        tabs.now = {
            steps: [
                STEP,
                {
                    ...STEP,
                    step_id: "s2",
                    status: "blocked",
                    last_tool: null,
                    blocker: {
                        reason_code: "budget",
                        detail: "Run budget of 2.00 USD is spent",
                    },
                },
                {
                    ...STEP,
                    step_id: "s3",
                    status: "awaiting_approval",
                    last_tool: null,
                    awaiting_approval_kind: "strategy",
                },
            ],
        };
        renderApp("/?role=researcher&tab=now");
        const list = await screen.findByTestId("panel-now-steps");
        expect(within(list).getAllByText(CLIENT.name)).toHaveLength(3);
        // The tool's short name, as the office shows it; cyan only while the step runs.
        const tool = within(list).getByTestId("panel-last-tool");
        expect(tool.textContent).toBe("web_search");
        expect(tool.getAttribute("data-live")).toBe("true");
        // Step keys read as words, not codes.
        expect(within(list).getAllByText("Research").length).toBeGreaterThan(0);
        const blocker = within(list).getByTestId("blocker");
        expect(blocker.getAttribute("data-kind")).toBe("budget");
        expect(blocker.textContent).toContain(
            "Run budget of 2.00 USD is spent",
        );
        expect(
            within(list).getByTestId("panel-approval-owed").textContent,
        ).toContain("strategy");
    });

    it("a step that owes an approval is decided from the panel, after a confirmation", async () => {
        me = {
            ...OWNER,
            permissions: [...OWNER.permissions, "approve-creative"],
        };
        tabs.now = {
            steps: [
                {
                    ...STEP,
                    status: "completed",
                    last_tool: null,
                    awaiting_approval_kind: "brief",
                    approval_id: "a9000000-0000-4000-8000-0000000000c1",
                },
            ],
        };
        renderApp("/?role=researcher&tab=now");
        const owed = await screen.findByTestId("panel-approval-owed");
        fireEvent.click(within(owed).getByTestId("panel-approval-decide"));
        const card = await screen.findByTestId("panel-approval-card");
        expect(card.dataset.approvalId).toBe(
            "a9000000-0000-4000-8000-0000000000c1",
        );
        fireEvent.click(within(card).getByTestId("approval-reject"));
        expect(within(card).getByTestId("approval-reason")).toBeTruthy();
        expect(within(card).getByTestId("approval-note")).toBeTruthy();
        // Nothing is sent before the form is complete and confirmed.
        fireEvent.click(within(card).getByTestId("approval-continue"));
        expect(within(card).getByTestId("approval-error").textContent).toBe(
            "Choose a reason.",
        );
        expect(api.calls.some((c) => c.path === "/approvals")).toBe(false);
    });

    it("an empty tab says so in words, and a failed read offers a retry", async () => {
        tabs.now = { steps: [] };
        renderApp("/?role=researcher&tab=now");
        await screen.findByText("No open steps for this role.");
        rolesReply = () => ({
            status: 500,
            error: { code: "server_error", message: "Database unavailable" },
        });
        fireEvent.click(screen.getByTestId("agent-panel-tab-cost"));
        const err = await screen.findByTestId("panel-error");
        expect(err.textContent).toContain("Database unavailable");
        rolesReply = (req) =>
            panel(
                req.query.get("tab") ?? "now",
                tabs[req.query.get("tab") ?? "now"],
            );
        fireEvent.click(within(err).getByText("Try again"));
        await screen.findByTestId("panel-cost");
    });

    it("an unknown role is a 404 with no retry", async () => {
        rolesReply = () => ({
            status: 404,
            error: { code: "not_found", message: "Unknown role" },
        });
        renderApp("/?role=researcher&tab=now");
        const err = await screen.findByTestId("panel-error");
        expect(err.textContent).toContain("This role does not exist.");
        expect(within(err).queryByText("Try again")).toBeNull();
    });

    it("History pages with the before cursor", async () => {
        const h = (id: string) => ({
            step_id: id,
            run_id: "r",
            client_name: CLIENT.name,
            definition_key: "occasion_brief",
            step_key: "research",
            status: "completed",
            attempt: 1,
            started_at: null,
            ended_at: "2026-11-01T07:00:00Z",
            duration_s: 95,
        });
        rolesReply = (req) => {
            const tab = req.query.get("tab") ?? "now";
            if (tab !== "history") return panel(tab, tabs[tab]);
            return req.query.get("before") === "h2"
                ? panel("history", { steps: [h("h3")], next_before: null })
                : panel("history", {
                      steps: [h("h1"), h("h2")],
                      next_before: "h2",
                  });
        };
        renderApp("/?role=researcher&tab=history");
        const list = await screen.findByTestId("panel-history-steps");
        expect(list.querySelectorAll("li")).toHaveLength(2);
        expect(list.textContent).toContain("1.6 min");
        fireEvent.click(screen.getByTestId("panel-history-more"));
        await waitFor(() =>
            expect(list.querySelectorAll("li")).toHaveLength(3),
        );
        expect(screen.queryByTestId("panel-history-more")).toBeNull();
        expect(screen.getByText("That is every finished step.")).toBeTruthy();
    });

    it("Interactions lists handoffs both ways; consultations list the question, answer and status", async () => {
        tabs.interactions = {
            handoffs: [
                {
                    id: "h1",
                    direction: "out",
                    other_role: "strategist",
                    step_id: "s1",
                    run_id: "r1",
                    client_id: CLIENT.id,
                    client_name: CLIENT.name,
                    from_step_key: "research",
                    to_step_key: "strategy",
                    summary: "Three occasions with sources",
                    created_at: "2026-11-02T07:00:00Z",
                },
                {
                    id: "h2",
                    direction: "in",
                    other_role: "director",
                    step_id: "s0",
                    run_id: "r1",
                    client_id: CLIENT.id,
                    client_name: CLIENT.name,
                    from_step_key: null,
                    to_step_key: "research",
                    summary: null,
                    created_at: "2026-11-02T06:00:00Z",
                },
            ],
            consultations: [
                {
                    id: "c1",
                    direction: "in",
                    other_role: "strategist",
                    step_id: "s9",
                    run_id: "r1",
                    client_id: CLIENT.id,
                    client_name: CLIENT.name,
                    question: "When is Newroz in 2027?",
                    answer: "On 2027-03-21.",
                    status: "answered",
                    cost_usd_estimate: "0.021000",
                    created_at: "2026-11-02T07:30:00Z",
                    answered_at: "2026-11-02T07:31:00Z",
                },
            ],
        };
        renderApp("/?role=researcher&tab=interactions");
        const list = await screen.findByTestId("panel-handoffs");
        expect(list.textContent).toContain("To Strategist");
        expect(list.textContent).toContain("From Agency Director");
        // Grouped by run, with the client once per run and the steps by name.
        expect(list.querySelectorAll("[data-run-id]")).toHaveLength(1);
        expect(screen.getByTestId("handoff-run-client").textContent).toBe(
            CLIENT.name,
        );
        expect(screen.getByTestId("handoff-steps").textContent).toBe(
            "Research to Strategy",
        );
        const consultations = screen.getByTestId("panel-consultations");
        expect(consultations.textContent).toContain("Asked by Strategist");
        expect(consultations.textContent).toContain("When is Newroz in 2027?");
        expect(screen.getByTestId("consultation-answer").textContent).toBe(
            "On 2027-03-21.",
        );
        expect(screen.getByTestId("consultation-status").textContent).toBe(
            "Answered",
        );
        expect(
            screen.queryByTestId("panel-consultations-unavailable"),
        ).toBeNull();
        // Arrows mirror in RTL with the page.
        expect(list.querySelector("[aria-hidden=true]")?.className).toContain(
            "rtl:-scale-x-100",
        );
    });

    it("Cost is labelled as an estimate with month, today and by-model amounts", async () => {
        tabs.cost = {
            estimate: true,
            month_usd: "1.254300",
            today_usd: "0.004200",
            by_model: {
                "claude-sonnet-4-5": "1.200000",
                "claude-haiku-4-5": "0.054300",
            },
            recent: [
                {
                    occurred_at: "2026-11-02T07:00:00Z",
                    step_id: "s1",
                    model: "claude-sonnet-4-5",
                    usd_estimate: "0.004200",
                },
            ],
        };
        renderApp("/?role=researcher&tab=cost");
        const cost = await screen.findByTestId("panel-cost");
        expect(cost.textContent).toContain("Estimate");
        expect(screen.getByTestId("panel-cost-month").textContent).toContain(
            "$1.25",
        );
        expect(screen.getByTestId("panel-cost-today").textContent).toContain(
            "$0.0042",
        );
        expect(cost.textContent).toContain("claude-haiku-4-5");
    });

    it("refetches (debounced) when a persisted event for this role arrives, not for other roles", async () => {
        renderApp("/?role=researcher&tab=now");
        await screen.findByTestId("panel-now-steps");
        await goLive();
        const before = roleCalls("now").length;
        live("tool.invoked", { role_key: "strategist" });
        await new Promise((r) => setTimeout(r, 600));
        expect(roleCalls("now").length).toBe(before);
        live("step.started");
        live("tool.invoked");
        await waitFor(() => expect(roleCalls("now").length).toBe(before + 1), {
            timeout: 2000,
        });
    });

    it("Sorani renders right to left with localized panel strings", async () => {
        tabs.now = { steps: [] };
        renderApp("/?role=researcher&tab=now", "ckb");
        await screen.findByText("هیچ هەنگاوێکی کراوە بۆ ئەم ڕۆڵە نییە.");
        expect(document.documentElement.dir).toBe("rtl");
        expect(screen.getByTestId("agent-panel-tab-history").textContent).toBe(
            "مێژوو",
        );
    });
});

describe("Ask this role", () => {
    async function openAsk(url = "/?role=researcher&tab=now") {
        renderApp(url);
        const dialog = await screen.findByRole("dialog");
        fireEvent.click(within(dialog).getByTestId("ask-toggle"));
        return dialog;
    }

    function withAsk(ask: Partial<typeof RESEARCHER.ask>) {
        rolesReply = (req) => {
            const tab = req.query.get("tab") ?? "now";
            if (tab === "step") return defaultRoles(req);
            return panel(tab, tabs[tab], {
                ...RESEARCHER,
                ask: { ...RESEARCHER.ask, ...ask },
            });
        };
    }

    it("not available: the section stays, dashed, with the reason localized from reason_code (never the English log text)", async () => {
        withAsk({
            available: false,
            reason_code: "definition_inactive",
            reason: "No active ask_researcher definition.",
        });
        await openAsk();
        const note = await screen.findByTestId("ask-unavailable");
        expect(note.className).toContain("border-dashed");
        expect(note.textContent).toContain("Not available for this role.");
        expect(note.textContent).toContain(
            "There is no active question workflow for this role.",
        );
        expect(note.textContent).not.toContain("ask_researcher definition");
        expect(screen.queryByTestId("ask-form")).toBeNull();
    });

    it("test mode is said before submit, neutral, and the button says what will happen", async () => {
        withAsk({ test_mode: true, agent: "test_mode" });
        await openAsk();
        const line = await screen.findByTestId("ask-agent-state");
        expect(line.textContent).toContain("No answer will be produced");
        expect(line.className).not.toMatch(/signal|accent/);
        expect(screen.getByTestId("ask-submit").textContent).toBe(
            "Create the step (test mode)",
        );
    });

    it("an unreachable agent service is said before submit: the ask would wait queued", async () => {
        withAsk({ agent: "unreachable" });
        await openAsk();
        const line = await screen.findByTestId("ask-agent-state");
        expect(line.getAttribute("data-agent")).toBe("unreachable");
        expect(line.textContent).toContain("waits in the queue");
        expect(screen.getByTestId("ask-submit").textContent).toBe(
            "Ask (waits in the queue)",
        );
    });

    it("with All clients in focus, asks for a client first", async () => {
        await openAsk();
        expect(
            (await screen.findByTestId("ask-pick-client")).textContent,
        ).toContain("pick the client");
    });

    it("is not offered without control-ai; the reason is said instead", async () => {
        me = PRODUCER;
        await openAsk();
        expect(screen.getByTestId("ask-no-permission").textContent).toContain(
            "Only the owner",
        );
        expect(screen.queryByTestId("ask-form")).toBeNull();
    });

    it("validates the question: required, at most 2,000 characters, and a client", async () => {
        await openAsk();
        await screen.findByTestId("ask-form");
        fireEvent.click(screen.getByTestId("ask-submit"));
        expect(screen.getByTestId("ask-error").textContent).toBe(
            "Write a question first.",
        );
        fireEvent.change(screen.getByTestId("ask-question"), {
            target: { value: "x".repeat(2001) },
        });
        fireEvent.click(screen.getByTestId("ask-submit"));
        expect(screen.getByTestId("ask-error").textContent).toContain("2,000");
        fireEvent.change(screen.getByTestId("ask-question"), {
            target: { value: "x".repeat(2000) },
        });
        fireEvent.click(screen.getByTestId("ask-submit"));
        expect(screen.getByTestId("ask-error").textContent).toBe(
            "Choose the client this question is about.",
        );
        expect(api.calls.some((c) => c.method === "POST")).toBe(false);
    });

    async function fillAndSend(question = "Which occasions matter in March?") {
        await screen.findByTestId("ask-form");
        await waitFor(() =>
            expect(
                screen.getByTestId("ask-client").querySelectorAll("option"),
            ).toHaveLength(2),
        );
        fireEvent.change(screen.getByTestId("ask-question"), {
            target: { value: question },
        });
        fireEvent.change(screen.getByTestId("ask-client"), {
            target: { value: CLIENT.id },
        });
        fireEvent.click(screen.getByTestId("ask-submit"));
    }

    async function ask(question?: string) {
        await openAsk();
        await fillAndSend(question);
        return screen.findByTestId("ask-follow");
    }

    const ASK_STEP = {
        ...STEP,
        step_id: "a5000000-0000-4000-8000-000000000001",
        run_id: "a7000000-0000-4000-8000-000000000001",
        definition_key: "ask_researcher",
        step_key: "answer",
        status: "queued",
        started_at: null,
        heartbeat_at: null,
        ended_at: null,
        last_tool: null,
        latest_attempt_step_id: "a5000000-0000-4000-8000-000000000001",
        summary_for_next_role: null,
        output: null,
        truncated: false,
    };

    const askPosts = () =>
        api.calls.filter(
            (c) => c.method === "POST" && c.path === "/roles/researcher/ask",
        );

    function routeAsk(extra: Record<string, () => unknown> = {}) {
        api = installFakeApi({
            ...routes(),
            "POST /roles/researcher/ask": () => ({
                status: 201,
                data: { run_id: ASK_STEP.run_id, step_id: ASK_STEP.step_id },
            }),
            ...(extra as Record<
                string,
                () => { status?: number; data?: unknown }
            >),
        });
    }

    it("pending: posts with an Idempotency-Key and follows the created step (tab=step) while it waits", async () => {
        routeAsk();
        stepRows[ASK_STEP.step_id] = ASK_STEP;
        const follow = await ask();
        const post = askPosts()[0];
        expect(post?.body).toEqual({
            question: "Which occasions matter in March?",
            client_id: CLIENT.id,
        });
        expect(post?.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("open"),
        );
        expect(follow.textContent).toContain("Waiting to start");
        // No step ids as content.
        expect(follow.textContent).not.toContain(ASK_STEP.step_id.slice(0, 8));
        expect(screen.queryByTestId("ask-answer")).toBeNull();
        const read = roleCalls("step").at(-1);
        expect(read?.query.get("step")).toBe(ASK_STEP.step_id);
        expect(read?.query.get("client")).toBe(CLIENT.id);
    });

    it("blocked in test mode: a neutral chip, said plainly, no answer", async () => {
        routeAsk();
        stepRows[ASK_STEP.step_id] = {
            ...ASK_STEP,
            status: "blocked",
            blocker: { reason_code: "policy", detail: { test_mode: true } },
        };
        const follow = await ask();
        const blocker = await within(follow).findByTestId("blocker");
        expect(blocker.getAttribute("data-kind")).toBe("test_mode");
        expect(blocker.textContent).toContain("no Anthropic API key");
        expect(blocker.innerHTML).not.toMatch(/text-signal|text-accent/);
        expect(blocker.innerHTML).toContain("border-dashed");
        expect(follow.textContent).toContain("Blocked, so there is no answer.");
        expect(screen.queryByTestId("ask-answer")).toBeNull();
    });

    it("completed: follows the step through its events and shows {answer, sources, confidence}", async () => {
        routeAsk();
        stepRows[ASK_STEP.step_id] = ASK_STEP;
        const follow = await ask();
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("open"),
        );
        await goLive();
        stepRows[ASK_STEP.step_id] = {
            ...ASK_STEP,
            status: "completed",
            ended_at: "2026-11-02T07:06:00Z",
            output: {
                answer: "Newroz on 21 March is the main one.",
                sources: [
                    {
                        kind: "url",
                        ref: "https://gov.krd/holidays",
                        fetched_at: "2026-11-02T07:05:00Z",
                    },
                    { kind: "fact", ref: "fact-17" },
                ],
                confidence: "high",
            },
        };
        live("step.completed", {
            step_id: ASK_STEP.step_id,
            run_id: ASK_STEP.run_id,
        });
        const answer = await within(follow).findByTestId(
            "ask-answer",
            {},
            { timeout: 2000 },
        );
        expect(answer.textContent).toContain(
            "Newroz on 21 March is the main one.",
        );
        expect(within(answer).getByTestId("ask-confidence").textContent).toBe(
            "High",
        );
        const link = within(answer).getByRole("link", {
            name: "https://gov.krd/holidays",
        });
        // Links are ink and underlined; cyan is for live work only.
        expect(link.className).toContain("underline");
        expect(link.className).not.toContain("accent");
        expect(within(answer).getByText("fact-17")).toBeTruthy();
    });

    it("a retried step is followed through latest_attempt_step_id", async () => {
        routeAsk();
        const retry = "a5000000-0000-4000-8000-000000000002";
        stepRows[ASK_STEP.step_id] = {
            ...ASK_STEP,
            status: "failed",
            latest_attempt_step_id: retry,
        };
        stepRows[retry] = {
            ...ASK_STEP,
            step_id: retry,
            latest_attempt_step_id: retry,
            status: "running",
            last_tool: {
                tool: "mcp__orbit__knowledge_search",
                ok: true,
                at: "2026-11-02T07:01:00Z",
            },
        };
        const follow = await ask();
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("open"),
        );
        expect(follow.querySelector("[data-ask-state=running]")).not.toBeNull();
        expect(within(follow).getByTestId("panel-last-tool").textContent).toBe(
            "knowledge_search",
        );
        expect(roleCalls("step").map((c) => c.query.get("step"))).toContain(
            retry,
        );
    });

    it("a step that is not visible (404) is said, not guessed", async () => {
        routeAsk();
        const follow = await ask();
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("not_visible"),
        );
        expect(screen.queryByTestId("ask-answer")).toBeNull();
    });

    it("a completed step whose output is not an answer is shown as recorded, never as an answer", async () => {
        routeAsk();
        stepRows[ASK_STEP.step_id] = {
            ...ASK_STEP,
            status: "completed",
            output: { note: "office e2e" },
        };
        const follow = await ask();
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("completed"),
        );
        expect(
            follow.querySelector("[data-ask-state=not_an_answer]"),
        ).not.toBeNull();
        expect(screen.queryByTestId("ask-answer")).toBeNull();
    });

    it("Stop this ask asks for confirmation, then stops the run with an Idempotency-Key and re-reads it", async () => {
        routeAsk({
            [`POST /runs/${ASK_STEP.run_id}/stop`]: () => {
                stepRows[ASK_STEP.step_id] = {
                    ...ASK_STEP,
                    status: "cancelled",
                };
                return {
                    data: {
                        run_id: ASK_STEP.run_id,
                        status: "cancelled",
                        changed: true,
                    },
                };
            },
        });
        stepRows[ASK_STEP.step_id] = ASK_STEP;
        const follow = await ask();
        fireEvent.click(await within(follow).findByTestId("ask-stop"));
        // Nothing is sent before the confirmation.
        expect(api.calls.some((c) => c.path.endsWith("/stop"))).toBe(false);
        fireEvent.click(within(follow).getByTestId("ask-stop-yes"));
        await waitFor(() =>
            expect(follow.getAttribute("data-phase")).toBe("ended"),
        );
        const stop = api.calls.find((c) => c.path.endsWith("/stop"));
        expect(stop?.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        expect(follow.textContent).toContain("Cancelled");
        expect(within(follow).queryByTestId("ask-stop")).toBeNull();
    });

    it("ask_unavailable is explained from error.reason_code; throttled says to wait", async () => {
        let n = 0;
        api = installFakeApi({
            ...routes(),
            "POST /roles/researcher/ask": () =>
                ++n === 1
                    ? {
                          status: 409,
                          error: {
                              code: "ask_unavailable",
                              message: "No active definition",
                              reason_code: "definition_invalid",
                          } as { code: string; message: string },
                      }
                    : {
                          status: 429,
                          error: {
                              code: "throttled",
                              message: "Too Many Attempts.",
                          },
                      },
        });
        await openAsk();
        await fillAndSend();
        await waitFor(() =>
            expect(screen.getByTestId("ask-error").textContent).toContain(
                "question workflow is not valid",
            ),
        );
        fireEvent.click(screen.getByTestId("ask-submit"));
        await waitFor(() =>
            expect(screen.getByTestId("ask-error").textContent).toContain(
                "Too many questions in a minute",
            ),
        );
    });

    it("the Idempotency-Key survives a remount: an unanswered send is repeated with the same key", async () => {
        let n = 0;
        api = installFakeApi({
            ...routes(),
            "POST /roles/researcher/ask": () =>
                ++n === 1
                    ? {
                          status: 503,
                          error: { code: "unavailable", message: "Try later" },
                      }
                    : {
                          status: 201,
                          data: {
                              run_id: ASK_STEP.run_id,
                              step_id: ASK_STEP.step_id,
                          },
                      },
        });
        stepRows[ASK_STEP.step_id] = ASK_STEP;
        await openAsk();
        await fillAndSend("Why?");
        await waitFor(() =>
            expect(screen.getByTestId("ask-error").textContent).toContain(
                "Try later",
            ),
        );
        // The whole page goes away (a reload, or the panel closing) and comes back.
        cleanup();
        await openAsk();
        // The draft is still there; sending it again repeats the same write.
        await screen.findByTestId("ask-form");
        expect(
            screen.getByTestId<HTMLTextAreaElement>("ask-question").value,
        ).toBe("Why?");
        await waitFor(() =>
            expect(
                screen.getByTestId("ask-client").querySelectorAll("option"),
            ).toHaveLength(2),
        );
        fireEvent.change(screen.getByTestId("ask-client"), {
            target: { value: CLIENT.id },
        });
        fireEvent.click(screen.getByTestId("ask-submit"));
        await screen.findByTestId("ask-follow");
        const keys = askPosts().map((c) => c.headers["idempotency-key"]);
        expect(keys).toHaveLength(2);
        expect(keys[0]).toBe(keys[1]);
        // Answered with 201: the pending send is cleared.
        expect(
            Object.keys(window.sessionStorage).filter((k) =>
                k.startsWith("orbit.ask.pending."),
            ),
        ).toEqual([]);
    });

    it("the draft survives collapsing the ask area", async () => {
        await openAsk();
        await screen.findByTestId("ask-form");
        fireEvent.change(screen.getByTestId("ask-question"), {
            target: { value: "Draft text" },
        });
        fireEvent.click(screen.getByTestId("ask-toggle"));
        fireEvent.click(screen.getByTestId("ask-toggle"));
        expect(
            screen.getByTestId<HTMLTextAreaElement>("ask-question").value,
        ).toBe("Draft text");
    });
});

describe("Cost needs view-costs", () => {
    it("without it the tab says who can see costs and makes no request", async () => {
        me = { ...OWNER, permissions: ["view-office"] };
        renderApp("/?role=researcher&tab=cost");
        const err = await screen.findByTestId("panel-error");
        expect(err.getAttribute("data-code")).toBe("forbidden");
        expect(err.textContent).toContain(
            "Costs are visible to the owner and the producer.",
        );
        expect(within(err).queryByText("Try again")).toBeNull();
        expect(roleCalls("cost")).toHaveLength(0);
    });
});
