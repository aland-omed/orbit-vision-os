import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ckb } from "../i18n/ckb";
import { ar } from "../i18n/ar";
import { en } from "../i18n/en";
import { ClientsProvider } from "../state/clients";
import { installFakeApi, OWNER, PRODUCER, CLIENT } from "../test/fakeApi";
import { KnowledgePage } from "./KnowledgePage";

const owner = { ...OWNER, permissions: [...OWNER.permissions, "manage-clients"] };
const producer = { ...PRODUCER, permissions: [...PRODUCER.permissions, "manage-clients"] };
const mount = () => render(<I18nProvider><AuthProvider><ClientsProvider><MemoryRouter><KnowledgePage /></MemoryRouter></ClientsProvider></AuthProvider></I18nProvider>);
const uuid = (n: number) => `e0000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
const RUN = uuid(900);
const fact = (n: number, over: Record<string, unknown> = {}) => ({ id: uuid(n), client_id: CLIENT.id, lineage_id: uuid(100 + n), version: 1, parent_id: null, subject: `Subject ${n}`, attribute: `attr${n}`, value: `value ${n}`, locale: "en", source_ref: `document:${uuid(500)}#line ${n}`, checked_at: "2026-11-02T10:00:00Z", valid_from: null, valid_to: null, status: "suspected", approved_at: null, retrieval_status: "unapproved", proposed_run_id: RUN, rejection_reason: null, ...over });
const kit = (over: Record<string, unknown> = {}) => ({ id: uuid(700), client_id: CLIENT.id, lineage_id: uuid(701), version: 1, parent_id: null, status: "draft", approved_at: null, colors: { primary: "#aa2200" }, typography: { body: "Vazirmatn" }, tone: "Warm and direct.", restrictions: [], disclaimers: [], languages: ["en"], logo_asset_ids: [], proposed_run_id: RUN, rejection_reason: null, ...over });
const onboarding = (over: Record<string, unknown> = {}, gates: { id: string; kind: string }[] = []) => ({ run: { id: RUN, status: "awaiting_approval", outcome: null, created_at: "2026-11-02T10:00:00Z", urls: [], ...over }, pending_approvals: gates });
const memory = (over: Record<string, unknown>) => ({ facts: [], assets: [], brand_kits: [], documents: [], glossary: [], lessons: [], coverage: { semantic_search: "not_available" }, ...over });
const base = (me: unknown, mem: () => unknown) => ({ "GET /auth/me": () => ({ data: me }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: mem() }) });
const off = (el: HTMLElement): boolean => (el as HTMLButtonElement).disabled;
beforeEach(() => { localStorage.clear(); localStorage.setItem("orbit.clientFocus", CLIENT.id); });

