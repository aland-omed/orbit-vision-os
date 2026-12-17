import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider, type Locale } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { EditorPage, VideographerPage } from "./ProductionDashboard";

const CAM = {
    id: "u-cam",
    name: "Dilshad",
    email: "cam@orbit.test",
    locale: "en",
    role: "videographer",
    permissions: ["production-dashboards", "upload-footage"],
};
const ED = { ...CAM, id: "u-ed", name: "Rebin", role: "editor" };
const NOBODY = { ...CAM, permissions: [] as string[] };
const SHOOT = "a0000000-0000-4000-8000-000000000001";
const EDIT = "a0000000-0000-4000-8000-000000000002";
const CLIENT = "c0000000-0000-4000-8000-000000000001";
const FOOTAGE = "f0000000-0000-4000-8000-000000000001";

const row = (
    id: string,
    kind: "shoot" | "edit",
    status: string,
    over: Record<string, unknown> = {},
) => ({
    id,
    client_id: CLIENT,
    client_name: "Zagros Coffee",
    kind,
    title: kind === "shoot" ? "Coffee reel shoot" : "Coffee reel edit",
    status,
    scheduled_on: "2026-11-10",
    due_on: null,
    effort_hours: kind === "shoot" ? 8 : 4,
    has_brief: true,
    ...over,
});
const assignment = (
    id: string,
    kind: "shoot" | "edit",
    status: string,
    assignee: string,
    over: Record<string, unknown> = {},
) => ({
    id,
    client_id: CLIENT,
    work_item_id: null,
    kind,
    title: kind === "shoot" ? "Coffee reel shoot" : "Coffee reel edit",
    assignee_user_id: assignee,
    source_assignment_id: kind === "edit" ? SHOOT : null,
    brief_artifact_id: "b1",
    effort_hours: kind === "shoot" ? 8 : 4,
    scheduled_on: "2026-11-10",
    due_on: null,
    status,
    proposed_on: null,
    blocker_note: null,
    shot_progress: {},
    ...over,
});
const brief = {
    script_artifact_id: "s0000000-0000-4000-8000-000000000001",
    shot_list: [
        { id: "s1", description: "Wide of the shop front", duration_s: 4 },
        { id: "s2", description: "Close-up of the pour" },
    ],
    storyboard: [{ frame: 1, description: "Open on the sign" }],
    mood_board: [{ note: "Warm morning light" }],
    lighting_notes: "Window light",
    camera_notes: "4K, 25 fps",
    location: "Garden Street",
    props: ["Cups"],
    schedule: { date: "2026-11-10", call_time: "08:00" },
    deliverables: [{ kind: "reel", format: "9:16", duration_s: 30 }],
    upload_target: "Orbit dashboard",
};
const footage = (over: Record<string, unknown> = {}) => ({
    id: FOOTAGE,
    assignment_id: SHOOT,
    original_name: "take1.mp4",
    mime: "video/mp4",
    byte_length: 1000,
    sha256: "a",
    status: "ingested",
    duration_ms: 2000,
    metadata: {
        tool: "ffprobe",
        video: { width: 320, height: 240, codec: "h264" },
    },
    scene_tags: [
        { label: "shop front", start_ms: 0, end_ms: 900, source: "person" },
    ],
    has_thumbnail: true,
    ingest_error: null,
    ...over,
});
const detail = (a: unknown, over: Record<string, unknown> = {}) => ({
    assignment: a,
    client_name: "Zagros Coffee",
    brief,
    messages: [],
    footage: [],
    revision_requests: [],
    editor: null,
    ...over,
});

const mount = (page: "cam" | "ed", url: string, locale: Locale = "en") =>
    render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <MemoryRouter initialEntries={[url]}>
                    {page === "cam" ? <VideographerPage /> : <EditorPage />}
                </MemoryRouter>
            </AuthProvider>
        </I18nProvider>,
    );
beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});
const me = (u: unknown) => ({ "GET /auth/me": () => ({ data: u }) });

