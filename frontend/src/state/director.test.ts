import { describe, expect, it } from "vitest";
import { type Delta, turnSchema } from "../api/director";
import {
    approvalCard,
    runCard,
    statusCard,
    systemCard,
    TURN_ID,
    TURN_ID_2,
    turn,
} from "../test/directorFixtures";
import {
    type DirectorAction,
    type DirectorState,
    directorReducer,
    includedSeq,
    initialDirectorState,
    openTurn,
    turnText,
} from "./director";

const T = (o: Record<string, unknown> = {}) => turnSchema.parse(turn(o));
const text = (seq: number, value: string, part?: number): Delta =>
    part === undefined
        ? { turn_id: TURN_ID, seq, type: "text", text: value }
        : { turn_id: TURN_ID, seq, type: "text", text: value, part };

function run(
    actions: DirectorAction[],
    from: DirectorState = initialDirectorState,
): DirectorState {
    return actions.reduce(directorReducer, from);
}
const shown = (s: DirectorState, id = TURN_ID) => turnText(s.turns[id]!);
const running = T({ status: "running", reply_text: "", finished_at: null });

describe("director reducer: history", () => {
    it("rebuilds the conversation oldest first from GET /director/turns (newest first)", () => {
        const s = run([
            {
                type: "history",
                mark: 0,
                turns: [
                    T({
                        id: TURN_ID_2,
                        created_at: "2026-11-02T08:00:00.000000Z",
                        text: "second",
                    }),
                    T({
                        id: TURN_ID,
                        created_at: "2026-11-02T07:00:00.000000Z",
                        text: "first",
                        reply_text: "Hello",
                    }),
                ],
            },
        ]);
        expect(s.loaded).toBe(true);
        expect(s.order).toEqual([TURN_ID, TURN_ID_2]);
        expect(shown(s)).toBe("Hello");
    });

    it("parses stored cards one by one and keeps a bad one as unreadable", () => {
        const s = run([
            {
                type: "history",
                mark: 0,
                turns: [T({ cards: [statusCard(), { type: "status" }] })],
            },
        ]);
        expect(s.turns[TURN_ID]!.cards.map((c) => c.type)).toEqual([
            "status",
            "unreadable",
        ]);
    });
});

describe("director reducer: live text", () => {
    it("streams chunks in seq order and parts in part order", () => {
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            { type: "delta", delta: text(1, "Researcher ") },
            { type: "delta", delta: text(2, "ئێستا", 1) },
            { type: "delta", delta: text(2, "is working ", 0) },
            { type: "delta", delta: text(3, ".") },
        ]);
        expect(shown(s)).toBe("Researcher is working ئێستا.");
    });

    it("ignores a repeated delta (same seq and part)", () => {
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            { type: "delta", delta: text(1, "A") },
            { type: "delta", delta: text(1, "A") },
        ]);
        expect(shown(s)).toBe("A");
    });

    it("asks for the stored copy when a seq is missing", () => {
        const before = run([{ type: "turn", turn: running, mark: 0 }]);
        const s = run([{ type: "delta", delta: text(1, "A") }], before);
        expect(s.refetch).toBe(before.refetch);
        const gap = run([{ type: "delta", delta: text(3, "C") }], s);
        expect(gap.refetch).toBe(s.refetch + 1);
    });

    it("creates a turn known only from deltas and asks for its stored copy", () => {
        const s = run([{ type: "delta", delta: text(1, "Hi") }]);
        expect(s.order).toEqual([TURN_ID]);
        expect(s.refetch).toBe(1);
        expect(shown(s)).toBe("Hi");
    });
});

describe("director reducer: backfill dedupe", () => {
    it("a delta received before the request was sent is inside the stored reply", () => {
        const live = run([
            { type: "turn", turn: running, mark: 0 },
            { type: "delta", delta: text(1, "Hello ") },
            { type: "delta", delta: text(2, "there") },
        ]);
        // The read was sent after both deltas arrived.
        const s = run(
            [
                {
                    type: "history",
                    mark: live.rx,
                    turns: [
                        T({
                            status: "running",
                            reply_text: "Hello there",
                            finished_at: null,
                        }),
                    ],
                },
            ],
            live,
        );
        expect(shown(s)).toBe("Hello there");
        // A late repeat of seq 2 adds nothing; seq 3 is appended once.
        const after = run(
            [
                { type: "delta", delta: text(2, "there") },
                { type: "delta", delta: text(3, "!") },
            ],
            s,
        );
        expect(shown(after)).toBe("Hello there!");
    });

    it("a delta received while the read was in flight counts as included when the reply ends with it", () => {
        const sent = run([
            { type: "turn", turn: running, mark: 0 },
            { type: "delta", delta: text(1, "One. ") },
        ]);
        const mark = sent.rx;
        const inFlight = run(
            [
                { type: "delta", delta: text(2, "Two. ") },
                { type: "delta", delta: text(3, "Three.") },
            ],
            sent,
        );
        // The store had committed seq 2 when it answered, not seq 3.
        const s = run(
            [
                {
                    type: "history",
                    mark,
                    turns: [
                        T({
                            status: "running",
                            reply_text: "One. Two. ",
                            finished_at: null,
                        }),
                    ],
                },
            ],
            inFlight,
        );
        expect(shown(s)).toBe("One. Two. Three.");
    });

    it("a delta the reply does not contain is appended", () => {
        const sent = run([{ type: "turn", turn: running, mark: 0 }]);
        const inFlight = run([{ type: "delta", delta: text(1, "Late") }], sent);
        const s = run(
            [
                {
                    type: "history",
                    mark: sent.rx,
                    turns: [
                        T({
                            status: "running",
                            reply_text: "",
                            finished_at: null,
                        }),
                    ],
                },
            ],
            inFlight,
        );
        expect(shown(s)).toBe("Late");
    });

    it("uses last_delta_seq when the stored turn carries it", () => {
        expect(
            includedSeq(
                "x",
                {
                    1: { parts: { 0: "x" }, rx: 9 },
                    2: { parts: { 0: "y" }, rx: 9 },
                },
                0,
                1,
            ),
        ).toBe(1);
    });

    it("an ended turn's stored copy replaces every live chunk", () => {
        const live = run([
            { type: "turn", turn: running, mark: 0 },
            { type: "delta", delta: text(1, "partial") },
        ]);
        const s = run(
            [
                {
                    type: "history",
                    mark: 0,
                    turns: [T({ reply_text: "The full answer." })],
                },
            ],
            live,
        );
        expect(shown(s)).toBe("The full answer.");
        // Deltas for an ended turn are already in its stored reply.
        expect(shown(run([{ type: "delta", delta: text(2, "more") }], s))).toBe(
            "The full answer.",
        );
    });
});

