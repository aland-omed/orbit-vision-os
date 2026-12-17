import { type PendingApproval, pendingApprovalSchema } from "../api/director";
import type { EventRow } from "../api/schemas";
import type { EventsState } from "./events";

/**
 * Approvals waiting for a decision, derived from the events reducer only: the office snapshot's
 * `pending_approvals` (p1.approval) at its cursor, then every applied event after that cursor in
 * `seq` order (`approval.requested` adds, `approval.recorded` removes, an ended run removes its
 * approvals, which Laravel cancels with it). The snapshot is re-read after each `approval.*`
 * event, so this converges on the stored rows.
 */
export function pendingApprovals(events: EventsState): PendingApproval[] {
    const list = new Map<string, PendingApproval>();
    for (const raw of events.pendingApprovals) {
        const parsed = pendingApprovalSchema.safeParse(raw);
        if (parsed.success) list.set(parsed.data.id, parsed.data);
    }
    const after = events.appliedLog
        .map((e) => e.row)
        .filter((r) => r.seq > events.rolesSeq)
        .sort((a, b) => a.seq - b.seq);
    for (const row of after) {
        const id = approvalIdOf(row);
        if (row.type === "approval.requested" && id !== null) {
            if (!list.has(id))
                list.set(id, {
                    id,
                    kind:
                        typeof row.payload.kind === "string"
                            ? row.payload.kind
                            : "",
                    run_id: row.run_id,
                    step_id: row.step_id,
                    role_key: row.role_key,
                    client_id: row.client_id,
                    created_at: row.occurred_at,
                });
        } else if (row.type === "approval.recorded" && id !== null) {
            list.delete(id);
        } else if (
            (row.type === "run.completed" || row.type === "run.cancelled") &&
            row.run_id !== null
        ) {
            for (const [key, a] of list)
                if (a.run_id === row.run_id) list.delete(key);
        }
    }
    return [...list.values()];
}

function approvalIdOf(row: EventRow): string | null {
    const id = row.payload.approval_id;
    return typeof id === "string" && id !== "" ? id : null;
}

export type RecordedDecision = "approved" | "rejected" | "revise_requested";

/** Decisions seen in applied `approval.recorded` events, by approval id. */
export function recordedDecisions(
    events: EventsState,
): Record<string, RecordedDecision> {
    const out: Record<string, RecordedDecision> = {};
    for (const { row } of events.appliedLog) {
        if (row.type !== "approval.recorded") continue;
        const id = approvalIdOf(row);
        const d = row.payload.decision;
        if (id === null) continue;
        // The event says `revise` (ApprovalDecision::recorded); the row says `revise_requested`.
        if (d === "approved" || d === "rejected") out[id] = d;
        else if (d === "revise" || d === "revise_requested")
            out[id] = "revise_requested";
    }
    return out;
}
