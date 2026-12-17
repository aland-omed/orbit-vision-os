import { describe, expect, it } from "vitest";
import {
    alertsCard,
    approvalCard,
    runCard,
    sourcesCard,
    statusCard,
    systemCard,
    turn,
} from "../test/directorFixtures";
import { cardSchema, deltaSchema, parseCard, turnSchema } from "./director";

describe("Director card schemas (PROTOCOLS section 10)", () => {
    it.each([
        ["status", statusCard()],
        ["run", runCard()],
        ["approval", approvalCard()],
        ["sources", sourcesCard()],
        ["alerts", alertsCard()],
        ["system", systemCard()],
        ["system ai_paused", systemCard("ai_paused", false)],
    ])("accepts a stored %s card", (_name, card) => {
        expect(cardSchema.safeParse(card).success).toBe(true);
    });

    it("refuses extra keys anywhere, as Laravel's schema does", () => {
        expect(
            cardSchema.safeParse({ ...statusCard(), extra: 1 }).success,
        ).toBe(false);
        const run = runCard();
        expect(
            cardSchema.safeParse({ ...run, run: { ...run.run, secret: "x" } })
                .success,
        ).toBe(false);
    });

    it("refuses unknown types, codes, states and reason codes", () => {
        expect(
            cardSchema.safeParse({ ...statusCard(), type: "chart" }).success,
        ).toBe(false);
        expect(cardSchema.safeParse(systemCard("made_up")).success).toBe(false);
        const status = statusCard();
        expect(
            cardSchema.safeParse({
                ...status,
                roles: [{ ...status.roles[0], state: "thinking" }],
            }).success,
        ).toBe(false);
        expect(
            cardSchema.safeParse({
                ...approvalCard(),
                reason_codes: ["because"],
            }).success,
        ).toBe(false);
    });

    it("refuses duplicate approval actions and over-long strings", () => {
        expect(
            cardSchema.safeParse(
                approvalCard(undefined, ["approve", "approve"]),
            ).success,
        ).toBe(false);
        expect(
            cardSchema.safeParse(
                systemCard("turn_failed", false, undefined, "x".repeat(501)),
            ).success,
        ).toBe(false);
    });

    it("bounds lists like Laravel (roles 20)", () => {
        const status = statusCard();
        const roles = Array.from({ length: 21 }, (_, i) => ({
            ...status.roles[0],
            key: `role_${i}`,
        }));
        expect(cardSchema.safeParse({ ...status, roles }).success).toBe(false);
    });

    it("parseCard keeps an unreadable card as a labelled gap with its id", () => {
        const bad = { ...statusCard(), roles: "everyone" };
        expect(parseCard(bad)).toEqual({
            type: "unreadable",
            card_id: bad.card_id,
        });
        expect(parseCard(42)).toEqual({ type: "unreadable", card_id: null });
    });
});

describe("director.delta", () => {
    it("reads text parts, card stubs and status deltas", () => {
        expect(
            deltaSchema.parse({
                turn_id: "t",
                seq: 3,
                type: "text",
                part: 1,
                text: "ب",
            }),
        ).toMatchObject({ part: 1 });
        expect(
            deltaSchema.parse({
                turn_id: "t",
                seq: 4,
                type: "card",
                card: null,
                card_omitted: true,
                card_id: "c",
            }),
        ).toMatchObject({ card_omitted: true });
        expect(
            deltaSchema.parse({
                turn_id: "t",
                seq: null,
                type: "status",
                status: "test_mode",
                error: null,
            }),
        ).toMatchObject({ status: "test_mode" });
    });

    it("refuses a text delta without a seq and unknown statuses", () => {
        expect(
            deltaSchema.safeParse({
                turn_id: "t",
                seq: null,
                type: "text",
                text: "x",
            }).success,
        ).toBe(false);
        expect(
            deltaSchema.safeParse({
                turn_id: "t",
                seq: null,
                type: "status",
                status: "thinking",
            }).success,
        ).toBe(false);
    });
});

describe("turn", () => {
    it("reads Laravel's turn and tolerates null lists", () => {
        const parsed = turnSchema.parse(
            turn({ attachments: null, cards: null, reply_text: null }),
        );
        expect(parsed.attachments).toEqual([]);
        expect(parsed.cards).toEqual([]);
        expect(parsed.reply_text).toBe("");
    });
});
