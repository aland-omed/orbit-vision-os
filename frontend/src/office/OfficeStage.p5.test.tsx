import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import type { EventRow } from "../api/schemas";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi } from "../test/fakeApi";
import { FIXTURE_EVENTS, FIXTURE_ROLES, fixtureSnapshot } from "./fixtures";
import { FlowView } from "./FlowView";
import {
    initialOfficeState,
    type OfficeState,
    officeReducer,
} from "./officeReducer";
import { OfficeStage } from "./OfficeStage";
import { ReplayBar, useReplay } from "./ReplayBar";

const RUN = "run-p5";
function row(
    seq: number,
    type: string,
    over: Partial<EventRow> = {},
): EventRow {
    return {
        ...(FIXTURE_EVENTS[0] as EventRow),
        seq,
        id: `p5-${seq}`,
        type,
        run_id: RUN,
        step_id: null,
        role_key: null,
        payload: {},
        summary: type,
        ...over,
    };
}

function office(...events: [EventRow, boolean][]): OfficeState {
    let s = officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: {
            ...fixtureSnapshot(10),
            active_runs: [
                {
                    id: RUN,
                    client_id: null,
                    definition_key: "occasion_brief",
                    status: "running",
                    created_at: null,
                    working_steps: 0,
                    current_step: null,
                },
            ],
        },
    });
    for (const [r, animate] of events)
        s = officeReducer(s, { type: "event", row: r, animate });
    return s;
}

const renderStage = (s: OfficeState, locale: "en" | "ckb" | "ar" = "en") =>
    render(
        <I18nProvider initial={locale}>
            <OfficeStage office={s} onTransitionDone={() => undefined} />
        </I18nProvider>,
    );

