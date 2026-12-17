import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { approvalCardSchema } from "../../api/director";
import { AuthProvider } from "../../auth/auth";
import { I18nProvider } from "../../i18n/i18n";
import { APPROVAL_ID, ASSET_IDS, RUN_ID, approvalCard, designApprovalCard } from "../../test/directorFixtures";
import { installFakeApi, OWNER } from "../../test/fakeApi";
import { ApprovalCardView } from "./ApprovalCard";
import { approvalSubjectFromCard } from "./Cards";

const mount = (card: unknown, locale?: "ckb") => {
    if (locale) localStorage.setItem("orbit.locale", locale);
    const api = installFakeApi({
        "GET /auth/me": () => ({ data: OWNER }),
        "POST /approvals": () => ({ data: { approval_id: APPROVAL_ID, status: "approved", run_id: RUN_ID, run_status: "completed", run_outcome: "approved", next_step_id: null } }),
    });
    render(<I18nProvider><AuthProvider><MemoryRouter><ApprovalCardView subject={approvalSubjectFromCard(approvalCardSchema.parse(card))} /></MemoryRouter></AuthProvider></I18nProvider>);
    return api;
};
beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });

describe("design preview on the graphic approval card", () => {
    it("shows size tabs, the thumbnails of the chosen size from the Studio image route, and the QA status", async () => {
        mount(designApprovalCard());
        const section = await screen.findByTestId("approval-design");
        const tabs = within(section).getAllByRole("tab");
        expect(tabs.map((x) => x.textContent)).toEqual(["1080x1350", "1080x1080"]);
        expect(tabs[0]!.getAttribute("aria-selected")).toBe("true");
        let thumbs = within(section).getAllByTestId("design-thumb");
        expect(thumbs).toHaveLength(2);
        expect(thumbs[0]!.getAttribute("src")).toBe(`/api/v1/studio/assets/${ASSET_IDS[0]}/image`);
        expect(thumbs[0]!.getAttribute("alt")).toBe("Lunch offer post, Kurdish (Sorani), 1080x1350");
        expect(within(section).getByTestId("design-qa").getAttribute("data-status")).toBe("pass");

        fireEvent.click(tabs[1]!);
        thumbs = within(section).getAllByTestId("design-thumb");
        expect(thumbs).toHaveLength(1);
        expect(thumbs[0]!.getAttribute("src")).toBe(`/api/v1/studio/assets/${ASSET_IDS[2]}/image`);
    });

    it("moves between tabs with the arrow keys", async () => {
        mount(designApprovalCard());
        const tabs = await screen.findAllByRole("tab");
        tabs[0]!.focus();
        fireEvent.keyDown(tabs[0]!, { key: "ArrowRight" });
        expect(screen.getAllByRole("tab")[1]!.getAttribute("aria-selected")).toBe("true");
        expect(document.activeElement).toBe(screen.getAllByRole("tab")[1]);
    });

    it("says plainly when checks failed or have not run", async () => {
        mount(designApprovalCard({ status: "fail", failed: ["logo", "copy"] }));
        const qa = await screen.findByTestId("design-qa");
        expect(qa.getAttribute("data-status")).toBe("fail");
        expect(qa.textContent).toContain("Logo at declared position");
    });

    it("shows not-run honestly and an empty state without compositions", async () => {
        const none = designApprovalCard({ status: "not_run", failed: [] }) as { design: { slides: { sizes: unknown[] }[] } };
        none.design.slides[0]!.sizes = [];
        mount(none);
        expect(await screen.findByTestId("design-empty")).toBeTruthy();
        expect(screen.queryByRole("tab")).toBeNull();
    });

    it("has no preview on other approvals", async () => {
        mount(approvalCard());
        await screen.findByTestId("approval-card");
        expect(screen.queryByTestId("approval-design")).toBeNull();
    });

    it("approves only after confirmation and sends an idempotency key", async () => {
        const api = mount(designApprovalCard());
        fireEvent.click(await screen.findByTestId("approval-approve"));
        expect(api.calls.filter((c) => c.method === "POST")).toHaveLength(0);
        expect(screen.getByTestId("approval-confirm").textContent).toContain("graphic");
        fireEvent.click(screen.getByTestId("approval-confirm-yes"));
        await screen.findByTestId("approval-result");
        const post = api.calls.find((c) => c.method === "POST" && c.path === "/approvals")!;
        expect(post.headers["idempotency-key"]).toBeTruthy();
        expect(post.body).toMatchObject({ approval_id: APPROVAL_ID, decision: "approve" });
    });

    it("renders in Sorani with right-to-left tabs and a translated QA line", async () => {
        mount(designApprovalCard({ status: "not_run", failed: [] }), "ckb");
        const qa = await screen.findByTestId("design-qa");
        expect(qa.textContent).toContain("پشکنینە خۆکارەکان");
        expect(document.documentElement.dir).toBe("rtl");
    });

    it("refuses a design with an unknown key", () => {
        const bad = designApprovalCard() as { design: Record<string, unknown> };
        bad.design["extra"] = 1;
        expect(() => approvalCardSchema.parse(bad)).toThrow();
    });
});