describe("onboarding bulk approval", () => {
    it("selects every proposed fact and approves them in one request with their exact versions and an idempotency key", async () => {
        let facts = [fact(1), fact(2, { version: 3 }), fact(3)];
        const fake = installFakeApi({ ...base(owner, () => memory({ facts, onboarding: onboarding() })),
            [`POST /clients/${CLIENT.id}/facts/decisions`]: () => { facts = facts.map(f => ({ ...f, status: "approved" })); return { status: 201, data: { decision: "approve", results: facts.map(f => ({ id: f.id, status: "approved" })) } }; } });
        mount();
        const panel = await screen.findByTestId("onboarding-panel");
        expect(within(panel).getAllByTestId("proposed-fact")).toHaveLength(3);
        const approve = within(panel).getByTestId("bulk-approve");
        expect(off(approve)).toBe(true);
        expect(fake.calls.some(c => c.path.endsWith("/decisions"))).toBe(false);
        fireEvent.click(within(panel).getByTestId("select-all-facts"));
        expect(within(panel).getByTestId("selected-count").textContent).toBe("3 selected");
        fireEvent.click(within(panel).getByTestId("bulk-approve"));
        await waitFor(() => expect(fake.calls.filter(c => c.path.endsWith("/decisions"))).toHaveLength(1));
        const sent = fake.calls.find(c => c.path.endsWith("/decisions"))!;
        expect(sent.body).toEqual({ decision: "approve", items: [{ id: uuid(1), expected_version: 1 }, { id: uuid(2), expected_version: 3 }, { id: uuid(3), expected_version: 1 }] });
        expect(sent.headers["idempotency-key"]).toBeTruthy();
        await waitFor(() => expect(screen.queryAllByTestId("proposed-fact")).toHaveLength(0));
        expect(screen.getByText("Decision recorded for 3 facts.")).toBeTruthy();
    });

    it("rejects only the selected facts, and only once a reason is typed", async () => {
        let facts = [fact(1), fact(2)];
        const fake = installFakeApi({ ...base(owner, () => memory({ facts, onboarding: onboarding() })),
            [`POST /clients/${CLIENT.id}/facts/decisions`]: () => { facts = [facts[1]!]; return { status: 201, data: { decision: "reject", results: [{ id: uuid(1), status: "rejected" }] } }; } });
        mount();
        const panel = await screen.findByTestId("onboarding-panel");
        fireEvent.click(within(panel).getByLabelText("Select Subject 1 · attr1"));
        const reject = within(panel).getByTestId("bulk-reject");
        expect(off(reject)).toBe(true);
        expect(within(panel).getByText("Type a reason to reject.")).toBeTruthy();
        fireEvent.change(within(panel).getByTestId("bulk-reason"), { target: { value: "Wrong price list." } });
        expect(off(within(panel).getByTestId("bulk-reject"))).toBe(false);
        fireEvent.click(within(panel).getByTestId("bulk-reject"));
        await waitFor(() => expect(fake.calls.find(c => c.path.endsWith("/decisions"))?.body).toEqual({ decision: "reject", reason: "Wrong price list.", items: [{ id: uuid(1), expected_version: 1 }] }));
        await waitFor(() => expect(screen.getAllByTestId("proposed-fact")).toHaveLength(1));
    });

    it("keeps one idempotency key for a retry of the same selection and a new key when the selection changes", async () => {
        const fake = installFakeApi({ ...base(owner, () => memory({ facts: [fact(1), fact(2)], onboarding: onboarding() })),
            [`POST /clients/${CLIENT.id}/facts/decisions`]: () => ({ status: 409, error: { code: "conflict", message: "Version does not match" } }) });
        mount();
        const panel = await screen.findByTestId("onboarding-panel");
        fireEvent.click(within(panel).getByLabelText("Select Subject 1 · attr1"));
        fireEvent.click(within(panel).getByTestId("bulk-approve"));
        await screen.findByRole("alert");
        fireEvent.click(within(panel).getByTestId("bulk-approve"));
        await waitFor(() => expect(fake.calls.filter(c => c.path.endsWith("/decisions"))).toHaveLength(2));
        const keys = fake.calls.filter(c => c.path.endsWith("/decisions")).map(c => c.headers["idempotency-key"]);
        expect(keys[0]).toBe(keys[1]);
        fireEvent.click(within(panel).getByLabelText("Select Subject 2 · attr2"));
        fireEvent.click(within(panel).getByTestId("bulk-approve"));
        await waitFor(() => expect(fake.calls.filter(c => c.path.endsWith("/decisions"))).toHaveLength(3));
        expect(fake.calls.filter(c => c.path.endsWith("/decisions"))[2]!.headers["idempotency-key"]).not.toBe(keys[0]);
    });

    it("shows no decision controls to someone who is not the owner and says why", async () => {
        installFakeApi(base(producer, () => memory({ facts: [fact(1)], onboarding: onboarding() })));
        mount();
        const panel = await screen.findByTestId("onboarding-panel");
        expect(within(panel).getAllByTestId("proposed-fact")).toHaveLength(1);
        expect(within(panel).queryByTestId("bulk-approve")).toBeNull();
        expect(within(panel).queryByTestId("onboarding-form")).toBeNull();
        expect(within(panel).getByText("Only the owner can start onboarding and decide proposals.")).toBeTruthy();
    });

    it("approves and rejects the proposed brand kit in the same flow", async () => {
        let kits = [kit()];
        const fake = installFakeApi({ ...base(owner, () => memory({ brand_kits: kits, onboarding: onboarding() })),
            [`POST /clients/${CLIENT.id}/brand-kits/${uuid(700)}/reject`]: () => { kits = [kit({ status: "rejected", rejection_reason: "Colours are off." })]; return { status: 201, data: {} }; } });
        mount();
        const card = await screen.findByTestId("proposed-kit");
        expect(within(card).getByText(/primary: #aa2200/)).toBeTruthy();
        expect(off(within(card).getByTestId("kit-reject"))).toBe(true);
        fireEvent.change(within(card).getByLabelText("Reason for rejecting the brand kit"), { target: { value: "Colours are off." } });
        fireEvent.click(within(card).getByTestId("kit-reject"));
        await waitFor(() => expect(fake.calls.find(c => c.path.endsWith("/reject"))?.body).toEqual({ reason: "Colours are off.", expected_version: 1 }));
        await waitFor(() => expect(screen.queryByTestId("proposed-kit")).toBeNull());
        expect(screen.getByText("No brand kit is waiting for review.")).toBeTruthy();
    });

    it("keeps a gate closed while its proposals are undecided and passes it through the approvals endpoint when they are decided", async () => {
        const GATE = uuid(800);
        let facts = [fact(1)];
        const fake = installFakeApi({ ...base(owner, () => memory({ facts, onboarding: onboarding({}, [{ id: GATE, kind: "facts" }]) })),
            [`POST /clients/${CLIENT.id}/facts/${uuid(1)}/approve`]: () => { facts = [fact(1, { status: "approved" })]; return { status: 201, data: {} }; },
            "POST /approvals": () => ({ data: { status: "approved" } }) });
        mount();
        const gate = await screen.findByTestId("onboarding-gate");
        const button = within(gate).getByRole("button", { name: "Approve this gate" });
        expect(off(button)).toBe(true);
        expect(within(gate).getByText("Decide every proposed fact first.")).toBeTruthy();
        fireEvent.click(within(screen.getByTestId("proposed-fact")).getByRole("button", { name: "Approve this version" }));
        await waitFor(() => expect(off(within(screen.getByTestId("onboarding-gate")).getByRole("button", { name: "Approve this gate" }))).toBe(false));
        fireEvent.click(within(screen.getByTestId("onboarding-gate")).getByRole("button", { name: "Approve this gate" }));
        await waitFor(() => expect(fake.calls.find(c => c.path === "/approvals")?.body).toEqual({ approval_id: GATE, decision: "approve" }));
    });
});

describe("starting onboarding", () => {
    it("posts the typed addresses as a list with an idempotency key", async () => {
        const fake = installFakeApi({ ...base(owner, () => memory({})), [`POST /clients/${CLIENT.id}/onboarding`]: () => ({ status: 201, data: { run_id: RUN, status: "queued", definition_key: "client_onboarding" } }) });
        mount();
        const form = await screen.findByTestId("onboarding-form");
        expect(within(screen.getByTestId("onboarding-panel")).getByTestId("onboarding-run").textContent).toBe("No onboarding run yet.");
        fireEvent.change(within(form).getByLabelText("Web addresses to read (one per line, up to 5)"), { target: { value: "https://a.example/menu\n\n https://b.example/ " } });
        fireEvent.click(within(form).getByTestId("onboarding-start"));
        await waitFor(() => expect(fake.calls.find(c => c.path.endsWith("/onboarding"))?.body).toEqual({ urls: ["https://a.example/menu", "https://b.example/"] }));
        expect(fake.calls.find(c => c.path.endsWith("/onboarding"))?.headers["idempotency-key"]).toBeTruthy();
        await screen.findByText("Onboarding started.");
    });

    it("shows the server's refusal and disables the start while a run is open, with the reason", async () => {
        installFakeApi({ ...base(owner, () => memory({ onboarding: onboarding() })) });
        mount();
        const form = await screen.findByTestId("onboarding-form");
        expect(off(within(form).getByTestId("onboarding-start"))).toBe(true);
        expect(within(form).getByText("An onboarding run is still open, so a new one cannot start.")).toBeTruthy();
        expect(screen.getByTestId("onboarding-run").textContent).toBe("Latest onboarding run: awaiting_approval");
    });

    it("shows the API's error when nothing can be onboarded", async () => {
        installFakeApi({ ...base(owner, () => memory({})), [`POST /clients/${CLIENT.id}/onboarding`]: () => ({ status: 422, error: { code: "nothing_to_onboard", message: "Upload and extract at least one document, or give at least one web address, before onboarding." } }) });
        mount();
        const form = await screen.findByTestId("onboarding-form");
        fireEvent.click(within(form).getByTestId("onboarding-start"));
        expect((await screen.findByRole("alert")).textContent).toContain("Upload and extract at least one document");
    });
});

describe("onboarding strings", () => {
    it("defines every onboarding string in Kurdish and Arabic", () => {
        const keys = Object.keys(en).filter(k => k.startsWith("onb."));
        expect(keys.length).toBeGreaterThan(30);
        for (const k of keys) { expect((ckb as Record<string, string>)[k]?.length).toBeGreaterThan(0); expect((ar as Record<string, string>)[k]?.length).toBeGreaterThan(0); }
    });
});
