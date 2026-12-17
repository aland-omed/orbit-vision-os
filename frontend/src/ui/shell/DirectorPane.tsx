import { useEffect, useLayoutEffect, useRef, useState } from "react";
import type { PendingApproval } from "../../api/director";
import { useI18n } from "../../i18n/i18n";
import { pendingApprovals } from "../../state/approvals";
import { useClients } from "../../state/clients";
import { isOpen, type TurnView, turnText } from "../../state/director";
import { useDirector } from "../../state/DirectorProvider";
import { useEventsOptional } from "../../state/EventsProvider";
import {
    ApprovalCardView,
    type ApprovalSubject,
} from "../director/ApprovalCard";
import { CardView } from "../director/Cards";
import { Composer, useAttachOptions } from "../director/Composer";
import { When } from "../panel/PanelTabs";
import { ExecutionStatus } from "./ExecutionStatus";
import { PaneHeader } from "../primitives";

function ReadinessChip() {
    const { t } = useI18n();
    const { agent } = useDirector();
    if (agent === null) return null;
    if (agent === "live")
        return (
            <span
                className="inline-flex items-center gap-1.5 text-12 text-ink-2"
                data-testid="director-readiness"
                data-agent="live"
            >
                <span
                    className="size-1.5 rounded-full bg-ok"
                    aria-hidden="true"
                />
                {t("director.state.live")}
            </span>
        );
    return (
        <span
            className="inline-flex items-center gap-1.5 rounded-chip border border-dashed border-line-strong px-2 py-0.5 text-12 text-ink-2"
            data-testid="director-readiness"
            data-agent={agent}
        >
            {t(
                agent === "test_mode"
                    ? "director.state.test_mode"
                    : "director.state.unreachable",
            )}
        </span>
    );
}

