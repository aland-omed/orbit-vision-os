import { z } from "zod";
import { api, ensureCsrf } from "./http";
import {
    clientsSchema,
    costsSchema,
    countersRawSchema,
    eventsPageSchema,
    meSchema,
    pauseSchema,
    rolesListSchema,
    runDetailSchema,
    runsPageSchema,
    snapshotSchema,
} from "./schemas";

export const fetchMe = () =>
    api("/auth/me", meSchema, { signalUnauthorized: false });

export async function login(email: string, password: string) {
    await ensureCsrf();
    return api("/auth/login", meSchema, {
        method: "POST",
        body: { email, password },
        signalUnauthorized: false,
    });
}

export const logout = () =>
    api("/auth/logout", z.null(), {
        method: "POST",
        signalUnauthorized: false,
    });

export const fetchCounters = () =>
    api("/dashboard/counters", countersRawSchema);

export const setAiPaused = (paused: boolean) =>
    api(paused ? "/system/pause" : "/system/resume", pauseSchema, {
        method: "POST",
    });

export const fetchSnapshot = () => api("/office/snapshot", snapshotSchema);

export const fetchEvents = (after: number, limit = 500) =>
    api("/office/events", eventsPageSchema, { query: { after, limit } });

/** One page of the events of a time window, in `seq` order after `after` (replay; read-only, `view-office`). */
export const fetchEventsWindow = (
    from: string,
    to: string,
    after: number,
    signal?: AbortSignal,
    limit = 500,
) =>
    api("/office/events", eventsPageSchema, {
        query: { from, to, after, limit },
        ...(signal ? { signal } : {}),
    });

export const fetchClients = () => api("/clients", clientsSchema);

export const fetchCosts = (limit = 200) =>
    api("/costs", costsSchema, { query: { limit } });

export const fetchRuns = (
    query: Record<string, string | number | undefined>,
    signal?: AbortSignal,
) => api("/runs", runsPageSchema, { query, ...(signal ? { signal } : {}) });

export const fetchRun = (id: string, signal?: AbortSignal) =>
    api(`/runs/${id}`, runDetailSchema, signal ? { signal } : {});

export const fetchRoleList = () => api("/roles", rolesListSchema);
