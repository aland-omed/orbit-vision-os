import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { CLIENT, installFakeApi, OWNER } from "../test/fakeApi";
import { ClientsPage } from "./ClientsPage";

const owner = { ...OWNER, permissions: [...OWNER.permissions, "manage-clients"] };
const base = `/clients/${CLIENT.id}`;
const CONTRACT_ID = "a0000000-0000-4000-8000-000000000001";
const DELIVERABLE_ID = "a0000000-0000-4000-8000-000000000002";
const contract = { id: CONTRACT_ID, title: "Retainer", starts_on: "2026-01-01", ends_on: null, period_unit: "month", value: { amount: "1500.00", currency: "USD", minor: 150000 }, status: "active", notes: null, deliverables: [{ id: DELIVERABLE_ID, contract_id: CONTRACT_ID, kind: "reel", quantity_per_period: 4 }] };
const rollup = { contract_id: CONTRACT_ID, as_of: "2026-02-10", periods: [{ period_start: "2026-01-01", period_end: "2026-02-01", deliverables: [{ deliverable_id: DELIVERABLE_ID, kind: "reel", quantity_per_period: 4, carried_in: 0, adjusted: 0, owed: 4, planned: 0, delivered: 6, approved: 0, carried_out: 0, remaining: 0, overdelivered: 2 }] }] };
const mount = () => render(<I18nProvider><AuthProvider><ClientsProvider><MemoryRouter><ClientsPage /></MemoryRouter></ClientsProvider></AuthProvider></I18nProvider>);
const emptyRoutes = {
    "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }),
    [`GET ${base}/contacts`]: () => ({ data: { contacts: [] } }), [`GET ${base}/contracts`]: () => ({ data: { contracts: [] } }),
    [`GET ${base}/work`]: () => ({ data: { runs: [] } }), [`GET ${base}/archive`]: () => ({ data: { artifacts: [] } }),
    [`GET ${base}/creative`]: () => ({ data: { handoffs: [] } }), "GET /costs": () => ({ data: { estimate: true, note: "n", has_more: false, totals: { usd_estimate: "0.000000", by_provider: [], by_client: [] }, entries: [] } }),
};
beforeEach(() => { localStorage.clear(); localStorage.setItem("orbit.clientFocus", CLIENT.id); });

describe("client detail tabs", () => {
    it("shows the six tabs and honest empty states read from the API", async () => {
        const fake = installFakeApi(emptyRoutes);
        mount();
        await screen.findByTestId("client-detail");
        expect(screen.getAllByRole("tab").map(t => t.textContent)).toEqual(["Overview", "Knowledge", "Contract", "Work", "Archive", "Costs"]);
        await screen.findByText("No contacts yet");
        fireEvent.click(screen.getByRole("tab", { name: "Contract" }));
        await screen.findByText("No contracts yet");
        fireEvent.click(screen.getByRole("tab", { name: "Work" }));
        await screen.findByText("No runs for this client yet");
        fireEvent.click(screen.getByRole("tab", { name: "Archive" }));
        await screen.findByText("No approved artifacts yet"); await screen.findByText("No creative handoffs yet");
        fireEvent.click(screen.getByRole("tab", { name: "Costs" }));
        await screen.findByText("No spend recorded for this client");
        expect(fake.calls.find(c => c.path === "/costs")?.query.get("client")).toBe(CLIENT.id);
    });

    it("renders the contract, the period rollup and records a ledger entry with an idempotency key", async () => {
        let entries: unknown[] = [];
        const fake = installFakeApi({
            ...emptyRoutes,
            [`GET ${base}/contracts`]: () => ({ data: { contracts: [contract] } }),
            [`GET ${base}/contracts/${CONTRACT_ID}/rollup`]: () => ({ data: rollup }),
            [`GET ${base}/contracts/${CONTRACT_ID}/ledger`]: () => ({ data: { entries } }),
            [`POST ${base}/contracts/${CONTRACT_ID}/ledger`]: req => { const b = req.body as Record<string, unknown>; const entry = { id: "a0000000-0000-4000-8000-000000000009", contract_id: CONTRACT_ID, deliverable_id: DELIVERABLE_ID, period_start: "2026-01-01", occurred_on: String(b.on), entry_type: b.entry_type, quantity: b.quantity, reason: b.reason, created_at: null }; entries = [entry]; return { status: 201, data: { entry } }; },
        });
        mount();
        fireEvent.click(await screen.findByRole("tab", { name: "Contract" }));
        const table = await screen.findByTestId("rollup-table");
        const row = within(table).getAllByRole("row")[1] as HTMLElement;
        expect(within(row).getAllByRole("cell").map(c => c.textContent)).toEqual(["2026-01-01", "reel", "4", "0", "6", "0", "0", "0", "0", "0", "2"]);
        expect(screen.getByText(/1500\.00 USD/)).toBeTruthy();
        await screen.findByText("No ledger entries yet");
        fireEvent.change(screen.getByLabelText("Quantity (adjustments may be negative)"), { target: { value: "2" } });
        fireEvent.change(screen.getByLabelText("Date"), { target: { value: "2026-02-05" } });
        fireEvent.change(screen.getByLabelText("Reason"), { target: { value: "Posted on Instagram" } });
        fireEvent.click(screen.getByTestId("entry-save"));
        await waitFor(() => expect(fake.calls.filter(c => c.method === "POST" && c.path.endsWith("/ledger"))).toHaveLength(1));
        const post = fake.calls.find(c => c.method === "POST");
        expect(post?.body).toMatchObject({ deliverable_id: DELIVERABLE_ID, entry_type: "delivered", quantity: 2, on: "2026-02-05", reason: "Posted on Instagram" });
        expect(post?.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        await screen.findByText(/Posted on Instagram/);
    });

    it("hides financial data from a non-owner and says so", async () => {
        installFakeApi({ ...emptyRoutes, "GET /auth/me": () => ({ data: { ...OWNER, role: "producer", permissions: ["view-office", "manage-clients"] } }) });
        mount();
        fireEvent.click(await screen.findByRole("tab", { name: "Contract" }));
        await screen.findByText("Only the owner can view and edit this.");
        fireEvent.click(screen.getByRole("tab", { name: "Costs" }));
        await screen.findByText("You do not have permission to view costs.");
    });
});
