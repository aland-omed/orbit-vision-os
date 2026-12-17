import { z } from "zod";
import type {
    ActiveRun,
    EventRow,
    RoleState,
    SnapshotRole,
} from "../api/schemas";
import { HUMAN_KEYS, type HumanKey, ROLE_SEATS } from "./layout";
import { directorAnchor, humanAnchor, reviewAnchor, seatAnchor } from "./paths";

/**
 * The office as a pure function of the snapshot and persisted events (ADR 0005,
 * docs/PROTOCOLS.md sections 1 and 8).
 *
 * - The snapshot is the baseline: role states there come from `run_steps` at `last_seq`.
 * - Events after the snapshot move roles forward until the next snapshot re-baselines them. The
 *   events provider re-reads the snapshot after every role event, so any approximation here
 *   lasts one round trip, and every approximation errs toward the less active state: the office
 *   may briefly show a role as queued that is working, never a role as working that is not.
 * - Every event is idempotent by `seq`. Events may arrive out of order: a step's status is the
 *   status of its highest-`seq` lifecycle event, so a late, older event never overrides a newer one.
 * - Animations are queued only for events marked `animate` (they arrived live while the page was
 *   open) and only when the event is newer than everything applied so far. Nothing else queues a
 *   transition, so there is no animation without an event.
 *
 * The PixiJS layer reads `roles`, `approvals` and `transitions`, plays a transition and reports it
 * done with `transitionDone`; it never changes office state.
 */

export type StepStatus =
    | "queued"
    | "running"
    | "blocked"
    | "failed"
    | "completed"
    | "cancelled"
    | "interrupted"
    /** Closed by `run.completed` / `run.cancelled` without its own terminal event. */
    | "closed";

const TERMINAL: ReadonlySet<StepStatus> = new Set([
    "completed",
    "cancelled",
    "interrupted",
    "closed",
]);

/** Event types that create a step (its first lifecycle event); any other first event means it existed already. */
const CREATING = new Set(["step.queued"]);

export interface ToolChip {
    name: string;
    ok: boolean;
    seq: number;
}

export interface StepRecord {
    id: string;
    runId: string | null;
    roleKey: string | null;
    /** Lifecycle statuses by `seq`, ascending, unique by `seq`. */
    history: { seq: number; status: StepStatus }[];
    /** The lowest `seq` seen for this step and its type. */
    firstSeq: number;
    firstType: string;
    /** Reason code of the latest block, and that block's `seq` (a late, older block never overrides it). */
    blockedReason: string | null;
    blockedSeq: number;
    /** The newest tool call on this step. */
    tool: ToolChip | null;
    /** `step.awaiting_approval`: the step completed and its output owes an approval (D3). */
    owedApproval: { kind: string | null; seq: number } | null;
}

export interface PendingApproval {
    key: string;
    seq: number | null;
    kind: string | null;
    runId: string | null;
    stepId: string | null;
    roleKey: string | null;
    summary: string | null;
}

export interface BaselineRole {
    key: string;
    name: string;
    department: string;
    state: RoleState;
    activeSteps: number;
    sinceSeq: number | null;
}

export interface OfficeRole {
    key: string;
    name: string;
    department: string;
    state: RoleState;
    /** Non-terminal steps of this role (the roster shows the count). */
    active_steps: number;
    /** `seq` of the event (or snapshot) the state comes from; changes when the state changes. */
    since_seq: number | null;
    /** The tool chip, only while the step it belongs to is running. */
    tool: ToolChip | null;
    blockedReason: string | null;
    /**
     * Blocked only because AI work is paused (`step.blocked` with reason `paused`): the role is
     * not in error and resumes when the owner resumes AI work. Set only with state `blocked`.
     */
    paused: boolean;
    /** Kind of the approval a completed step of this role owes (`step.awaiting_approval`), `""` when the kind is unknown. */
    approvalOwed: string | null;
}

export interface HandoffTransition {
    id: string;
    kind: "handoff";
    seq: number;
    fromRole: string;
    toRole: string;
}

/** One character moving along the path graph between two anchors (src/office/paths.ts). */
export interface WalkMove {
    role: string;
    from: string;
    to: string;
}
/** `review.requested`, `step.blocked` and their resolutions: roles walk to or from an anchor. */
export interface WalkTransition {
    id: string;
    kind: "walk";
    seq: number;
    moves: WalkMove[];
}
/** `consultation.requested` (phase ask) and `consultation.answered` (answer): a question line between two desks. */
export interface ConsultTransition {
    id: string;
    kind: "consult";
    seq: number;
    phase: "ask" | "answer";
    fromRole: string;
    toRole: string;
}
/** `approval.requested`: a dossier from the gated role's desk to the owner's desk, which lights. */
export interface ApprovalTransition {
    id: string;
    kind: "approval";
    seq: number;
    fromRole: string;
}
/** `assignment.created`: a brief from the producer's desk to the human's station in the production corner. */
export interface BriefTransition {
    id: string;
    kind: "brief";
    seq: number;
    fromRole: string;
    human: HumanKey;
}
/** `run.completed` (not rejected) and `assignment.completed`: the figures that did the work celebrate once. */
export interface CelebrateTransition {
    id: string;
    kind: "celebrate";
    seq: number;
    roles: string[];
    humans: HumanKey[];
}
export type Transition =
    | HandoffTransition
    | WalkTransition
    | ConsultTransition
    | ApprovalTransition
    | BriefTransition
    | CelebrateTransition;

/** Where a character stands and whether it is at the review table; a pure function of persisted state. */
export interface Figure {
    anchor: string;
    reviewing: boolean;
}
export interface HumanFigure {
    key: HumanKey;
    anchor: string;
    state: "idle" | "working";
    /** Open assignments (created, not completed). */
    open: number;
}
export interface SubagentMarker {
    count: number;
    /** Subagent type names with how many of each are running. */
    names: { name: string; count: number }[];
}
export interface Thumb {
    kind: string | null;
    version: number | null;
    seq: number;
}
export interface OpenReview {
    key: string;
    seq: number;
    runId: string | null;
    stepId: string | null;
    maker: string | null;
    reviewer: string | null;
}
export interface OpenConsultation {
    id: string;
    seq: number;
    runId: string | null;
    fromRole: string;
    toRole: string;
}
export interface OpenAssignment {
    id: string;
    seq: number;
    human: HumanKey;
}
/** An edge of the Flow view: a recorded handoff or consultation between two steps or roles. */
export interface FlowLink {
    id: string;
    kind: "handoff" | "consultation";
    seq: number;
    runId: string | null;
    fromStep: string | null;
    toStep: string | null;
    fromRole: string | null;
    toRole: string | null;
    /** Consultations only: answered. */
    answered?: boolean;
}

