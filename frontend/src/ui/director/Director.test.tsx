import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AuthProvider } from "../../auth/auth";
import { I18nProvider, type Locale } from "../../i18n/i18n";
import type { OfficeChannelHandlers } from "../../realtime/officeChannel";
import { ClientsProvider } from "../../state/clients";
import { CountersProvider, type CountersValue } from "../../state/counters";
import { DirectorProvider } from "../../state/DirectorProvider";
import { EventsProvider } from "../../state/EventsProvider";
import {
    APPROVAL_ID,
    approvalCard,
    NOT_CONNECTED,
    RUN_ID,
    STEP_ID,
    statusCard,
    systemCard,
    TURN_ID,
    TURN_ID_2,
    turn,
} from "../../test/directorFixtures";
import {
    CLIENT,
    type FakeRequest,
    installFakeApi,
    OWNER,
    panel,
    RESEARCHER,
} from "../../test/fakeApi";
import { DirectorPane } from "../shell/DirectorPane";
import { validateDecision } from "./ApprovalCard";

const channels = vi.hoisted(() => ({
    office: null as OfficeChannelHandlers | null,
    director: null as OfficeChannelHandlers | null,
    names: [] as string[],
}));
vi.mock("../../realtime/officeChannel", () => ({
    reverbConfig: () => ({ key: "k", host: "h", port: 1, tls: false }),
    connectOfficeChannel: (_c: unknown, h: OfficeChannelHandlers) => {
        channels.office = h;
        return () => undefined;
    },
    connectPrivateChannel: (
        _c: unknown,
        name: string,
        event: string,
        h: OfficeChannelHandlers,
    ) => {
        channels.names.push(`${name}:${event}`);
        channels.director = h;
        return () => undefined;
    },
}));

const DECIDER = {
    ...OWNER,
    permissions: [
        ...OWNER.permissions,
        "approve-creative",
        "approve-publish-ads",
    ],
};

const SNAPSHOT = {
    roles: [],
    active_runs: [],
    pending_approvals: [] as unknown[],
    last_seq: 20,
};

let me: typeof DECIDER = DECIDER;
let turns: unknown[] = [];
let agent: "live" | "test_mode" | "unreachable" = "live";
let api: ReturnType<typeof installFakeApi>;
let extra: Record<string, (req: FakeRequest) => unknown> = {};

function routes() {
    return {
        "GET /auth/me": () => ({ data: me }),
        "GET /clients": () => ({ data: [CLIENT] }),
        "GET /office/snapshot": () => ({ data: SNAPSHOT }),
        "GET /office/events": () => ({
            data: { events: [], last_seq: 20, has_more: false },
        }),
        "GET /director/turns": () => ({ data: { turns } }),
        "GET /roles/director": (req: FakeRequest) =>
            panel(
                req.query.get("tab") ?? "now",
                { steps: [] },
                {
                    ...RESEARCHER,
                    key: "director",
                    ask: {
                        ...RESEARCHER.ask,
                        available: false,
                        reason_code: "director_session",
                        test_mode: agent === "test_mode",
                        agent,
                    },
                },
            ),
        // Looked up per request, so a test can set them after the fake API is installed.
        ...Object.fromEntries(
            ["POST /director/turns", "POST /director/interrupt", "POST /approvals"].map((k) => [k, (req: FakeRequest) => extra[k]?.(req)]),
        ),
    } as Parameters<typeof installFakeApi>[0];
}

function renderPane(
    locale: Locale = "en",
    paused = false,
    wrap: (n: ReactNode) => ReactNode = (n) => n,
) {
    const counters = {
        counters: { aiPaused: paused },
        stale: false,
    } as unknown as CountersValue;
    return render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <EventsProvider>
                    <ClientsProvider>
                        <CountersProvider value={counters}>
                            <DirectorProvider>
                                {wrap(<DirectorPane />)}
                            </DirectorProvider>
                        </CountersProvider>
                    </ClientsProvider>
                </EventsProvider>
            </AuthProvider>
        </I18nProvider>,
    );
}

