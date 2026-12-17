import { type FormEvent, useCallback, useId, useState } from "react";
import { ApiError } from "../../api/http";
import {
    type AskAnswer,
    askAnswerSchema,
    type AskAvailability,
    askRole,
    fetchRoleStep,
    QUESTION_MAX,
    type RoleStep,
    stopRun,
} from "../../api/roles";
import type { EventRow } from "../../api/schemas";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import { readAsk, writeAsk } from "../../state/askStorage";
import { useClients } from "../../state/clients";
import { useEventTick } from "../../state/useEventTick";
import { isRecord, OutputView } from "./OutputView";
import { BlockerLine, LastTool, StepStatus } from "./PanelTabs";
import { useRemote } from "./useRemote";

/** A question that was accepted: the server created a run with one step. */
export interface AskedQuestion {
    run_id: string;
    step_id: string;
    client_id: string;
    question: string;
}

/** A send not yet answered with 201: its body and the key a resend must reuse. */
export interface PendingSend {
    body: string;
    key: string;
}

interface Draft {
    question: string;
    client: string;
}

/** Where the asked step is, read from the API (never from the event rows themselves). */
export type AskProgress =
    | { phase: "open"; step: RoleStep }
    | { phase: "completed"; output: unknown; truncated: boolean }
    | { phase: "ended"; status: string }
    | { phase: "not_visible" };

const str = (v: unknown): v is string => typeof v === "string";

const REASON_CODES = [
    "director_session",
    "codex_role",
    "definition_inactive",
    "definition_invalid",
] as const;
function isReasonCode(v: string): v is (typeof REASON_CODES)[number] {
    return (REASON_CODES as readonly string[]).includes(v);
}

export function readFollowed(
    user: string | number,
    role: string,
): AskedQuestion | null {
    const v = readAsk("followed", user, role);
    return isRecord(v) &&
        str(v.run_id) &&
        str(v.step_id) &&
        str(v.client_id) &&
        str(v.question)
        ? {
              run_id: v.run_id,
              step_id: v.step_id,
              client_id: v.client_id,
              question: v.question,
          }
        : null;
}

function readPending(user: string | number, role: string): PendingSend | null {
    const v = readAsk("pending", user, role);
    return isRecord(v) && str(v.body) && str(v.key)
        ? { body: v.body, key: v.key }
        : null;
}

function readDraft(user: string | number, role: string): Draft | null {
    const v = readAsk("draft", user, role);
    return isRecord(v) && str(v.question) && str(v.client)
        ? { question: v.question, client: v.client }
        : null;
}

/** The body a send is identified by: the same question for the same client is the same write. */
export function sendBody(question: string, clientId: string): string {
    return JSON.stringify([question, clientId]);
}

/** Statuses after which the step will not change again. */
const TERMINAL = new Set(["failed", "cancelled", "interrupted"]);

/**
 * Reads the asked step (`tab=step`), moving on to its newest attempt when it was retried. Only a
 * completed step with nothing owed counts as answered; a step this user cannot see is reported
 * as not visible, never guessed at.
 */
export async function readAskProgress(
    role: string,
    asked: AskedQuestion,
    signal: AbortSignal,
): Promise<AskProgress> {
    const query = { client: asked.client_id, signal };
    try {
        let { step } = (await fetchRoleStep(role, asked.step_id, query)).data;
        if (step.latest_attempt_step_id !== step.step_id)
            step = (await fetchRoleStep(role, step.latest_attempt_step_id, query))
                .data.step;
        if (step.status === "completed" && step.awaiting_approval_kind === null)
            return {
                phase: "completed",
                output: step.output,
                truncated: step.truncated,
            };
        if (TERMINAL.has(step.status))
            return { phase: "ended", status: step.status };
        return { phase: "open", step };
    } catch (err) {
        if (err instanceof ApiError && err.code === "not_found")
            return { phase: "not_visible" };
        throw err;
    }
}