export type Announcement =
    | { kind: "handoff"; seq: number; fromRole: string; toRole: string }
    | {
          kind: "review_requested";
          seq: number;
          maker: string | null;
          reviewer: string | null;
      }
    | { kind: "review_completed"; seq: number; verdict: string | null }
    | {
          kind: "consultation";
          seq: number;
          fromRole: string;
          toRole: string;
          answered: boolean;
      }
    | { kind: "assignment"; seq: number; human: HumanKey; done: boolean }
    | {
          kind: "subagent";
          seq: number;
          roleKey: string | null;
          name: string | null;
          started: boolean;
      }
    | { kind: "run_completed"; seq: number }
    | { kind: "approval_requested"; seq: number; roleKey: string | null }
    | { kind: "approval_recorded"; seq: number; decision: string | null }
    | { kind: "blocked"; seq: number; roleKey: string; reason: string | null }
    | { kind: "approval_owed"; seq: number; roleKey: string };

export interface OfficeState {
    /** `last_seq` of the baseline snapshot; -1 before the first one. */
    baseSeq: number;
    /**
     * `last_seq` of the first snapshot (the page's mount); -1 before it. Nothing at or below it
     * animates. Later re-baselines do not raise it: rows that arrive after a reconnect are tagged
     * as backfill and never animate anyway, while a live row can legitimately arrive after the
     * snapshot re-read its own lifecycle event triggered, and must still play.
     */
    mountSeq: number;
    baseline: Record<string, BaselineRole>;
    /** Role keys in snapshot order. */
    roleOrder: string[];
    steps: Record<string, StepRecord>;
    /** Runs known to be finished, with the `seq` that ended them. */
    endedRuns: Record<string, number>;
    activeRuns: ActiveRun[];
    /** Runs active at the baseline snapshot. */
    baselineRunIds: string[];
    /** Pending approvals from the snapshot that this build could identify. */
    approvals: Record<string, PendingApproval>;
    /** Snapshot approvals without an id this build can read; counted, cleared by unmatched decisions. */
    anonymousApprovals: number;
    /** Approvals already decided, by key, with the `seq` of the decision (late requests stay cleared). */
    decided: Record<string, number>;
    /** Applied seqs (bounded) and whether the row was a broadcast stub. */
    applied: Record<number, "stub" | "full">;
    /** Highest `seq` applied. */
    maxSeq: number;
    transitions: Transition[];
    announcement: Announcement | null;
    /** `seq` of the last event that was allowed to animate (live, fresh, after the mount snapshot). */
    animatedSeq: number;
    /** Open reviews, by key; closed by `review.completed` or the end of their run. */
    reviews: Record<string, OpenReview>;
    /** Review keys already completed, with the `seq` that closed them (a late request stays closed). */
    reviewsDone: Record<string, number>;
    /** Open consultations by id (requested, not answered). */
    consultations: Record<string, OpenConsultation>;
    consultationsDone: Record<string, number>;
    /** Open human assignments by id. */
    assignments: Record<string, OpenAssignment>;
    assignmentsDone: Record<string, number>;
    /** Running subagents per step: `subagent.started` minus `subagent.completed`, by agent id. */
    subagentLog: Record<string, Record<string, { name: string; seq: number }>>;
    /** The newest artifact per step: its kind picks the desk-screen thumbnail. */
    artifacts: Record<string, Thumb>;
    /** Handoffs and consultations seen, newest last (bounded): the Flow view's edges. */
    links: FlowLink[];
    /** Derived after every action. */
    roles: OfficeRole[];
    /** Derived: anchor and pose context per role, from open reviews and blocked roles. */
    figures: Record<string, Figure>;
    /** Derived: the two human avatars, working while an assignment is open. */
    humans: Record<HumanKey, HumanFigure>;
    /** Derived: subagent markers beside desks. */
    subagents: Record<string, SubagentMarker>;
    /** Derived: desk-screen thumbnails of roles with an open step or an owed approval. */
    thumbs: Record<string, Thumb>;
}

export interface OfficeSnapshot {
    roles: SnapshotRole[];
    active_runs: ActiveRun[];
    pending_approvals: unknown[];
    last_seq: number;
}

export type OfficeAction =
    | { type: "snapshot"; snapshot: OfficeSnapshot }
    | { type: "event"; row: EventRow; animate?: boolean }
    | { type: "transitionDone"; id: string }
    | { type: "reset" };

export const MAX_TRANSITIONS = 8;
const APPLIED_WINDOW = 2000;
const MAX_LINKS = 300;

const idleHumans = (): Record<HumanKey, HumanFigure> => ({
    videographer: {
        key: "videographer",
        anchor: humanAnchor("videographer"),
        state: "idle",
        open: 0,
    },
    editor: {
        key: "editor",
        anchor: humanAnchor("editor"),
        state: "idle",
        open: 0,
    },
});

export const initialOfficeState: OfficeState = {
    animatedSeq: 0,
    reviews: {},
    reviewsDone: {},
    consultations: {},
    consultationsDone: {},
    assignments: {},
    assignmentsDone: {},
    subagentLog: {},
    artifacts: {},
    links: [],
    figures: {},
    humans: idleHumans(),
    subagents: {},
    thumbs: {},
    baseSeq: -1,
    mountSeq: -1,
    baseline: {},
    roleOrder: [],
    steps: {},
    endedRuns: {},
    activeRuns: [],
    baselineRunIds: [],
    approvals: {},
    anonymousApprovals: 0,
    decided: {},
    applied: {},
    maxSeq: 0,
    transitions: [],
    announcement: null,
    roles: [],
};

