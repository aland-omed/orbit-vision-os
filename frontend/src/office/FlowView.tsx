import { useMemo } from "react";
import type { ActiveRun } from "../api/schemas";
import { useI18n } from "../i18n/i18n";
import { departmentHue } from "../ui/departments";
import {
    buildFlow,
    type FlowEdge,
    type FlowNode,
    type FlowRun,
    type FlowState,
    NODE_H,
    NODE_W,
} from "./flow";
import { ROLE_DEPARTMENT } from "./layout";
import type { OfficeState } from "./officeReducer";

const DOT: Record<FlowState, string> = {
    queued: "border border-ink-2 bg-[linear-gradient(90deg,var(--text-2)_50%,transparent_50%)]",
    working: "bg-accent",
    blocked: "bg-danger",
    failed: "border border-danger",
    done: "bg-ink-3",
    unknown: "border border-ink-3",
};

function edgePath(a: FlowNode, b: FlowNode): string {
    if (b.x !== a.x) {
        const forward = b.x > a.x;
        const x1 = forward ? a.x + NODE_W : a.x;
        const x2 = forward ? b.x : b.x + NODE_W;
        const y1 = a.y + NODE_H / 2;
        const y2 = b.y + NODE_H / 2;
        const mid = (x1 + x2) / 2;
        return `M ${x1} ${y1} C ${mid} ${y1}, ${mid} ${y2}, ${x2} ${y2}`;
    }
    const down = b.y > a.y;
    const x = a.x + NODE_W / 2;
    const y1 = down ? a.y + NODE_H : a.y;
    const y2 = down ? b.y : b.y + NODE_H;
    return `M ${x} ${y1} C ${x + 36} ${y1}, ${x + 36} ${y2}, ${x} ${y2}`;
}

function RunGraph({
    graph,
    onOpenRun,
}: {
    graph: FlowRun;
    onOpenRun: (runId: string) => void;
}) {
    const { t, tMaybe, dir } = useI18n();
    const byId = new Map(graph.nodes.map((n) => [n.id, n]));
    const nameOf = (role: string | null) =>
        role ? tMaybe(`role.${role}`, role) : "";
    const edgeText = (e: FlowEdge) => {
        const a = byId.get(e.from);
        const b = byId.get(e.to);
        const params = {
            from: nameOf(a?.roleKey ?? null),
            to: nameOf(b?.roleKey ?? null),
        };
        return e.kind === "handoff"
            ? t("office.flow.edgeHandoff", params)
            : t("office.flow.edgeConsultation", params);
    };
    return (
        <section
            className="absolute start-0"
            style={{ top: graph.y, width: graph.width, height: graph.height }}
            aria-label={t("office.flow.run", { run: graph.run.id.slice(0, 8) })}
            data-testid="flow-run"
            data-run-id={graph.run.id}
        >
            <header
                className="flex items-center gap-2 text-12 text-ink-2"
                dir={dir}
            >
                <button
                    type="button"
                    onClick={() => onOpenRun(graph.run.id)}
                    className="rounded-chip px-1.5 py-0.5 font-medium text-ink-1 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                    data-testid={`flow-open-${graph.run.id}`}
                >
                    <bdi>
                        {tMaybe(
                            `workflow.${graph.run.definition_key}`,
                            graph.run.definition_key,
                        )}
                    </bdi>
                </button>
                <span className="text-ink-3">
                    <bdi>
                        {tMaybe(`run.${graph.run.status}`, graph.run.status)}
                    </bdi>
                </span>
            </header>
            <svg
                className="pointer-events-none absolute inset-0"
                width={graph.width}
                height={graph.height}
                aria-hidden="true"
            >
                <defs>
                    <marker
                        id="flow-arrow"
                        viewBox="0 0 8 8"
                        refX="7"
                        refY="4"
                        markerWidth="7"
                        markerHeight="7"
                        orient="auto"
                    >
                        <path d="M 0 0 L 8 4 L 0 8 z" fill="var(--text-2)" />
                    </marker>
                </defs>
                {graph.edges.map((e) => {
                    const a = byId.get(e.from);
                    const b = byId.get(e.to);
                    if (!a || !b) return null;
                    return (
                        <path
                            key={e.id}
                            d={edgePath(a, b)}
                            fill="none"
                            stroke={
                                e.kind === "handoff"
                                    ? "var(--text-2)"
                                    : "var(--text-3)"
                            }
                            strokeWidth={1.5}
                            strokeDasharray={
                                e.kind === "consultation" ? "5 4" : undefined
                            }
                            markerEnd={
                                e.kind === "handoff"
                                    ? "url(#flow-arrow)"
                                    : undefined
                            }
                            data-testid={`flow-edge-${e.kind}`}
                            data-from={e.from}
                            data-to={e.to}
                            data-answered={
                                e.kind === "consultation"
                                    ? e.answered
                                    : undefined
                            }
                        />
                    );
                })}
            </svg>
            {graph.nodes.map((n) => (
                <button
                    key={n.id}
                    type="button"
                    onClick={() => onOpenRun(n.runId)}
                    className="absolute flex flex-col items-start justify-center gap-0.5 rounded-card border border-line bg-surface px-2.5 text-start transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent data-[state=blocked]:border-danger/50 data-[state=working]:border-accent/40"
                    style={{
                        left: n.x,
                        top: n.y,
                        width: NODE_W,
                        height: NODE_H,
                    }}
                    data-testid={`flow-node-${n.id}`}
                    data-role={n.roleKey ?? undefined}
                    data-state={n.state}
                    aria-label={t("office.flow.node", {
                        role: nameOf(n.roleKey),
                        state: t(flowStateKey(n.state)),
                    })}
                    dir={dir}
                >
                    <span className="flex items-center gap-1.5 text-13 font-medium text-ink-1">
                        <span
                            className="h-3 w-0.5 shrink-0 rounded-full"
                            style={{ background: nodeHue(n) }}
                            aria-hidden="true"
                        />
                        <bdi>{nameOf(n.roleKey)}</bdi>
                    </span>
                    <span className="flex items-center gap-1.5 text-12 text-ink-3">
                        <span
                            className={`size-1.5 shrink-0 rounded-full ${DOT[n.state]}`}
                            aria-hidden="true"
                        />
                        {t(flowStateKey(n.state))}
                        {n.stepKey && (
                            <code dir="ltr" className="text-ink-3">
                                {n.stepKey}
                            </code>
                        )}
                    </span>
                </button>
            ))}
            {/* Edges as text, for screen readers. */}
            <ul className="sr-only">
                {graph.edges.map((e) => (
                    <li key={e.id}>
                        {edgeText(e)}
                        {e.kind === "consultation" &&
                            `, ${t(e.answered ? "office.flow.answered" : "office.flow.waiting")}`}
                    </li>
                ))}
            </ul>
        </section>
    );
}

