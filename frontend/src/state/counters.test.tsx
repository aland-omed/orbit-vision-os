import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ApiError } from "../api/http";
import { useCounters } from "./counters";

type Raw = { ai_paused: boolean; approvals_waiting: unknown; runs_active: unknown; ai_spend: unknown; production_load: unknown };
const endpoints = vi.hoisted(() => ({
  fetchCounters: vi.fn<() => Promise<Raw>>(),
  setAiPaused: vi.fn<(p: boolean) => Promise<{ ai_paused: boolean }>>(),
}));
vi.mock("../api/endpoints", () => endpoints);

const raw = (paused: boolean, runs = 1): Raw => ({
  ai_paused: paused,
  approvals_waiting: { available: false, reason: "r", delivered_by: "p1.approval" },
  runs_active: { available: true, value: runs },
  ai_spend: { available: false, reason: "r", delivered_by: null },
  production_load: { available: false, reason: "r", delivered_by: "p4.producer" },
});

beforeEach(() => {
  vi.useFakeTimers();
  endpoints.fetchCounters.mockReset();
  endpoints.setAiPaused.mockReset();
});
afterEach(() => vi.useRealTimers());

describe("useCounters", () => {
  it("keeps the last values and marks them stale when a refresh fails", async () => {
    endpoints.fetchCounters.mockResolvedValueOnce(raw(false, 3)).mockRejectedValueOnce(new ApiError(0, "network", "down"));
    const { result } = renderHook(() => useCounters(0));
    await act(() => vi.advanceTimersByTimeAsync(0));
    expect(result.current.stale).toBe(false);
    await act(() => vi.advanceTimersByTimeAsync(30_000));
    expect(result.current.stale).toBe(true);
    expect(result.current.error).toBe("down");
    expect(result.current.counters?.runsActive).toEqual({ ok: true, value: { available: true, value: 3 } });
  });

  it("ignores a read that started before the latest pause answer, then reads again", async () => {
    let release: (v: Raw) => void = () => undefined;
    endpoints.fetchCounters
      .mockImplementationOnce(() => new Promise<Raw>((resolve) => (release = resolve)))
      .mockResolvedValueOnce(raw(true));
    endpoints.setAiPaused.mockResolvedValue({ ai_paused: true });
    const { result } = renderHook(() => useCounters(0));
    await act(() => vi.advanceTimersByTimeAsync(0)); // first read in flight
    await act(async () => {
      await result.current.setAiPaused(true);
    });
    // The old read answers "running" after the pause was confirmed: it must not win.
    await act(async () => {
      release(raw(false));
      await vi.advanceTimersByTimeAsync(0);
    });
    expect(endpoints.fetchCounters).toHaveBeenCalledTimes(2);
    expect(result.current.counters?.aiPaused).toBe(true);
  });
});