/** A pending approval in the snapshot. Its shape is fixed by p1.approval; read what is there. */
const snapshotApprovalSchema = z.looseObject({
    id: z.union([z.string(), z.number()]),
    kind: z.string().nullish(),
    run_id: z.string().nullish(),
    step_id: z.string().nullish(),
    role_key: z.string().nullish(),
    summary: z.string().nullish(),
});

const str = (v: unknown): string | null =>
    typeof v === "string" && v !== ""
        ? v
        : typeof v === "number"
          ? String(v)
          : null;

function approvalKey(id: unknown): string | null {
    const s = str(id);
    return s === null ? null : `approval:${s}`;
}

function insertHistory(
    history: StepRecord["history"],
    seq: number,
    status: StepStatus,
): StepRecord["history"] {
    if (history.some((h) => h.seq === seq)) return history;
    return [...history, { seq, status }].sort((a, b) => a.seq - b.seq);
}

/**
 * A step of an ended run: events after the end are dropped, and a step still open at the end is
 * closed at the end's `seq`. The result is the same whatever order the events arrived in.
 */
function closeAt(
    history: StepRecord["history"],
    endedAt: number | undefined,
): StepRecord["history"] {
    if (endedAt === undefined) return history;
    const before = history.filter(
        (h) => h.seq < endedAt && h.status !== "closed",
    );
    const last = before[before.length - 1]?.status;
    return last !== undefined && TERMINAL.has(last)
        ? before
        : [...before, { seq: endedAt, status: "closed" }];
}

export function latestStatus(step: StepRecord): StepStatus | null {
    return step.history[step.history.length - 1]?.status ?? null;
}

/** Status at a cursor: the last lifecycle event at or below it; "existing" when the step existed but no event says how. */
function statusAt(
    step: StepRecord,
    seq: number,
): StepStatus | "existing" | null {
    let found: StepStatus | null = null;
    for (const h of step.history) {
        if (h.seq <= seq) found = h.status;
        else break;
    }
    if (found !== null) return found;
    if (step.firstSeq <= seq) return "existing";
    // First seen after the cursor: it existed at the cursor unless its first event created it.
    return CREATING.has(step.firstType) ? null : "existing";
}

function lastChangeSeq(step: StepRecord): number {
    return step.history[step.history.length - 1]?.seq ?? step.firstSeq;
}

/** `step.blocked` reason code written by `PauseRunningSteps` and the start gate (docs/PROTOCOLS.md). */
export const PAUSED = "paused";

const STATE_RANK: Record<RoleState, number> = {
    idle: 0,
    failed: 1,
    queued: 2,
    blocked: 3,
    working: 4,
};

function stateOf(status: StepStatus): RoleState | null {
    switch (status) {
        case "running":
            return "working";
        case "blocked":
            return "blocked";
        case "queued":
            return "queued";
        case "failed":
            return "failed";
        default:
            return null;
    }
}

function strongest(states: RoleState[]): RoleState {
    let best: RoleState = "idle";
    for (const s of states) if (STATE_RANK[s] > STATE_RANK[best]) best = s;
    return best;
}

/** One role from its baseline plus the steps touched after the baseline. */
function deriveRole(state: OfficeState, base: BaselineRole): OfficeRole {
    const S = state.baseSeq;
    const mine = Object.values(state.steps).filter(
        (s) => s.roleKey === base.key,
    );
    // Touched = a lifecycle event after the baseline. A tool call alone says nothing about status.
    const touched = mine.filter((s) => s.history.some((h) => h.seq > S));
    // Snapshot role states count only steps of non-terminal runs, so once every run that was
    // active at the baseline has ended, no untouched baseline step can still be open.
    const baselineClosed =
        state.baselineRunIds.length > 0 &&
        state.baselineRunIds.every((id) => (state.endedRuns[id] ?? -1) > S);

    const runningStep = mine
        .filter((s) => latestStatus(s) === "running")
        .sort((a, b) => lastChangeSeq(b) - lastChangeSeq(a))[0];
    const tool = runningStep?.tool ?? null;
    const blockedSteps = mine
        .filter((s) => latestStatus(s) === "blocked")
        .sort((a, b) => lastChangeSeq(b) - lastChangeSeq(a));
    const blockedStep = blockedSteps[0];
    // Paused only when every blocked step this build knows of was blocked for `paused`; one other
    // reason (or none read yet) keeps the red blocked marker, so a pause never hides an error.
    const allPaused =
        blockedSteps.length > 0 &&
        blockedSteps.every((s) => s.blockedReason === PAUSED);
    const owed = mine
        .filter(
            (s) =>
                s.owedApproval !== null &&
                latestStatus(s) === "completed" &&
                (s.runId === null || state.endedRuns[s.runId] === undefined),
        )
        .sort(
            (a, b) => (b.owedApproval?.seq ?? 0) - (a.owedApproval?.seq ?? 0),
        )[0];
    const approvalOwed = owed ? (owed.owedApproval?.kind ?? "") : null;

    if (touched.length === 0 && !(baselineClosed && base.activeSteps > 0)) {
        return {
            key: base.key,
            name: base.name,
            department: base.department,
            state: base.state,
            active_steps: base.activeSteps,
            since_seq: base.sinceSeq,
            tool: base.state === "working" ? tool : null,
            blockedReason:
                base.state === "blocked"
                    ? (blockedStep?.blockedReason ?? null)
                    : null,
            paused: base.state === "blocked" && allPaused,
            approvalOwed,
        };
    }

    // Steps the snapshot already counted: touched steps that existed and were open at the baseline.
    const countedAtBase = touched.filter((s) => {
        const at = statusAt(s, S);
        return at !== null && (at === "existing" || !TERMINAL.has(at));
    });
    const untouched = baselineClosed
        ? 0
        : Math.max(0, base.activeSteps - countedAtBase.length);
    // If a step that explained the baseline state has moved on, the untouched ones are at most as
    // active as the baseline and at least queued: show the least active non-idle state.
    const explained = countedAtBase.some((s) => {
        const at = statusAt(s, S);
        return at === "existing" || (at !== null && stateOf(at) === base.state);
    });
    const untouchedState: RoleState = explained ? "queued" : base.state;

    const open = touched.filter((s) => {
        const st = latestStatus(s);
        return st !== null && !TERMINAL.has(st);
    });
    const states = open
        .map((s) => stateOf(latestStatus(s) as StepStatus))
        .filter((s): s is RoleState => s !== null);
    if (untouched > 0 && untouchedState !== "idle") states.push(untouchedState);
    const derived = strongest(states);
    const sinceSeq =
        touched.length > 0
            ? Math.max(...touched.map(lastChangeSeq))
            : Math.max(
                  S,
                  ...state.baselineRunIds.map((id) => state.endedRuns[id] ?? S),
              );

    return {
        key: base.key,
        name: base.name,
        department: base.department,
        state: derived,
        active_steps: open.length + untouched,
        since_seq:
            derived === base.state && base.sinceSeq !== null
                ? base.sinceSeq
                : sinceSeq,
        tool: derived === "working" ? tool : null,
        blockedReason:
            derived === "blocked" ? (blockedStep?.blockedReason ?? null) : null,
        // Untouched baseline steps the snapshot shows blocked have no reason this build can read.
        paused:
            derived === "blocked" &&
            allPaused &&
            !(untouched > 0 && untouchedState === "blocked"),
        approvalOwed,
    };
}