function nodeHue(n: FlowNode): string {
    return `color-mix(in srgb, ${departmentHue(roleDepartment(n.roleKey))} 70%, var(--bg-2))`;
}

// The department of a role for the hue tick only; unknown roles get the neutral hue.
function roleDepartment(role: string | null): string {
    return (role && ROLE_DEPARTMENT[role]) || "";
}

function flowStateKey(
    s: FlowState,
):
    | "state.idle"
    | "state.queued"
    | "state.working"
    | "state.blocked"
    | "state.failed"
    | "office.flow.done"
    | "office.flow.unknown" {
    switch (s) {
        case "queued":
            return "state.queued";
        case "working":
            return "state.working";
        case "blocked":
            return "state.blocked";
        case "failed":
            return "state.failed";
        case "done":
            return "office.flow.done";
        default:
            return "office.flow.unknown";
    }
}

/** The Flow view: the active runs of the office state as a dependency graph. Click opens the run inspector. */
export function FlowView({
    office,
    onOpenRun,
    runFilter,
}: {
    office: OfficeState;
    onOpenRun: (runId: string) => void;
    runFilter?: (run: ActiveRun) => boolean;
}) {
    const { t } = useI18n();
    const graph = useMemo(
        () => buildFlow(office, runFilter),
        [office, runFilter],
    );
    return (
        <section
            aria-labelledby="flow-title"
            className="rounded-card border border-line bg-surface p-3"
            data-testid="office-flow"
        >
            <h3 id="flow-title" className="mb-2 text-13 font-medium text-ink-1">
                {t("office.flow.title")}
            </h3>
            {graph.runs.length === 0 ? (
                <p className="text-13 text-ink-3" data-testid="flow-empty">
                    {t("office.flow.empty")}
                </p>
            ) : (
                <div className="overflow-x-auto" dir="ltr">
                    <div
                        className="relative"
                        style={{ width: graph.width, height: graph.height }}
                    >
                        {graph.runs.map((r) => (
                            <RunGraph
                                key={r.run.id}
                                graph={r}
                                onOpenRun={onOpenRun}
                            />
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}
