import { render, screen, fireEvent, within, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER, PRODUCER } from "../test/fakeApi";
import { StrategyPage } from "./StrategyPage";

const mount = (path = "/strategy") => render(<I18nProvider><AuthProvider><MemoryRouter initialEntries={[path]}><StrategyPage /></MemoryRouter></AuthProvider></I18nProvider>);
const uuid = (n: number) => `e0000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
const base = { "GET /auth/me": () => ({ data: { ...OWNER, permissions: [...OWNER.permissions, "approve-creative"] } }) };
const artifact = (n: number, over: Record<string, unknown> = {}) => ({ artifact_id: uuid(n), client_id: uuid(1), client_name: "Zagros Coffee", run_id: uuid(2), kind: "concept", title: "Concepts", status: "pending_approval", version: 2, lineage_id: uuid(3), decided_at: null, created_at: "2026-11-03T10:00:00.000000Z", ...over });
const approval = (over: Record<string, unknown> = {}) => ({ id: uuid(50), kind: "concept", status: "pending", run_id: uuid(2), step_id: uuid(4), step_key: "finalize", role_key: "creative_director", definition_key: "concepts", client_name: "Zagros Coffee", round: 0, summary: "Three concepts.", created_at: "2026-11-03T10:00:00.000000Z", decision_note: null, reason_code: null, ...over });
const item = (n: number, over: Record<string, unknown> = {}) => ({ id: `c${n}`, title: `Concept ${n}`, hook: `Hook ${n}`, big_idea: `Idea ${n}`, rationale: `Why ${n}`, formats: ["reel"], risks: [], similarity: null, flagged: false, nearest: null, ...over });
const orig = (over: Record<string, unknown> = {}) => ({ status: "not_available", reason: "Embeddings are not configured. No similarity was computed.", reason_code: "embeddings_not_configured", window_days: 180, compared_against: 0, flag_threshold: 0.85, checked_at: "2026-11-03T10:05:00.000000Z", ...over });
beforeEach(() => { localStorage.clear(); sessionStorage.clear(); });

describe("Strategy page", () => {
    it("lists approved strategies per client, with recommendations and plan items", async () => {
        installFakeApi({ ...base, "GET /studio/strategies": () => ({ data: { strategies: [
            artifact(10, { kind: "strategy", title: "Newroz brief", status: "approved", decided_at: "2026-11-03T11:00:00.000000Z", content: { recommendations: [{ occasion: "Newroz", date: "2027-03-21", angle: "Picnic table", rationale: "Families" }], not_recommended: [{ occasion: "X", reason: "y" }] } }),
            artifact(11, { kind: "strategy", title: "November plan", status: "approved", content: { type: "monthly_plan", items: [{ date: "2026-11-10", format: "reel", channel: "instagram", direction: "Coffee morning" }] } }),
        ] } }) });
        mount();
        const client = await screen.findByTestId("strategy-client");
        expect(within(client).getByText("Zagros Coffee")).toBeTruthy();
        expect(within(client).getAllByTestId("strategy-card")).toHaveLength(2);
        expect(within(client).getByTestId("strategy-recommendation").textContent).toContain("Picnic table");
        expect(within(client).getByTestId("strategy-plan-item").textContent).toContain("Coffee morning");
        expect(client.textContent).toContain("1 occasions were left out on purpose");
    });

    it("has honest empty states for strategy, concepts and script packages", async () => {
        installFakeApi({ ...base, "GET /studio/strategies": () => ({ data: { strategies: [] } }), "GET /studio/concepts": () => ({ data: { reviews: [] } }), "GET /studio/script-packages": () => ({ data: { packages: [] } }) });
        mount();
        expect(await screen.findByText("No approved strategy yet")).toBeTruthy();
        fireEvent.click(screen.getByRole("tab", { name: "Concepts review" }));
        expect(await screen.findByText("No concepts have reached review yet")).toBeTruthy();
        fireEvent.click(screen.getByRole("tab", { name: "Script packages" }));
        expect(await screen.findByText("No script package has reached review yet")).toBeTruthy();
    });

    it("needs permission to view the office", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: { ...PRODUCER, permissions: [] } }) });
        mount();
        expect(await screen.findByText(/need permission to view the office/)).toBeTruthy();
    });
});

describe("Concepts review", () => {
    const review = (over: Record<string, unknown> = {}) => ({ ...artifact(20), approval: approval(), items: [item(1), item(2), item(3)], originality: orig(), ...over });

    it("shows three cards side by side with originality 'not available' and the reason, never a number", async () => {
        installFakeApi({ ...base, "GET /studio/concepts": () => ({ data: { reviews: [review()] } }) });
        mount("/strategy?tab=concepts");
        const cards = await screen.findAllByTestId("concept-card");
        expect(cards).toHaveLength(3);
        expect(screen.getByTestId("concept-cards").className).toContain("md:grid-cols-3");
        for (const c of cards) expect(within(c).getByTestId("originality-na").textContent).toContain("not available");
        expect(screen.queryByTestId("originality-score")).toBeNull();
        expect(screen.getByTestId("originality-summary").textContent).toContain("Embeddings are not configured");
    });

    it("shows the measured similarity per concept, flags a high one and names the closest earlier concept", async () => {
        const items = [item(1, { similarity: 0.91, flagged: true, nearest: { artifact_id: uuid(99), concept_id: "c2", title: "Old coffee idea" } }), item(2, { similarity: 0.31 }), item(3, { similarity: 0 })];
        installFakeApi({ ...base, "GET /studio/concepts": () => ({ data: { reviews: [review({ items, originality: orig({ status: "scored", reason: null, reason_code: null, compared_against: 9 }) })] } }) });
        mount("/strategy?tab=concepts");
        const cards = await screen.findAllByTestId("concept-card");
        expect(within(cards[0]!).getByTestId("originality-score").textContent).toContain("0.91");
        expect(within(cards[0]!).getByTestId("originality-score").textContent).toContain("High similarity");
        expect(within(cards[0]!).getByText(/Old coffee idea/)).toBeTruthy();
        expect(within(cards[1]!).getByTestId("originality-score").textContent).toContain("0.31");
        expect(within(cards[1]!).getByTestId("originality-score").textContent).not.toContain("High similarity");
        expect(within(cards[2]!).getByTestId("originality-score").textContent).toContain("0 (compared with 9");
        expect(screen.getByTestId("originality-summary").textContent).toContain("Compared with 9 approved concepts of the last 180 days");
    });

    it("decides through the existing approvals endpoint: approve sends the approval id and an idempotency key", async () => {
        const fake = installFakeApi({ ...base, "GET /studio/concepts": () => ({ data: { reviews: [review()] } }),
            "POST /approvals": () => ({ status: 201, data: { approval_id: uuid(50), status: "approved", run_id: uuid(2), run_status: "completed", run_outcome: "approved", next_step_id: null } }) });
        mount("/strategy?tab=concepts");
        const card = await screen.findByTestId("studio-approval");
        fireEvent.click(within(card).getByTestId("approval-approve"));
        fireEvent.click(within(card).getByTestId("approval-confirm-yes"));
        await waitFor(() => expect(fake.calls.filter((c) => c.method === "POST" && c.path === "/approvals")).toHaveLength(1));
        const sent = fake.calls.find((c) => c.path === "/approvals")!;
        expect(sent.body).toMatchObject({ approval_id: uuid(50), decision: "approve" });
        expect(sent.headers["idempotency-key"]).toBeTruthy();
        expect((await within(card).findByTestId("approval-result")).textContent).toContain("Approved");
    });

    it("offers reject and revise only with a reason and a note, and shows a decided review without actions", async () => {
        const fake = installFakeApi({ ...base, "GET /studio/concepts": () => ({ data: { reviews: [review(), review({ ...artifact(21), status: "rejected", approval: approval({ id: uuid(51), status: "revise_requested", decision_note: "Too generic.", reason_code: "wrong_angle" }) })] } }) });
        mount("/strategy?tab=concepts");
        const cards = await screen.findAllByTestId("studio-approval");
        fireEvent.click(within(cards[0]!).getByTestId("approval-revise"));
        fireEvent.click(within(cards[0]!).getByTestId("approval-continue"));
        expect(within(cards[0]!).getByTestId("approval-error").textContent).toMatch(/reason/i);
        expect(fake.calls.some((c) => c.path === "/approvals")).toBe(false);
        expect(within(cards[1]!).queryByTestId("approval-approve")).toBeNull();
        expect(screen.getByText(/Too generic\./)).toBeTruthy();
    });

    it("says when a version has no approval row", async () => {
        installFakeApi({ ...base, "GET /studio/concepts": () => ({ data: { reviews: [review({ approval: null, items: [] })] } }) });
        mount("/strategy?tab=concepts");
        expect(await screen.findByText("This version holds no readable concepts.")).toBeTruthy();
        expect(screen.getByText("No approval row exists for this version yet.")).toBeTruthy();
    });
});

describe("Script packages", () => {
    const pkg = (over: Record<string, unknown> = {}) => ({ ...artifact(30, { kind: "script_package", title: "Package" }), approval: approval({ kind: "script", definition_key: "script_package", step_key: "finalize", role_key: "localizer" }),
        content: { storyboard: [{ frame: 1, shot: "Close-up", visual: "Steam rising", on_screen_text: ["Good morning"], duration_s: 3 }, { frame: 2, shot: "Wide", visual: "The cafe", duration_s: 4 }],
            variants: [{ locale: "en", voiceover: ["Start the day."], caption: "Morning ritual" }, { locale: "ckb", voiceover: ["ڕۆژەکەت دەست پێبکە."], caption: "ڕێوڕەسمی بەیانی", notes: ["Check the dialect."] }, { locale: "ar", voiceover: ["ابدأ يومك."] }] }, ...over });

    it("shows a storyboard strip and one tab per language with the right direction", async () => {
        installFakeApi({ ...base, "GET /studio/script-packages": () => ({ data: { packages: [pkg()] } }) });
        mount("/strategy?tab=scripts");
        const strip = await screen.findByTestId("storyboard-strip");
        expect(within(strip).getAllByTestId("storyboard-frame")).toHaveLength(2);
        expect(strip.textContent).toContain("Steam rising");
        expect(screen.getAllByRole("tab").filter((t) => t.getAttribute("data-testid")?.startsWith("locale-tab-"))).toHaveLength(3);
        let panel = screen.getByTestId("variant-panel");
        expect([panel.getAttribute("dir"), panel.getAttribute("lang")]).toEqual(["ltr", "en"]);
        expect(panel.textContent).toContain("Start the day.");
        fireEvent.click(screen.getByTestId("locale-tab-ckb"));
        panel = screen.getByTestId("variant-panel");
        expect([panel.getAttribute("dir"), panel.getAttribute("lang")]).toEqual(["rtl", "ckb"]);
        expect(panel.textContent).toContain("ڕۆژەکەت دەست پێبکە.");
        expect(screen.getByTestId("variant-notes").textContent).toContain("Check the dialect.");
        expect(screen.getByText(/written by a model/)).toBeTruthy();
        fireEvent.click(screen.getByTestId("locale-tab-ar"));
        expect(screen.getByTestId("variant-panel").getAttribute("dir")).toBe("rtl");
    });

    it("moves between language tabs with the arrow keys", async () => {
        installFakeApi({ ...base, "GET /studio/script-packages": () => ({ data: { packages: [pkg()] } }) });
        mount("/strategy?tab=scripts");
        const en = await screen.findByTestId("locale-tab-en");
        fireEvent.keyDown(en, { key: "ArrowRight" });
        expect(screen.getByTestId("locale-tab-ckb").getAttribute("aria-selected")).toBe("true");
    });

    it("says so when the package has no storyboard or languages, and when it has no approval", async () => {
        installFakeApi({ ...base, "GET /studio/script-packages": () => ({ data: { packages: [pkg({ content: {}, approval: null })] } }) });
        mount("/strategy?tab=scripts");
        expect(await screen.findByTestId("storyboard-empty")).toBeTruthy();
        expect(screen.getByTestId("variants-empty")).toBeTruthy();
        expect(screen.getByText("No approval row exists for this version yet.")).toBeTruthy();
    });

    it("shows the load failure instead of an empty list", async () => {
        installFakeApi({ ...base, "GET /studio/script-packages": () => ({ status: 500, error: { code: "server", message: "Boom" } }) });
        mount("/strategy?tab=scripts");
        expect(await screen.findByText("This could not be loaded")).toBeTruthy();
    });
});
