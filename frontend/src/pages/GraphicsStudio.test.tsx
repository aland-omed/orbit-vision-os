import { render, screen, fireEvent, within, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER, PRODUCER } from "../test/fakeApi";
import { GraphicsStudio } from "./GraphicsStudio";

const mount = () => render(<I18nProvider><AuthProvider><MemoryRouter><GraphicsStudio /></MemoryRouter></AuthProvider></I18nProvider>);
const uuid = (n: number) => `d0000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
const base = { "GET /auth/me": () => ({ data: { ...OWNER, permissions: [...OWNER.permissions, "approve-creative"] } }) };
const SHA = "a".repeat(64);
const render_ = (n: number, locale: string, over: Record<string, unknown> = {}) => ({
    job_id: uuid(100 + n), mode: "compose", locale, status: "succeeded", template_commit: "a".repeat(40),
    outputs: [{ size: "1080x1080@2", asset_id: uuid(200 + n), width_px: 2160, height_px: 2160, sha256: SHA }, { size: "1080x1350@2", asset_id: uuid(210 + n), width_px: 2160, height_px: 2700, sha256: SHA }],
    warnings: [], a11y_text: [], assets_bound: [], error_code: null, error: null, created_at: "2026-11-03T10:00:00.000000Z", ...over,
});
const spec = (over: Record<string, unknown> = {}) => ({
    artifact_id: uuid(10), design_spec_id: uuid(11), title: "Lunch post", version: 2, versions: 2, status: "pending_approval", template_key: "feed_post_v1", template_commit: "a".repeat(40),
    brief: "Feed post for the lunch offer", locales: ["ckb", "en"], sizes: [{ w: 1080, h: 1080 }, { w: 1080, h: 1350 }],
    slots: { ckb: { headline: "نانی نیوەڕۆ" }, en: { headline: "Lunch is served" } }, assets: { logo: null, product: uuid(30) },
    imagery: { candidates: [{ asset_id: uuid(30), width: 1024, height: 1024, status: "review_pending", kind: "generated_image", provenance: "x" }, { asset_id: uuid(31), width: 1024, height: 1024, status: "approved", kind: "image", provenance: "upload" }], chosen_asset_id: uuid(30), notes: "warm light" },
    created_at: "2026-11-03T10:00:00.000000Z", renders: [render_(1, "ckb", { warnings: ["slot body overflows its box"] }), render_(2, "en")], ...over,
});
const graphic = (over: Record<string, unknown> = {}) => ({
    run_id: uuid(2), client_id: uuid(1), client_name: "Rojhalat Kitchen", definition_key: "graphic", run_status: "awaiting_approval", brief: "Feed post for the lunch offer",
    specs: [spec()], graphic: { artifact_id: uuid(40), kind: "graphic", title: "Lunch", status: "pending_approval", version: 1, design_spec_artifact_ids: [uuid(10)], caption: null },
    revision_rounds_limit: 2, revisions: [{ approval_id: uuid(50), round: 0, status: "revise_requested", reason_code: "wrong_angle", decision_note: "Warmer please", created_at: "2026-11-03T10:00:00.000000Z", decided_at: "2026-11-03T10:30:00.000000Z" }, { approval_id: uuid(51), round: 1, status: "pending", reason_code: null, decision_note: null, created_at: "2026-11-03T11:00:00.000000Z", decided_at: null }],
    exports: [], ...over,
});
const specs = [{ key: "instagram_feed", label: "Instagram feed", sizes: ["1080x1080", "1080x1350"], format: "png" }, { key: "instagram_story", label: "Instagram story and reel", sizes: ["1080x1920"], format: "png" }];
const list = (g: unknown[]) => ({ "GET /studio/graphics": () => ({ data: { graphics: g, platform_specs: specs } }) });
beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });

describe("Graphics studio", () => {
    it("shows the brief, imagery candidates with honest labels, and a composition per locale and size", async () => {
        installFakeApi({ ...base, ...list([graphic()]) });
        mount();

        expect((await screen.findByTestId("graphic-brief")).textContent).toBe("Feed post for the lunch offer");
        const cands = screen.getAllByTestId("imagery-candidate");
        expect(cands).toHaveLength(2);
        expect(cands[0]!.textContent).toContain("Generated, not reviewed");
        expect(cands[0]!.textContent).toContain("Chosen");
        expect(cands[0]!.getAttribute("data-chosen")).toBe("true");
        expect(cands[1]!.textContent).toContain("Approved asset");
        expect(within(cands[0]!).getByRole("img").getAttribute("src")).toBe(`/api/v1/studio/assets/${uuid(30)}/image`);

        // Kurdish first, first size: the stored composition, with its own warnings and the text in the right direction.
        const comp = screen.getByTestId("composition");
        expect([comp.getAttribute("data-locale"), comp.getAttribute("data-size")]).toEqual(["ckb", "1080x1080"]);
        expect(within(comp).getByRole("img").getAttribute("src")).toBe(`/api/v1/studio/assets/${uuid(201)}/image`);
        expect(within(screen.getByTestId("render-warnings")).getByText("slot body overflows its box")).toBeTruthy();
        const headline = within(screen.getByTestId("slot-text")).getByText("نانی نیوەڕۆ");
        expect([headline.getAttribute("lang"), headline.getAttribute("dir")]).toEqual(["ckb", "rtl"]);

        fireEvent.click(screen.getByRole("tab", { name: "1080x1350" }));
        expect(within(screen.getByTestId("composition")).getByRole("img").getAttribute("src")).toBe(`/api/v1/studio/assets/${uuid(211)}/image`);
        fireEvent.click(screen.getByRole("tab", { name: "English" }));
        expect(screen.getByTestId("composition").getAttribute("data-locale")).toBe("en");
        expect(within(screen.getByTestId("render-warnings")).getByText("The render service reported no warnings.")).toBeTruthy();
        expect(within(screen.getByTestId("slot-text")).getByText("Lunch is served").getAttribute("dir")).toBe("ltr");
    });

    it("says plainly when there is no imagery or nothing was composed, and shows a failed composition", async () => {
        installFakeApi({ ...base, ...list([graphic({ specs: [spec({ imagery: { candidates: [], chosen_asset_id: null, notes: null }, renders: [render_(1, "ckb", { status: "failed", outputs: [], error_code: "integrity_failed", error: "text differs" })] })] })]) });
        mount();

        expect((await screen.findByTestId("imagery-empty")).textContent).toContain("No imagery candidates were recorded");
        expect(screen.getByTestId("composition-none").textContent).toContain("Nothing has been composed");
        expect(within(screen.getByTestId("render-failures")).getByRole("alert").textContent).toContain("integrity_failed");
        expect(screen.queryByTestId("composition")).toBeNull();
    });

    it("lists revision rounds with reasons, and says when the limit hands the work to a person", async () => {
        installFakeApi({ ...base, ...list([graphic({ revisions: [
            { approval_id: uuid(50), round: 0, status: "revise_requested", reason_code: "wrong_angle", decision_note: "Warmer please", created_at: null, decided_at: null },
            { approval_id: uuid(51), round: 1, status: "revise_requested", reason_code: "tone", decision_note: null, created_at: null, decided_at: null },
        ] })]) });
        mount();

        expect((await screen.findByTestId("rounds-used")).textContent).toBe("2 of 2 rounds of model work used");
        const rows = within(screen.getByTestId("rounds")).getAllByRole("listitem");
        expect(rows[0]!.textContent).toContain("Round 1: revision requested");
        expect(rows[0]!.textContent).toContain("Warmer please");
        expect(screen.getByRole("status").textContent).toContain("a person decides");
    });

    it("explains why exports are not available until the graphic is approved, and keeps the button disabled", async () => {
        installFakeApi({ ...base, ...list([graphic()]) });
        mount();
        const btn = await screen.findByTestId<HTMLButtonElement>("export-create");
        expect(btn.disabled).toBe(true);
        expect(screen.getByTestId("export-why").textContent).toContain("is waiting for approval");
        expect(btn.getAttribute("aria-describedby")).toBe("export-why");
        expect(screen.getByTestId("exports-none")).toBeTruthy();
    });

    it("creates an export set from an approved graphic and lists its downloads and what was not composed", async () => {
        let created = false;
        const item = (n: number, size: string) => ({ design_spec_artifact_id: uuid(10), slide: null, locale: "ckb", size, format: "png", asset_id: uuid(300 + n), sha256: SHA, width_px: 2160, height_px: size === "1080x1080" ? 2160 : 2700, filename: `rojhalat-kitchen_feed_post_v1_ckb_${size}.png` });
        const set = { id: uuid(60), artifact_id: uuid(40), platform_spec: "instagram_feed", label: "Instagram feed", items: [item(1, "1080x1080"), item(2, "1080x1350")], missing: [{ design_spec_artifact_id: uuid(10), locale: "ar", size: "1080x1350", reason: "size_not_composed" }], created_at: "2026-11-03T12:00:00.000000Z" };
        const api = installFakeApi({
            ...base,
            "GET /studio/graphics": () => ({ data: { graphics: [graphic({ graphic: { artifact_id: uuid(40), kind: "graphic", title: "Lunch", status: "approved", version: 1, design_spec_artifact_ids: [uuid(10)], caption: null }, exports: created ? [set] : [] })], platform_specs: specs } }),
            "POST /export-sets": () => { created = true; return { status: 201, data: set }; },
        });
        mount();
        const btn = await screen.findByTestId<HTMLButtonElement>("export-create");
        expect(btn.disabled).toBe(false);
        fireEvent.change(screen.getByLabelText("Platform spec"), { target: { value: "instagram_feed" } });
        fireEvent.click(btn);

        const files = await screen.findAllByTestId("export-file");
        expect(files).toHaveLength(2);
        const post = api.calls.find((c) => c.method === "POST")!;
        expect(post.body).toEqual({ artifact_id: uuid(40), platform_spec: "instagram_feed" });
        expect(post.headers["Idempotency-Key"] ?? post.headers["idempotency-key"]).toBeTruthy();
        const dl = within(files[0]!).getByRole("link");
        expect(dl.getAttribute("href")).toBe(`/api/v1/export-sets/${uuid(60)}/items/0`);
        expect(dl.getAttribute("download")).toBe("rojhalat-kitchen_feed_post_v1_ckb_1080x1080.png");
        expect(files[0]!.textContent).toContain("PNG · 2160 by 2160 px");
        expect(screen.getByRole("link", { name: "Download all (zip)" }).getAttribute("href")).toBe(`/api/v1/export-sets/${uuid(60)}/zip`);
        expect(screen.getByTestId("export-missing").textContent).toContain("Not composed: ar 1080x1350");
    });

    it("shows the refusal when the export cannot be made", async () => {
        installFakeApi({
            ...base,
            "GET /studio/graphics": () => ({ data: { graphics: [graphic({ graphic: { artifact_id: uuid(40), kind: "graphic", title: "Lunch", status: "approved", version: 1, design_spec_artifact_ids: [uuid(10)], caption: null } })], platform_specs: specs } }),
            "POST /export-sets": () => ({ status: 422, error: { code: "nothing_to_export", message: "None of the platform spec's sizes (1080x1920) were composed for this graphic." } }),
        });
        mount();
        fireEvent.click(await screen.findByTestId("export-create"));
        expect((await screen.findByRole("alert")).textContent).toContain("None of the platform spec's sizes");
    });

    it("needs the approve-creative permission to export", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: OWNER }), ...list([graphic({ graphic: { artifact_id: uuid(40), kind: "graphic", title: "Lunch", status: "approved", version: 1, design_spec_artifact_ids: [], caption: null } })]) });
        mount();
        const btn = await screen.findByTestId<HTMLButtonElement>("export-create");
        await waitFor(() => expect(btn.disabled).toBe(true));
        expect(screen.getByTestId("export-why").textContent).toContain("permission to approve creative work");
    });

    it("has an honest empty state and a permission gate", async () => {
        installFakeApi({ ...base, ...list([]) });
        const first = mount();
        expect(await screen.findByText("No graphic has been designed yet")).toBeTruthy();
        first.unmount();
        installFakeApi({ "GET /auth/me": () => ({ data: { ...PRODUCER, permissions: [] } }) });
        mount();
        expect(await screen.findByText(/need permission to view the office/)).toBeTruthy();
    });

    it("shows every slide of a carousel as its own composition", async () => {
        installFakeApi({ ...base, ...list([graphic({ definition_key: "carousel", specs: [spec({ artifact_id: uuid(10) }), spec({ artifact_id: uuid(12), design_spec_id: uuid(13), renders: [render_(5, "ckb")] })] })]) });
        mount();
        expect(await screen.findByText("Slide 1: composition per size")).toBeTruthy();
        expect(screen.getByText("Slide 2: composition per size")).toBeTruthy();
        expect(screen.getAllByTestId("composition")).toHaveLength(2);
    });
});
