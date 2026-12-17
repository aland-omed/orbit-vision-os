import { vi } from "vitest";

export interface FakeRequest {
    method: string;
    path: string;
    query: URLSearchParams;
    body: unknown;
    headers: Record<string, string>;
}

type Reply = {
    status?: number;
    data?: unknown;
    error?: { code: string; message: string };
};
type Handler = (req: FakeRequest) => Reply | Promise<Reply> | undefined;

/**
 * Replaces `fetch` with a router over `/api/v1` paths that answers with the API envelope.
 * Unrouted requests fail the test loudly (500 with the path), so nothing is silently faked.
 */
export function installFakeApi(routes: Record<string, Handler>) {
    const calls: FakeRequest[] = [];
    document.cookie = "XSRF-TOKEN=test-token";
    const fetchMock = vi.fn(
        async (input: RequestInfo | URL, init?: RequestInit) => {
            const url = new URL(input instanceof Request ? input.url : input.toString(), "http://localhost");
            const method = init?.method ?? "GET";
            const headers = (init?.headers ?? {}) as Record<string, string>;
            const req: FakeRequest = {
                method,
                path: url.pathname.replace(/^\/api\/v1/, ""),
                query: url.searchParams,
                body:
                    typeof init?.body === "string"
                        ? JSON.parse(init.body)
                        : undefined,
                headers,
            };
            calls.push(req);
            const handler = routes[`${method} ${req.path}`];
            const reply = handler ? await handler(req) : undefined;
            if (!reply)
                return new Response(
                    JSON.stringify({
                        ok: false,
                        data: null,
                        error: {
                            code: "unrouted",
                            message: `${method} ${req.path}`,
                        },
                    }),
                    { status: 500 },
                );
            const status = reply.status ?? 200;
            const ok = status < 400;
            return new Response(
                JSON.stringify({
                    ok,
                    data: ok ? (reply.data ?? null) : null,
                    error: ok ? null : reply.error,
                }),
                { status, headers: { "content-type": "application/json" } },
            );
        },
    );
    vi.stubGlobal("fetch", fetchMock);
    return { calls, fetchMock };
}

export const OWNER = {
    id: 1,
    name: "Owner",
    email: "owner@orbit.test",
    locale: "en",
    role: "owner",
    permissions: ["view-office", "view-costs", "control-ai"],
};

export const PRODUCER = {
    ...OWNER,
    id: 2,
    name: "Producer",
    role: "producer",
    permissions: ["view-office", "view-costs"],
};

export const CLIENT = {
    id: "c0000000-0000-4000-8000-000000000001",
    name: "Zagros Coffee",
    slug: "zagros-coffee",
    sector: "food",
    city: "Erbil",
    languages: ["ckb", "en"],
    status: "active",
    timezone: "Asia/Baghdad",
};

export const RESEARCHER = {
    key: "researcher",
    name: "Researcher",
    department: "Research & Strategy",
    model: "claude-sonnet-4-5",
    state: "working" as "idle" | "queued" | "working" | "blocked" | "failed",
    since_seq: 12,
    ask: {
        available: true,
        reason_code: null as
            | "director_session"
            | "codex_role"
            | "definition_inactive"
            | "definition_invalid"
            | null,
        reason: null as string | null,
        test_mode: false,
        agent: "live" as "live" | "test_mode" | "unreachable",
    },
};

export function panel(tab: string, data: unknown, role = RESEARCHER) {
    return { data: { role, tab, data } };
}

export const EMPTY_TABS: Record<string, unknown> = {
    now: { steps: [] },
    history: { steps: [], next_before: null },
    outputs: { outputs: [] },
    interactions: { handoffs: [], consultations: [] },
    cost: {
        estimate: true,
        month_usd: "0.000000",
        today_usd: "0.000000",
        by_model: [],
        recent: [],
    },
};