/** "Stop this ask": owner only (the form is), confirmed before the run is cancelled. */
function StopAsk({ runId, onStopped }: { runId: string; onStopped: () => void }) {
    const { t } = useI18n();
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // One key per run: a repeated confirm after a lost answer repeats the same stop.
    const [key] = useState(() => crypto.randomUUID());
    const stop = () => {
        setBusy(true);
        setError(null);
        stopRun(runId, key).then(
            () => {
                setBusy(false);
                setConfirming(false);
                onStopped();
            },
            (err: unknown) => {
                setBusy(false);
                if (err instanceof ApiError && err.code === "run_terminal") {
                    // It finished meanwhile: read what it produced.
                    setConfirming(false);
                    onStopped();
                    return;
                }
                setError(err instanceof Error ? err.message : String(err));
            },
        );
    };
    if (!confirming)
        return (
            <button
                type="button"
                onClick={() => setConfirming(true)}
                className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                data-testid="ask-stop"
            >
                {t("panel.ask.stop")}
            </button>
        );
    return (
        <div
            className="flex flex-col gap-2 rounded-chip border border-danger/40 px-3 py-2 text-13"
            data-testid="ask-stop-confirm"
        >
            <p className="text-ink-1">{t("panel.ask.stopConfirm")}</p>
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    onClick={stop}
                    aria-busy={busy || undefined}
                    className="rounded-chip border border-danger/60 px-3 py-1.5 text-13 text-danger hover:bg-danger/10"
                    data-testid="ask-stop-yes"
                >
                    {busy ? t("panel.ask.stopping") : t("panel.ask.stopYes")}
                </button>
                <button
                    type="button"
                    onClick={() => setConfirming(false)}
                    className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                >
                    {t("panel.ask.stopNo")}
                </button>
            </div>
            {error && (
                <p className="text-12 text-danger">
                    {t("panel.ask.stopFailed", { message: error })}
                </p>
            )}
        </div>
    );
}