function delta(d: Record<string, unknown>) {
    act(() => channels.director?.onEvent({ turn_id: TURN_ID, ...d }));
}

beforeEach(() => {
    me = DECIDER;
    turns = [];
    agent = "live";
    extra = {};
    channels.office = null;
    channels.director = null;
    channels.names = [];
    window.sessionStorage.clear();
    SNAPSHOT.pending_approvals = [];
    api = installFakeApi(routes());
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const posts = (path: string) =>
    api.calls.filter((c) => c.method === "POST" && c.path === path);

describe("Director chat", () => {
    it("has a real empty state and subscribes to the user's own channel", async () => {
        renderPane();
        expect(await screen.findByTestId("director-empty")).toBeTruthy();
        await waitFor(() =>
            expect(channels.names).toContain(
                `director.${OWNER.id}:director.delta`,
            ),
        );
        expect(screen.getByTestId("director-readiness").dataset.agent).toBe(
            "live",
        );
    });

    it("rebuilds history from GET /director/turns with its cards", async () => {
        turns = [
            turn({
                id: TURN_ID_2,
                text: "Start a brief",
                created_at: "2026-11-02T08:00:00.000000Z",
                reply_text: "Started.",
            }),
            turn({ reply_text: "Here is the office.", cards: [statusCard()] }),
        ];
        renderPane();
        const list = await screen.findByTestId("director-turns");
        const items = within(list)
            .getAllByRole("listitem", { hidden: false })
            .filter((li) => li.dataset.turnId);
        expect(items.map((li) => li.dataset.turnId)).toEqual([
            TURN_ID,
            TURN_ID_2,
        ]);
        expect(within(items[0]!).getByTestId("card-status")).toBeTruthy();
        expect(within(items[0]!).getByText("Here is the office.")).toBeTruthy();
    });

    it("labels a test-mode turn with Laravel's wording in a neutral note", async () => {
        agent = "test_mode";
        turns = [
            turn({
                status: "test_mode",
                cards: [systemCard()],
                error: {
                    code: "director_not_connected",
                    message: NOT_CONNECTED,
                },
            }),
        ];
        renderPane();
        const card = await screen.findByTestId("card-system");
        expect(card.dataset.code).toBe("director_not_connected");
        expect(within(card).getByTestId("test-mode-chip").textContent).toBe(
            "Test mode",
        );
        expect(within(card).getByText(NOT_CONNECTED).getAttribute("lang")).toBe(
            "en",
        );
        expect(card.className).toContain("border-dashed");
        // No duplicate error line beside the card, and no invented answer.
        expect(screen.queryByTestId("turn-error")).toBeNull();
        expect(screen.queryByTestId("turn-text")).toBeNull();
        expect(await screen.findByTestId("composer-note")).toBeTruthy();
        expect(screen.getByTestId("composer-send").textContent).toBe(
            "Send (test mode, no answer)",
        );
    });

    it("streams live text by seq and part, then reads the final copy when the turn ends", async () => {
        turns = [];
        extra["POST /director/turns"] = () => ({
            status: 201,
            data: {
                turn: turn({
                    status: "running",
                    reply_text: "",
                    finished_at: null,
                }),
            },
        });
        renderPane();
        await screen.findByTestId("director-empty");
        fireEvent.change(screen.getByTestId("composer-text"), {
            target: { value: "What is everyone working on?" },
        });
        fireEvent.click(screen.getByTestId("composer-send"));
        await screen.findByTestId("turn-director");
        expect(screen.getByTestId("director-interrupt")).toBeTruthy();
        delta({ seq: 1, type: "text", part: 0, text: "Research " });
        delta({ seq: 2, type: "text", part: 1, text: "working." });
        delta({ seq: 2, type: "text", part: 0, text: "is " });
        expect(screen.getByTestId("turn-text").textContent).toBe(
            "Research is working.",
        );
        turns = [
            turn({ reply_text: "Research is working.", cards: [statusCard()] }),
        ];
        delta({ seq: null, type: "status", status: "completed", error: null });
        await screen.findByTestId("card-status");
        expect(screen.getByTestId("turn-text").textContent).toBe(
            "Research is working.",
        );
        expect(screen.queryByTestId("director-interrupt")).toBeNull();
    });

    it("interrupts the open turn with one key per turn", async () => {
        turns = [turn({ status: "running", finished_at: null })];
        extra["POST /director/interrupt"] = () => ({
            data: { turn_id: TURN_ID, status: "interrupted", changed: true },
        });
        renderPane();
        fireEvent.click(await screen.findByTestId("director-interrupt"));
        await waitFor(() =>
            expect(posts("/director/interrupt")).toHaveLength(1),
        );
        const call = posts("/director/interrupt")[0]!;
        expect(call.body).toEqual({ turn_id: TURN_ID });
        expect(call.headers["idempotency-key"]).toBe(
            `director-interrupt:${TURN_ID}`,
        );
    });

    it("says turn_in_progress in words and keeps the draft", async () => {
        extra["POST /director/turns"] = () => ({
            status: 409,
            error: {
                code: "turn_in_progress",
                message: "A turn is already running.",
            },
        });
        renderPane();
        await screen.findByTestId("director-empty");
        fireEvent.change(screen.getByTestId("composer-text"), {
            target: { value: "Hello" },
        });
        fireEvent.click(screen.getByTestId("composer-send"));
        expect(
            (await screen.findByTestId("composer-error")).textContent,
        ).toContain("still answering an earlier message");
        expect(
            screen.getByTestId<HTMLTextAreaElement>("composer-text").value,
        ).toBe("Hello");
    });

    it("reuses the Idempotency-Key of an unanswered send after a remount", async () => {
        let fail = true;
        extra["POST /director/turns"] = () =>
            fail
                ? {
                      status: 503,
                      error: { code: "unavailable", message: "Down." },
                  }
                : {
                      status: 201,
                      data: {
                          turn: turn({ status: "running", finished_at: null }),
                      },
                  };
        const first = renderPane();
        await screen.findByTestId("director-empty");
        fireEvent.change(screen.getByTestId("composer-text"), {
            target: { value: "Hello" },
        });
        fireEvent.click(screen.getByTestId("composer-send"));
        await screen.findByTestId("composer-error");
        first.unmount();
        fail = false;
        renderPane();
        // The draft came back from sessionStorage.
        await waitFor(() =>
            expect(
                screen.getByTestId<HTMLTextAreaElement>("composer-text")
                    .value,
            ).toBe("Hello"),
        );
        fireEvent.click(screen.getByTestId("composer-send"));
        await waitFor(() => expect(posts("/director/turns")).toHaveLength(2));
        const [a, b] = posts("/director/turns");
        expect(a!.headers["idempotency-key"]).toBe(
            b!.headers["idempotency-key"],
        );
        // Answered: the key is spent, and a new draft gets a new one.
        await waitFor(() =>
            expect(
                window.sessionStorage.getItem(
                    `orbit.director.pending.${OWNER.id}`,
                ),
            ).toBeNull(),
        );
    });

    it("refuses an empty message in words, without a request", async () => {
        renderPane();
        await screen.findByTestId("director-empty");
        fireEvent.click(screen.getByTestId("composer-send"));
        expect((await screen.findByTestId("composer-error")).textContent).toBe(
            "Write a message first.",
        );
        expect(posts("/director/turns")).toHaveLength(0);
    });

    it("says when AI work is paused before anything is sent", async () => {
        renderPane("en", true);
        const note = await screen.findByTestId("composer-note");
        expect(note.dataset.kind).toBe("paused");
        expect(screen.getByTestId("composer-send").textContent).toBe(
            "Send (will not reach the Director)",
        );
    });

    it("shows a failed turn with Laravel's message, never agent text", async () => {
        turns = [
            turn({
                status: "failed",
                reply_text: "",
                error: {
                    code: "max_budget",
                    message:
                        "The Director reached its budget for this message before finishing.",
                },
            }),
        ];
        renderPane();
        const err = await screen.findByTestId("turn-error");
        expect(err.dataset.code).toBe("max_budget");
        expect(err.textContent).toBe(
            "The Director reached its budget for this message before finishing.",
        );
        expect(screen.getByTestId("turn-status").textContent).toBe("Failed");
    });

    it("attaches a visible client to the next message", async () => {
        extra["POST /director/turns"] = () => ({
            status: 201,
            data: { turn: turn({ status: "running", finished_at: null }) },
        });
        renderPane();
        await screen.findByTestId("director-empty");
        fireEvent.click(screen.getByTestId("composer-attach"));
        const option = await screen.findByText("Zagros Coffee");
        fireEvent.click(option);
        expect(screen.getByTestId("composer-attachment").dataset.type).toBe(
            "client",
        );
        fireEvent.change(screen.getByTestId("composer-text"), {
            target: { value: "Brief for them" },
        });
        fireEvent.click(screen.getByTestId("composer-send"));
        await waitFor(() => expect(posts("/director/turns")).toHaveLength(1));
        expect(posts("/director/turns")[0]!.body).toEqual({
            text: "Brief for them",
            attachments: [{ type: "client", id: CLIENT.id }],
        });
    });

    it("renders in Sorani right to left with localized system titles", async () => {
        turns = [turn({ status: "test_mode", cards: [systemCard()] })];
        renderPane("ckb");
        const card = await screen.findByTestId("card-system");
        expect(document.documentElement.dir).toBe("rtl");
        expect(within(card).getByText("بەڕێوەبەر پەیوەست نییە")).toBeTruthy();
    });
});

describe("approval decisions", () => {
    it("validates the form like Laravel", () => {
        expect(validateDecision("approve", "", "")).toBeNull();
        expect(validateDecision("reject", "", "")).toBe("reasonRequired");
        expect(validateDecision("reject", "  ", "off_brief")).toBe(
            "noteRequired",
        );
        expect(
            validateDecision("revise", "Tighten it", "wrong_angle"),
        ).toBeNull();
        expect(validateDecision("approve", "x".repeat(2001), "")).toBe(
            "noteTooLong",
        );
    });

    async function chatApproval(locale: Locale = "en") {
        turns = [turn({ cards: [approvalCard()] })];
        renderPane(locale);
        return screen.findByTestId("approval-card");
    }

    it("asks for confirmation before approving, then shows the result", async () => {
        extra["POST /approvals"] = () => ({
            data: {
                approval_id: APPROVAL_ID,
                status: "approved",
                run_id: RUN_ID,
                run_status: "completed",
                run_outcome: "approved",
                next_step_id: null,
            },
        });
        const card = await chatApproval();
        fireEvent.click(within(card).getByTestId("approval-approve"));
        expect(
            within(card).getByTestId("approval-confirm").textContent,
        ).toContain("Approve this brief?");
        expect(posts("/approvals")).toHaveLength(0);
        fireEvent.click(within(card).getByTestId("approval-confirm-yes"));
        const result = await within(card).findByTestId("approval-result");
        expect(result.textContent).toContain("The run completed as approved.");
        expect(posts("/approvals")[0]!.body).toEqual({
            approval_id: APPROVAL_ID,
            decision: "approve",
            note: null,
            reason_code: null,
        });
        expect(card.dataset.status).toBe("approved");
    });

    it("needs a reason and a note to reject, with localized reason labels", async () => {
        const card = await chatApproval("ckb");
        fireEvent.click(within(card).getByTestId("approval-reject"));
        fireEvent.click(within(card).getByTestId("approval-continue"));
        expect(within(card).getByTestId("approval-error").textContent).toBe(
            "هۆکارێک هەڵبژێرە.",
        );
        const select = within(card).getByTestId<HTMLSelectElement>("approval-reason");
        expect([...select.options].map((o) => o.textContent)).toContain(
            "گونجانی کولتووری",
        );
        fireEvent.change(select, { target: { value: "cultural_fit" } });
        fireEvent.click(within(card).getByTestId("approval-continue"));
        expect(
            within(card).getByTestId("approval-error").textContent,
        ).toContain("تێبینییەک بنووسە");
        expect(posts("/approvals")).toHaveLength(0);
    });

    it("revises with the note and keeps the same key after a lost answer", async () => {
        let answer: "lost" | "ok" = "lost";
        extra["POST /approvals"] = () =>
            answer === "lost"
                ? {
                      status: 502,
                      error: { code: "bad_gateway", message: "Lost." },
                  }
                : {
                      data: {
                          approval_id: APPROVAL_ID,
                          status: "revise_requested",
                          run_id: RUN_ID,
                          run_status: "running",
                          run_outcome: null,
                          next_step_id: STEP_ID,
                      },
                  };
        const card = await chatApproval();
        fireEvent.click(within(card).getByTestId("approval-revise"));
        fireEvent.change(within(card).getByTestId("approval-reason"), {
            target: { value: "weak_evidence" },
        });
        fireEvent.change(within(card).getByTestId("approval-note"), {
            target: { value: "Add two sources." },
        });
        fireEvent.click(within(card).getByTestId("approval-continue"));
        fireEvent.click(within(card).getByTestId("approval-confirm-yes"));
        await within(card).findByTestId("approval-error");
        // Back on the form with the note kept; confirm again.
        answer = "ok";
        fireEvent.click(within(card).getByTestId("approval-continue"));
        fireEvent.click(within(card).getByTestId("approval-confirm-yes"));
        const result = await within(card).findByTestId("approval-result");
        expect(result.textContent).toContain(
            "A new attempt of the step is queued",
        );
        const [a, b] = posts("/approvals");
        expect(a!.headers["idempotency-key"]).toBe(
            b!.headers["idempotency-key"],
        );
        expect(b!.body).toEqual({
            approval_id: APPROVAL_ID,
            decision: "revise",
            note: "Add two sources.",
            reason_code: "weak_evidence",
        });
    });

    it("says an approval was already decided", async () => {
        extra["POST /approvals"] = () => ({
            status: 409,
            error: { code: "approval_decided", message: "Already decided." },
        });
        const card = await chatApproval();
        fireEvent.click(within(card).getByTestId("approval-approve"));
        fireEvent.click(within(card).getByTestId("approval-confirm-yes"));
        expect(
            (await within(card).findByTestId("approval-error")).textContent,
        ).toBe("This approval was already decided.");
    });

    it("explains when the role may not decide (no actions offered)", async () => {
        turns = [turn({ cards: [approvalCard(undefined, [])] })];
        renderPane();
        const card = await screen.findByTestId("approval-card");
        expect(
            within(card).getByText(
                "Your role can see this approval but may not decide it.",
            ),
        ).toBeTruthy();
        expect(within(card).queryByTestId("approval-approve")).toBeNull();
    });

    it("lists approvals waiting from the snapshot and drops one when approval.recorded arrives", async () => {
        SNAPSHOT.pending_approvals = [
            {
                id: APPROVAL_ID,
                kind: "brief",
                run_id: RUN_ID,
                step_id: STEP_ID,
                role_key: "strategist",
                client_id: CLIENT.id,
                created_at: "2026-11-02T07:05:00.000000Z",
            },
        ];
        renderPane();
        const section = await screen.findByTestId("director-approvals");
        expect(section.dataset.count).toBe("1");
        // One waiting approval opens as a card; this user may decide by permission.
        expect(within(section).getByTestId("approval-approve")).toBeTruthy();
        await waitFor(() => expect(channels.office).not.toBeNull());
        act(() => channels.office?.onSubscribed());
        act(() =>
            channels.office?.onEvent({
                seq: 21,
                id: "e-21",
                type: "approval.recorded",
                occurred_at: "2026-11-02T07:06:00Z",
                run_id: RUN_ID,
                step_id: STEP_ID,
                role_key: "strategist",
                client_id: CLIENT.id,
                actor: "user:1",
                summary: "Approval recorded",
                payload: { approval_id: APPROVAL_ID, decision: "approved" },
                source: "laravel",
            }),
        );
        await waitFor(() =>
            expect(screen.queryByTestId("director-approvals")).toBeNull(),
        );
    });
});