/**
 * Anchors from persisted state: a role in an open review stands at the review table (its own seat
 * if that is where it sits); a blocked role that is not merely paused stands in the Director's
 * office; everyone else sits at their desk. Pure, so a snapshot, a replay and a live feed that end
 * in the same events end with the same positions.
 */
function deriveFigures(
    state: OfficeState,
    roles: OfficeRole[],
): Record<string, Figure> {
    const figures: Record<string, Figure> = {};
    const reviewing = new Set<string>();
    let reviewRank = 0;
    const reviews = Object.values(state.reviews).sort((a, b) => a.seq - b.seq);
    for (const r of reviews) {
        for (const role of [r.maker, r.reviewer]) {
            if (!role || !ROLE_SEATS[role] || reviewing.has(role)) continue;
            reviewing.add(role);
            const atTable = ROLE_SEATS[role]?.station === "review_table";
            figures[role] = {
                anchor: atTable ? seatAnchor(role) : reviewAnchor(reviewRank++),
                reviewing: true,
            };
        }
    }
    let directorRank = 0;
    for (const role of roles) {
        if (!ROLE_SEATS[role.key] || figures[role.key]) continue;
        const sent = role.state === "blocked" && !role.paused;
        figures[role.key] = {
            anchor: sent
                ? directorAnchor(directorRank++)
                : seatAnchor(role.key),
            reviewing: false,
        };
    }
    return figures;
}

function deriveSubagents(state: OfficeState): Record<string, SubagentMarker> {
    const out: Record<string, SubagentMarker> = {};
    for (const [stepId, agents] of Object.entries(state.subagentLog)) {
        const step = state.steps[stepId];
        if (!step?.roleKey) continue;
        // A finished step has no subagents left, whether or not their stop hook fired.
        const status = latestStatus(step);
        if (status !== null && TERMINAL.has(status)) continue;
        if (status === "completed" || status === "failed") continue;
        const marker = out[step.roleKey] ?? { count: 0, names: [] };
        for (const a of Object.values(agents)) {
            marker.count += 1;
            const entry = marker.names.find((n) => n.name === a.name);
            if (entry) entry.count += 1;
            else marker.names.push({ name: a.name, count: 1 });
        }
        out[step.roleKey] = marker;
    }
    for (const m of Object.values(out))
        m.names.sort((a, b) => a.name.localeCompare(b.name));
    return out;
}

function deriveThumbs(
    state: OfficeState,
    roles: OfficeRole[],
): Record<string, Thumb> {
    const out: Record<string, Thumb> = {};
    for (const role of roles) {
        let best: Thumb | null = null;
        for (const step of Object.values(state.steps)) {
            if (step.roleKey !== role.key) continue;
            const art = state.artifacts[step.id];
            if (!art) continue;
            const status = latestStatus(step);
            const open =
                (status !== null && !TERMINAL.has(status)) ||
                (status === "completed" && step.owedApproval !== null);
            if (!open) continue;
            if (best === null || art.seq > best.seq) best = art;
        }
        if (best) out[role.key] = best;
    }
    return out;
}

function deriveHumans(state: OfficeState): Record<HumanKey, HumanFigure> {
    const humans = idleHumans();
    for (const a of Object.values(state.assignments)) {
        const h = humans[a.human];
        h.open += 1;
        h.state = "working";
    }
    return humans;
}

function derive(state: OfficeState): OfficeState {
    const roles: OfficeRole[] = [];
    for (const key of state.roleOrder) {
        const base = state.baseline[key];
        if (base) roles.push(deriveRole(state, base));
    }
    return {
        ...state,
        roles,
        figures: deriveFigures(state, roles),
        humans: deriveHumans(state),
        subagents: deriveSubagents(state),
        thumbs: deriveThumbs(state, roles),
    };
}

function isHumanKey(v: unknown): v is HumanKey {
    return typeof v === "string" && (HUMAN_KEYS as string[]).includes(v);
}

/** Roles that had a step in a run, in seat order of the roster (for the celebration). */
function rolesOfRun(state: OfficeState, runId: string): string[] {
    const found = new Set<string>();
    for (const s of Object.values(state.steps))
        if (s.runId === runId && s.roleKey && ROLE_SEATS[s.roleKey])
            found.add(s.roleKey);
    return [...found].sort();
}

function pushLink(state: OfficeState, link: FlowLink): FlowLink[] {
    if (state.links.some((l) => l.id === link.id)) return state.links;
    const next = [...state.links, link].sort((a, b) => a.seq - b.seq);
    return next.length > MAX_LINKS ? next.slice(next.length - MAX_LINKS) : next;
}

/** Walk transitions for the anchors that changed between two derived states. */
function walkMoves(prev: OfficeState, next: OfficeState): WalkMove[] {
    const moves: WalkMove[] = [];
    for (const [role, fig] of Object.entries(next.figures)) {
        const before = prev.figures[role]?.anchor ?? seatAnchor(role);
        if (before !== fig.anchor)
            moves.push({ role, from: before, to: fig.anchor });
    }
    return moves;
}

