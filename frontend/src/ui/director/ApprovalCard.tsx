import { type FormEvent, useEffect, useId, useRef, useState } from "react";
import {
    type ApprovalStatus,
    type ConceptsPreview,
    type DesignPreview,
    type Decision,
    DECISIONS,
    type DecisionResult,
    decidePermission,
    decideApproval,
    decisionResultSchema,
    NOTE_MAX,
    REASON_CODES,
    type ReasonCode,
} from "../../api/director";
import { ApiError } from "../../api/http";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import { pendingApprovals, recordedDecisions } from "../../state/approvals";
import { useDirectorOptional } from "../../state/DirectorProvider";
import {
    draftKey,
    pendingKey,
    readDraft,
    writeDraft,
} from "../../state/draftStorage";
import { useEventsOptional } from "../../state/EventsProvider";
import { useStepName, useWorkflowName } from "../panel/format";
import { When } from "../panel/PanelTabs";
import { DesignPreviewView } from "./DesignPreview";

/** What an approval card shows: from a Director `approval` card, the office snapshot or a panel step. */
export interface ApprovalSubject {
    id: string;
    kind: string;
    /** The status the source recorded; live events and this tab's own decision override it. */
    status: ApprovalStatus;
    runId: string | null;
    stepId: string | null;
    stepKey: string | null;
    definitionKey: string | null;
    roleKey: string | null;
    clientName: string | null;
    round: number | null;
    summary: string | null;
    createdAt: string | null;
    /** Decisions Laravel offers this user (an `approval` card); null derives them from permissions. */
    actions: readonly Decision[] | null;
    reasonCodes: readonly ReasonCode[] | null;
    /** Set on concept approvals (Director card): the concepts with the platform's originality. */
    concepts?: ConceptsPreview | null;
    /** Set on graphic approvals (Director card): sizes, thumbnails and QA status (p3.studio_ui). */
    design?: DesignPreview | null;
}

/** Originality of one concept or of the set, as the platform measured it, or "not available" with why. */
export function OriginalityLine({
    status,
    similarity,
    flagged,
    reason,
    windowDays,
    compared,
}: {
    status: "scored" | "not_available";
    similarity: number | null;
    flagged: boolean;
    reason: string | null;
    windowDays: number;
    compared: number;
}) {
    const { t, formatNumber } = useI18n();
    if (status !== "scored" || similarity === null)
        return (
            <p className="text-12 text-ink-2" data-testid="originality-na">
                {t("originality.notAvailable")}
                {reason && (
                    <>
                        {" "}
                        <bdi className="bidi-plain text-ink-3">{reason}</bdi>
                    </>
                )}
            </p>
        );
    return (
        <p
            className={`text-12 ${flagged ? "font-medium text-danger" : "text-ink-2"}`}
            data-testid="originality-score"
        >
            {t("originality.score", {
                value: formatNumber(Math.round(similarity * 100) / 100),
                days: windowDays,
                count: compared,
            })}
            {flagged && <> {t("originality.flagged")}</>}
        </p>
    );
}

function ConceptsPreviewView({ concepts }: { concepts: ConceptsPreview }) {
    const { t } = useI18n();
    const o = concepts.originality;
    return (
        <section
            className="mt-3 border-t border-line pt-2"
            aria-label={t("concepts.preview")}
            data-testid="approval-concepts"
        >
            <h5 className="mb-1.5 text-12 font-medium text-ink-3">
                {t("concepts.preview")}
            </h5>
            <ol className="m-0 flex list-none flex-col gap-2 p-0">
                {concepts.items.map((c) => (
                    <li
                        key={c.id}
                        className="rounded-chip border border-line px-2 py-1.5"
                        data-testid="approval-concept"
                    >
                        <p className="bidi-plain text-13 font-medium text-ink-1">
                            <bdi>{c.title}</bdi>
                        </p>
                        {c.hook && (
                            <p className="bidi-plain text-12 text-ink-2">
                                <bdi>{c.hook}</bdi>
                            </p>
                        )}
                        <OriginalityLine
                            status={o.status}
                            similarity={c.similarity}
                            flagged={c.flagged}
                            reason={o.reason}
                            windowDays={o.window_days}
                            compared={o.compared_against}
                        />
                    </li>
                ))}
            </ol>
        </section>
    );
}

