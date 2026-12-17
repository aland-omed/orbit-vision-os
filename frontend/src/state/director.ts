import {
    type Attachment,
    type Card,
    type Delta,
    OPEN_TURN,
    parseCard,
    type Turn,
    type TurnStatus,
    type UnreadableCard,
} from "../api/director";

/**
 * The Director chat state (docs/PROTOCOLS.md section 10). Two sources:
 *
 * - `GET /director/turns` (and the turn a `POST` returns): Laravel's stored copy, authoritative;
 * - `director.delta` broadcasts on `private-director.{user_id}`: text chunks by `seq` (a chunk
 *   split by size shares its `seq` and carries a `part` index), card copies, status changes.
 *
 * Merging the two without duplicating text: Laravel broadcasts a delta after the transaction that
 * stored it commits, so a delta that arrived before a history request was sent is already in that
 * answer's `reply_text`. A delta that arrived while the request was in flight may or may not be;
 * it counts as included when `reply_text` ends with the chunks up to it. When the turn carries
 * `last_delta_seq` (not in the contract yet) that is used instead. Once a turn has ended its stored
 * copy replaces every live chunk.
 *
 * The reducer is pure; `DirectorProvider` performs the fetches it asks for (`refetch`).
 */

export type ShownCard = Card | UnreadableCard;

export interface LiveChunk {
    /** Parts by index; a chunk split by size is concatenated in part order. */
    parts: Record<number, string>;
    /** Receive serial of the newest part, compared with the history request mark. */
    rx: number;
}

export interface TurnView {
    id: string;
    status: TurnStatus;
    text: string;
    attachments: Attachment[];
    createdAt: string | null;
    finishedAt: string | null;
    accountingStatus?: string;
    error: { code: string; message: string } | null;
    /** `reply_text` of the newest stored copy. */
    stored: string;
    /** Highest `seq` known to be inside `stored` (0 when none). */
    storedSeq: number;
    /** Live text chunks with a `seq` above `storedSeq`. */
    live: Record<number, LiveChunk>;
    cards: ShownCard[];
    /** True once a stored copy has been read; a turn known only from deltas is false. */
    fromServer: boolean;
}

export interface DirectorState {
    /** Turns oldest first. */
    order: string[];
    turns: Record<string, TurnView>;
    loaded: boolean;
    loadError: string | null;
    /** Receive serial: bumped by every delta. */
    rx: number;
    /** Bumped when the stored copy must be read again (an omitted card, a gap, an ended turn). */
    refetch: number;
}

export type DirectorAction =
    /** A history request is being sent; `mark` is the `rx` at that moment. */
    | { type: "history"; turns: Turn[]; mark: number }
    | { type: "historyFailed"; reason: string }
    /** One stored turn (a POST answer). */
    | { type: "turn"; turn: Turn; mark: number }
    | { type: "delta"; delta: Delta }
    /** The channel re-subscribed: anything sent meanwhile is read from the store. */
    | { type: "resync" }
    | { type: "reset" };

export const initialDirectorState: DirectorState = {
    order: [],
    turns: {},
    loaded: false,
    loadError: null,
    rx: 0,
    refetch: 0,
};

export function isOpen(status: TurnStatus): boolean {
    return OPEN_TURN.has(status);
}

/** A chunk's text: its parts in index order. */
export function chunkText(chunk: LiveChunk): string {
    return Object.keys(chunk.parts)
        .map(Number)
        .sort((a, b) => a - b)
        .map((i) => chunk.parts[i])
        .join("");
}

function sortedSeqs(live: Record<number, LiveChunk>): number[] {
    return Object.keys(live)
        .map(Number)
        .sort((a, b) => a - b);
}

/** The text shown for a turn: the stored reply, then the live chunks after it in `seq` order. */
export function turnText(turn: TurnView): string {
    return (
        turn.stored +
        sortedSeqs(turn.live)
            .map((s) => chunkText(turn.live[s] as LiveChunk))
            .join("")
    );
}

/** True when the live chunks above the stored copy are not consecutive (a broadcast was missed). */
export function hasGap(turn: TurnView): boolean {
    let expected = turn.storedSeq + 1;
    for (const s of sortedSeqs(turn.live)) {
        if (s !== expected) return true;
        expected += 1;
    }
    return false;
}