function upsertStep(
    state: OfficeState,
    row: EventRow,
    stepId: string,
    status: StepStatus | null,
): Record<string, StepRecord> {
    const prev = state.steps[stepId];
    const base: StepRecord = prev ?? {
        id: stepId,
        runId: row.run_id,
        roleKey: row.role_key,
        history: [],
        firstSeq: row.seq,
        firstType: row.type,
        blockedReason: null,
        blockedSeq: 0,
        tool: null,
        owedApproval: null,
    };
    const next: StepRecord = { ...base };
    if (next.runId === null) next.runId = row.run_id;
    if (next.roleKey === null) next.roleKey = row.role_key;
    if (row.seq < next.firstSeq) {
        next.firstSeq = row.seq;
        next.firstType = row.type;
    }
    // A step of a run that already ended cannot be reopened by a late event.
    const endedAt =
        next.runId !== null ? state.endedRuns[next.runId] : undefined;
    if (status !== null) {
        next.history = closeAt(
            insertHistory(next.history, row.seq, status),
            endedAt,
        );
    }
    return { ...state.steps, [stepId]: next };
}

function pushTransition(state: OfficeState, t: Transition): Transition[] {
    if (state.transitions.some((x) => x.id === t.id)) return state.transitions;
    const next = [...state.transitions, t];
    // The state is already final; dropping the oldest queued animations only skips a replay.
    return next.length > MAX_TRANSITIONS
        ? next.slice(next.length - MAX_TRANSITIONS)
        : next;
}

function roleOfStep(state: OfficeState, stepId: unknown): string | null {
    const id = str(stepId);
    return id === null ? null : (state.steps[id]?.roleKey ?? null);
}

