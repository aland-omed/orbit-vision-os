import { render, screen, fireEvent, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { installFakeApi, OWNER, CLIENT } from "../test/fakeApi";
import { KnowledgePage } from "./KnowledgePage";

const owner = { ...OWNER, permissions: [...OWNER.permissions, "manage-clients"] };
const mount = () => render(<I18nProvider><AuthProvider><ClientsProvider><MemoryRouter><KnowledgePage /></MemoryRouter></ClientsProvider></AuthProvider></I18nProvider>);
const id = (n: number) => `d0000000-0000-4000-8000-00000000000${n}`;
const doc = (status: string, extra: Record<string, unknown> = {}) => ({ id: id(1), title: "Menu", original_name: "menu.pdf", kind: "pdf", locale: "en", status, extractor: null, status_note: null, proposed_fact_count: 0, ...extra });
const fact = { id: id(2), client_id: CLIENT.id, lineage_id: id(3), version: 1, parent_id: null, subject: "Menu", attribute: "Hours", value: "9 to 5", locale: "en", source_ref: `document:${id(1)}#1`, checked_at: "2026-11-02T10:00:00Z", valid_from: null, valid_to: null, status: "suspected", approved_at: null, retrieval_status: "unapproved" };
const engine = (status: "ready" | "not_configured") => ({ embedding_provider: { status, reason: status === "ready" ? null : "OPENAI_API_KEY is not configured.", model: "text-embedding-3-small" }, indexed_facts: 0, eligible_facts: 0 });
const memory = (over: Record<string, unknown>) => ({ facts: [], assets: [], brand_kits: [], documents: [], glossary: [], lessons: [], engine: engine("not_configured"), coverage: { semantic_search: "not_available" }, ...over });
beforeEach(() => { localStorage.clear(); localStorage.setItem("orbit.clientFocus", CLIENT.id); });

describe("knowledge engine tab", () => {
    it("shows honest extraction states and the not-configured semantic search label", async () => {
        installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: memory({ documents: [doc("extractor_unavailable", { status_note: "pdftotext (poppler) is not installed" }), { ...doc("needs_manual_text"), id: id(4), title: "Photo", kind: "image" }] }) }) });
        mount();
        const rows = await screen.findAllByTestId("document-row");
        expect(within(rows[0]!).getByTestId("document-status").textContent).toBe("Extractor not installed");
        expect(within(rows[0]!).getByText("pdftotext (poppler) is not installed")).toBeTruthy();
        expect(within(rows[1]!).getByTestId("document-status").textContent).toBe("Needs text typed in");
        expect(screen.getByTestId("embedding-status").textContent).toContain("Semantic search is not available: OPENAI_API_KEY is not configured.");
    });

    it("uploads a document as multipart with an idempotency key and refreshes the status", async () => {
        let docs: unknown[] = [];
        const fake = installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: memory({ documents: docs }) }), [`POST /clients/${CLIENT.id}/documents`]: () => { docs = [doc("extracted")]; return { status: 201, data: { document: docs[0] } }; } });
        mount();
        const form = await screen.findByTestId("document-form");
        fireEvent.change(within(form).getByLabelText("Document title"), { target: { value: "Menu" } });
        fireEvent.change(within(form).getByLabelText("File (PDF, PNG, JPEG or WebP)"), { target: { files: [new File(["%PDF-1.4"], "menu.pdf", { type: "application/pdf" })] } });
        fireEvent.submit(form);
        await waitFor(() => expect(fake.calls.filter(c => c.method === "POST" && c.path.endsWith("/documents"))).toHaveLength(1));
        const sent = fake.fetchMock.mock.calls.find(([input]) => typeof input === "string" && input.endsWith("/documents"))?.[1];
        expect(sent?.body).toBeInstanceOf(FormData);
        expect((sent?.body as FormData).get("title")).toBe("Menu");
        expect(fake.calls.find(c => c.path.endsWith("/documents"))?.headers["idempotency-key"]).toBeTruthy();
        await waitFor(() => expect(screen.getByTestId("document-status").textContent).toBe("Text extracted"));
    });

    it("lists proposed facts as unapproved and approves the exact version only on click", async () => {
        let facts = [fact];
        const fake = installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: memory({ facts }) }), [`POST /clients/${CLIENT.id}/facts/${fact.id}/approve`]: () => { facts = [{ ...fact, status: "approved" }]; return { status: 201, data: { fact: facts[0] } }; } });
        mount();
        const row = await screen.findByTestId("proposed-fact");
        expect(within(row).getByText("9 to 5")).toBeTruthy();
        expect(fake.calls.some(c => c.path.endsWith("/approve"))).toBe(false);
        fireEvent.click(within(row).getByRole("button", { name: "Approve this version" }));
        await waitFor(() => expect(fake.calls.find(c => c.path.endsWith("/approve"))?.body).toEqual({ expected_version: 1 }));
        await waitFor(() => expect(screen.queryByTestId("proposed-fact")).toBeNull());
    });

    it("adds a glossary term and a lesson, and approves the lesson", async () => {
        let glossary: unknown[] = []; let lessons: unknown[] = [];
        const term = { id: id(5), term: "Qahwa", locale: "ckb", rule: "use", preferred: "قاوە", note: null };
        const lesson = { id: id(6), title: "No discounts", body: "Owner dislikes them", kind: "avoid", status: "suspected", source_ref: null };
        const fake = installFakeApi({ "GET /auth/me": () => ({ data: owner }), "GET /clients": () => ({ data: [CLIENT] }), [`GET /clients/${CLIENT.id}/memory`]: () => ({ data: memory({ glossary, lessons }) }),
            [`POST /clients/${CLIENT.id}/glossary`]: () => { glossary = [term]; return { status: 201, data: { glossary: term } }; },
            [`POST /clients/${CLIENT.id}/lessons`]: () => { lessons = [lesson]; return { status: 201, data: { lesson } }; },
            [`POST /clients/${CLIENT.id}/lessons/${lesson.id}/approve`]: () => { lessons = [{ ...lesson, status: "approved" }]; return { status: 201, data: { lesson: lessons[0] } }; } });
        mount();
        const g = await screen.findByTestId("glossary-form");
        fireEvent.change(within(g).getByLabelText("Term"), { target: { value: "Qahwa" } });
        fireEvent.click(screen.getByTestId("glossary-save"));
        await screen.findByTestId("glossary-row");
        expect(fake.calls.find(c => c.path.endsWith("/glossary"))?.body).toMatchObject({ term: "Qahwa", locale: "ckb", rule: "use", preferred: null });
        const l = screen.getByTestId("lesson-form");
        fireEvent.change(within(l).getByLabelText("Lesson title"), { target: { value: "No discounts" } });
        fireEvent.change(within(l).getByLabelText("What was learned"), { target: { value: "Owner dislikes them" } });
        fireEvent.click(screen.getByTestId("lesson-save"));
        const row = await screen.findByTestId("lesson-row");
        expect(within(row).getByText("Not approved")).toBeTruthy();
        fireEvent.click(within(row).getByRole("button", { name: "Approve this version" }));
        await waitFor(() => expect(within(screen.getByTestId("lesson-row")).getByText("Approved")).toBeTruthy());
    });
});
