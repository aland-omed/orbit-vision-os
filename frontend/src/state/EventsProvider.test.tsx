import { act, render } from "@testing-library/react";
import { useEffect } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ApiError } from "../api/http";
import type { EventRow, EventsPage, Snapshot } from "../api/schemas";
import type { OfficeChannelHandlers } from "../realtime/officeChannel";
import {
    type EventsContextValue,
    EventsProvider,
    useEvents,
} from "./EventsProvider";

const endpoints = vi.hoisted(() => ({
    fetchSnapshot: vi.fn<() => Promise<Snapshot>>(),
    fetchEvents:
        vi.fn<(after: number, limit?: number) => Promise<EventsPage>>(),
}));
vi.mock("../api/endpoints", () => endpoints);

const channel = vi.hoisted(() => ({
    handlers: null as OfficeChannelHandlers | null,
}));
vi.mock("../realtime/officeChannel", () => ({
    reverbConfig: () => ({ key: "k", host: "h", port: 1, tls: false }),
    connectOfficeChannel: (
        _config: unknown,
        handlers: OfficeChannelHandlers,
    ) => {
        channel.handlers = handlers;
        return () => undefined;
    },
}));

function row(
    seq: number,
    type = "tool.invoked",
    extra: Partial<EventRow> = {},
): EventRow {
    return {
        seq,
        id: `id-${seq}`,
        type,
        occurred_at: "2026-11-02T07:00:00Z",
        run_id: null,
        step_id: null,
        role_key: "researcher",
        client_id: null,
        actor: "role:researcher",
        summary: `event ${seq}`,
        payload: {},
        source: "laravel",
        ...extra,
    };
}

function snapshot(
    lastSeq: number,
    state: "idle" | "working" = "idle",
): Snapshot {
    return {
        roles: [
            {
                key: "researcher",
                name: "Researcher",
                department: "Research & Strategy",
                state,
                active_steps: 0,
                since_seq: null,
            },
        ],
        active_runs: [],
        pending_approvals: [],
        last_seq: lastSeq,
    };
}

const page = (events: EventRow[], hasMore = false): EventsPage => ({
    events,
    last_seq: events.at(-1)?.seq ?? 0,
    has_more: hasMore,
});

const holder: { value: EventsContextValue | null } = { value: null };
function Probe() {
    const value = useEvents();
    useEffect(() => {
        holder.value = value;
    });
    return null;
}
const ctx = () => {
    if (!holder.value) throw new Error("not rendered");
    return holder.value;
};

/** Advances fake time inside act, then lets React flush the effects that the time produced. */
async function tick(ms = 0) {
    await act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });
    for (let i = 0; i < 4; i++) {
        await act(async () => {
            await vi.advanceTimersByTimeAsync(0);
        });
    }
}

async function mount() {
    const view = render(
        <EventsProvider>
            <Probe />
        </EventsProvider>,
    );
    act(() => {
        channel.handlers?.onSubscribed();
    });
    await tick(10);
    return view;
}

beforeEach(() => {
    vi.useFakeTimers();
    holder.value = null;
    endpoints.fetchSnapshot.mockReset();
    endpoints.fetchEvents.mockReset();
});
afterEach(() => {
    vi.useRealTimers();
});