function applyEvent(
    state: OfficeState,
    row: EventRow,
    animate: boolean,
): OfficeState {
    const seen = state.applied[row.seq];
    const isStub = row.payload_omitted === true;
    if (seen === "full" || (seen === "stub" && isStub)) return state;
    // A full row replacing a stub: lifecycle was already applied from the stub's columns; only the
    // payload-dependent detail is applied now.
    const detailOnly = seen === "stub";
    // Newer than everything applied: only then may it animate (a late event must not replay out of order).
    const fresh =
        row.seq > state.maxSeq || (detailOnly && row.seq >= state.maxSeq);
    // Nothing the mount snapshot already covers animates.
    const canAnimate = animate && fresh && !isStub && row.seq > state.mountSeq;

    let next: OfficeState = {
        ...state,
        applied: { ...state.applied, [row.seq]: isStub ? "stub" : "full" },
        maxSeq: Math.max(state.maxSeq, row.seq),
        animatedSeq: canAnimate ? row.seq : state.animatedSeq,
    };
    const p = row.payload;
    const stepId = row.step_id;

    const lifecycle = (status: StepStatus) => {
        if (!detailOnly && stepId)
            next = { ...next, steps: upsertStep(next, row, stepId, status) };
    };

    switch (row.type) {
        case "step.queued":
            lifecycle("queued");
            break;
        case "step.started":
            lifecycle("running");
            break;
        case "step.completed":
            lifecycle("completed");
            break;
        case "step.failed":
            lifecycle("failed");
            break;
        case "step.cancelled":
            lifecycle("cancelled");
            break;
        case "step.blocked": {
            lifecycle("blocked");
            if (stepId && !isStub) {
                const s = next.steps[stepId];
                if (s && s.blockedSeq <= row.seq)
                    next = {
                        ...next,
                        steps: {
                            ...next.steps,
                            [stepId]: {
                                ...s,
                                blockedReason: str(p.reason_code),
                                blockedSeq: row.seq,
                            },
                        },
                    };
            }
            if (canAnimate && row.role_key) {
                next.announcement = {
                    kind: "blocked",
                    seq: row.seq,
                    roleKey: row.role_key,
                    reason: str(p.reason_code),
                };
            }
            break;
        }
        case "step.awaiting_approval": {
            // Written with `step.completed` when a gated step completes: the step is done (its
            // role goes idle) and its output owes an approval. Not activity: nothing animates.
            const id = stepId ?? str(p.step_id);
            if (!id) break;
            const owedRow: EventRow = { ...row, step_id: id };
            if (!detailOnly)
                next = {
                    ...next,
                    steps: upsertStep(next, owedRow, id, "completed"),
                };
            const s = next.steps[id];
            const decidedAt = next.decided[`step:${id}`];
            if (
                s &&
                (decidedAt === undefined || decidedAt < row.seq) &&
                (s.owedApproval === null || s.owedApproval.seq <= row.seq)
            ) {
                next = {
                    ...next,
                    steps: {
                        ...next.steps,
                        [id]: {
                            ...s,
                            owedApproval: {
                                kind: isStub
                                    ? (s.owedApproval?.kind ?? null)
                                    : str(p.kind),
                                seq: row.seq,
                            },
                        },
                    },
                };
            }
            if (canAnimate && row.role_key)
                next.announcement = {
                    kind: "approval_owed",
                    seq: row.seq,
                    roleKey: row.role_key,
                };
            break;
        }
        case "step.recovered": {
            // The event names the new attempt (queued); the interrupted attempt is in the payload.
            lifecycle("queued");
            const previous = str(p.previous_step_id);
            if (previous && !isStub) {
                const prevRow: EventRow = { ...row, step_id: previous };
                next = {
                    ...next,
                    steps: upsertStep(next, prevRow, previous, "interrupted"),
                };
            }
            break;
        }
        case "tool.invoked": {
            if (!stepId || isStub) {
                // Register the step so its role is known; the chip needs the payload.
                if (stepId && !next.steps[stepId])
                    next = {
                        ...next,
                        steps: upsertStep(next, row, stepId, null),
                    };
                break;
            }
            next = { ...next, steps: upsertStep(next, row, stepId, null) };
            const s = next.steps[stepId];
            const name = str(p.tool) ?? str(p.tool_name) ?? str(p.name);
            if (s && name && (s.tool === null || s.tool.seq < row.seq)) {
                next = {
                    ...next,
                    steps: {
                        ...next.steps,
                        [stepId]: {
                            ...s,
                            tool: { name, ok: p.ok !== false, seq: row.seq },
                        },
                    },
                };
            }
            break;
        }
        case "handoff.created": {
            if (isStub) break;
            const fromRole =
                str(p.from_role) ??
                roleOfStep(next, p.from_step_id) ??
                row.role_key;
            const toRole = str(p.to_role) ?? roleOfStep(next, p.to_step_id);
            next = {
                ...next,
                links: pushLink(next, {
                    id: `handoff:${row.seq}`,
                    kind: "handoff",
                    seq: row.seq,
                    runId: row.run_id,
                    fromStep: str(p.from_step_id),
                    toStep: str(p.to_step_id),
                    fromRole,
                    toRole,
                }),
            };
            if (canAnimate && fromRole && toRole && fromRole !== toRole) {
                next.transitions = pushTransition(next, {
                    id: `handoff:${row.seq}`,
                    kind: "handoff",
                    seq: row.seq,
                    fromRole,
                    toRole,
                });
                next.announcement = {
                    kind: "handoff",
                    seq: row.seq,
                    fromRole,
                    toRole,
                };
            }
            break;
        }
        case "approval.requested": {
            if (isStub) break;
            const key = approvalKey(p.approval_id) ?? `event:${row.id}`;
            const decidedAt = next.decided[key];
            if (decidedAt !== undefined && decidedAt > row.seq) break;
            if (!next.approvals[key]) {
                next = {
                    ...next,
                    approvals: {
                        ...next.approvals,
                        [key]: {
                            key,
                            seq: row.seq,
                            kind: str(p.kind),
                            runId: row.run_id,
                            stepId: row.step_id,
                            roleKey: row.role_key,
                            summary: row.summary || null,
                        },
                    },
                };
            }
            if (canAnimate) {
                next.announcement = {
                    kind: "approval_requested",
                    seq: row.seq,
                    roleKey: row.role_key,
                };
                if (row.role_key && ROLE_SEATS[row.role_key])
                    next.transitions = pushTransition(next, {
                        id: `approval:${row.seq}`,
                        kind: "approval",
                        seq: row.seq,
                        fromRole: row.role_key,
                    });
            }
            break;
        }
        case "review.requested": {
            if (isStub) break;
            const key =
                str(p.review_id) ??
                (row.step_id ? `step:${row.step_id}` : `seq:${row.seq}`);
            if ((next.reviewsDone[key] ?? 0) > row.seq) break;
            const maker =
                str(p.maker_role) ??
                str(p.from_role) ??
                roleOfStep(next, p.maker_step_id ?? p.subject_step_id);
            const reviewer = str(p.reviewer_role) ?? row.role_key ?? "reviewer";
            next = {
                ...next,
                reviews: {
                    ...next.reviews,
                    [key]: {
                        key,
                        seq: row.seq,
                        runId: row.run_id,
                        stepId: row.step_id,
                        maker,
                        reviewer,
                    },
                },
            };
            if (canAnimate)
                next.announcement = {
                    kind: "review_requested",
                    seq: row.seq,
                    maker,
                    reviewer,
                };
            break;
        }
        case "review.completed": {
            if (isStub) break;
            const key =
                str(p.review_id) ??
                (row.step_id ? `step:${row.step_id}` : `seq:${row.seq}`);
            const open = Object.values(next.reviews).filter(
                (r) =>
                    r.key === key ||
                    (str(p.review_id) === null &&
                        row.step_id !== null &&
                        r.stepId === row.step_id),
            );
            const { ...rest } = next.reviews;
            for (const r of open) delete rest[r.key];
            next = {
                ...next,
                reviews: rest,
                reviewsDone: {
                    ...next.reviewsDone,
                    [key]: Math.max(next.reviewsDone[key] ?? 0, row.seq),
                },
            };
            if (canAnimate)
                next.announcement = {
                    kind: "review_completed",
                    seq: row.seq,
                    verdict: str(p.verdict),
                };
            break;
        }
        case "consultation.requested":
        case "consultation.answered": {
            if (isStub) break;
            const answered = row.type === "consultation.answered";
            const id = str(p.consultation_id) ?? `seq:${row.seq}`;
            const known = next.consultations[id];
            const fromRole =
                str(p.from_role) ??
                known?.fromRole ??
                roleOfStep(next, p.asking_step_id);
            const toRole =
                str(p.to_role) ??
                known?.toRole ??
                roleOfStep(next, p.consulted_step_id);
            if (answered) {
                const { [id]: _closed, ...open } = next.consultations;
                next = {
                    ...next,
                    consultations: open,
                    consultationsDone: {
                        ...next.consultationsDone,
                        [id]: Math.max(
                            next.consultationsDone[id] ?? 0,
                            row.seq,
                        ),
                    },
                    links: next.links.map((l) =>
                        l.id === `consultation:${id}`
                            ? { ...l, answered: true }
                            : l,
                    ),
                };
            } else if ((next.consultationsDone[id] ?? 0) < row.seq) {
                if (fromRole && toRole)
                    next = {
                        ...next,
                        consultations: {
                            ...next.consultations,
                            [id]: {
                                id,
                                seq: row.seq,
                                runId: row.run_id,
                                fromRole,
                                toRole,
                            },
                        },
                    };
            }
            if (
                fromRole &&
                toRole &&
                !next.links.some((l) => l.id === `consultation:${id}`)
            )
                next = {
                    ...next,
                    links: pushLink(next, {
                        id: `consultation:${id}`,
                        kind: "consultation",
                        seq: row.seq,
                        runId: row.run_id,
                        fromStep: str(p.asking_step_id),
                        toStep: str(p.consulted_step_id),
                        fromRole,
                        toRole,
                        answered,
                    }),
                };
            if (canAnimate && fromRole && toRole) {
                next.transitions = pushTransition(next, {
                    id: `consult:${row.seq}`,
                    kind: "consult",
                    seq: row.seq,
                    phase: answered ? "answer" : "ask",
                    fromRole: answered ? toRole : fromRole,
                    toRole: answered ? fromRole : toRole,
                });
                next.announcement = {
                    kind: "consultation",
                    seq: row.seq,
                    fromRole,
                    toRole,
                    answered,
                };
            }
            break;
        }
        case "subagent.started":
        case "subagent.completed": {
            // The hooks carry the subagent type and id, never its purpose (docs/PROTOCOLS.md).
            if (isStub || !stepId) break;
            if (!next.steps[stepId])
                next = {
                    ...next,
                    steps: upsertStep(next, row, stepId, null),
                };
            const agentId = str(p.agent_id) ?? `seq:${row.seq}`;
            const log = { ...(next.subagentLog[stepId] ?? {}) };
            const started = row.type === "subagent.started";
            if (started) {
                if (!log[agentId])
                    log[agentId] = {
                        name: str(p.name) ?? "subagent",
                        seq: row.seq,
                    };
            } else delete log[agentId];
            next = {
                ...next,
                subagentLog: { ...next.subagentLog, [stepId]: log },
            };
            if (canAnimate)
                next.announcement = {
                    kind: "subagent",
                    seq: row.seq,
                    roleKey: row.role_key,
                    name: str(p.name),
                    started,
                };
            break;
        }
        case "artifact.created":
        case "artifact.versioned": {
            if (isStub || !stepId) break;
            const prev = next.artifacts[stepId];
            if (prev && prev.seq > row.seq) break;
            const version = typeof p.version === "number" ? p.version : null;
            next = {
                ...next,
                artifacts: {
                    ...next.artifacts,
                    [stepId]: { kind: str(p.kind), version, seq: row.seq },
                },
            };
            if (!next.steps[stepId])
                next = {
                    ...next,
                    steps: upsertStep(next, row, stepId, null),
                };
            break;
        }
        case "assignment.created":
        case "assignment.completed": {
            // Reserved (docs/PROTOCOLS.md): no module records human assignments yet; the reducer is ready.
            if (isStub) break;
            const human = isHumanKey(p.human_role) ? p.human_role : null;
            if (!human) break;
            const id = str(p.assignment_id) ?? `seq:${row.seq}`;
            const done = row.type === "assignment.completed";
            if (done) {
                const { [id]: _closed, ...open } = next.assignments;
                next = {
                    ...next,
                    assignments: open,
                    assignmentsDone: {
                        ...next.assignmentsDone,
                        [id]: Math.max(next.assignmentsDone[id] ?? 0, row.seq),
                    },
                };
            } else if ((next.assignmentsDone[id] ?? 0) < row.seq) {
                next = {
                    ...next,
                    assignments: {
                        ...next.assignments,
                        [id]: { id, seq: row.seq, human },
                    },
                };
            }
            if (canAnimate) {
                if (done)
                    next.transitions = pushTransition(next, {
                        id: `celebrate:${row.seq}`,
                        kind: "celebrate",
                        seq: row.seq,
                        roles: [],
                        humans: [human],
                    });
                else
                    next.transitions = pushTransition(next, {
                        id: `brief:${row.seq}`,
                        kind: "brief",
                        seq: row.seq,
                        fromRole:
                            row.role_key && ROLE_SEATS[row.role_key]
                                ? row.role_key
                                : "producer",
                        human,
                    });
                next.announcement = {
                    kind: "assignment",
                    seq: row.seq,
                    human,
                    done,
                };
            }
            break;
        }
        case "approval.recorded": {
            if (isStub) break;
            // A decision on a step's output clears the "approval owed" marker of that step.
            if (row.step_id) {
                const owedStep = next.steps[row.step_id];
                next = {
                    ...next,
                    decided: {
                        ...next.decided,
                        [`step:${row.step_id}`]: Math.max(
                            next.decided[`step:${row.step_id}`] ?? 0,
                            row.seq,
                        ),
                    },
                };
                if (
                    owedStep?.owedApproval &&
                    owedStep.owedApproval.seq < row.seq
                )
                    next = {
                        ...next,
                        steps: {
                            ...next.steps,
                            [row.step_id]: { ...owedStep, owedApproval: null },
                        },
                    };
            }
            const key = approvalKey(p.approval_id);
            const pending = Object.values(next.approvals).filter(
                (a) => a.seq === null || a.seq < row.seq,
            );
            const match =
                (key !== null
                    ? pending.find((a) => a.key === key)
                    : undefined) ??
                (key === null && row.step_id
                    ? pending.find((a) => a.stepId === row.step_id)
                    : undefined) ??
                (key === null && row.run_id
                    ? pending.find((a) => a.runId === row.run_id)
                    : undefined);
            if (match) {
                const { [match.key]: _gone, ...rest } = next.approvals;
                next = {
                    ...next,
                    approvals: rest,
                    decided: { ...next.decided, [match.key]: row.seq },
                };
            } else {
                if (key !== null)
                    next = {
                        ...next,
                        decided: { ...next.decided, [key]: row.seq },
                    };
                // A decision for an approval this build could not identify in the snapshot.
                if (row.seq > next.baseSeq && next.anonymousApprovals > 0)
                    next = {
                        ...next,
                        anonymousApprovals: next.anonymousApprovals - 1,
                    };
            }
            if (canAnimate)
                next.announcement = {
                    kind: "approval_recorded",
                    seq: row.seq,
                    decision: str(p.decision),
                };
            break;
        }
        case "run.completed":
        case "run.cancelled": {
            if (detailOnly || !row.run_id) break;
            const runId = row.run_id;
            const steps: Record<string, StepRecord> = {};
            for (const [id, s] of Object.entries(next.steps)) {
                if (s.runId !== runId) {
                    steps[id] = s;
                    continue;
                }
                const endedAt = Math.min(
                    next.endedRuns[runId] ?? row.seq,
                    row.seq,
                );
                steps[id] = { ...s, history: closeAt(s.history, endedAt) };
            }
            const approvals = Object.fromEntries(
                Object.entries(next.approvals).filter(
                    ([, a]) => a.runId !== runId,
                ),
            );
            const celebrants =
                canAnimate &&
                row.type === "run.completed" &&
                str(p.outcome) !== "rejected"
                    ? rolesOfRun(next, runId)
                    : [];
            next = {
                ...next,
                steps,
                approvals,
                reviews: Object.fromEntries(
                    Object.entries(next.reviews).filter(
                        ([, r]) => r.runId !== runId,
                    ),
                ),
                consultations: Object.fromEntries(
                    Object.entries(next.consultations).filter(
                        ([, c]) => c.runId !== runId,
                    ),
                ),
                endedRuns: {
                    ...next.endedRuns,
                    [runId]: Math.min(
                        next.endedRuns[runId] ?? row.seq,
                        row.seq,
                    ),
                },
                // Queued handoffs of this run still play: they happened before it ended.
                activeRuns: next.activeRuns.filter((r) => r.id !== runId),
            };
            if (celebrants.length > 0) {
                next.transitions = pushTransition(next, {
                    id: `celebrate:${row.seq}`,
                    kind: "celebrate",
                    seq: row.seq,
                    roles: celebrants,
                    humans: [],
                });
                next.announcement = { kind: "run_completed", seq: row.seq };
            }
            break;
        }
        default:
            // Unknown or not yet drawn types (subagents, artifacts, codex, types added later) change
            // nothing but the seq cursor: no step, no role state, no animation.
            break;
    }
    return pruneApplied(next);
}

