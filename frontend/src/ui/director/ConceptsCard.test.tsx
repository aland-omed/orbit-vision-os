import { render, screen, within } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../../auth/auth";
import { I18nProvider } from "../../i18n/i18n";
import { approvalCardSchema } from "../../api/director";
import { installFakeApi, OWNER } from "../../test/fakeApi";
import { approvalCard } from "../../test/directorFixtures";
import { approvalSubjectFromCard } from "./Cards";
import { ApprovalCardView } from "./ApprovalCard";

const uuid = "5a6b7c8d-9e0f-4a1b-8c2d-3e4f5a6b7c8d";
const conceptCard = (originality: Record<string, unknown>, sims: (number | null)[]) => {
    const card = approvalCard() as Record<string, unknown>;
    return approvalCardSchema.parse({
        ...card,
        approval: { ...(card["approval"] as object), kind: "concept" },
        concepts: { artifact_id: uuid, version: 2, items: sims.map((s, i) => ({ id: `c${i + 1}`, title: `Concept ${i + 1}`, hook: i === 0 ? "A hook" : null, similarity: s, flagged: s !== null && s >= 0.85 })), originality },
    });
};
const mount = (card: ReturnType<typeof conceptCard>) => {
    installFakeApi({ "GET /auth/me": () => ({ data: OWNER }) });
    return render(<I18nProvider><AuthProvider><MemoryRouter><ApprovalCardView subject={approvalSubjectFromCard(card)} /></MemoryRouter></AuthProvider></I18nProvider>);
};

describe("Director concepts card", () => {
    it("shows three concepts with the platform's originality score", async () => {
        mount(conceptCard({ status: "scored", reason: null, window_days: 180, compared_against: 7 }, [0.9, 0.2, 0]));
        const list = await screen.findByTestId("approval-concepts");
        const items = within(list).getAllByTestId("approval-concept");
        expect(items).toHaveLength(3);
        expect(within(items[0]!).getByTestId("originality-score").textContent).toContain("0.9");
        expect(within(items[0]!).getByTestId("originality-score").textContent).toContain("High similarity");
        expect(within(items[2]!).getByTestId("originality-score").textContent).toContain("0 (compared with 7");
    });

    it("shows not available with the reason, and no score, when the platform measured none", async () => {
        mount(conceptCard({ status: "not_available", reason: "Embeddings are not configured.", window_days: 180, compared_against: 0 }, [null, null, null]));
        const items = await screen.findAllByTestId("approval-concept");
        for (const i of items) expect(within(i).getByTestId("originality-na").textContent).toContain("Embeddings are not configured.");
        expect(screen.queryByTestId("originality-score")).toBeNull();
    });

    it("shows no concepts section on other approvals", async () => {
        const card = approvalCardSchema.parse(approvalCard());
        installFakeApi({ "GET /auth/me": () => ({ data: OWNER }) });
        render(<I18nProvider><AuthProvider><MemoryRouter><ApprovalCardView subject={approvalSubjectFromCard(card)} /></MemoryRouter></AuthProvider></I18nProvider>);
        await screen.findByTestId("approval-card");
        expect(screen.queryByTestId("approval-concepts")).toBeNull();
    });

    it("refuses a similarity outside -1..1 and an unknown status", () => {
        expect(() => conceptCard({ status: "scored", reason: null, window_days: 180, compared_against: 1 }, [1.7])).toThrow();
        expect(() => conceptCard({ status: "maybe", reason: null, window_days: 180, compared_against: 1 }, [0.1])).toThrow();
    });
});