export type ShownStatus = ApprovalStatus | "decided";

/** Validation of the decision form; Laravel validates the same rules again. */
export function validateDecision(
    decision: Decision,
    note: string,
    reason: ReasonCode | "",
): "noteRequired" | "reasonRequired" | "noteTooLong" | null {
    if (note.length > NOTE_MAX) return "noteTooLong";
    if (decision === "approve") return null;
    if (reason === "") return "reasonRequired";
    if (note.trim() === "") return "noteRequired";
    return null;
}

function readResult(user: string | number, id: string): DecisionResult | null {
    const parsed = decisionResultSchema.safeParse(
        readDraft(draftKey("approval", "result", user, id)),
    );
    return parsed.success ? parsed.data : null;
}

/** The approval's status as this page knows it: own decision, then events, then the source. */
export function useApprovalStatus(
    subject: ApprovalSubject,
    own: DecisionResult | null,
): ShownStatus {
    const events = useEventsOptional();
    if (own) return own.status;
    if (events) {
        const recorded = recordedDecisions(events.state)[subject.id];
        if (recorded) return recorded;
    }
    if (subject.status !== "pending") return subject.status;
    if (events?.state.initialized && events.state.phase === "live") {
        const waiting = pendingApprovals(events.state).some(
            (a) => a.id === subject.id,
        );
        if (!waiting) return "decided";
    }
    return "pending";
}

type Mode =
    | { step: "idle" }
    | { step: "form"; decision: Decision }
    | { step: "confirm"; decision: Decision }
    | { step: "sending"; decision: Decision };

const BUTTON =
    "rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