describe("videographer dashboard", () => {
    it("lists only shoots, opens one with its brief, and says why submitting is not possible without footage", async () => {
        const api = installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: {
                    assignments: [
                        row(SHOOT, "shoot", "accepted"),
                        row(EDIT, "edit", "assigned"),
                    ],
                },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(assignment(SHOOT, "shoot", "accepted", "u-cam")),
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        expect(await screen.findAllByTestId("assignment-row")).toHaveLength(1);
        expect(await screen.findByTestId("brief")).toBeTruthy();
        expect(screen.getByTestId("brief").textContent).toContain(
            "Garden Street",
        );
        expect(screen.getAllByTestId("shot-check")).toHaveLength(2);
        // Submitting needs ingested footage: the control stays announced as unavailable and says why; a click sends nothing.
        const submit = screen.getByTestId("submit");
        expect(submit.getAttribute("aria-disabled")).toBe("true");
        expect(screen.getByTestId("submit-why").textContent).toContain(
            "ingested",
        );
        expect(submit.getAttribute("aria-describedby")).toBe(
            screen.getByTestId("submit-why").id,
        );
        fireEvent.click(submit);
        expect(api.calls.filter((c) => c.method === "POST")).toHaveLength(0);
        expect(screen.getByTestId("footage-empty")).toBeTruthy();
    });

    it("accepts, marks a shot and proposes a date through the API with idempotency keys", async () => {
        let status = "assigned";
        const api = installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", status)] },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(assignment(SHOOT, "shoot", status, "u-cam")),
            }),
            [`POST /production/assignments/${SHOOT}/accept`]: () => {
                status = "accepted";
                return {
                    data: {
                        assignment: assignment(
                            SHOOT,
                            "shoot",
                            "accepted",
                            "u-cam",
                        ),
                    },
                };
            },
            [`PUT /production/assignments/${SHOOT}/shots/s1`]: () => ({
                data: {
                    assignment: assignment(
                        SHOOT,
                        "shoot",
                        "in_progress",
                        "u-cam",
                        { shot_progress: { s1: true } },
                    ),
                },
            }),
            [`POST /production/assignments/${SHOOT}/propose-date`]: () => ({
                data: {
                    assignment: assignment(
                        SHOOT,
                        "shoot",
                        "date_proposed",
                        "u-cam",
                        { proposed_on: "2026-11-12" },
                    ),
                },
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        // Before accepting, shots cannot be marked and the page says so.
        expect(
            (await screen.findAllByTestId("shot-check"))[0]!.getAttribute(
                "aria-disabled",
            ),
        ).toBe("true");
        expect(screen.getByTestId("shots-why").textContent).toContain(
            "accepted",
        );
        fireEvent.click(await screen.findByTestId("accept"));
        await waitFor(() =>
            expect(
                screen
                    .getByTestId("assignment-status")
                    .getAttribute("data-status"),
            ).toBe("accepted"),
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/accept"))!.headers[
                "idempotency-key"
            ],
        ).toBeTruthy();
        await waitFor(() =>
            expect(screen.queryByTestId("shots-why")).toBeNull(),
        );
        fireEvent.click(screen.getAllByTestId("shot-check")[0]!);
        await waitFor(() =>
            expect(
                api.calls.some(
                    (c) => c.method === "PUT" && c.path.endsWith("/shots/s1"),
                ),
            ).toBe(true),
        );
        expect(api.calls.find((c) => c.method === "PUT")!.body).toEqual({
            done: true,
        });
        fireEvent.click(screen.getByTestId("propose-open"));
        fireEvent.change(screen.getByTestId("propose-date"), {
            target: { value: "2026-11-12" },
        });
        fireEvent.click(screen.getByTestId("propose-send"));
        await waitFor(() =>
            expect(
                api.calls.some((c) => c.path.endsWith("/propose-date")),
            ).toBe(true),
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/propose-date"))!.body,
        ).toEqual({ proposed_on: "2026-11-12" });
    });

    it("shows ingested metadata as measured, and a failed ingestion with its reason", async () => {
        installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "in_progress")] },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(
                    assignment(SHOOT, "shoot", "in_progress", "u-cam"),
                    {
                        footage: [
                            footage(),
                            footage({
                                id: "f0000000-0000-4000-8000-000000000002",
                                original_name: "bad.mov",
                                status: "ingest_failed",
                                duration_ms: null,
                                metadata: {},
                                scene_tags: [],
                                has_thumbnail: false,
                                ingest_error: "moov atom not found",
                            }),
                        ],
                    },
                ),
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        const items = await screen.findAllByTestId("footage-item");
        expect(items).toHaveLength(2);
        expect(within(items[0]!).getByTestId("footage-meta").textContent).toBe(
            "2 s · 320×240 · h264",
        );
        expect(within(items[0]!).getByText("shop front")).toBeTruthy();
        expect(
            within(items[1]!).getByTestId("footage-meta").textContent,
        ).toContain("moov atom not found");
        // With ingested footage the submit control is live.
        expect(screen.getByTestId("submit").getAttribute("aria-disabled")).toBe(
            "false",
        );
    });

    it("uploads a file with a key that follows the file", async () => {
        const api = installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "accepted")] },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(assignment(SHOOT, "shoot", "accepted", "u-cam")),
            }),
            [`POST /production/assignments/${SHOOT}/footage`]: () => ({
                status: 201,
                data: { footage: footage() },
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        const input = await screen.findByTestId<HTMLInputElement>(
            "footage-input",
        );
        const file = new File(["abc"], "take1.mp4", {
            type: "video/mp4",
            lastModified: 1000,
        });
        fireEvent.change(input, { target: { files: [file] } });
        await waitFor(() =>
            expect(api.calls.some((c) => c.path.endsWith("/footage"))).toBe(
                true,
            ),
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/footage"))!.headers[
                "idempotency-key"
            ],
        ).toBe(`footage:${SHOOT}:take1.mp4:3:1000`);
    });

    it("reports a blocker and shows the conversation", async () => {
        const api = installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "accepted")] },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(assignment(SHOOT, "shoot", "accepted", "u-cam"), {
                    messages: [
                        {
                            id: "m1",
                            author_user_id: "u-p",
                            author_role: "producer",
                            kind: "answer",
                            body: "The pour clip is 2 s.",
                            grounded_on: [FOOTAGE],
                            created_at: "2026-11-03T10:00:00.000000Z",
                        },
                    ],
                }),
            }),
            [`POST /production/assignments/${SHOOT}/messages`]: () => ({
                data: {
                    assignment: assignment(SHOOT, "shoot", "blocked", "u-cam"),
                },
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        expect((await screen.findByTestId("conv-list")).textContent).toContain(
            "The pour clip is 2 s.",
        );
        fireEvent.click(screen.getByTestId("kind-blocker"));
        fireEvent.change(screen.getByTestId("conv-body"), {
            target: { value: "Shop closed that day" },
        });
        fireEvent.click(screen.getByTestId("conv-send"));
        await waitFor(() =>
            expect(api.calls.some((c) => c.path.endsWith("/messages"))).toBe(
                true,
            ),
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/messages"))!.body,
        ).toEqual({ kind: "blocker", body: "Shop closed that day" });
    });

    it("has honest empty states: nothing assigned, nothing chosen, no access, a failed load", async () => {
        installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(EDIT, "edit", "assigned")] },
            }),
        });
        const first = mount("cam", "/videographer");
        expect(
            await screen.findByText("No shoots are assigned to you"),
        ).toBeTruthy();
        first.unmount();
        installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "assigned")] },
            }),
        });
        const second = mount("cam", "/videographer");
        expect(await screen.findByText("Choose an assignment")).toBeTruthy();
        second.unmount();
        installFakeApi({ ...me(NOBODY) });
        const third = mount("cam", "/videographer");
        expect(
            await screen.findByText(
                "Your account has no production dashboard.",
            ),
        ).toBeTruthy();
        third.unmount();
        installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                status: 500,
                error: { code: "boom", message: "Database down" },
            }),
        });
        mount("cam", "/videographer");
        expect(
            await screen.findByText("The assignments could not be loaded."),
        ).toBeTruthy();
    });

    it("tells staff they are only viewing, and lets them confirm a proposed date", async () => {
        const staff = {
            ...OWNER,
            permissions: ["view-office", "production-dashboards"],
        };
        const api = installFakeApi({
            ...me(staff),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "date_proposed")] },
            }),
            [`GET /production/assignments/${SHOOT}`]: () => ({
                data: detail(
                    assignment(SHOOT, "shoot", "date_proposed", "u-cam", {
                        proposed_on: "2026-11-12",
                    }),
                ),
            }),
            [`POST /production/assignments/${SHOOT}/confirm-date`]: () => ({
                status: 422,
                error: {
                    code: "capacity_refused",
                    message: "Dilshad has 0 free hours that week.",
                },
            }),
        });
        mount("cam", `/videographer?a=${SHOOT}`);
        expect((await screen.findByTestId("not-yours")).textContent).toContain(
            "You are viewing",
        );
        expect(screen.queryByTestId("accept")).toBeNull();
        fireEvent.click(await screen.findByTestId("confirm-date-send"));
        expect((await screen.findByTestId("action-error")).textContent).toBe(
            "Dilshad has 0 free hours that week.",
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/confirm-date"))!.body,
        ).toEqual({ scheduled_on: "2026-11-12" });
    });

    it("renders in Arabic with right-to-left direction and the Arabic status names", async () => {
        installFakeApi({
            ...me(CAM),
            "GET /production/assignments": () => ({
                data: { assignments: [row(SHOOT, "shoot", "blocked")] },
            }),
        });
        mount("cam", "/videographer", "ar");
        expect((await screen.findByTestId("row-status")).textContent).toBe("معطّلة");
        expect(document.documentElement.dir).toBe("rtl");
    });
});

