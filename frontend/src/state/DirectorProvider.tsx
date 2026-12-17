import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useReducer,
    useRef,
    useState,
} from "react";
import {
    ATTACHMENTS_MAX,
    type Attachment,
    attachmentSchema,
    deltaSchema,
    fetchTurns,
    interruptTurn,
    startTurn,
} from "../api/director";
import { ApiError } from "../api/http";
import { fetchRolePanel } from "../api/roles";
import { useAuth } from "../auth/auth";
import { connectPrivateChannel, reverbConfig } from "../realtime/officeChannel";
import {
    type DirectorState,
    directorReducer,
    initialDirectorState,
} from "./director";
import { draftKey, pendingKey, readDraft, writeDraft } from "./draftStorage";
import type { RealtimeStatus } from "./EventsProvider";

/** The agent service as Laravel's readiness check sees it (`GET /roles/director`, `ask.agent`). */
export type AgentReadiness = "live" | "test_mode" | "unreachable" | null;

export interface Draft {
    text: string;
    attachments: Attachment[];
}

export type SendResult =
    | { ok: true }
    | {
          ok: false;
          code: string;
          message: string;
          fields?: Record<string, string[]> | undefined;
      };

export interface DirectorContextValue {
    state: DirectorState;
    realtime: RealtimeStatus;
    agent: AgentReadiness;
    draft: Draft;
    setDraft: (draft: Draft) => void;
    /** Adds an attachment to the draft (at most five, no duplicates); false when it did not fit. */
    attach: (attachment: Attachment) => boolean;
    send: () => Promise<SendResult>;
    interrupt: (turnId: string) => Promise<SendResult>;
    reload: () => void;
    /** Asks the Director pane to show the approvals waiting (the owner-desk badge, the panel). */
    focusApprovals: (approvalId?: string | null) => void;
    approvalFocus: { id: string | null; n: number };
}

const DirectorContext = createContext<DirectorContextValue | null>(null);

const EMPTY_DRAFT: Draft = { text: "", attachments: [] };

function readStoredDraft(user: string | number): Draft {
    const raw = readDraft(draftKey("director", "draft", user));
    if (typeof raw !== "object" || raw === null) return EMPTY_DRAFT;
    const text = "text" in raw && typeof raw.text === "string" ? raw.text : "";
    const list =
        "attachments" in raw && Array.isArray(raw.attachments)
            ? raw.attachments
            : [];
    const attachments = list
        .map((a) => attachmentSchema.safeParse(a))
        .flatMap((p) => (p.success ? [p.data] : []))
        .slice(0, ATTACHMENTS_MAX);
    return { text, attachments };
}

function failure(err: unknown): SendResult {
    if (err instanceof ApiError)
        return {
            ok: false,
            code: err.code,
            message: err.message,
            fields: err.fields,
        };
    return {
        ok: false,
        code: "network",
        message: err instanceof Error ? err.message : String(err),
    };
}

/**
 * Wires the Director reducer to `GET /director/turns`, the `director.{user}` channel and the
 * composer's writes. Mounted above both panes so a narrow layout's tab switch keeps the chat.
 */
export function DirectorProvider({ children }: { children: ReactNode }) {
    const { user } = useAuth();
    // Everything here is one person's (drafts, keys, channel): a different user starts over.
    return (
        <UserDirectorProvider key={String(user?.id ?? "anonymous")}>
            {children}
        </UserDirectorProvider>
    );
}