function pruneApplied(state: OfficeState): OfficeState {
    const keys = Object.keys(state.applied);
    if (keys.length <= APPLIED_WINDOW) return state;
    const floor = state.maxSeq - APPLIED_WINDOW;
    const applied: Record<number, "stub" | "full"> = {};
    for (const k of keys) {
        const seq = Number(k);
        const v = state.applied[seq];
        if (seq > floor && v) applied[seq] = v;
    }
    return { ...state, applied };
}

function applySnapshot(
    state: OfficeState,
    snapshot: OfficeSnapshot,
): OfficeState {
    // Never let an older snapshot overwrite a newer baseline.
    if (snapshot.last_seq < state.baseSeq) return state;
    const S = snapshot.last_seq;
    const baseline: Record<string, BaselineRole> = {};
    for (const r of snapshot.roles) {
        baseline[r.key] = {
            key: r.key,
            name: r.name,
            department: r.department,
            state: r.state,
            activeSteps: r.active_steps,
            sinceSeq: r.since_seq,
        };
    }

    // Approvals: the snapshot's list replaces everything requested at or before its cursor.
    const approvals: Record<string, PendingApproval> = {};
    let anonymous = 0;
    for (const raw of snapshot.pending_approvals) {
        const parsed = snapshotApprovalSchema.safeParse(raw);
        const key = parsed.success ? approvalKey(parsed.data.id) : null;
        if (!parsed.success || key === null) {
            anonymous += 1;
            continue;
        }
        const decidedAt = state.decided[key];
        if (decidedAt !== undefined && decidedAt > S) continue;
        approvals[key] = {
            key,
            seq: null,
            kind: parsed.data.kind ?? null,
            runId: parsed.data.run_id ?? null,
            stepId: parsed.data.step_id ?? null,
            roleKey: parsed.data.role_key ?? null,
            summary: parsed.data.summary ?? null,
        };
    }
    for (const a of Object.values(state.approvals))
        if (a.seq !== null && a.seq > S && !approvals[a.key])
            approvals[a.key] = a;

    // Steps of runs that ended at or before the cursor are fully described by the snapshot.
    const steps: Record<string, StepRecord> = {};
    for (const [id, s] of Object.entries(state.steps)) {
        const endedAt = s.runId !== null ? state.endedRuns[s.runId] : undefined;
        if (endedAt !== undefined && endedAt <= S && lastChangeSeq(s) <= S)
            continue;
        steps[id] = s;
    }
    const activeRuns = snapshot.active_runs.filter((r) => {
        const endedAt = state.endedRuns[r.id];
        return endedAt === undefined || endedAt <= S;
    });

    return {
        ...state,
        baseSeq: S,
        mountSeq: state.mountSeq < 0 ? S : state.mountSeq,
        baseline,
        baselineRunIds: snapshot.active_runs.map((r) => r.id),
        roleOrder: snapshot.roles.map((r) => r.key),
        approvals,
        anonymousApprovals: anonymous,
        steps,
        activeRuns,
        // maxSeq stays an event cursor: a snapshot must not make the events it covers look late.
    };
}