function Answer({ answer }: { answer: AskAnswer }) {
    const { t, tMaybe } = useI18n();
    return (
        <div className="flex flex-col gap-3" data-testid="ask-answer">
            <p className="bidi-plain text-14 whitespace-pre-wrap text-ink-1">
                {answer.answer}
            </p>
            <dl className="m-0 flex flex-col gap-2 text-13">
                <div className="flex gap-2">
                    <dt className="text-ink-3">{t("panel.ask.confidence")}</dt>
                    <dd className="m-0 text-ink-1" data-testid="ask-confidence">
                        {t(`panel.ask.confidence.${answer.confidence}`)}
                    </dd>
                </div>
                <div className="flex flex-col gap-1">
                    <dt className="text-ink-3">{t("panel.ask.sources")}</dt>
                    <dd className="m-0">
                        {answer.sources.length === 0 ? (
                            <span className="text-ink-2">
                                {t("panel.ask.noSources")}
                            </span>
                        ) : (
                            <ul
                                className="flex flex-col gap-1"
                                data-testid="ask-sources"
                            >
                                {answer.sources.map((s, i) => {
                                    const link =
                                        s.kind === "url" &&
                                        /^https?:\/\//.test(s.ref);
                                    return (
                                        <li
                                            key={i}
                                            className="flex flex-col"
                                            data-kind={s.kind}
                                        >
                                            <span className="flex min-w-0 items-baseline gap-1.5">
                                                <span className="shrink-0 text-12 text-ink-3">
                                                    {tMaybe(
                                                        `panel.ask.sourceKind.${s.kind}`,
                                                        s.kind,
                                                    )}
                                                </span>
                                                {link ? (
                                                    <a
                                                        href={s.ref}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        dir="ltr"
                                                        className="min-w-0 break-all text-ink-1 underline underline-offset-2 hover:text-ink-2"
                                                    >
                                                        {s.ref}
                                                    </a>
                                                ) : (
                                                    <bdi>
                                                        <code
                                                            dir="ltr"
                                                            className="text-12 break-all text-ink-1"
                                                        >
                                                            {s.ref}
                                                        </code>
                                                    </bdi>
                                                )}
                                            </span>
                                            {s.fetched_at && (
                                                <FetchedAt iso={s.fetched_at} />
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </dd>
                </div>
            </dl>
        </div>
    );
}

function FetchedAt({ iso }: { iso: string }) {
    const { t, formatDateTime } = useI18n();
    return (
        <span className="text-12 text-ink-3">
            {t("panel.ask.fetched", { time: formatDateTime(iso) })}
        </span>
    );
}

function Progress({ progress }: { progress: AskProgress }) {
    const { t, tMaybe } = useI18n();
    switch (progress.phase) {
        case "open": {
            const { step } = progress;
            if (step.status === "blocked" && step.blocker)
                return (
                    <div
                        className="flex flex-col gap-1.5 text-13"
                        data-ask-state="blocked"
                    >
                        <p className="text-ink-1">
                            {t("panel.ask.state.blocked")}
                        </p>
                        <BlockerLine blocker={step.blocker} />
                    </div>
                );
            return (
                <div
                    className="flex flex-col gap-1 text-13"
                    data-ask-state={step.status}
                >
                    <StepStatus status={step.status} />
                    <p className="text-ink-2">
                        {step.status === "running"
                            ? t("panel.ask.state.running")
                            : step.status === "blocked"
                              ? t("panel.ask.state.blocked")
                              : t("panel.ask.state.queued")}
                    </p>
                    {step.last_tool && (
                        <LastTool
                            tool={step.last_tool.tool}
                            ok={step.last_tool.ok}
                            running={step.status === "running"}
                        />
                    )}
                </div>
            );
        }
        case "completed": {
            const answer = askAnswerSchema.safeParse(progress.output);
            if (answer.success)
                return (
                    <div
                        className="flex flex-col gap-2"
                        data-ask-state="completed"
                    >
                        <StepStatus status="completed" />
                        <Answer answer={answer.data} />
                    </div>
                );
            return (
                <div
                    className="flex flex-col gap-2 text-13"
                    data-ask-state="not_an_answer"
                >
                    <p className="text-ink-2">
                        {t("panel.ask.state.notAnswer")}
                    </p>
                    <OutputView
                        output={progress.output}
                        truncated={progress.truncated}
                    />
                </div>
            );
        }
        case "ended":
            return (
                <div
                    className="flex flex-col gap-1 text-13"
                    data-ask-state={progress.status}
                >
                    <StepStatus status={progress.status} />
                    <p className="text-ink-2">
                        {t("panel.ask.state.ended", {
                            status: tMaybe(
                                `panel.status.${progress.status}`,
                                progress.status,
                            ),
                        })}
                    </p>
                </div>
            );
        case "not_visible":
            return (
                <p className="text-13 text-ink-2" data-ask-state="not_visible">
                    {t("panel.ask.state.notVisible")}
                </p>
            );
    }
}

function Follow({
    roleKey,
    asked,
    onReset,
}: {
    roleKey: string;
    asked: AskedQuestion;
    onReset: () => void;
}) {
    const { t } = useI18n();
    const { nameOf } = useClients();
    const match = useCallback(
        (row: EventRow) =>
            row.step_id === asked.step_id || row.run_id === asked.run_id,
        [asked.step_id, asked.run_id],
    );
    const tick = useEventTick(match, 250);
    const load = useCallback(
        (signal: AbortSignal) => readAskProgress(roleKey, asked, signal),
        [roleKey, asked],
    );
    const [remote, retry] = useRemote(
        `${roleKey}:${asked.step_id}`,
        tick,
        load,
    );
    const settled =
        remote.status === "ready" &&
        (remote.data.phase === "completed" || remote.data.phase === "ended");
    const client = nameOf(asked.client_id);
    return (
        <div
            className="flex flex-col gap-3"
            data-testid="ask-follow"
            data-step-id={asked.step_id}
            data-run-id={asked.run_id}
            data-phase={
                remote.status === "ready" ? remote.data.phase : remote.status
            }
        >
            <figure className="m-0 flex flex-col gap-1 rounded-chip border border-line bg-canvas/60 px-3 py-2">
                <figcaption className="text-12 text-ink-3">
                    {client
                        ? t("panel.ask.youAsked", { client })
                        : t("panel.ask.youAskedNoClient")}
                </figcaption>
                <blockquote className="bidi-plain m-0 text-13 whitespace-pre-wrap text-ink-1">
                    {asked.question}
                </blockquote>
            </figure>
            <div role="status" aria-live="polite">
                {remote.status === "loading" ? (
                    <p className="text-13 text-ink-3">
                        {t("panel.ask.state.checking")}
                    </p>
                ) : remote.status === "error" ? (
                    <div className="flex flex-col gap-2 text-13">
                        <p className="text-danger">
                            {t("panel.ask.readFailed", {
                                message: remote.error.message,
                            })}
                        </p>
                        <button
                            type="button"
                            onClick={retry}
                            className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                        >
                            {t("common.retry")}
                        </button>
                    </div>
                ) : (
                    <Progress progress={remote.data} />
                )}
            </div>
            {!settled && remote.status === "ready" && (
                <StopAsk runId={asked.run_id} onStopped={retry} />
            )}
            <button
                type="button"
                onClick={onReset}
                className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                data-testid="ask-again"
            >
                {settled ? t("panel.ask.again") : t("panel.ask.newQuestion")}
            </button>
        </div>
    );
}

/** Why asking is not available, in the reader's language (`reason_code`), never forced English. */
function Unavailable({ availability }: { availability: AskAvailability }) {
    const { t } = useI18n();
    const code = availability.reason_code;
    return (
        <div
            className="flex flex-col gap-1 rounded-card border border-dashed border-line-strong px-3 py-2.5 text-13"
            data-testid="ask-unavailable"
            data-reason-code={code ?? undefined}
            role="note"
        >
            <p className="text-ink-1">{t("panel.ask.unavailable")}</p>
            {code !== null && (
                <p className="text-12 text-ink-2">
                    {t(`panel.ask.reason.${code}`)}
                </p>
            )}
        </div>
    );
}

type FormError = "empty" | "tooLong" | "client" | "noClients";

/**
 * "Ask this role": one bounded step (max 3 turns), owner only. Shows only what the step produced.
 * The draft, the unanswered send (with its Idempotency-Key) and the followed question live in
 * sessionStorage per user and role, so a collapse, a remount or a reload loses none of them.
 */
export function AskRole({
    roleKey,
    availability,
}: {
    roleKey: string;
    /** `role.ask` from the panel read; null until the first read answers. */
    availability: AskAvailability | null;
}) {
    const { t, formatNumber } = useI18n();
    const { can, user } = useAuth();
    const userId = user?.id ?? "anonymous";
    const { clients, focusId } = useClients();
    const id = useId();
    const [asked, setAsked] = useState<AskedQuestion | null>(() =>
        readFollowed(userId, roleKey),
    );
    const [draft, setDraftState] = useState<Draft>(
        () =>
            readDraft(userId, roleKey) ?? {
                question: "",
                client: focusId ?? "",
            },
    );
    const setDraft = (next: Draft) => {
        setDraftState(next);
        writeAsk("draft", userId, roleKey, next);
    };
    const [formError, setFormError] = useState<FormError | null>(null);
    const [sendError, setSendError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    if (!can("control-ai"))
        return (
            <p className="text-13 text-ink-2" data-testid="ask-no-permission">
                {t("panel.ask.noPermission")}
            </p>
        );

    if (asked)
        return (
            <Follow
                roleKey={roleKey}
                asked={asked}
                onReset={() => {
                    writeAsk("followed", userId, roleKey, null);
                    writeAsk("pending", userId, roleKey, null);
                    writeAsk("draft", userId, roleKey, null);
                    setAsked(null);
                    setDraftState({ question: "", client: focusId ?? "" });
                }}
            />
        );

    // A question already asked is followed (above) even if asking has become unavailable since.
    if (availability === null)
        return <p className="text-13 text-ink-3">{t("common.loading")}</p>;
    if (!availability.available)
        return <Unavailable availability={availability} />;
    const testMode = availability.test_mode;
    const unreachable = availability.agent === "unreachable";

    const chosenClient = draft.client !== "" ? draft.client : (focusId ?? "");
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (sending) return;
        const text = draft.question.trim();
        const err: FormError | null =
            text.length === 0
                ? "empty"
                : text.length > QUESTION_MAX
                  ? "tooLong"
                  : clients !== null && clients.length === 0
                    ? "noClients"
                    : chosenClient === ""
                      ? "client"
                      : null;
        setFormError(err);
        setSendError(null);
        if (err) return;
        // One key per question and client, stored before the POST: a resend after a lost answer,
        // a remount or a reload repeats the same write instead of starting a second run.
        const body = sendBody(text, chosenClient);
        const stored = readPending(userId, roleKey);
        const pending =
            stored?.body === body ? stored : { body, key: crypto.randomUUID() };
        writeAsk("pending", userId, roleKey, pending);
        setSending(true);
        askRole(
            roleKey,
            { question: text, client_id: chosenClient },
            pending.key,
        ).then(
            (res) => {
                const next = {
                    ...res,
                    client_id: chosenClient,
                    question: text,
                };
                writeAsk("followed", userId, roleKey, next);
                writeAsk("pending", userId, roleKey, null);
                writeAsk("draft", userId, roleKey, null);
                setAsked(next);
                setSending(false);
            },
            (error: unknown) => {
                setSending(false);
                const message =
                    error instanceof Error ? error.message : String(error);
                if (error instanceof ApiError && error.code === "ask_unavailable") {
                    const code = error.reasonCode;
                    setSendError(
                        code && isReasonCode(code)
                            ? t(`panel.ask.reason.${code}`)
                            : t("panel.ask.error.ask_unavailable"),
                    );
                    return;
                }
                if (error instanceof ApiError && error.code === "throttled") {
                    setSendError(t("panel.ask.error.throttled"));
                    return;
                }
                if (
                    error instanceof ApiError &&
                    error.code === "idempotency_conflict"
                ) {
                    // The key was used for another body: the next send needs a new one.
                    if (error.code === "idempotency_conflict")
                        writeAsk("pending", userId, roleKey, null);
                    setSendError(t(`panel.ask.error.${error.code}`));
                    return;
                }
                setSendError(
                    error instanceof ApiError && error.fields
                        ? Object.values(error.fields).flat().join(" ") ||
                              message
                        : message,
                );
            },
        );
    };

    const length = draft.question.trim().length;
    return (
        <form
            className="flex flex-col gap-3"
            onSubmit={submit}
            noValidate
            data-testid="ask-form"
        >
            <p className="text-12 text-ink-2">{t("panel.ask.about")}</p>
            {(testMode || unreachable) && (
                <p
                    className="rounded-chip border border-dashed border-line-strong px-2.5 py-1.5 text-12 text-ink-2"
                    data-testid="ask-agent-state"
                    data-agent={availability.agent}
                >
                    {t(testMode ? "panel.ask.testMode" : "panel.ask.agentUnreachable")}
                </p>
            )}
            <div className="flex flex-col gap-1">
                <label
                    htmlFor={`${id}-q`}
                    className="text-12 font-medium text-ink-2"
                >
                    {t("panel.ask.question")}
                </label>
                <textarea
                    id={`${id}-q`}
                    value={draft.question}
                    onChange={(e) =>
                        setDraft({ ...draft, question: e.target.value })
                    }
                    rows={3}
                    dir="auto"
                    aria-invalid={
                        formError === "empty" ||
                        formError === "tooLong" ||
                        undefined
                    }
                    aria-describedby={`${id}-count ${id}-err`}
                    className="resize-y rounded-chip border border-line-strong bg-canvas px-2.5 py-2 text-13 text-ink-1 placeholder:text-ink-3"
                    data-testid="ask-question"
                />
                <span
                    id={`${id}-count`}
                    className={`text-end text-12 tabular-nums ${length > QUESTION_MAX ? "text-danger" : "text-ink-3"}`}
                >
                    <bdi>
                        {formatNumber(length)} / {formatNumber(QUESTION_MAX)}
                    </bdi>
                </span>
            </div>
            <div className="flex flex-col gap-1">
                <label
                    htmlFor={`${id}-c`}
                    className="text-12 font-medium text-ink-2"
                >
                    {t("panel.ask.client")}
                </label>
                <select
                    id={`${id}-c`}
                    value={chosenClient}
                    onChange={(e) =>
                        setDraft({ ...draft, client: e.target.value })
                    }
                    aria-invalid={formError === "client" || undefined}
                    className="rounded-chip border border-line-strong bg-canvas px-2 py-1.5 text-13 text-ink-1"
                    data-testid="ask-client"
                >
                    <option value="">{t("panel.ask.chooseClient")}</option>
                    {(clients ?? []).map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
                {focusId === null && (
                    <span
                        className="text-12 text-ink-3"
                        data-testid="ask-pick-client"
                    >
                        {t("panel.ask.pickClient")}
                    </span>
                )}
            </div>
            <p
                id={`${id}-err`}
                className="text-13 text-danger"
                role="alert"
                data-testid="ask-error"
            >
                {formError === "tooLong"
                    ? t("panel.ask.error.tooLong", {
                          max: formatNumber(QUESTION_MAX),
                      })
                    : formError
                      ? t(`panel.ask.error.${formError}`)
                      : sendError
                        ? t("panel.ask.failed", { message: sendError })
                        : ""}
            </p>
            <button
                type="submit"
                aria-busy={sending || undefined}
                className="w-fit rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 font-medium text-ink-1 hover:bg-surface"
                data-testid="ask-submit"
            >
                {sending
                    ? t("panel.ask.sending")
                    : t(
                          testMode
                              ? "panel.ask.submitTestMode"
                              : unreachable
                                ? "panel.ask.submitQueued"
                                : "panel.ask.submit",
                      )}
            </button>
        </form>
    );
}