function UserDirectorProvider({ children }: { children: ReactNode }) {
    const { user } = useAuth();
    const userId = user?.id ?? "anonymous";
    const [state, dispatch] = useReducer(directorReducer, initialDirectorState);
    const stateRef = useRef(state);
    useEffect(() => {
        stateRef.current = state;
    }, [state]);
    const [realtime, setRealtime] = useState<RealtimeStatus>(() =>
        reverbConfig() ? "connecting" : "unconfigured",
    );
    const [agent, setAgent] = useState<AgentReadiness>(null);
    const [draft, setDraftState] = useState<Draft>(() =>
        readStoredDraft(userId),
    );
    const [approvalFocus, setApprovalFocus] = useState<{
        id: string | null;
        n: number;
    }>({ id: null, n: 0 });

    const disposed = useRef(false);
    useEffect(() => {
        disposed.current = false;
        return () => {
            disposed.current = true;
        };
    }, []);

    // History: one read in flight; a request made meanwhile runs once more when it lands.
    const inFlight = useRef(false);
    const again = useRef(false);
    const load = useCallback(() => {
        const run = () => {
            if (inFlight.current) {
                again.current = true;
                return;
            }
            inFlight.current = true;
            // Deltas received before this request was sent are inside its answer (docs: director.ts).
            const mark = stateRef.current.rx;
            fetchTurns(50).then(
                (page) => {
                    inFlight.current = false;
                    if (disposed.current) return;
                    dispatch({ type: "history", turns: page.turns, mark });
                    if (again.current) {
                        again.current = false;
                        run();
                    }
                },
                (err: unknown) => {
                    inFlight.current = false;
                    if (disposed.current) return;
                    dispatch({
                        type: "historyFailed",
                        reason:
                            err instanceof ApiError
                                ? `${err.code}: ${err.message}`
                                : String(err),
                    });
                    again.current = false;
                },
            );
        };
        run();
    }, []);

    useEffect(() => {
        load();
    }, [load, state.refetch]);

    // Live deltas on the user's own private channel.
    useEffect(() => {
        const config = reverbConfig();
        if (!config || user === null) return;
        return connectPrivateChannel(
            config,
            `director.${String(user.id)}`,
            "director.delta",
            {
                onEvent: (raw) => {
                    const delta = deltaSchema.safeParse(raw);
                    if (delta.success)
                        dispatch({ type: "delta", delta: delta.data });
                    // An unreadable broadcast: read the stored copy instead of guessing.
                    else dispatch({ type: "resync" });
                },
                onSubscribed: () => {
                    setRealtime("subscribed");
                    dispatch({ type: "resync" });
                },
                onLost: () => setRealtime("lost"),
                onAuthFailed: () => setRealtime("auth_failed"),
            },
        );
    }, [user]);

    // Readiness of the agent service, as Laravel's own check reports it; re-read after each turn ends.
    const ended = state.order.filter((id) => {
        const s = state.turns[id]?.status;
        return s !== undefined && s !== "starting" && s !== "running";
    }).length;
    useEffect(() => {
        const controller = new AbortController();
        fetchRolePanel("director", "now", {
            signal: controller.signal,
            limit: 1,
        }).then(
            (panel) => setAgent(panel.role.ask.agent),
            () => {
                // Unknown: the pane then says nothing about readiness rather than guess.
                if (!controller.signal.aborted) setAgent(null);
            },
        );
        return () => controller.abort();
    }, [ended]);

    const setDraft = useCallback(
        (next: Draft) => {
            setDraftState(next);
            writeDraft(
                draftKey("director", "draft", userId),
                next.text === "" && next.attachments.length === 0 ? null : next,
            );
        },
        [userId],
    );
    const draftRef = useRef(draft);
    useEffect(() => {
        draftRef.current = draft;
    }, [draft]);

    const attach = useCallback(
        (a: Attachment) => {
            const current = draftRef.current;
            if (
                current.attachments.some(
                    (x) => x.type === a.type && x.id === a.id,
                )
            )
                return true;
            if (current.attachments.length >= ATTACHMENTS_MAX) return false;
            setDraft({ ...current, attachments: [...current.attachments, a] });
            return true;
        },
        [setDraft],
    );

    const send = useCallback(async (): Promise<SendResult> => {
        const current = draftRef.current;
        const body = { text: current.text, attachments: current.attachments };
        const storage = draftKey("director", "pending", userId);
        // One key per draft: a resend after a lost answer, a remount or a reload repeats this write.
        const key = pendingKey(storage, JSON.stringify(body));
        const mark = stateRef.current.rx;
        try {
            const res = await startTurn(body, key);
            writeDraft(storage, null);
            if (!disposed.current) {
                dispatch({ type: "turn", turn: res.turn, mark });
                setDraft(EMPTY_DRAFT);
            }
            return { ok: true };
        } catch (err) {
            if (err instanceof ApiError) {
                // A refused body will be refused again; a new draft gets a new key.
                if (err.code === "idempotency_conflict" || err.status === 422)
                    writeDraft(storage, null);
                if (err.code === "turn_in_progress") load();
            }
            return failure(err);
        }
    }, [userId, setDraft, load]);

    const interrupt = useCallback(
        async (turnId: string): Promise<SendResult> => {
            try {
                // One key per turn: interrupting the same turn twice is the same write.
                await interruptTurn(turnId, `director-interrupt:${turnId}`);
                load();
                return { ok: true };
            } catch (err) {
                return failure(err);
            }
        },
        [load],
    );

    const focusApprovals = useCallback(
        (id: string | null = null) =>
            setApprovalFocus((f) => ({ id, n: f.n + 1 })),
        [],
    );

    return (
        <DirectorContext.Provider
            value={{
                state,
                realtime,
                agent,
                draft,
                setDraft,
                attach,
                send,
                interrupt,
                reload: load,
                focusApprovals,
                approvalFocus,
            }}
        >
            {children}
        </DirectorContext.Provider>
    );
}

export function useDirector(): DirectorContextValue {
    const value = useContext(DirectorContext);
    if (!value) throw new Error("useDirector outside DirectorProvider");
    return value;
}

export function useDirectorOptional(): DirectorContextValue | null {
    return useContext(DirectorContext);
}
