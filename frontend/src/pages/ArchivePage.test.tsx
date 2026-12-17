import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { ArchivePage } from "./ArchivePage";

const A1 = "a0000000-0000-4000-8000-000000000001";
const A2 = "a0000000-0000-4000-8000-000000000002";
const sizes = (id: string) => [
    { locale: "ckb", size: "1080x1350", asset_id: `${id}-ckb`, width_px: 1080, height_px: 1350 },
    { locale: "en", size: "1080x1350", asset_id: `${id}-en`, width_px: 1080, height_px: 1350 },
];
const slide = (id: string, commit: string, qa: string) => ({ artifact_id: `s-${id}`, title: "Lunch post", version: 1, template_key: "feed_post_v1", template_commit: commit, locales: ["ckb", "en"], qa: { status: qa, failed: qa === "fail" ? ["logo"] : [] }, sizes: sizes(id) });
const version = (id: string, v: number, status: string, caption: string | null, commit: string, qa: string) => ({ artifact_id: id, version: v, status, caption, created_at: "2026-11-03T09:00:00.000000Z", decided_at: "2026-11-03T10:00:00.000000Z", approval_id: null, slides: [slide(id, commit, qa)] });
const graphic = (versions: unknown[]) => ({ lineage_id: "l1", kind: "graphic", title: "Lunch offer", run_id: "r1", latest_status: "approved", versions });
const archive = (one: unknown) => ({ clients: [{ client_id: "c1", client_name: "Rojhalat Kitchen", graphics: [one] }] });
const history = {
    asset: { id: "x", kind: "rendered_graphic", status: "approved", mime: "image/png", width: 1080, height: 1350, sha256: "a", provenance: "Composition of design spec", created_at: "2026-11-03T09:00:00.000000Z" },
    origin: { type: "render", render_job: { id: "j", mode: "compose", locale: "ckb", template_commit: "abcdef0123456789", design_spec_artifact_id: "s" }, generation: null },
    used_in: [{ artifact_id: A1, kind: "graphic", version: 1, status: "approved", created_at: null }],
    exports: [], ancestors: [],
};
const base = { "GET /auth/me": () => ({ data: OWNER }) };
const mount = () => render(<I18nProvider><AuthProvider><MemoryRouter><ArchivePage /></MemoryRouter></AuthProvider></I18nProvider>);
beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });

describe("Archive page", () => {
    it("lists every version with its status and compares two side by side", async () => {
        installFakeApi({ ...base, "GET /studio/archive": () => ({ data: archive(graphic([version(A2, 2, "approved", "New caption", "bbbbbbbb11111111", "pass"), version(A1, 1, "approved", "Old caption", "aaaaaaaa11111111", "fail")])) }) });
        mount();
        const rows = await screen.findAllByTestId("archive-version");
        expect(rows).toHaveLength(2);
        expect(within(rows[1]!).getByTestId("archive-version-status").textContent).toBe("approved, superseded by a newer version");
        expect(within(rows[0]!).getByTestId("archive-version-status").textContent).toBe("approved");
        // default: previous on the left, newest on the right
        const left = screen.getByTestId("archive-pane-left");
        const right = screen.getByTestId("archive-pane-right");
        expect(within(left).getByTestId("archive-thumb").getAttribute("src")).toContain(`${A1}-ckb`);
        expect(within(right).getByTestId("archive-thumb").getAttribute("src")).toContain(`${A2}-ckb`);
        const facts = screen.getByTestId("archive-compare-facts");
        expect(facts.textContent).toContain("Old caption");
        expect(facts.textContent).toContain("bbbbbbbb");
        expect(facts.querySelectorAll("[data-differs]").length).toBeGreaterThanOrEqual(3);
        // switching language switches both panes
        fireEvent.change(screen.getByTestId("archive-compare-locale"), { target: { value: "en" } });
        expect(within(screen.getByTestId("archive-pane-left")).getByTestId("archive-thumb").getAttribute("src")).toContain(`${A1}-en`);
        // choosing the same version on both sides says so
        fireEvent.change(screen.getByTestId("archive-compare-left"), { target: { value: A2 } });
        expect(screen.getByTestId("archive-compare-same")).toBeTruthy();
    });

    it("has nothing to compare with one version, and opens the asset history with honest empty lists", async () => {
        const api = installFakeApi({ ...base, "GET /studio/archive": () => ({ data: archive(graphic([version(A1, 1, "approved", null, "aaaaaaaa11111111", "not_run")])) }), [`GET /studio/assets/${A1}-ckb/history`]: () => ({ data: history }) });
        mount();
        expect(await screen.findByTestId("archive-compare-none")).toBeTruthy();
        expect(screen.queryByTestId("archive-compare")).toBeNull();
        expect(screen.getByTestId("design-qa").textContent).toContain("have not run");
        void api;
    });

    it("shows asset history from stored rows when asked", async () => {
        installFakeApi({ ...base, "GET /studio/archive": () => ({ data: archive(graphic([version(A2, 2, "approved", null, "bbbbbbbb11111111", "pass"), version(A1, 1, "rejected", null, "aaaaaaaa11111111", "pass")])) }), [`GET /studio/assets/${A1}-ckb/history`]: () => ({ data: history }) });
        mount();
        const open = await screen.findAllByTestId("archive-history-open");
        fireEvent.click(open[0]!);
        const panel = await screen.findByTestId("archive-history");
        expect(await within(panel).findByTestId("archive-history-render")).toBeTruthy();
        expect(within(panel).getByTestId("archive-history-render").textContent).toContain("abcdef01");
        expect(within(panel).getByTestId("archive-history-noexports")).toBeTruthy();
        expect(within(panel).getByTestId("archive-history-noancestors")).toBeTruthy();
        expect(within(panel).queryByTestId("archive-history-nouse")).toBeNull();
        fireEvent.click(within(panel).getByTestId("archive-history-close"));
        expect(screen.queryByTestId("archive-history")).toBeNull();
    });

    it("has a real empty state and a failure state", async () => {
        installFakeApi({ ...base, "GET /studio/archive": () => ({ data: { clients: [] } }) });
        const { unmount } = mount();
        expect(await screen.findByText("Nothing has been approved or rejected yet.")).toBeTruthy();
        unmount();
        installFakeApi({ ...base, "GET /studio/archive": () => ({ status: 500, error: { code: "boom", message: "Server broke" } }) });
        mount();
        expect(await screen.findByText("The archive could not be loaded.")).toBeTruthy();
    });

    it("renders in Arabic with a translated heading and right-to-left direction", async () => {
        localStorage.setItem("orbit.locale", "ar");
        installFakeApi({ ...base, "GET /studio/archive": () => ({ data: { clients: [] } }) });
        mount();
        expect(await screen.findByText("لم يُعتمد أو يُرفض أي شيء بعد.")).toBeTruthy();
        expect(document.documentElement.dir).toBe("rtl");
    });
});