describe("OfficeStage p5 overlays (jsdom: no canvas)", () => {
    it("draws the two humans as people, idle until an assignment is open", () => {
        renderStage(office());
        const vid = screen.getByTestId("office-tag-videographer");
        expect(vid.dataset.state).toBe("idle");
        // Idle: a tick, like an idle role; hovering shows the name and that it is a person.
        expect(vid.textContent).toBe("");
        fireEvent.mouseEnter(vid);
        const open = screen.getByTestId("office-tag-videographer");
        expect(open.textContent).toContain("Videographer");
        expect(open.textContent).toContain("Person");
        expect(screen.queryByTestId("office-ring-videographer")).toBeNull();
        expect(
            screen.getByTestId("office-station-production_corner").textContent,
        ).toBe("Production corner");
    });

    it("a recorded assignment works the human and a brief is queued", () => {
        const s = office([
            row(11, "assignment.created", {
                role_key: "producer",
                payload: { assignment_id: "a1", human_role: "editor" },
            }),
            true,
        ]);
        renderStage(s);
        expect(screen.getByTestId("office-tag-editor").dataset.state).toBe(
            "working",
        );
        expect(screen.getByTestId("office-ring-editor")).toBeTruthy();
        expect(
            screen.getByTestId("office-tag-videographer").dataset.state,
        ).toBe("idle");
    });

    it("positions a role at its review anchor and hides its tags while the walk is queued", () => {
        const s = office([
            row(11, "review.requested", {
                payload: {
                    review_id: "r1",
                    maker_role: "writer",
                    reviewer_role: "reviewer",
                },
            }),
            true,
        ]);
        renderStage(s);
        const stack = screen.getByTestId("office-stack-writer");
        expect(stack.dataset.anchor).toBe("review:0");
        expect(stack.dataset.reviewing).toBe("true");
        // The walk has not been acknowledged by a canvas here, so the tags wait for the figure.
        expect(stack.dataset.walking).toBe("true");
        expect(stack.style.opacity).toBe("0");
        expect(screen.getByTestId("office-reviewing-writer").textContent).toBe(
            "In review",
        );
        expect(screen.getByTestId("office-announcement").textContent).toContain(
            "review table",
        );
    });

    it("shows the Director's-office anchor for a blocked role", () => {
        const s = office(
            [
                row(11, "step.started", {
                    step_id: "01a1fixt-0000-7000-8000-0000000step3",
                    role_key: "designer",
                }),
                false,
            ],
            [
                row(12, "step.blocked", {
                    step_id: "01a1fixt-0000-7000-8000-0000000step3",
                    role_key: "designer",
                    payload: { reason_code: "budget" },
                }),
                false,
            ],
        );
        renderStage(s);
        expect(
            screen.getByTestId("office-stack-designer").dataset.anchor,
        ).toMatch(/^director:/);
    });

    it("marks subagents with their count and names", () => {
        const step = "01a1fixt-0000-7000-8000-0000000step1";
        const s = office(
            [
                row(11, "step.started", {
                    step_id: step,
                    role_key: "researcher",
                }),
                false,
            ],
            [
                row(12, "subagent.started", {
                    step_id: step,
                    role_key: "researcher",
                    payload: { name: "source-checker", agent_id: "a1" },
                }),
                false,
            ],
        );
        renderStage(s);
        const chip = screen.getByTestId("office-subagents-researcher");
        expect(chip.dataset.count).toBe("1");
        expect(chip.textContent).toContain("1 subagent");
        expect(chip.textContent).toContain("source-checker");
    });

    it("renders Sorani and Arabic labels for the new overlays", () => {
        renderStage(office(), "ckb");
        fireEvent.mouseEnter(screen.getByTestId("office-tag-editor"));
        expect(screen.getByTestId("office-tag-editor").textContent).toContain(
            "مۆنتاژکاری ڤیدیۆ",
        );
        expect(
            screen.getByTestId("office-station-production_corner").textContent,
        ).toBe("گۆشەی بەرهەمهێنان");
    });
    it("renders Arabic labels for the new overlays", () => {
        renderStage(office(), "ar");
        fireEvent.mouseEnter(screen.getByTestId("office-tag-editor"));
        expect(screen.getByTestId("office-tag-editor").textContent).toContain(
            "مونتير الفيديو",
        );
        expect(
            screen.getByTestId("office-station-production_corner").textContent,
        ).toBe("ركن الإنتاج");
    });

    it("zooms and pans with buttons and keys, and resets", () => {
        renderStage(office());
        const view = screen.getByTestId("office-viewport");
        expect(view.dataset.zoom).toBe("1");
        expect(
            screen.getByTestId<HTMLButtonElement>("office-zoom-out")
                .disabled,
        ).toBe(true);
        fireEvent.click(screen.getByTestId("office-zoom-in"));
        expect(view.dataset.zoom).toBe("1.5");
        expect(screen.getByTestId("office-zoom-level").textContent).toBe(
            "150%",
        );
        fireEvent.keyDown(view, { key: "+" });
        expect(view.dataset.zoom).toBe("2");
        fireEvent.keyDown(view, { key: "ArrowLeft" });
        fireEvent.keyDown(view, { key: "0" });
        expect(view.dataset.zoom).toBe("1");
        expect(view.dataset.pan).toBe("0,0");
    });

    it("exposes the viewport as a keyboard-focusable group with a hint", () => {
        renderStage(office());
        const view = screen.getByTestId("office-viewport");
        expect(view.getAttribute("tabindex")).toBe("0");
        expect(view.getAttribute("role")).toBe("group");
        expect(
            document.getElementById("office-view-hint")?.textContent,
        ).toContain("arrow keys");
    });
});

describe("FlowView", () => {
    it("opens the run inspector from a node and from the run title", () => {
        const step = "01a1fixt-0000-7000-8000-0000000step1";
        const s = office(
            [
                row(11, "step.started", {
                    step_id: step,
                    role_key: "researcher",
                }),
                false,
            ],
            [
                row(12, "handoff.created", {
                    payload: { from_step_id: step, to_step_id: "other-step" },
                }),
                false,
            ],
        );
        const onOpen = vi.fn();
        render(
            <I18nProvider initial="en">
                <FlowView office={s} onOpenRun={onOpen} />
            </I18nProvider>,
        );
        fireEvent.click(screen.getByTestId(`flow-node-${step}`));
        expect(onOpen).toHaveBeenCalledWith(RUN);
        fireEvent.click(screen.getByTestId(`flow-open-${RUN}`));
        expect(onOpen).toHaveBeenCalledTimes(2);
    });
    it("says so when no run is in progress", () => {
        render(
            <I18nProvider initial="en">
                <FlowView
                    office={officeReducer(initialOfficeState, {
                        type: "snapshot",
                        snapshot: fixtureSnapshot(5),
                    })}
                    onOpenRun={() => undefined}
                />
            </I18nProvider>,
        );
        expect(screen.getByTestId("flow-empty")).toBeTruthy();
    });
});

