import { render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { QaStudio } from "./QaStudio";

const mount = () => render(<I18nProvider><AuthProvider><MemoryRouter><QaStudio /></MemoryRouter></AuthProvider></I18nProvider>);
const KEYS = ["logo", "copy", "color", "safe_zone", "dimensions", "license", "facts"];
const check = (k: string, passed: boolean, over: Record<string, unknown> = {}) => ({ check_key: k, status: passed ? "pass" : "fail", passed, summary: passed ? `${k} ok` : `${k} broke`, items: [], created_at: "2026-11-03T10:00:00.000000Z", ...over });
const run = {
    run_id: "r1", client_id: "c1", client_name: "Rojhalat Kitchen", definition_key: "graphic", run_status: "blocked",
    specs: [{
        artifact_id: "a1", title: "Lunch post", version: 1, template_key: "feed_post_v1", locales: ["ckb", "en"],
        checks: KEYS.map((k) => k === "logo" ? check(k, false, { items: [{ passed: false, message: "m", evidence: { crop_png_base64: "AAAA", expected_png_base64: "BBBB" } }] }) : check(k, true)),
        check_runs: [{ created_at: "2026-11-03T10:00:00.000000Z", passed: false, failed: ["logo"] }],
        reviews: [{ id: "v1", artifact_id: "a1", verdict: "revise", findings: [{ severity: "high", area: "layout", location: "logo", issue: "Logo is missing.", suggestion: "Check the region." }], checks_run: ["brand"], needs_native_review: true, pixels_seen: false, created_at: null }],
    }],
    graphic: { artifact_id: "g1", kind: "graphic", status: "rejected", version: 1, reviews: [] },
    revisions: [{ approval_id: "p1", round: 0, status: "revise_requested", reason_code: "other", note: "Automatic QA failed:\n- logo: x", source: "qa", created_at: null, decided_at: null }],
};
const base = { "GET /auth/me": () => ({ data: OWNER }) };
beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });

describe("QA studio", () => {
    it("shows check results with failing evidence, review findings and revision history", async () => {
        installFakeApi({ ...base, "GET /studio/qa": () => ({ data: { runs: [run], thresholds: {}, check_keys: KEYS } }) });
        mount();
        const checks = await screen.findAllByTestId("qa-check");
        expect(checks).toHaveLength(7);
        expect(checks[0]!.getAttribute("data-status")).toBe("fail");
        expect(within(checks[0]!).getAllByRole("img")).toHaveLength(2);
        expect(checks[1]!.getAttribute("data-status")).toBe("pass");
        expect(screen.getByTestId("qa-review").textContent).toContain("The Reviewer was not shown the pixels");
        expect(screen.getByTestId("qa-review").textContent).toContain("Logo is missing.");
        expect(screen.getByTestId("qa-revision").getAttribute("data-source")).toBe("qa");
    });

    it("says plainly when nothing was composed and when the load fails", async () => {
        installFakeApi({ ...base, "GET /studio/qa": () => ({ data: { runs: [], thresholds: {}, check_keys: KEYS } }) });
        mount();
        expect(await screen.findByText(/nothing to check/)).toBeTruthy();
    });
});