function cardId(card: ShownCard): string | null {
    return card.card_id;
}

function mergeCards(current: ShownCard[], incoming: ShownCard[]): ShownCard[] {
    const out = [...current];
    for (const card of incoming) {
        const id = cardId(card);
        const at = id === null ? -1 : out.findIndex((c) => cardId(c) === id);
        if (at === -1) out.push(card);
        else if (out[at]?.type === "unreadable" && card.type !== "unreadable")
            out[at] = card;
    }
    return out;
}

/**
 * The highest `seq` of `live` that the stored reply already contains. Chunks received before the
 * request was sent are in it; for later ones, the longest consecutive run ending at a candidate
 * must be a suffix of the reply.
 */
export function includedSeq(
    stored: string,
    live: Record<number, LiveChunk>,
    mark: number,
    lastDeltaSeq?: number,
): number {
    if (lastDeltaSeq !== undefined) return lastDeltaSeq;
    const seqs = sortedSeqs(live);
    let floor = 0;
    for (const s of seqs)
        if ((live[s] as LiveChunk).rx <= mark) floor = Math.max(floor, s);
    for (let i = seqs.length - 1; i >= 0; i--) {
        const candidate = seqs[i] as number;
        if (candidate <= floor) break;
        // The consecutive run of chunks ending at the candidate.
        let start = i;
        while (start > 0 && seqs[start - 1] === (seqs[start] as number) - 1)
            start -= 1;
        const run = seqs
            .slice(start, i + 1)
            .map((s) => chunkText(live[s] as LiveChunk))
            .join("");
        if (run !== "" && stored.endsWith(run)) return candidate;
    }
    return floor;
}

function fromStored(
    turn: Turn,
    previous: TurnView | undefined,
    mark: number,
): TurnView {
    const cards = turn.cards.map(parseCard);
    const open = isOpen(turn.status);
    let live: Record<number, LiveChunk> = {};
    let storedSeq = 0;
    if (open && previous) {
        storedSeq = Math.max(
            previous.fromServer ? previous.storedSeq : 0,
            includedSeq(
                turn.reply_text,
                previous.live,
                mark,
                turn.last_delta_seq,
            ),
        );
        for (const [s, chunk] of Object.entries(previous.live))
            if (Number(s) > storedSeq) live[Number(s)] = chunk;
    } else if (!open) {
        // An ended turn's stored copy is complete: no live chunk is kept.
        live = {};
        storedSeq = turn.last_delta_seq ?? Number.MAX_SAFE_INTEGER;
    }
    // A status already seen live that is newer than this copy (an interrupt that landed after the
    // read) wins over an open stored status.
    const status =
        previous && open && !isOpen(previous.status)
            ? previous.status
            : turn.status;
    return {
        id: turn.id,
        status,
        text: turn.text,
        attachments: turn.attachments,
        createdAt: turn.created_at,
        finishedAt: turn.finished_at,
        accountingStatus: turn.accounting_status,
        error: status === turn.status ? turn.error : (previous?.error ?? null),
        stored: turn.reply_text,
        storedSeq,
        live,
        // Stored cards first (their order), then anything only seen live so far.
        cards: mergeCards(cards, previous?.cards ?? []),
        fromServer: true,
    };
}

function placeholder(id: string): TurnView {
    return {
        id,
        status: "running",
        text: "",
        attachments: [],
        createdAt: null,
        finishedAt: null,
        error: null,
        stored: "",
        storedSeq: 0,
        live: {},
        cards: [],
        fromServer: false,
    };
}

function withTurn(state: DirectorState, view: TurnView): DirectorState {
    const known = view.id in state.turns;
    return {
        ...state,
        turns: { ...state.turns, [view.id]: view },
        order: known ? state.order : [...state.order, view.id],
    };
}