export function ApprovalCardView({
    subject,
    testId = "approval-card",
}: {
    subject: ApprovalSubject;
    testId?: string;
}) {
    const { t, tMaybe } = useI18n();
    const { user, can } = useAuth();
    const director = useDirectorOptional();
    const workflow = useWorkflowName();
    const stepName = useStepName();
    const userId = user?.id ?? "anonymous";
    const [result, setResult] = useState<DecisionResult | null>(() =>
        readResult(userId, subject.id),
    );
    const status = useApprovalStatus(subject, result);
    const [mode, setMode] = useState<Mode>({ step: "idle" });
    const [note, setNote] = useState("");
    const [reason, setReason] = useState<ReasonCode | "">("");
    const [error, setError] = useState<string | null>(null);
    const [attached, setAttached] = useState(false);
    const id = useId();
    const confirmRef = useRef<HTMLParagraphElement>(null);
    const firstFieldRef = useRef<HTMLSelectElement>(null);

    const allowed: readonly Decision[] =
        subject.actions ??
        (can(decidePermission(subject.kind)) && can("view-office")
            ? DECISIONS
            : []);
    const reasons =
        subject.reasonCodes && subject.reasonCodes.length > 0
            ? subject.reasonCodes
            : REASON_CODES;
    const kind = tMaybe(
        `approval.kind.${subject.kind}`,
        subject.kind.replace(/_/g, " "),
    );
    const pending = status === "pending";

    useEffect(() => {
        if (mode.step === "confirm") confirmRef.current?.focus();
        if (mode.step === "form") firstFieldRef.current?.focus();
    }, [mode.step]);

    const choose = (decision: Decision) => {
        setError(null);
        setMode(
            decision === "approve"
                ? { step: "confirm", decision }
                : { step: "form", decision },
        );
    };

    const onContinue = (e: FormEvent) => {
        e.preventDefault();
        if (mode.step !== "form") return;
        const problem = validateDecision(mode.decision, note, reason);
        if (problem) {
            setError(t(`approval.error.${problem}`));
            return;
        }
        setError(null);
        setMode({ step: "confirm", decision: mode.decision });
    };

    const submit = async (decision: Decision) => {
        const problem = validateDecision(decision, note, reason);
        if (problem) {
            setError(t(`approval.error.${problem}`));
            setMode(
                decision === "approve"
                    ? { step: "idle" }
                    : { step: "form", decision },
            );
            return;
        }
        const body = {
            approval_id: subject.id,
            decision,
            note:
                decision === "approve"
                    ? note.trim() === ""
                        ? null
                        : note
                    : note,
            reason_code: decision === "approve" ? null : (reason as ReasonCode),
        };
        const storage = draftKey("approval", "pending", userId, subject.id);
        // Stored before the request: a resend after a lost answer or a reload repeats this write.
        const key = pendingKey(storage, JSON.stringify(body));
        setMode({ step: "sending", decision });
        setError(null);
        try {
            const res = await decideApproval(body, key);
            writeDraft(storage, null);
            writeDraft(draftKey("approval", "result", userId, subject.id), res);
            setResult(res);
            setMode({ step: "idle" });
        } catch (err) {
            const code = err instanceof ApiError ? err.code : "network";
            if (
                err instanceof ApiError &&
                (err.status === 409 ||
                    err.status === 422 ||
                    err.status === 404 ||
                    err.status === 403)
            )
                writeDraft(storage, null);
            setError(
                code === "approval_decided" ||
                    code === "not_found" ||
                    code === "forbidden"
                    ? t(`approval.error.${code}`)
                    : `${t("approval.error.generic")} ${err instanceof Error ? err.message : String(err)}`,
            );
            setMode(
                decision === "approve"
                    ? { step: "idle" }
                    : { step: "form", decision },
            );
        }
    };

    const role = subject.roleKey
        ? tMaybe(`role.${subject.roleKey}`, subject.roleKey)
        : null;
    const refs = [
        `approval ${subject.id}`,
        subject.runId ? `run ${subject.runId}` : null,
        subject.stepId ? `step ${subject.stepId}` : null,
    ]
        .filter(Boolean)
        .join("\n");

    return (
        <article
            className="rounded-card border border-signal/40 bg-surface p-3"
            aria-labelledby={`${id}-title`}
            data-testid={testId}
            data-approval-id={subject.id}
            data-status={status}
            title={`${t("card.refs")}:\n${refs}`}
        >
            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                <h4
                    id={`${id}-title`}
                    className="text-13 font-semibold text-ink-1"
                >
                    {t("approval.title", { kind })}
                </h4>
                <span
                    className={`inline-flex items-center gap-1.5 text-12 font-medium ${pending ? "text-signal" : "text-ink-2"}`}
                    data-testid="approval-status"
                >
                    <span
                        className={`size-1.5 rounded-full ${pending ? "bg-signal" : "border border-ink-2"}`}
                        aria-hidden="true"
                    />
                    {t(`approval.status.${status}`)}
                </span>
            </header>
            {subject.summary && (
                <p className="bidi-plain mb-2 text-14 text-ink-1">
                    <bdi>{subject.summary}</bdi>
                </p>
            )}
            <dl className="m-0 grid grid-cols-2 gap-x-4 gap-y-1.5 text-13">
                {role && (
                    <div className="flex min-w-0 flex-col">
                        <dt className="text-12 text-ink-3">
                            {t("approval.from")}
                        </dt>
                        <dd className="m-0 text-ink-1">{role}</dd>
                    </div>
                )}
                <div className="flex min-w-0 flex-col">
                    <dt className="text-12 text-ink-3">
                        {t("approval.client")}
                    </dt>
                    <dd className="m-0 text-ink-1">
                        {subject.clientName ? (
                            <bdi className="bidi-plain">
                                {subject.clientName}
                            </bdi>
                        ) : (
                            <span className="text-ink-2">
                                {t("approval.agencyWide")}
                            </span>
                        )}
                    </dd>
                </div>
                {(subject.stepKey || subject.definitionKey) && (
                    <div className="flex min-w-0 flex-col">
                        <dt className="text-12 text-ink-3">
                            {t("approval.step")}
                        </dt>
                        <dd className="m-0 text-ink-1">
                            {subject.stepKey ? stepName(subject.stepKey) : null}
                            {subject.definitionKey && (
                                <span className="text-ink-3">
                                    {subject.stepKey ? " · " : ""}
                                    {workflow(subject.definitionKey)}
                                </span>
                            )}
                        </dd>
                    </div>
                )}
                {subject.createdAt && (
                    <div className="flex min-w-0 flex-col">
                        <dt className="text-12 text-ink-3">
                            {t("approval.requested")}
                        </dt>
                        <dd className="m-0 text-ink-1">
                            <When iso={subject.createdAt} />
                        </dd>
                    </div>
                )}
                {subject.round !== null && subject.round > 0 && (
                    <div className="flex min-w-0 flex-col">
                        <dt className="text-12 text-ink-3">
                            {t("approval.round")}
                        </dt>
                        <dd className="m-0 text-ink-1">
                            <bdi className="tabular-nums">{subject.round}</bdi>
                        </dd>
                    </div>
                )}
            </dl>

            {subject.concepts && (
                <ConceptsPreviewView concepts={subject.concepts} />
            )}

            {subject.design && <DesignPreviewView design={subject.design} />}

            {result && (
                <div
                    className="mt-3 border-t border-line pt-2 text-13 text-ink-2"
                    role="status"
                    data-testid="approval-result"
                >
                    <p className="text-ink-1">
                        {t(`approval.status.${result.status}`)}
                    </p>
                    {result.run_outcome === "approved" ||
                    result.run_outcome === "rejected" ? (
                        <p>
                            {t(`approval.result.outcome.${result.run_outcome}`)}
                        </p>
                    ) : (
                        <p>
                            {t("approval.result.run", {
                                status: tMaybe(
                                    `run.${result.run_status}`,
                                    result.run_status,
                                ),
                            })}
                        </p>
                    )}
                    {result.next_step_id && <p>{t("approval.result.next")}</p>}
                </div>
            )}

            {pending && allowed.length === 0 && (
                <p className="mt-3 rounded-chip border border-dashed border-line-strong px-2 py-1 text-12 text-ink-2">
                    {t("approval.noPermission")}
                </p>
            )}

            {pending && allowed.length > 0 && mode.step === "idle" && (
                <div
                    className="mt-3 flex flex-wrap gap-2"
                    role="group"
                    aria-label={t("approval.title", { kind })}
                >
                    {allowed.map((d) => (
                        <button
                            key={d}
                            type="button"
                            className={BUTTON}
                            onClick={() => choose(d)}
                            data-testid={`approval-${d}`}
                        >
                            {t(`approval.${d}`)}
                        </button>
                    ))}
                    {director && (
                        <button
                            type="button"
                            className="px-1 text-13 text-ink-1 underline underline-offset-2 hover:text-ink-2"
                            onClick={() =>
                                setAttached(
                                    director.attach({
                                        type: "approval",
                                        id: subject.id,
                                    }),
                                )
                            }
                            data-testid="approval-discuss"
                        >
                            {t("approval.discuss")}
                        </button>
                    )}
                    {attached && (
                        <span
                            className="self-center text-12 text-ink-3"
                            role="status"
                        >
                            {t("approval.attached")}
                        </span>
                    )}
                </div>
            )}

            {pending && mode.step === "form" && (
                <form
                    className="mt-3 flex flex-col gap-2 border-t border-line pt-3"
                    onSubmit={onContinue}
                    noValidate
                >
                    <label
                        className="flex flex-col gap-1 text-12 text-ink-2"
                        htmlFor={`${id}-reason`}
                    >
                        {t("approval.reason")}
                    </label>
                    <select
                        id={`${id}-reason`}
                        ref={firstFieldRef}
                        value={reason}
                        onChange={(e) =>
                            setReason(e.target.value as ReasonCode | "")
                        }
                        className="rounded-chip border border-line-strong bg-raised px-2 py-1.5 text-13 text-ink-1"
                        data-testid="approval-reason"
                        aria-required="true"
                    >
                        <option value="">{t("approval.reasonPick")}</option>
                        {reasons.map((r) => (
                            <option key={r} value={r}>
                                {t(`approval.reasonCode.${r}`)}
                            </option>
                        ))}
                    </select>
                    <label
                        className="text-12 text-ink-2"
                        htmlFor={`${id}-note`}
                    >
                        {t("approval.note")}
                    </label>
                    <textarea
                        id={`${id}-note`}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        rows={3}
                        dir="auto"
                        aria-required="true"
                        aria-describedby={`${id}-note-hint ${id}-note-count`}
                        className="bidi-plain rounded-chip border border-line-strong bg-raised px-2 py-1.5 text-13 text-ink-1"
                        data-testid="approval-note"
                    />
                    <div className="flex flex-wrap justify-between gap-2 text-12 text-ink-3">
                        <span id={`${id}-note-hint`}>
                            {t(
                                `approval.noteHint.${mode.decision === "reject" ? "reject" : "revise"}`,
                            )}
                        </span>
                        <bdi
                            id={`${id}-note-count`}
                            className={`tabular-nums ${note.length > NOTE_MAX ? "text-danger" : ""}`}
                        >
                            {note.length} / {NOTE_MAX}
                        </bdi>
                    </div>
                    {error && (
                        <p
                            role="alert"
                            className="text-13 text-danger"
                            data-testid="approval-error"
                        >
                            {error}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            className={BUTTON}
                            data-testid="approval-continue"
                        >
                            {t("approval.continue")}
                        </button>
                        <button
                            type="button"
                            className="px-2 text-13 text-ink-2 hover:text-ink-1"
                            onClick={() => {
                                setError(null);
                                setMode({ step: "idle" });
                            }}
                        >
                            {t("approval.cancel")}
                        </button>
                    </div>
                </form>
            )}

            {pending &&
                (mode.step === "confirm" || mode.step === "sending") && (
                    <div
                        className="mt-3 flex flex-col gap-2 border-t border-line pt-3"
                        role="group"
                        aria-labelledby={`${id}-confirm`}
                    >
                        <p
                            id={`${id}-confirm`}
                            ref={confirmRef}
                            tabIndex={-1}
                            className="text-13 text-ink-1"
                            data-testid="approval-confirm"
                        >
                            {t(`approval.confirm.${mode.decision}`, { kind })}
                        </p>
                        {mode.decision !== "approve" && reason !== "" && (
                            <p className="text-12 text-ink-2">
                                {t("approval.reason")}:{" "}
                                {t(`approval.reasonCode.${reason}`)}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                className={BUTTON}
                                onClick={() => {
                                    if (mode.step === "confirm")
                                        void submit(mode.decision);
                                }}
                                aria-busy={mode.step === "sending" || undefined}
                                data-testid="approval-confirm-yes"
                            >
                                {mode.step === "sending"
                                    ? t("approval.sending")
                                    : t(`approval.confirmYes.${mode.decision}`)}
                            </button>
                            {mode.step === "confirm" && (
                                <button
                                    type="button"
                                    className="px-2 text-13 text-ink-2 hover:text-ink-1"
                                    onClick={() =>
                                        setMode(
                                            mode.decision === "approve"
                                                ? { step: "idle" }
                                                : {
                                                      step: "form",
                                                      decision: mode.decision,
                                                  },
                                        )
                                    }
                                >
                                    {t("approval.back")}
                                </button>
                            )}
                        </div>
                    </div>
                )}
            {error && mode.step !== "form" && (
                <p
                    role="alert"
                    className="mt-2 text-13 text-danger"
                    data-testid="approval-error"
                >
                    {error}
                </p>
            )}
        </article>
    );
}
