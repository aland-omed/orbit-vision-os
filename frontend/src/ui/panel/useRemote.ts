import { useEffect, useRef, useState } from "react";
import { ApiError } from "../../api/http";

export type Remote<T> =
    | { status: "loading" }
    | { status: "error"; error: ApiError | Error }
    | {
          status: "ready";
          data: T;
          refreshing: boolean;
          refreshError: string | null;
      };

function asError(err: unknown): ApiError | Error {
    return err instanceof Error ? err : new Error(String(err));
}

/**
 * Loads `load()` whenever `key` changes or `tick` changes (an event said the rows may have moved).
 *
 * - A new `key` in the same `group` (another tab of the same role and client) keeps the last
 *   answer on screen, marked refreshing, until the new one arrives.
 * - A new `group` (another role or client) starts from loading: nothing of the old role is shown.
 * - A refetch that fails keeps the last answer and reports why; a first read that fails is an
 *   error. Nothing is invented in between.
 */
export function useRemote<T>(
    key: string,
    tick: number,
    load: (signal: AbortSignal) => Promise<T>,
    group: string = key,
): [Remote<T>, () => void] {
    const [state, setState] = useState<Remote<T>>({ status: "loading" });
    const [retry, setRetry] = useState(0);
    const loadRef = useRef(load);
    useEffect(() => {
        loadRef.current = load;
    }, [load]);
    const last = useRef<{ key: string; group: string } | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        const sameKey = last.current?.key === key;
        const sameGroup = last.current?.group === group;
        last.current = { key, group };
        setState((prev) =>
            sameGroup && prev.status === "ready"
                ? { ...prev, refreshing: true, refreshError: null }
                : { status: "loading" },
        );
        loadRef.current(controller.signal).then(
            (data) => {
                if (!controller.signal.aborted)
                    setState({
                        status: "ready",
                        data,
                        refreshing: false,
                        refreshError: null,
                    });
            },
            (err: unknown) => {
                if (controller.signal.aborted) return;
                const error = asError(err);
                setState((prev) =>
                    // Only a refetch of the same rows may keep the last answer.
                    sameKey && prev.status === "ready"
                        ? {
                              ...prev,
                              refreshing: false,
                              refreshError: error.message,
                          }
                        : { status: "error", error },
                );
            },
        );
        return () => controller.abort();
    }, [key, group, tick, retry]);

    return [state, () => setRetry((n) => n + 1)];
}

export function errorCode(err: ApiError | Error): string | null {
    return err instanceof ApiError ? err.code : null;
}