describe("editor dashboard", () => {
    const editor = (
        workspace: Record<string, unknown> = {},
        over: Record<string, unknown> = {},
    ) => ({
        source_footage: [footage()],
        workspace,
        brand_assets: {
            brand_kit_id: "k1",
            colors: { primary: "#112233" },
            typography: { heading: "Vazirmatn" },
            logo_asset_ids: [],
            tone: "warm",
        },
        output_specs: [{ kind: "reel", format: "9:16", duration_s: 30 }],
        ...over,
    });
    const editDetail = (
        status: string,
        workspace: Record<string, unknown> = {},
        extra: Record<string, unknown> = {},
    ) =>
        detail(assignment(EDIT, "edit", status, "u-ed"), {
            editor: editor(workspace),
            ...extra,
        });
    const list = {
        "GET /production/assignments": () => ({
            data: {
                assignments: [
                    row(SHOOT, "shoot", "accepted"),
                    row(EDIT, "edit", "in_progress"),
                ],
            },
        }),
    };

    it("shows source footage with metadata, output specs and brand assets", async () => {
        installFakeApi({
            ...me(ED),
            ...list,
            [`GET /production/assignments/${EDIT}`]: () => ({
                data: editDetail("in_progress"),
            }),
        });
        mount("ed", `/editor?a=${EDIT}`);
        expect(await screen.findAllByTestId("assignment-row")).toHaveLength(1);
        expect(
            (await screen.findByTestId("source-list")).textContent,
        ).toContain("320×240");
        expect(screen.getByTestId("specs").textContent).toContain("9:16");
        expect(screen.getByTestId("brand").textContent).toContain("#112233");
        expect(screen.getByTestId("sequence-empty")).toBeTruthy();
        // Subtitles carry their language and direction so Kurdish and Arabic text is shaped and aligned correctly.
        expect(screen.getByTestId("subs-ckb").getAttribute("dir")).toBe("rtl");
        expect(screen.getByTestId("subs-ckb").getAttribute("lang")).toBe("ckb");
        expect(screen.getByTestId("subs-en").getAttribute("dir")).toBe("ltr");
        expect(screen.getByTestId("submit-why").textContent).toContain(
            "sequence",
        );
    });

    it("builds a sequence, writes subtitles per language and saves the workspace in milliseconds", async () => {
        const api = installFakeApi({
            ...me(ED),
            ...list,
            [`GET /production/assignments/${EDIT}`]: () => ({
                data: editDetail("in_progress"),
            }),
            [`PUT /production/assignments/${EDIT}/workspace`]: () => ({
                data: {
                    assignment: assignment(EDIT, "edit", "in_progress", "u-ed"),
                },
            }),
        });
        mount("ed", `/editor?a=${EDIT}`);
        fireEvent.click(await screen.findByTestId("sequence-add"));
        fireEvent.change(screen.getByTestId("seq-in"), {
            target: { value: "0.5" },
        });
        fireEvent.change(screen.getByTestId("seq-out"), {
            target: { value: "1.5" },
        });
        fireEvent.change(screen.getByTestId("subs-ckb"), {
            target: { value: "سڵاو" },
        });
        fireEvent.change(screen.getByTestId("music"), {
            target: { value: "Warm oud" },
        });
        fireEvent.click(screen.getByTestId("workspace-save"));
        await waitFor(() =>
            expect(api.calls.some((c) => c.method === "PUT")).toBe(true),
        );
        expect(api.calls.find((c) => c.method === "PUT")!.body).toEqual({
            outline: [],
            sequence: [{ footage_id: FOOTAGE, in_ms: 500, out_ms: 1500 }],
            subtitles: { en: "", ckb: "سڵاو", ar: "" },
            music_direction: "Warm oud",
        });
    });

    it("refuses a clip that ends before it starts, without calling the API", async () => {
        const api = installFakeApi({
            ...me(ED),
            ...list,
            [`GET /production/assignments/${EDIT}`]: () => ({
                data: editDetail("in_progress"),
            }),
        });
        mount("ed", `/editor?a=${EDIT}`);
        fireEvent.click(await screen.findByTestId("sequence-add"));
        fireEvent.change(screen.getByTestId("seq-in"), {
            target: { value: "2" },
        });
        fireEvent.change(screen.getByTestId("seq-out"), {
            target: { value: "1" },
        });
        fireEvent.click(screen.getByTestId("workspace-save"));
        expect(
            (await screen.findByTestId("workspace-problem")).textContent,
        ).toContain("after its start");
        expect(api.calls.some((c) => c.method === "PUT")).toBe(false);
    });

    it("submits the cut once a sequence is stored and sends a revision request with the scene", async () => {
        let submitted = false;
        const api = installFakeApi({
            ...me(ED),
            ...list,
            [`GET /production/assignments/${EDIT}`]: () => ({
                data: editDetail(
                    submitted ? "submitted" : "in_progress",
                    {
                        sequence: [
                            { footage_id: FOOTAGE, in_ms: 0, out_ms: 1000 },
                        ],
                    },
                    {
                        revision_requests: [
                            {
                                id: "r1",
                                scene_ref: "scene-2",
                                message: "Shorter pour",
                                status: "routed",
                                run_id: "r",
                            },
                        ],
                    },
                ),
            }),
            [`POST /production/assignments/${EDIT}/submit`]: () => {
                submitted = true;
                return {
                    data: {
                        assignment: assignment(
                            EDIT,
                            "edit",
                            "submitted",
                            "u-ed",
                        ),
                    },
                };
            },
            [`POST /production/assignments/${EDIT}/revision-requests`]: () => ({
                status: 201,
                data: {
                    revision_request: {
                        id: "r2",
                        scene_ref: "scene-3",
                        message: "x",
                        status: "open",
                        run_id: null,
                    },
                },
            }),
        });
        mount("ed", `/editor?a=${EDIT}`);
        expect((await screen.findByTestId("rev-list")).textContent).toContain(
            "Shorter pour",
        );
        fireEvent.change(screen.getByTestId("rev-scene"), {
            target: { value: "scene-3" },
        });
        fireEvent.change(screen.getByTestId("rev-message"), {
            target: { value: "Cut the intro" },
        });
        fireEvent.click(screen.getByTestId("rev-send"));
        await waitFor(() =>
            expect(
                api.calls.some((c) => c.path.endsWith("/revision-requests")),
            ).toBe(true),
        );
        expect(
            api.calls.find((c) => c.path.endsWith("/revision-requests"))!.body,
        ).toEqual({
            subject_artifact_id: brief.script_artifact_id,
            scene_ref: "scene-3",
            message: "Cut the intro",
        });
        expect(screen.getByTestId("submit").getAttribute("aria-disabled")).toBe(
            "false",
        );
        fireEvent.click(screen.getByTestId("submit"));
        await waitFor(() =>
            expect(
                screen
                    .getByTestId("assignment-status")
                    .getAttribute("data-status"),
            ).toBe("submitted"),
        );
        expect(screen.getByTestId("closed-note")).toBeTruthy();
        expect(screen.queryByTestId("workspace-save")).toBeNull();
        expect(screen.getByTestId("workspace-why")).toBeTruthy();
    });

    it("says there is no source footage when the shoot has none, and has an empty list for no edits", async () => {
        installFakeApi({
            ...me(ED),
            ...list,
            [`GET /production/assignments/${EDIT}`]: () => ({
                data: detail(assignment(EDIT, "edit", "in_progress", "u-ed"), {
                    editor: editor(
                        {},
                        {
                            source_footage: [],
                            brand_assets: null,
                            output_specs: [],
                        },
                    ),
                }),
            }),
        });
        const view = mount("ed", `/editor?a=${EDIT}`);
        expect(
            (await screen.findByTestId("source-empty")).textContent,
        ).toContain("no ingested footage");
        expect(screen.getByTestId("sequence-why")).toBeTruthy();
        expect(screen.getByTestId("brand-empty")).toBeTruthy();
        expect(screen.getByTestId("specs-empty")).toBeTruthy();
        view.unmount();
        installFakeApi({
            ...me(ED),
            "GET /production/assignments": () => ({
                data: { assignments: [] },
            }),
        });
        mount("ed", "/editor");
        expect(
            await screen.findByText("No edits are assigned to you"),
        ).toBeTruthy();
    });
});
