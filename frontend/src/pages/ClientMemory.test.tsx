import { render, screen, fireEvent, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { installFakeApi, OWNER, CLIENT } from "../test/fakeApi";
import { ClientsPage } from "./ClientsPage";
import { KnowledgePage } from "./KnowledgePage";
const owner = { ...OWNER, permissions: [...OWNER.permissions, "manage-clients"] };
const mount = (page: React.ReactNode) => render(<I18nProvider><AuthProvider><ClientsProvider><MemoryRouter>{page}</MemoryRouter></ClientsProvider></AuthProvider></I18nProvider>);
beforeEach(() => { localStorage.clear(); });

describe("client memory owner workflow", () => {
    it("creates a real client request and refreshes the client directory", async () => {
        let added = false;
        const client = { ...CLIENT, updated_at: "2026-11-02T10:00:00.000000Z" };
        const fake = installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: added ? [client] : [] }), "POST /clients": () => { added = true; return { status: 201, data: client }; } });
        mount(<ClientsPage />);
        await screen.findByTestId("client-save");
        fireEvent.change(screen.getByTestId("client-name"), { target: { value: "Zagros Coffee" } });
        fireEvent.click(screen.getByTestId("client-save"));
        await waitFor(() => expect(fake.calls.filter(c => c.method === "POST" && c.path === "/clients")).toHaveLength(1));
        expect(fake.calls.find(c => c.method === "POST")?.body).toMatchObject({ name: "Zagros Coffee", languages: ["ckb"], timezone: "Asia/Baghdad" });
        await screen.findByRole("tab", { name: "Knowledge" });
    });
    it("saves a fact as unapproved and explicitly approves its exact version", async () => {
        localStorage.setItem("orbit.clientFocus", CLIENT.id);
        let facts: Record<string, unknown>[] = [];
        const row = { id: "d0000000-0000-4000-8000-000000000001", client_id: CLIENT.id, lineage_id: "e0000000-0000-4000-8000-000000000001", version: 1, parent_id: null, subject: "Cafe", attribute: "Hours", value: "9–5", locale: "ckb", source_ref: "Owner interview", checked_at: "2026-11-02T10:00:00Z", valid_from: null, valid_to: null, status: "suspected", approved_at: null, retrieval_status: "unapproved" };
        const fake = installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: { facts, assets: [], brand_kits: [], coverage: { semantic_search: "not_available" } } }), [`POST /clients/${CLIENT.id}/facts`]: () => { facts = [row]; return { status: 201, data: { fact: row } }; }, [`POST /clients/${CLIENT.id}/facts/${row.id}/approve`]: () => { facts = [{ ...row, status: "approved", retrieval_status: "current", approved_at: "2026-11-02T11:00:00Z" }]; return { data: { fact: facts[0] } }; } });
        mount(<KnowledgePage />);
        await screen.findByTestId("fact-save");
        for (const [label,value] of [["Subject or product","Cafe"],["Fact name","Hours"],["Value","9–5"],["Source or evidence reference","Owner interview"],["Source checked at","2026-11-02T10:00"]]) fireEvent.change(screen.getByLabelText(label!, { exact: true }), { target: { value } });
        fireEvent.click(screen.getByTestId("fact-save"));
        const approve = await screen.findByRole("button", { name: "Approve this version" });
        fireEvent.click(approve);
        await waitFor(() => expect(fake.calls.some(c => c.path.endsWith("/approve") && (c.body as { expected_version: number }).expected_version === 1)).toBe(true));
        await screen.findByText(/Approved.*current/);
    });
});