function sortOrder(turns: Record<string, TurnView>, order: string[]): string[] {
    // Stored turns by creation time; a turn known only from deltas keeps its arrival place at the end.
    const index = new Map(order.map((id, i) => [id, i]));
    return [...order].sort((a, b) => {
        const ta = turns[a]?.createdAt ?? null;
        const tb = turns[b]?.createdAt ?? null;
        if (ta !== null && tb !== null && ta !== tb) return ta < tb ? -1 : 1;
        if (ta === null && tb !== null) return 1;
        if (tb === null && ta !== null) return -1;
        return (index.get(a) ?? 0) - (index.get(b) ?? 0);
    });
}

function applyDelta(state: DirectorState, delta: Delta): DirectorState {
    const rx = state.rx + 1;
    const base = { ...state, rx };
    const turn = state.turns[delta.turn_id] ?? placeholder(delta.turn_id);
    const unknown = !(delta.turn_id in state.turns);
    switch (delta.type) {
        case "text": {
            // At or below the stored copy, or an ended turn: already in the stored reply.
            if (
                delta.seq <= turn.storedSeq ||
                (turn.fromServer && !isOpen(turn.status))
            )
                return base;
            const part = delta.part ?? 0;
            const chunk = turn.live[delta.seq];
            if (chunk && chunk.parts[part] !== undefined) return base;
            const next: TurnView = {
                ...turn,
                live: {
                    ...turn.live,
                    [delta.seq]: {
                        parts: { ...(chunk?.parts ?? {}), [part]: delta.text },
                        rx,
                    },
                },
            };
            const out = withTurn(base, next);
            // A missed broadcast, or a turn this page has not read yet: read the stored copy.
            return hasGap(next) || unknown
                ? { ...out, refetch: out.refetch + 1 }
                : out;
        }
        case "card": {
            if (
                delta.card === null ||
                delta.card === undefined ||
                delta.card_omitted === true
            ) {
                // Too large to broadcast: Laravel's stored copy has it.
                return { ...withTurn(base, turn), refetch: base.refetch + 1 };
            }
            const card = parseCard(delta.card);
            const out = withTurn(base, {
                ...turn,
                cards: mergeCards(turn.cards, [card]),
            });
            return card.type === "unreadable" || unknown
                ? { ...out, refetch: out.refetch + 1 }
                : out;
        }
        case "status": {
            // An ended turn never reopens from a late status delta.
            if (turn.fromServer && !isOpen(turn.status) && isOpen(delta.status))
                return base;
            const next: TurnView = {
                ...turn,
                status: delta.status,
                error: delta.error !== undefined ? delta.error : turn.error,
            };
            const out = withTurn(base, next);
            // An ended turn: its final reply and cards are read from the store.
            return !isOpen(delta.status) || unknown
                ? { ...out, refetch: out.refetch + 1 }
                : out;
        }
    }
}

export function directorReducer(
    state: DirectorState,
    action: DirectorAction,
): DirectorState {
    switch (action.type) {
        case "history": {
            const turns = { ...state.turns };
            const order = [...state.order];
            for (const t of action.turns) {
                if (!(t.id in turns)) order.push(t.id);
                turns[t.id] = fromStored(t, turns[t.id], action.mark);
            }
            return {
                ...state,
                turns,
                order: sortOrder(turns, order),
                loaded: true,
                loadError: null,
            };
        }
        case "historyFailed":
            return { ...state, loadError: action.reason };
        case "turn": {
            const next = withTurn(
                state,
                fromStored(
                    action.turn,
                    state.turns[action.turn.id],
                    action.mark,
                ),
            );
            return { ...next, order: sortOrder(next.turns, next.order) };
        }
        case "delta":
            return applyDelta(state, action.delta);
        case "resync":
            return { ...state, refetch: state.refetch + 1 };
        case "reset":
            return initialDirectorState;
    }
}

/** The newest turn that is still starting or running, if any. */
export function openTurn(state: DirectorState): TurnView | null {
    for (let i = state.order.length - 1; i >= 0; i--) {
        const turn = state.turns[state.order[i] as string];
        if (turn && isOpen(turn.status)) return turn;
    }
    return null;
}

/** The newest turn, open or not. */
export function lastTurn(state: DirectorState): TurnView | null {
    const id = state.order[state.order.length - 1];
    return id === undefined ? null : (state.turns[id] ?? null);
}