/** A user message: its text and attachments, as stored. */
function UserMessage({ turn }: { turn: TurnView }) {
    const { t } = useI18n();
    const options = useAttachOptions();
    return (
        <div className="flex flex-col items-end gap-1" data-testid="turn-user">
            <div className="max-w-[90%] rounded-card border border-line bg-raised px-3 py-2">
                <p
                    className="bidi-plain text-14 whitespace-pre-wrap text-ink-1"
                    dir="auto"
                >
                    {turn.text}
                </p>
                {turn.attachments.length > 0 && (
                    <ul
                        className="mt-1.5 flex flex-wrap gap-1"
                        aria-label={t("director.attached")}
                    >
                        {turn.attachments.map((a) => {
                            const o = options.find(
                                (x) => x.type === a.type && x.id === a.id,
                            );
                            return (
                                <li
                                    key={`${a.type}:${a.id}`}
                                    className="rounded-chip border border-line px-1.5 py-px text-12 text-ink-2"
                                >
                                    <span className="text-ink-3">
                                        {t(`director.attach.type.${a.type}`)}
                                    </span>{" "}
                                    <bdi className="bidi-plain">
                                        {o
                                            ? o.label
                                            : t("director.attach.notListed")}
                                    </bdi>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
            {turn.createdAt && (
                <When iso={turn.createdAt} className="text-12 text-ink-3" />
            )}
        </div>
    );
}

/** The Director's side of a turn: status, streamed text, cards, and Laravel's error wording. */
function DirectorReply({ turn }: { turn: TurnView }) {
    const { t } = useI18n();
    const text = turnText(turn);
    const open = isOpen(turn.status);
    const hasSystem = turn.cards.some((c) => c.type === "system");
    // A system card already labels test mode, a pause or an unreachable service; failures stay red.
    const showStatus = turn.status !== "completed" && (turn.status === "failed" || open || !hasSystem);
    return (
        <div
            className="flex flex-col gap-2"
            data-testid="turn-director"
            data-status={turn.status}
        >
            <p className="flex items-center gap-2 text-12 font-medium text-ink-3">
                <span>{t("director.title")}</span>
                {turn.status === "completed" && turn.accountingStatus === "unknown" && (
                    <span className="text-ink-2" data-testid="accounting-unknown">{t("director.accounting.unknown")}</span>
                )}
                {showStatus && (
                    <span
                        className={`inline-flex items-center gap-1.5 ${
                            turn.status === "failed"
                                ? "text-danger"
                                : open
                                  ? "text-ink-2"
                                  : "rounded-chip border border-dashed border-line-strong px-1.5 py-px text-ink-2"
                        }`}
                        data-testid="turn-status"
                    >
                        {open && (
                            <span
                                className="size-1.5 rounded-full border border-ink-2"
                                aria-hidden="true"
                            />
                        )}
                        {t(`director.turn.${turn.status}`)}
                    </span>
                )}
            </p>
            {text !== "" && (
                <p
                    className="bidi-plain text-14 whitespace-pre-wrap text-ink-1"
                    dir="auto"
                    data-testid="turn-text"
                >
                    {text}
                </p>
            )}
            {open && text === "" && turn.cards.length === 0 && (
                <p className="text-13 text-ink-3">
                    {t("director.turn.waiting")}
                </p>
            )}
            {turn.cards.map((card, i) => (
                <CardView key={card.card_id ?? `unreadable-${i}`} card={card} />
            ))}
            {/* Failures and interrupts without a system card: Laravel's message, never agent text. */}
            {turn.error && !hasSystem && !open && (
                <p
                    className={`text-13 ${turn.status === "failed" ? "text-danger" : "text-ink-2"}`}
                    data-testid="turn-error"
                    data-code={turn.error.code}
                >
                    <span lang="en" dir="ltr">
                        {turn.error.message}
                    </span>
                </p>
            )}
            {turn.status === "completed" &&
                text === "" &&
                turn.cards.length === 0 && (
                    <p className="text-13 text-ink-2">
                        {t("director.turn.noReply")}
                    </p>
                )}
        </div>
    );
}

export function subjectFromPending(
    a: PendingApproval,
    clientName: string | null,
): ApprovalSubject {
    return {
        id: a.id,
        kind: a.kind,
        status: "pending",
        runId: a.run_id,
        stepId: a.step_id,
        stepKey: null,
        definitionKey: null,
        roleKey: a.role_key,
        clientName,
        round: null,
        summary: null,
        createdAt: a.created_at,
        actions: null,
        reasonCodes: null,
    };
}

/** Approvals waiting at the owner's desk, from the office snapshot and approval events. */
function WaitingApprovals() {
    const { t, tMaybe, tCount } = useI18n();
    const events = useEventsOptional();
    const { nameOf } = useClients();
    const { approvalFocus } = useDirector();
    const list = events ? pendingApprovals(events.state) : [];
    // The reader's own pick, tagged with the focus request it followed: a newer request from the
    // owner-desk badge wins over an older pick, and a pick made after it wins over the request.
    const [pick, setPick] = useState<{ id: string | null; at: number }>({
        id: null,
        at: 0,
    });
    const expanded = pick.at >= approvalFocus.n ? pick.id : approvalFocus.id;
    const setExpanded = (id: string | null) =>
        setPick({ id, at: approvalFocus.n });
    const heading = useRef<HTMLHeadingElement>(null);

    // The owner-desk badge asked for the approvals: move focus to them.
    useEffect(() => {
        if (approvalFocus.n === 0) return;
        heading.current?.focus();
        heading.current?.scrollIntoView({ block: "nearest" });
    }, [approvalFocus]);

    if (list.length === 0) return null;
    const shown =
        expanded !== null && list.some((a) => a.id === expanded)
            ? expanded
            : list.length === 1
              ? (list[0]?.id ?? null)
              : expanded;
    return (
        <section
            aria-labelledby="director-approvals"
            className="shrink-0 border-b border-line px-4 py-3"
            data-testid="director-approvals"
            data-count={list.length}
        >
            <h3
                id="director-approvals"
                ref={heading}
                tabIndex={-1}
                className="mb-2 flex items-center gap-2 text-13 font-semibold text-signal"
            >
                <span
                    className="size-1.5 rounded-full bg-signal"
                    aria-hidden="true"
                />
                {t("approvals.title")}
                <span className="font-normal text-ink-2">
                    {tCount("office.approvalsWaiting", list.length)}
                </span>
            </h3>
            <ul className="flex max-h-[45vh] flex-col gap-2 overflow-y-auto">
                {list.map((a) => {
                    const isShown = shown === a.id;
                    const client = nameOf(a.client_id);
                    return (
                        <li key={a.id} data-approval-id={a.id}>
                            {isShown ? (
                                <div className="flex flex-col gap-1">
                                    <ApprovalCardView
                                        subject={subjectFromPending(a, client)}
                                        testId="waiting-approval-card"
                                    />
                                    {list.length > 1 && (
                                        <button
                                            type="button"
                                            className="self-start text-12 text-ink-2 underline underline-offset-2 hover:text-ink-1"
                                            onClick={() => setExpanded(null)}
                                        >
                                            {t("approvals.hide")}
                                        </button>
                                    )}
                                </div>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setExpanded(a.id)}
                                    className="flex w-full flex-wrap items-center gap-x-2 gap-y-0.5 rounded-card border border-line bg-surface px-3 py-2 text-start text-13 hover:bg-raised"
                                    aria-expanded={false}
                                    data-testid="waiting-approval"
                                >
                                    <span className="text-ink-1">
                                        {t("approval.title", {
                                            kind: tMaybe(
                                                `approval.kind.${a.kind}`,
                                                a.kind,
                                            ),
                                        })}
                                    </span>
                                    {a.role_key && (
                                        <span className="text-ink-2">
                                            {tMaybe(
                                                `role.${a.role_key}`,
                                                a.role_key,
                                            )}
                                        </span>
                                    )}
                                    {client && (
                                        <bdi className="bidi-plain text-ink-2">
                                            {client}
                                        </bdi>
                                    )}
                                    <span className="ms-auto text-12 text-ink-1 underline underline-offset-2">
                                        {t("approvals.review")}
                                    </span>
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function RealtimeNote() {
    const { t } = useI18n();
    const { realtime, reload } = useDirector();
    if (realtime === "subscribed" || realtime === "connecting") return null;
    return (
        <p
            className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-2 text-12 text-ink-2"
            role="status"
            data-testid="director-realtime"
            data-state={realtime}
        >
            {t(`director.realtime.${realtime}`)}
            <button
                type="button"
                onClick={reload}
                className="text-ink-1 underline underline-offset-2"
            >
                {t("director.reload")}
            </button>
        </p>
    );
}

/**
 * Right pane: the Director chat (p1.director). History comes from `GET /director/turns`, live text
 * and cards from `director.delta`; cards render only from their schemas, never from the prose.
 */
export function DirectorPane() {
    const { t } = useI18n();
    const { state, reload } = useDirector();
    const scroller = useRef<HTMLDivElement>(null);
    const stick = useRef(true);
    const turns = state.order
        .map((id) => state.turns[id])
        .filter((x): x is TurnView => x !== undefined);
    const last = turns[turns.length - 1];
    const tail = last
        ? `${last.id}:${turnText(last).length}:${last.cards.length}:${last.status}`
        : "";

    // Follow the newest content while the reader is at the bottom; leave them where they are otherwise.
    useLayoutEffect(() => {
        const el = scroller.current;
        if (el && stick.current) el.scrollTop = el.scrollHeight;
    }, [tail, turns.length]);

    return (
        <section
            aria-labelledby="director-title"
            className="flex min-h-0 min-w-0 flex-1 flex-col border-s border-line bg-surface"
            data-testid="director-pane"
        >
            <PaneHeader title={t("director.title")} id="director-title">
                <ReadinessChip />
            </PaneHeader>
            <ExecutionStatus />
            <WaitingApprovals />
            <RealtimeNote />
            <div
                ref={scroller}
                onScroll={(e) => {
                    const el = e.currentTarget;
                    stick.current =
                        el.scrollHeight - el.scrollTop - el.clientHeight < 48;
                }}
                className="flex min-h-0 flex-1 flex-col overflow-y-auto px-4 py-4"
            >
                {state.loadError && (
                    <div
                        className="mb-3 text-13 text-danger"
                        role="alert"
                        data-testid="director-load-error"
                    >
                        {t("director.loadFailed")}{" "}
                        <bdi lang="en" className="text-ink-2">
                            {state.loadError}
                        </bdi>{" "}
                        <button
                            type="button"
                            onClick={reload}
                            className="text-ink-1 underline underline-offset-2"
                        >
                            {t("common.retry")}
                        </button>
                    </div>
                )}
                {!state.loaded && !state.loadError ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : turns.length === 0 && state.loaded ? (
                    <div
                        className="flex flex-col gap-2"
                        data-testid="director-empty"
                    >
                        <h3 className="text-16 font-semibold text-ink-1">
                            {t("director.empty.title")}
                        </h3>
                        <p className="max-w-[48ch] text-13 text-ink-2">
                            {t("director.empty.body")}
                        </p>
                    </div>
                ) : (
                    <ol
                        className="flex flex-col gap-5"
                        aria-label={t("director.conversation")}
                        data-testid="director-turns"
                    >
                        {turns.map((turn) => (
                            <li
                                key={turn.id}
                                className="flex flex-col gap-3"
                                data-turn-id={turn.id}
                                data-status={turn.status}
                            >
                                <UserMessage turn={turn} />
                                <DirectorReply turn={turn} />
                            </li>
                        ))}
                    </ol>
                )}
                {/* One polite announcement per turn status, not per streamed word. */}
                <p className="sr-only" role="status" aria-live="polite">
                    {last && last.status !== "completed"
                        ? t(`director.turn.${last.status}`)
                        : last
                          ? t("director.turn.completed")
                          : ""}
                </p>
            </div>
            <Composer />
        </section>
    );
}