describe("director reducer: cards and status", () => {
    it("adds a broadcast card once, by card_id, and keeps stored order on backfill", () => {
        const run1 = runCard();
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            {
                type: "delta",
                delta: { turn_id: TURN_ID, seq: 2, type: "card", card: run1 },
            },
            {
                type: "delta",
                delta: { turn_id: TURN_ID, seq: 2, type: "card", card: run1 },
            },
        ]);
        expect(s.turns[TURN_ID]!.cards).toHaveLength(1);
        const st = statusCard();
        const back = run(
            [
                {
                    type: "history",
                    mark: s.rx,
                    turns: [
                        T({
                            status: "running",
                            finished_at: null,
                            cards: [st, run1],
                        }),
                    ],
                },
            ],
            s,
        );
        expect(back.turns[TURN_ID]!.cards.map((c) => c.card_id)).toEqual([
            st.card_id,
            run1.card_id,
        ]);
    });

    it("an omitted card is read from the store", () => {
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            {
                type: "delta",
                delta: {
                    turn_id: TURN_ID,
                    seq: 1,
                    type: "card",
                    card: null,
                    card_omitted: true,
                    card_id: "x",
                },
            },
        ]);
        expect(s.refetch).toBe(1);
        expect(s.turns[TURN_ID]!.cards).toHaveLength(0);
    });

    it("an ended status reads the final copy; a late running status never reopens it", () => {
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            {
                type: "delta",
                delta: {
                    turn_id: TURN_ID,
                    type: "status",
                    status: "interrupted",
                    error: {
                        code: "interrupted",
                        message: "Interrupted by the user.",
                    },
                },
            },
        ]);
        expect(s.turns[TURN_ID]!.status).toBe("interrupted");
        expect(s.refetch).toBe(1);
        expect(openTurn(s)).toBeNull();
        const stored = run(
            [
                {
                    type: "history",
                    mark: s.rx,
                    turns: [
                        T({
                            status: "interrupted",
                            error: {
                                code: "interrupted",
                                message: "Interrupted by the user.",
                            },
                        }),
                    ],
                },
            ],
            s,
        );
        const late = run(
            [
                {
                    type: "delta",
                    delta: {
                        turn_id: TURN_ID,
                        type: "status",
                        status: "running",
                    },
                },
            ],
            stored,
        );
        expect(late.turns[TURN_ID]!.status).toBe("interrupted");
    });

    it("an interrupt seen live wins over an older open copy", () => {
        const s = run([
            { type: "turn", turn: running, mark: 0 },
            {
                type: "delta",
                delta: {
                    turn_id: TURN_ID,
                    type: "status",
                    status: "interrupted",
                    error: null,
                },
            },
            { type: "history", mark: 0, turns: [running] },
        ]);
        expect(s.turns[TURN_ID]!.status).toBe("interrupted");
    });

    it("a test-mode turn keeps Laravel's system card", () => {
        const s = run([
            {
                type: "turn",
                mark: 0,
                turn: T({
                    status: "test_mode",
                    cards: [systemCard()],
                    error: { code: "director_not_connected", message: "x" },
                }),
            },
        ]);
        const card = s.turns[TURN_ID]!.cards[0];
        expect(card?.type === "system" && card.test_mode).toBe(true);
        expect(openTurn(s)).toBeNull();
    });

    it("an approval card from the store renders from its schema", () => {
        const s = run([
            {
                type: "history",
                mark: 0,
                turns: [T({ cards: [approvalCard()] })],
            },
        ]);
        expect(s.turns[TURN_ID]!.cards[0]?.type).toBe("approval");
    });
});