describe("EventsProvider", () => {
    it("loads the snapshot and history, backfills, then applies live events", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(5));
        endpoints.fetchEvents.mockImplementation((after) =>
            Promise.resolve(after === 0 ? page([row(4), row(5)]) : page([row(6)])),
        );
        await mount();
        expect(ctx().state.phase).toBe("live");
        expect(ctx().state.recent.map((e) => e.seq)).toEqual([6, 5, 4]);

        act(() => {
            channel.handlers?.onEvent(row(7));
        });
        await tick(0);
        expect(ctx().state.recent[0]?.seq).toBe(7);
    });

    it("re-reads the snapshot again when the first re-read is still older than the role event", async () => {
        endpoints.fetchSnapshot.mockResolvedValueOnce(snapshot(5));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        await mount();

        // The first re-read answers before the step event is visible to it; the second sees it.
        endpoints.fetchSnapshot
            .mockResolvedValueOnce(snapshot(5))
            .mockResolvedValueOnce(snapshot(6, "working"));
        act(() => {
            channel.handlers?.onEvent(row(6, "step.started"));
        });
        await tick(1000);
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(3);
        expect(ctx().state.roles[0]?.state).toBe("working");
    });

    it("stops on a contract error instead of retrying", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents.mockRejectedValue(
            new ApiError(
                200,
                "contract_mismatch",
                "Unexpected response shape from /office/events.",
            ),
        );
        await mount();
        await tick(120_000);
        expect(ctx().state.phase).toBe("stalled");
        expect(ctx().state.stalledReason).toContain("contract_mismatch");
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
    });

    it("backs off after network failures and recovers", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents
            .mockRejectedValueOnce(new ApiError(0, "network", "down"))
            .mockRejectedValueOnce(new ApiError(0, "network", "down"))
            .mockResolvedValue(page([row(1)]));
        await mount();
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        await tick(1999);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        await tick(1);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(2);
        // Second failure: the next wait is 4 s.
        await tick(3999);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(2);
        await tick(1);
        expect(ctx().state.phase).toBe("live");
        expect(ctx().state.recent.map((e) => e.seq)).toEqual([1]);
    });

    it("fetches a stub's row by seq, waits before retrying, and records why it gave up", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        await mount();

        endpoints.fetchEvents.mockClear();
        endpoints.fetchEvents.mockRejectedValue(
            new ApiError(500, "server_error", "Something went wrong."),
        );
        await act(async () => {
            channel.handlers?.onEvent(
                row(9, "artifact.created", { payload_omitted: true }),
            );
            await vi.advanceTimersByTimeAsync(0);
        });
        expect(endpoints.fetchEvents).toHaveBeenLastCalledWith(8, 1);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        await tick(1500);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        await tick(10_000);
        await tick(10_000);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(3);
        expect(ctx().state.unresolvedStubs).toEqual([
            { seq: 9, reason: "server_error: Something went wrong." },
        ]);
    });

    it("replaces a stub with its fetched row", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        await mount();
        endpoints.fetchEvents.mockResolvedValue(
            page([row(9, "artifact.created", { payload: { big: true } })]),
        );
        await act(async () => {
            channel.handlers?.onEvent(
                row(9, "artifact.created", { payload_omitted: true }),
            );
            await vi.advanceTimersByTimeAsync(10);
        });
        expect(ctx().state.recent[0]?.payload).toEqual({ big: true });
        expect(ctx().state.stubs).toEqual({});
    });

    it("re-reads role snapshots with growing backoff while the roles stay stale", async () => {
        endpoints.fetchSnapshot.mockResolvedValueOnce(snapshot(5));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        await mount();
        endpoints.fetchSnapshot.mockRejectedValue(new ApiError(503, "http_error", "down"));
        act(() => {
            channel.handlers?.onEvent(row(6, "step.started"));
        });
        await tick(150); // debounce, first failure
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(2);
        await tick(1999);
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(2);
        await tick(1); // 2 s
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(3);
        await tick(3999);
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(3);
        await tick(1); // 4 s
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(4);
        expect(ctx().state.phase).toBe("live");
    });

    it("stops re-reading role snapshots on unmount", async () => {
        endpoints.fetchSnapshot.mockResolvedValueOnce(snapshot(5));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        const view = await mount();
        endpoints.fetchSnapshot.mockRejectedValue(new ApiError(0, "network", "down"));
        act(() => {
            channel.handlers?.onEvent(row(6, "step.started"));
        });
        await tick(150);
        const calls = endpoints.fetchSnapshot.mock.calls.length;
        view.unmount();
        await vi.advanceTimersByTimeAsync(300_000);
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(calls);
        expect(vi.getTimerCount()).toBe(0);
    });

    it("stalls on a role snapshot that breaks the contract instead of retrying", async () => {
        endpoints.fetchSnapshot.mockResolvedValueOnce(snapshot(5));
        endpoints.fetchEvents.mockResolvedValue(page([]));
        await mount();
        endpoints.fetchSnapshot.mockRejectedValue(new ApiError(200, "contract_mismatch", "Unexpected response shape from /office/snapshot."));
        act(() => {
            channel.handlers?.onEvent(row(6, "step.started"));
        });
        await tick(150);
        await tick(120_000);
        expect(endpoints.fetchSnapshot).toHaveBeenCalledTimes(2);
        expect(ctx().state.phase).toBe("stalled");
    });

    it("stalls a backfill refused for good (403) but retries 429 and 5xx", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents
            .mockRejectedValueOnce(new ApiError(429, "throttled", "slow down"))
            .mockRejectedValueOnce(new ApiError(502, "bad_response", "proxy error"))
            .mockRejectedValueOnce(new ApiError(403, "forbidden", "This action is not allowed for your role."));
        await mount();
        expect(ctx().state.phase).toBe("backfilling");
        await tick(2000);
        expect(ctx().state.phase).toBe("backfilling");
        await tick(4000);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(3);
        expect(ctx().state.phase).toBe("stalled");
        expect(ctx().state.stalledReason).toContain("forbidden");
    });

    it("clears a pending backfill retry on unmount", async () => {
        endpoints.fetchSnapshot.mockResolvedValue(snapshot(0));
        endpoints.fetchEvents.mockRejectedValue(new ApiError(0, "network", "down"));
        const view = await mount();
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        view.unmount();
        await vi.advanceTimersByTimeAsync(300_000);
        expect(endpoints.fetchEvents).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
    });
});