export function officeReducer(
    state: OfficeState,
    action: OfficeAction,
): OfficeState {
    switch (action.type) {
        case "reset":
            return initialOfficeState;
        case "snapshot": {
            const next = applySnapshot(state, action.snapshot);
            return next === state ? state : derive(next);
        }
        case "event": {
            const applied = applyEvent(
                state,
                action.row,
                action.animate === true,
            );
            if (applied === state) return state;
            const next = derive(applied);
            // An event that was allowed to animate also walks every figure whose anchor it changed
            // (review table, Director's office, and back). The final positions are state either way.
            if (next.animatedSeq === action.row.seq) {
                const moves = walkMoves(state, next);
                if (moves.length > 0)
                    return {
                        ...next,
                        transitions: pushTransition(next, {
                            id: `walk:${action.row.seq}`,
                            kind: "walk",
                            seq: action.row.seq,
                            moves,
                        }),
                    };
            }
            return next;
        }
        case "transitionDone": {
            if (!state.transitions.some((t) => t.id === action.id))
                return state;
            return {
                ...state,
                transitions: state.transitions.filter(
                    (t) => t.id !== action.id,
                ),
            };
        }
    }
}

/** Badge count on the owner's desk. */
export function pendingApprovalCount(state: OfficeState): number {
    return Object.keys(state.approvals).length + state.anonymousApprovals;
}

/** Strips the MCP server prefix from tool names for the desk chip (`mcp__orbit__web_fetch` → `web_fetch`). */
export function shortToolName(name: string): string {
    const parts = name.split("__");
    return parts[parts.length - 1] || name;
}

/**
 * Running steps of an active run: the snapshot's `working_steps`, moved by the lifecycle events
 * applied after it. Until the next snapshot re-read, a run chip must not say a step is working
 * after its `step.blocked`, `step.completed` or `run.cancelled` arrived. Errs low: a step whose
 * status at the snapshot is unknown counts as already included.
 */
export function runWorkingSteps(state: OfficeState, run: ActiveRun): number {
    if (state.endedRuns[run.id] !== undefined) return 0;
    let n = run.working_steps;
    for (const s of Object.values(state.steps)) {
        if (s.runId !== run.id) continue;
        if (!s.history.some((h) => h.seq > state.baseSeq)) continue;
        const at = statusAt(s, state.baseSeq);
        const counted = at === "running" || at === "existing";
        const running = latestStatus(s) === "running";
        if (counted && !running) n -= 1;
        else if (!counted && running) n += 1;
    }
    return Math.max(0, n);
}
