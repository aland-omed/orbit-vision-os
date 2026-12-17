import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider, type Locale } from "../i18n/i18n";
import { installFakeApi, OWNER, PRODUCER } from "../test/fakeApi";
import { TemplateRegistry } from "./TemplateRegistry";

const APPROVER = { ...OWNER, permissions: [...OWNER.permissions, "approve-creative"] };
const mount = (locale: Locale = "en") =>
    render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <MemoryRouter>
                    <TemplateRegistry />
                </MemoryRouter>
            </AuthProvider>
        </I18nProvider>,
    );
const uuid = (n: number) => `e0000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
const BASE = "a".repeat(40);
const HEAD = "b".repeat(40);
const summary = (n: number, over: Record<string, unknown> = {}) => ({
    id: uuid(n), kind: "build", status: "needs_review", template_key: `acme_feed_v${n}`, template_kind: "feed_post", client_id: uuid(99), template_id: null,
    base_commit: BASE, head_commit: HEAD, branch: `task/${uuid(n)}`, review_reason: "golden_review", failure_code: null, failure_detail: null, test_mode: false,
    files_changed: ["templates/acme_feed_v1/template.css"], model: "codex-test",
    usage: { input_tokens: 1200, cached_input_tokens: 200, cache_write_input_tokens: 0, output_tokens: 500, reasoning_output_tokens: 50 },
    accounting_status: "unknown", usd_estimate: null, before_status: null, after_status: "fail", merged_version_id: null,
    created_at: "2026-11-03T10:00:00.000000Z", started_at: "2026-11-03T10:00:01.000000Z", finished_at: "2026-11-03T10:03:00.000000Z", ...over,
});
const res = (locale: string, over: Record<string, unknown> = {}) => ({ locale, size: "1080x1080", status: "fail", failures: ["no golden stored for this fixture"], warnings: [], golden_status: "missing", image: true, ...over });
const side = (commit: string, status: string, results: unknown[]) => ({ commit, status, passed: status === "pass" ? results.length : 0, total: results.length, error: null, results });
const detail = (n: number, over: Record<string, unknown> = {}) => ({
    task: {
        ...summary(n), spec: {}, diff_truncated: false,
        diff: "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1 @@\n-p { margin-left: 8px; }\n+p { margin-inline-start: 8px; }\n",
        output: { template_version_notes: "Logical properties.", risks: ["Check the Arabic headline"], files_changed: [] },
        before: side(BASE, "pass", [res("ckb", { status: "pass", failures: [], golden_status: "pass" })]),
        after: side(HEAD, "fail", [res("ckb"), res("ar"), res("en")]),
        events: [{ seq: 1, type: "codex.task.started", summary: "started", occurred_at: "2026-11-03T10:00:01.000000Z" }],
        ...over,
    },
});
const list = (tasks: unknown[], worker: Record<string, unknown> = { state: "live", reason: null, model: "codex-test" }) => ({ data: { tasks, worker } });
const open = async () => {
    fireEvent.click(await screen.findByRole("tab", { name: "Codex tasks" }));
};

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});

describe("Template Studio tasks", () => {
    it("has an honest empty queue that says how tasks are created and simulates nothing", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: APPROVER }), "GET /templates": () => ({ data: { templates: [] } }), "GET /template-tasks": () => list([]) });
        mount();
        await open();
        expect(await screen.findByText("No Codex task has been created yet")).toBeTruthy();
        expect(screen.getByText(/POST \/api\/v1\/template-tasks/)).toBeTruthy();
        expect(screen.queryByTestId("task-item")).toBeNull();
    });

    it("labels the worker's test mode and a failed task as not run, with no diff and no merge", async () => {
        const failed = summary(1, { status: "failed", failure_code: "not_configured", failure_detail: "labelled test mode", test_mode: true, files_changed: [], head_commit: null, usage: null, review_reason: null, after_status: null });
        installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([failed], { state: "test_mode", reason: "no_codex_key", model: null }),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: { task: { ...failed, spec: {}, diff: null, diff_truncated: false, output: null, before: null, after: null, events: [] } } }),
        });
        mount();
        await open();
        expect((await screen.findByTestId("worker-state")).getAttribute("data-state")).toBe("test_mode");
        expect(screen.getByTestId("worker-state").textContent).toContain("No CODEX_API_KEY is set");
        const failure = await screen.findByTestId("task-failure");
        expect(failure.textContent).toContain("Not run (test mode)");
        expect(failure.textContent).toContain("No diff exists and no template version was created");
        expect(screen.queryByTestId("task-diff")).toBeNull();
        expect(screen.queryByTestId("merge-button")).toBeNull();
        expect(screen.getByTestId("task-usage").textContent).toContain("No usage was reported");
        expect(screen.getByTestId("task-item").textContent).toContain("Labelled test mode: nothing ran");
    });

    it("shows the queue, the diff, usage, before and after renders, and tells unknown cost from no cost", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1), summary(2, { status: "running", head_commit: null, usage: null, files_changed: [], review_reason: null, after_status: null })]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1).task ? detail(1) : detail(1) }),
        });
        mount();
        await open();
        const items = await screen.findAllByTestId("task-item");
        expect(items).toHaveLength(2);
        expect(within(items[0]!).getByTestId("task-status").textContent).toBe("Needs your review");
        expect(within(items[1]!).getByTestId("task-status").textContent).toBe("Running");

        const diff = await screen.findByTestId("task-diff");
        const lines = Array.from(diff.querySelectorAll("[data-line]"));
        expect(lines.filter((l) => l.getAttribute("data-line") === "add").map((l) => l.textContent)).toEqual(["+p { margin-inline-start: 8px; }"]);
        expect(lines.filter((l) => l.getAttribute("data-line") === "del").map((l) => l.textContent)).toEqual(["-p { margin-left: 8px; }"]);
        expect(within(diff).getByTestId("task-files").textContent).toContain("templates/acme_feed_v1/template.css");
        expect(screen.getByTestId("task-usage").textContent).toContain("1,200 input tokens (200 cached), 500 output tokens");
        expect(screen.getByTestId("task-cost").getAttribute("data-accounting")).toBe("unknown");
        expect(screen.getByTestId("task-cost").textContent).toContain("Cost unknown");
        expect(screen.getByTestId("task-review-reason").getAttribute("data-reason")).toBe("golden_review");
        expect(screen.getByTestId("task-notes").textContent).toContain("Check the Arabic headline");

        const before = screen.getByTestId("render-before");
        const after = screen.getByTestId("render-after");
        expect(before.querySelector("img")?.getAttribute("src")).toBe(`/api/v1/template-tasks/${uuid(1)}/fixtures/before/ckb/1080x1080/image`);
        expect(after.querySelector("img")?.getAttribute("src")).toBe(`/api/v1/template-tasks/${uuid(1)}/fixtures/after/ckb/1080x1080/image`);
        expect(within(after).getByTestId("golden-after").getAttribute("data-status")).toBe("missing");
        fireEvent.click(screen.getByRole("tab", { name: "Arabic" }));
        expect(screen.getByTestId("render-before").textContent).toContain("No render image is stored");
    });

    it("says there is no before render for a new template", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1)]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1, { before: null }) }),
        });
        mount();
        await open();
        expect((await screen.findByTestId("render-before")).textContent).toContain("did not exist at the base commit");
    });

    it("merges only after the owner confirms the goldens, sends one key, and shows the merged state", async () => {
        let merged = false;
        const { calls } = installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1, merged ? { status: "merged", merged_version_id: uuid(50), review_reason: null } : {})]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1, merged ? { status: "merged", merged_version_id: uuid(50), review_reason: null } : {}) }),
            [`POST /template-tasks/${uuid(1)}/merge`]: () => {
                merged = true;
                return { data: { task: summary(1, { status: "merged", merged_version_id: uuid(50) }) } };
            },
        });
        mount();
        await open();
        const button = await screen.findByTestId<HTMLButtonElement>("merge-button");
        expect(button.disabled).toBe(true);
        fireEvent.click(screen.getByTestId("accept-goldens"));
        expect(button.disabled).toBe(false);
        fireEvent.click(button);
        expect((await screen.findByTestId("task-merged")).textContent).toContain("Template version e0000000 was created");
        const post = calls.find((c) => c.method === "POST")!;
        expect(post.body).toEqual({ accept_goldens: true });
        expect(post.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        expect(screen.queryByTestId("merge-button")).toBeNull();
    });

    it("shows the localized reason when the merge is refused, and leaves the task open", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1, { review_reason: null, status: "succeeded" })]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1, { review_reason: null, status: "succeeded" }) }),
            [`POST /template-tasks/${uuid(1)}/merge`]: () => ({ status: 409, error: { code: "stale_base", message: "main moved" } }),
        });
        mount();
        await open();
        fireEvent.click(await screen.findByTestId("merge-button"));
        expect((await screen.findByTestId("decision-message")).textContent).toContain("Create a new task");
        expect(screen.getByTestId("merge-button")).toBeTruthy();
    });

    it("rejects with a reason", async () => {
        const { calls } = installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1)]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1) }),
            [`POST /template-tasks/${uuid(1)}/reject`]: () => ({ data: { task: summary(1, { status: "rejected" }) } }),
        });
        mount();
        await open();
        fireEvent.change(await screen.findByLabelText("Reason for rejecting (optional)"), { target: { value: "Wrong look" } });
        fireEvent.click(screen.getByTestId("reject-button"));
        await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
        expect(calls.find((c) => c.method === "POST")!.body).toEqual({ reason: "Wrong look" });
    });

    it("explains why merging is unavailable instead of hiding it, for a user without approval rights", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: PRODUCER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1)]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1) }),
        });
        mount();
        await open();
        expect((await screen.findByTestId("merge-unavailable")).textContent).toContain("you need permission to approve creative work");
        expect((screen.getByTestId<HTMLButtonElement>("merge-button")).disabled).toBe(true);
        expect((screen.getByTestId<HTMLButtonElement>("reject-button")).disabled).toBe(true);
    });

    it("blocks merging a branch whose fixtures fail for more than goldens", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: APPROVER }),
            "GET /templates": () => ({ data: { templates: [] } }),
            "GET /template-tasks": () => list([summary(1, { review_reason: "fixtures_failing" })]),
            [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1, { review_reason: "fixtures_failing" }) }),
        });
        mount();
        await open();
        expect((await screen.findByTestId("merge-unavailable")).textContent).toContain("fixtures fail for reasons other than goldens");
        expect((screen.getByTestId<HTMLButtonElement>("merge-button")).disabled).toBe(true);
    });

    it("renders in Sorani and Arabic with right-to-left layout and commits kept left-to-right", async () => {
        for (const locale of ["ckb", "ar"] as const) {
            installFakeApi({
                "GET /auth/me": () => ({ data: APPROVER }),
                "GET /templates": () => ({ data: { templates: [] } }),
                "GET /template-tasks": () => list([summary(1)]),
                [`GET /template-tasks/${uuid(1)}`]: () => ({ data: detail(1) }),
            });
            const view = mount(locale);
            expect(document.documentElement.dir).toBe("rtl");
            fireEvent.click(await screen.findByRole("tab", { name: locale === "ar" ? "مهام Codex" : "ئەرکەکانی Codex" }));
            const item = await screen.findByTestId("task-item");
            expect(item.textContent).toContain(locale === "ar" ? "تحتاج مراجعتك" : "پێویستی بە پێداچوونەوەی تۆ هەیە");
            expect((await screen.findByTestId("task-diff")).querySelector("pre")?.getAttribute("dir")).toBe("ltr");
            expect(screen.getByTestId("task-files").getAttribute("dir")).toBe("ltr");
            view.unmount();
        }
    });
});