function ReplayHarness() {
    const replay = useReplay(FIXTURE_ROLES);
    return (
        <>
            <ReplayBar replay={replay} onExit={() => undefined} />
            <output data-testid="roles-blocked">
                {replay.office?.roles
                    .filter((r) => r.state === "blocked")
                    .map((r) => r.key)
                    .join(",")}
            </output>
            <output data-testid="approvals">
                {replay.office
                    ? Object.keys(replay.office.approvals).length
                    : -1}
            </output>
        </>
    );
}

describe("Replay: one fetch for the day, then no network", () => {
    it("loads once, scrubs from memory and reproduces the recorded state", async () => {
        const api = installFakeApi({
            "GET /office/events": () => ({
                data: {
                    events: FIXTURE_EVENTS,
                    last_seq: 116,
                    has_more: false,
                },
            }),
        });
        render(
            <I18nProvider initial="en">
                <ReplayHarness />
            </I18nProvider>,
        );
        expect(screen.getByTestId("replay-banner").textContent).toContain(
            "not live",
        );
        fireEvent.click(screen.getByTestId("replay-load"));
        await waitFor(() =>
            expect(screen.getByTestId("replay-scrubber")).toBeTruthy(),
        );
        const requests = api.calls.length;
        expect(requests).toBe(1);
        const q = api.calls[0]?.query;
        expect(q?.get("from")).toBeTruthy();
        expect(q?.get("to")).toBeTruthy();

        const scrub = screen.getByTestId("replay-scrubber");
        fireEvent.change(scrub, { target: { value: "13" } });
        expect(screen.getByTestId("replay-position").textContent).toBe(
            "Event 13 of 16",
        );
        expect(screen.getByTestId("roles-blocked").textContent).toBe(
            "designer",
        );
        expect(screen.getByTestId("approvals").textContent).toBe("1");
        expect(screen.getByTestId("replay-last").textContent).toContain(
            "approval.requested",
        );
        fireEvent.change(scrub, { target: { value: "16" } });
        expect(screen.getByTestId("roles-blocked").textContent).toBe("");
        expect(screen.getByTestId("approvals").textContent).toBe("0");
        fireEvent.change(scrub, { target: { value: "0" } });
        expect(screen.getByTestId("replay-clock").textContent).toBe("–");
        // Nothing was requested while scrubbing.
        expect(api.calls.length).toBe(requests);
    });

    it("pages through a long day and reports a load failure", async () => {
        const first = FIXTURE_EVENTS.slice(0, 8);
        const second = FIXTURE_EVENTS.slice(8);
        const api = installFakeApi({
            "GET /office/events": (req) =>
                req.query.get("after") === "0"
                    ? { data: { events: first, last_seq: 108, has_more: true } }
                    : {
                          data: {
                              events: second,
                              last_seq: 116,
                              has_more: false,
                          },
                      },
        });
        render(
            <I18nProvider initial="en">
                <ReplayHarness />
            </I18nProvider>,
        );
        fireEvent.click(screen.getByTestId("replay-load"));
        await waitFor(() =>
            expect(screen.getByTestId("replay-scrubber")).toBeTruthy(),
        );
        expect(api.calls.map((c) => c.query.get("after"))).toEqual([
            "0",
            "108",
        ]);
        expect(screen.getByTestId("replay-position").textContent).toBe(
            "Event 0 of 16",
        );
    });

    it("shows an error when the day cannot be loaded", async () => {
        installFakeApi({
            "GET /office/events": () => ({
                status: 500,
                error: { code: "boom", message: "x" },
            }),
        });
        render(
            <I18nProvider initial="en">
                <ReplayHarness />
            </I18nProvider>,
        );
        fireEvent.click(screen.getByTestId("replay-load"));
        await waitFor(() => expect(screen.getByRole("alert")).toBeTruthy());
    });
});
