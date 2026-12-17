import type { ActiveRun } from "../api/schemas";
import {
    latestStatus,
    type OfficeState,
    type StepStatus,
} from "./officeReducer";

/**
 * The Flow view's graph: the same reducer state as the office, drawn as a dependency graph of the
 * active runs. Nodes are the steps the reducer knows (snapshot `current_step` and lifecycle
 * events); edges are recorded `handoff.created` and `consultation.*` events. Nothing is invented:
 * a step the office never heard of is not a node, and a run with no known step shows only its
 * current step from the snapshot.
 */

export const NODE_W = 148;
export const NODE_H = 44;
export const COL_GAP = 52;
export const ROW_GAP = 14;
export const RUN_HEADER = 28;
export const RUN_GAP = 18;
export const PAD = 12;

export type FlowState =
    "queued" | "working" | "blocked" | "failed" | "done" | "unknown";

export interface FlowNode {
    id: string;
    runId: string;
    roleKey: string | null;
    /** Step key when the snapshot told us (only the run's current step). */
    stepKey: string | null;
    state: FlowState;
    layer: number;
    x: number;
    y: number;
}
export interface FlowEdge {
    id: string;
    kind: "handoff" | "consultation";
    from: string;
    to: string;
    answered: boolean;
}
export interface FlowRun {
    run: ActiveRun;
    x: number;
    y: number;
    width: number;
    height: number;
    nodes: FlowNode[];
    edges: FlowEdge[];
}
export interface FlowGraph {
    runs: FlowRun[];
    width: number;
    height: number;
}

function flowState(status: StepStatus | null): FlowState {
    switch (status) {
        case "running":
            return "working";
        case "queued":
            return "queued";
        case "blocked":
            return "blocked";
        case "failed":
            return "failed";
        case "completed":
        case "cancelled":
        case "interrupted":
        case "closed":
            return "done";
        default:
            return "unknown";
    }
}

const SNAPSHOT_STATE: Record<string, FlowState> = {
    running: "working",
    queued: "queued",
    blocked: "blocked",
    failed: "failed",
    completed: "done",
};

/** `runFilter` keeps only runs of one client (the focus), like the run chips. */
export function buildFlow(
    state: OfficeState,
    runFilter: (run: ActiveRun) => boolean = () => true,
): FlowGraph {
    const runs: FlowRun[] = [];
    let y = PAD;
    let width = 0;
    for (const run of state.activeRuns) {
        if (!runFilter(run) || state.endedRuns[run.id] !== undefined) continue;
        const steps = Object.values(state.steps)
            .filter((s) => s.runId === run.id && s.roleKey)
            .sort((a, b) => a.firstSeq - b.firstSeq);
        const nodes: FlowNode[] = steps.map((s) => ({
            id: s.id,
            runId: run.id,
            roleKey: s.roleKey,
            stepKey:
                run.current_step && run.current_step.role_key === s.roleKey
                    ? run.current_step.key
                    : null,
            state: flowState(latestStatus(s)),
            layer: 0,
            x: 0,
            y: 0,
        }));
        if (nodes.length === 0 && run.current_step) {
            nodes.push({
                id: `current:${run.id}`,
                runId: run.id,
                roleKey: run.current_step.role_key,
                stepKey: run.current_step.key,
                state: SNAPSHOT_STATE[run.current_step.status] ?? "unknown",
                layer: 0,
                x: 0,
                y: 0,
            });
        }
        const byId = new Map(nodes.map((n) => [n.id, n]));
        const edges: FlowEdge[] = [];
        for (const link of state.links) {
            if (link.runId !== run.id) continue;
            // Edge ends: the recorded steps, else the newest step of the named role in this run.
            const find = (stepId: string | null, role: string | null) =>
                (stepId ? byId.get(stepId) : undefined) ??
                (role
                    ? [...nodes].reverse().find((n) => n.roleKey === role)
                    : undefined);
            const a = find(link.fromStep, link.fromRole);
            const b = find(link.toStep, link.toRole);
            if (!a || !b || a === b) continue;
            edges.push({
                id: link.id,
                kind: link.kind,
                from: a.id,
                to: b.id,
                answered: link.answered === true,
            });
        }
        // Layers: longest path over handoff edges (a consultation never orders steps).
        const handoffs = edges.filter((e) => e.kind === "handoff");
        for (let pass = 0; pass < nodes.length; pass++) {
            let changed = false;
            for (const e of handoffs) {
                const a = byId.get(e.from);
                const b = byId.get(e.to);
                if (a && b && b.layer < a.layer + 1) {
                    b.layer = a.layer + 1;
                    changed = true;
                }
            }
            if (!changed) break;
        }
        const rows = new Map<number, number>();
        for (const n of nodes) {
            const row = rows.get(n.layer) ?? 0;
            rows.set(n.layer, row + 1);
            n.x = PAD + n.layer * (NODE_W + COL_GAP);
            n.y = RUN_HEADER + row * (NODE_H + ROW_GAP);
        }
        const tallest = Math.max(1, ...rows.values());
        const layers = Math.max(1, ...nodes.map((n) => n.layer + 1));
        const runWidth = PAD * 2 + layers * NODE_W + (layers - 1) * COL_GAP;
        const height = RUN_HEADER + tallest * (NODE_H + ROW_GAP);
        runs.push({ run, x: 0, y, width: runWidth, height, nodes, edges });
        y += height + RUN_GAP;
        width = Math.max(width, runWidth);
    }
    return { runs, width: Math.max(width, 1), height: Math.max(y, 1) };
}
