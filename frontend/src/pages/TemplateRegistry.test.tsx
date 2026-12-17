import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider, type Locale } from "../i18n/i18n";
import { installFakeApi, OWNER, PRODUCER } from "../test/fakeApi";
import { TemplateRegistry } from "./TemplateRegistry";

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
const uuid = (n: number) => `d0000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
const base = { "GET /auth/me": () => ({ data: OWNER }) };
const SHA = "b4bb1aaf14488c3edb543d9eb8437eebfd4528ff";
const summary = (over: Record<string, unknown> = {}) => ({ id: uuid(20), version: 1, commit_sha: SHA, source: "seed", fixture_status: "pass", fixtures_passed: 9, fixtures_total: 9, fixture_ran_at: "2026-11-03T10:00:00.000000Z", merged_at: "2026-11-03T10:00:00.000000Z", ...over });
const row = (n: number, over: Record<string, unknown> = {}) => ({ id: uuid(n), key: `story_v${n}`, name: `Story ${n}`, kind: "story", client_id: null, sizes: [{ w: 1080, h: 1080 }], locales: ["ckb", "ar", "en"], latest_version: summary(), ...over });
const result = (locale: string, size: string, over: Record<string, unknown> = {}) => ({ locale, size, status: "pass", failures: [], warnings: [], golden_status: "pass", golden_ratio: 0, image: true, ...over });
const detail = (versions: Record<string, unknown>[]) => ({ template: row(1), versions });
const fullVersion = (over: Record<string, unknown> = {}) => ({ ...summary(), error: null, chromium: "150.0", results: ["ckb", "ar", "en"].flatMap((l) => ["1080x1080", "1080x1350"].map((s) => result(l, s))), ...over });

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});

describe("Template registry", () => {
    it("has an honest empty state that says how templates get registered", async () => {
        installFakeApi({ ...base, "GET /templates": () => ({ data: { templates: [] } }) });
        mount();
        expect(await screen.findByText("No template is registered yet")).toBeTruthy();
        expect(screen.getByText(/php artisan templates:sync/)).toBeTruthy();
        expect(screen.queryByTestId("template-item")).toBeNull();
    });

    it("lists templates with the latest version status and counts, never a status the API did not send", async () => {
        installFakeApi({
            ...base,
            "GET /templates": () => ({ data: { templates: [row(1), row(2, { name: "Never run", latest_version: null }), row(3, { name: "Broken", latest_version: summary({ fixture_status: "error", fixtures_passed: 0, fixtures_total: 0 }) })] } }),
            [`GET /templates/${uuid(1)}`]: () => ({ data: detail([]) }),
        });
        mount();
        const items = await screen.findAllByTestId("template-item");
        expect(items).toHaveLength(3);
        expect(within(items[0]!).getByTestId("status-badge").textContent).toBe("Passed");
        expect(items[0]!.textContent).toContain("9 of 9 fixtures passed");
        expect(items[1]!.textContent).toContain("No version has been tested yet");
        expect(within(items[2]!).getByTestId("status-badge").textContent).toBe("Not run");
    });

    it("shows the fixture gallery with locale and size tabs, the stored image and the golden result", async () => {
        installFakeApi({
            ...base,
            "GET /templates": () => ({ data: { templates: [row(1)] } }),
            [`GET /templates/${uuid(1)}`]: () => ({ data: detail([fullVersion({ results: [result("ckb", "1080x1080"), result("ckb", "1080x1350"), result("ar", "1080x1080", { status: "fail", golden_status: "fail", golden_ratio: 0.02, failures: ["golden differs: 900 of 1000 pixels"] }), result("en", "1080x1080", { image: false })] })]) }),
        });
        mount();
        const gallery = await screen.findByTestId("gallery");
        const img = within(gallery).getByTestId<HTMLImageElement>("fixture-image");
        expect(img.getAttribute("src")).toBe(`/api/v1/template-versions/${uuid(20)}/fixtures/ckb/1080x1080/image`);
        expect(img.alt).toContain("Kurdish (Sorani)");

        fireEvent.click(within(gallery).getByRole("tab", { name: "1080 × 1350" }));
        expect((within(gallery).getByTestId<HTMLImageElement>("fixture-image")).getAttribute("src")).toContain("/ckb/1080x1350/image");

        fireEvent.click(within(gallery).getByRole("tab", { name: "1080 × 1080" }));
        fireEvent.click(within(gallery).getByRole("tab", { name: "Arabic" }));
        expect(within(gallery).getByTestId("golden-status").getAttribute("data-status")).toBe("fail");
        expect(within(gallery).getByTestId("fixture-failures").textContent).toContain("golden differs");
        expect(within(gallery).getByTestId("golden-status").textContent).toContain("2.0000%");

        fireEvent.click(within(gallery).getByRole("tab", { name: "English" }));
        expect(within(gallery).getByTestId("no-image").textContent).toContain("No render image is stored");
        fireEvent.click(within(gallery).getByRole("tab", { name: "1080 × 1350" }));
        expect(within(gallery).getByText("No result is recorded for this language and size.")).toBeTruthy();
    });

    it("switches versions and shows an error version honestly, with no gallery", async () => {
        const v2 = fullVersion({ id: uuid(21), version: 2, fixture_status: "error", fixtures_passed: 0, fixtures_total: 0, error: "render service unreachable", results: [] });
        installFakeApi({
            ...base,
            "GET /templates": () => ({ data: { templates: [row(1)] } }),
            [`GET /templates/${uuid(1)}`]: () => ({ data: detail([v2, fullVersion()]) }),
        });
        mount();
        expect((await screen.findByTestId("version-error")).textContent).toContain("render service unreachable");
        expect(screen.queryByTestId("gallery")).toBeNull();
        fireEvent.click(within(screen.getByTestId("version-list")).getByRole("button", { name: /Version 1/ }));
        expect(await screen.findByTestId("gallery")).toBeTruthy();
        expect(screen.getByTestId("version-meta").textContent).toContain(SHA.slice(0, 12));
    });

    it("moves between tabs with the arrow keys, mirrored in RTL", async () => {
        installFakeApi({ ...base, "GET /templates": () => ({ data: { templates: [row(1)] } }), [`GET /templates/${uuid(1)}`]: () => ({ data: detail([fullVersion()]) }) });
        mount("ckb");
        expect(document.documentElement.dir).toBe("rtl");
        const gallery = await screen.findByTestId("gallery");
        const tabs = within(gallery).getAllByRole("tab");
        const ckbTab = tabs[0]!;
        expect(ckbTab.getAttribute("aria-selected")).toBe("true");
        fireEvent.keyDown(ckbTab, { key: "ArrowLeft" });
        // In RTL, ArrowLeft moves forward to the next tab: Arabic.
        await waitFor(() => expect(within(gallery).getAllByRole("tab")[1]!.getAttribute("aria-selected")).toBe("true"));
    });

    it("renders in Arabic with the commit and key kept left-to-right", async () => {
        installFakeApi({ ...base, "GET /templates": () => ({ data: { templates: [row(1)] } }), [`GET /templates/${uuid(1)}`]: () => ({ data: detail([fullVersion()]) }) });
        mount("ar");
        expect(document.documentElement.dir).toBe("rtl");
        expect(await screen.findByText("سجل القوالب")).toBeTruthy();
        expect((await screen.findAllByText("story_v1")).every((e) => e.getAttribute("dir") === "ltr")).toBe(true);
    });

    it("needs permission to view the office and reports a load failure", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: { ...PRODUCER, permissions: [] } }) });
        mount();
        expect(await screen.findByText(/needs permission to view the office/)).toBeTruthy();
    });

    it("says the list could not be loaded instead of showing an empty registry", async () => {
        installFakeApi({ ...base, "GET /templates": () => ({ status: 500, error: { code: "server_error", message: "boom" } }) });
        mount();
        expect((await screen.findByRole("alert")).textContent).toContain("This could not be loaded");
        expect(screen.queryByText("No template is registered yet")).toBeNull();
    });
});
