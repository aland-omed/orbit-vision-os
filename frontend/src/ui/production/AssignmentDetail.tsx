import { useCallback, useId, useRef, useState, type FormEvent } from "react";
import {
    acceptAssignment,
    confirmDate,
    type AssignmentDetail as Detail,
    fetchAssignment,
    type MessageKind,
    proposeDate,
    sendMessage,
    submitAssignment,
} from "../../api/production";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import type { MessageKey } from "../../i18n/en";
import { useLoad } from "../../pages/templateStudioShared";
import { EmptyState } from "../primitives";
import { EditPanel } from "./EditPanel";
import { ShootPanel } from "./ShootPanel";
import {
    buttonCls,
    ErrorLine,
    fieldCls,
    Fact,
    primaryCls,
    Section,
    StatusChip,
    useAction,
} from "./shared";

const ACTIVE = ["accepted", "in_progress", "blocked"];

/** The whole of one assignment: brief, actions for its assignee, the shoot or edit panel, and the conversation. */
export function AssignmentDetail({
    id,
    onChanged,
    reload,
}: {
    id: string;
    onChanged: () => void;
    reload: number;
}) {
    const { t } = useI18n();
    const [local, setLocal] = useState(0);
    const bump = useCallback(() => {
        setLocal((n) => n + 1);
        onChanged();
    }, [onChanged]);
    const load = useLoad<Detail>(
        () => fetchAssignment(id),
        `${id}:${local}:${reload}`,
        local + reload,
    );
    if (load.error)
        return (
            <EmptyState
                icon="system"
                title={t("prod.detail.loadFailed")}
                tone="danger"
            >
                <p className="bidi-plain">{load.error}</p>
            </EmptyState>
        );
    if (!load.data || load.data.assignment.id !== id)
        return (
            <p className="text-13 text-ink-3" role="status">
                {t("common.loading")}
            </p>
        );
    return <Body detail={load.data} onChanged={bump} />;
}

function Body({
    detail,
    onChanged,
}: {
    detail: Detail;
    onChanged: () => void;
}) {
    const { t, formatNumber } = useI18n();
    const { user, can } = useAuth();
    const a = detail.assignment;
    const mine = user !== null && String(user.id) === a.assignee_user_id;
    const staff = can("view-office");
    const brief = detail.brief;
    const closed = ["submitted", "done", "cancelled"].includes(a.status);
    return (
        <article
            className="flex flex-col gap-5"
            aria-labelledby="assignment-title"
            data-testid="assignment-detail"
        >
            <header className="flex flex-col gap-2">
                <div className="flex flex-wrap items-center gap-3">
                    <h2
                        id="assignment-title"
                        className="bidi-plain text-20 font-semibold text-ink-1"
                        dir="auto"
                    >
                        {a.title}
                    </h2>
                    <StatusChip status={a.status} />
                </div>
                <dl className="grid gap-3 sm:grid-cols-4">
                    <Fact label={t("prod.fact.client")}>
                        {detail.client_name ?? t("strategy.unnamedClient")}
                    </Fact>
                    <Fact label={t("prod.fact.scheduled")}>
                        {a.scheduled_on ?? t("prod.fact.noDate")}
                    </Fact>
                    <Fact label={t("prod.fact.due")}>
                        {a.due_on ?? t("prod.fact.noDate")}
                    </Fact>
                    <Fact label={t("prod.fact.effort")}>
                        {t(
                            a.kind === "shoot"
                                ? "prod.fact.effort.shoot"
                                : "prod.fact.effort.edit",
                            {
                                count: formatNumber(
                                    a.kind === "shoot"
                                        ? a.effort_hours / 8
                                        : a.effort_hours,
                                ),
                            },
                        )}
                    </Fact>
                </dl>
                {a.proposed_on && (
                    <p
                        className="text-13 text-ink-2"
                        data-testid="proposed-note"
                    >
                        {t("prod.proposed", { date: a.proposed_on })}
                    </p>
                )}
                {a.blocker_note && (
                    <p
                        className="bidi-plain text-13 text-signal"
                        data-testid="blocker-note"
                    >
                        {t("prod.blockerNote", { note: a.blocker_note })}
                    </p>
                )}
            </header>

            {!mine && (
                <p className="text-13 text-ink-2" data-testid="not-yours">
                    {staff ? t("prod.viewing.staff") : t("prod.viewing.other")}
                </p>
            )}
            {mine && !closed && (
                <ActionBar detail={detail} onChanged={onChanged} />
            )}
            {closed && (
                <p className="text-13 text-ink-2" data-testid="closed-note">
                    {t(`prod.closed.${a.status}` as MessageKey)}
                </p>
            )}
            {staff && a.status === "date_proposed" && (
                <ConfirmDate detail={detail} onChanged={onChanged} />
            )}

            <Section id="brief-title" title={t("prod.brief")}>
                {brief === null ? (
                    <EmptyState icon="dot" title={t("prod.brief.none")} compact>
                        {t("prod.brief.none.why")}
                    </EmptyState>
                ) : (
                    <dl
                        className="grid gap-3 sm:grid-cols-2"
                        data-testid="brief"
                    >
                        <Fact label={t("prod.brief.location")}>
                            {brief.location || t("prod.brief.unset")}
                        </Fact>
                        <Fact label={t("prod.brief.schedule")}>
                            {[
                                brief.schedule.date,
                                brief.schedule.call_time,
                                brief.schedule.duration_h !== undefined
                                    ? t("prod.brief.hours", {
                                          count: formatNumber(
                                              brief.schedule.duration_h,
                                          ),
                                      })
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(" · ") || t("prod.brief.unset")}
                        </Fact>
                        <Fact label={t("prod.brief.camera")}>
                            {brief.camera_notes || t("prod.brief.unset")}
                        </Fact>
                        <Fact label={t("prod.brief.lighting")}>
                            {brief.lighting_notes || t("prod.brief.unset")}
                        </Fact>
                        <Fact label={t("prod.brief.props")}>
                            {brief.props.length > 0
                                ? brief.props.join(", ")
                                : t("prod.brief.unset")}
                        </Fact>
                        <Fact label={t("prod.brief.upload")}>
                            {brief.upload_target || t("prod.brief.unset")}
                        </Fact>
                        {brief.mood_board.length > 0 && (
                            <div className="sm:col-span-2">
                                <dt className="text-12 text-ink-3">
                                    {t("prod.brief.mood")}
                                </dt>
                                <dd>
                                    <ul className="list-disc ps-5 text-13 text-ink-1">
                                        {brief.mood_board.map((m, i) => (
                                            <li key={i}><bdi>{m.note}</bdi></li>
                                        ))}
                                    </ul>
                                </dd>
                            </div>
                        )}
                        {brief.storyboard.length > 0 && (
                            <div className="sm:col-span-2">
                                <dt className="text-12 text-ink-3">
                                    {t("prod.brief.storyboard")}
                                </dt>
                                <dd>
                                    <ol className="list-decimal ps-5 text-13 text-ink-1">
                                        {brief.storyboard.map((f, i) => (
                                            <li key={i}><bdi>{f.description}</bdi></li>
                                        ))}
                                    </ol>
                                </dd>
                            </div>
                        )}
                    </dl>
                )}
            </Section>

            {a.kind === "shoot" ? (
                <ShootPanel detail={detail} mine={mine} onChanged={onChanged} />
            ) : (
                <EditPanel detail={detail} mine={mine} onChanged={onChanged} />
            )}

            <Conversation
                detail={detail}
                mine={mine}
                staff={staff}
                onChanged={onChanged}
            />
        </article>
    );
}

function ActionBar({
    detail,
    onChanged,
}: {
    detail: Detail;
    onChanged: () => void;
}) {
    const { t } = useI18n();
    const a = detail.assignment;
    const act = useAction(onChanged);
    const [proposing, setProposing] = useState(false);
    const [date, setDate] = useState("");
    const [note, setNote] = useState("");
    const dateRef = useRef<HTMLInputElement>(null);
    const dateId = useId();
    const submitReason = submitBlock(detail);
    const submitDescId = useId();

    const propose = async (e: FormEvent) => {
        e.preventDefault();
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return;
        if (
            await act.run(() =>
                proposeDate(
                    a.id,
                    date,
                    note.trim() === "" ? null : note.trim(),
                ),
            )
        ) {
            setProposing(false);
            setDate("");
            setNote("");
        }
    };
    return (
        <div
            className="flex flex-col gap-3 rounded-card border border-line bg-surface p-4"
            role="group"
            aria-label={t("prod.actions")}
            data-testid="actions"
        >
            <div className="flex flex-wrap gap-2">
                {a.status === "assigned" && (
                    <button
                        type="button"
                        className={primaryCls}
                        disabled={act.busy}
                        onClick={() =>
                            void act.run(() => acceptAssignment(a.id))
                        }
                        data-testid="accept"
                    >
                        {t("prod.accept")}
                    </button>
                )}
                {["assigned", "accepted", "blocked", "in_progress"].includes(
                    a.status,
                ) && (
                    <button
                        type="button"
                        className={buttonCls}
                        aria-expanded={proposing}
                        onClick={() => {
                            setProposing((p) => !p);
                            setTimeout(() => dateRef.current?.focus(), 0);
                        }}
                        data-testid="propose-open"
                    >
                        {t("prod.propose")}
                    </button>
                )}
                {ACTIVE.includes(a.status) && (
                    <>
                        <button
                            type="button"
                            className={primaryCls}
                            aria-disabled={submitReason !== null || act.busy}
                            aria-describedby={
                                submitReason ? submitDescId : undefined
                            }
                            onClick={() => {
                                if (submitReason === null && !act.busy)
                                    void act.run(() => submitAssignment(a.id));
                            }}
                            data-testid="submit"
                        >
                            {t(
                                a.kind === "shoot"
                                    ? "prod.submit.shoot"
                                    : "prod.submit.edit",
                            )}
                        </button>
                    </>
                )}
            </div>
            {ACTIVE.includes(a.status) && submitReason !== null && (
                <p
                    id={submitDescId}
                    className="text-12 text-ink-2"
                    data-testid="submit-why"
                >
                    {t(submitReason)}
                </p>
            )}
            {proposing && (
                <form
                    onSubmit={(e) => void propose(e)}
                    className="flex flex-wrap items-end gap-3"
                    data-testid="propose-form"
                >
                    <label
                        htmlFor={dateId}
                        className="flex flex-col gap-1 text-13 text-ink-2"
                    >
                        {t("prod.propose.date")}
                        <input
                            id={dateId}
                            ref={dateRef}
                            type="date"
                            required
                            value={date}
                            onChange={(e) => setDate(e.target.value)}
                            className={fieldCls}
                            dir="ltr"
                            data-testid="propose-date"
                        />
                    </label>
                    <label className="flex min-w-48 flex-1 flex-col gap-1 text-13 text-ink-2">
                        {t("prod.propose.note")}
                        <input
                            type="text"
                            maxLength={500}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            className={fieldCls}
                        />
                    </label>
                    <button
                        type="submit"
                        className={buttonCls}
                        disabled={act.busy || date === ""}
                        data-testid="propose-send"
                    >
                        {t("prod.propose.send")}
                    </button>
                </form>
            )}
            <ErrorLine error={act.error} />
        </div>
    );
}

/** Why submitting is not possible yet, from the stored state; null when it is. */
function submitBlock(detail: Detail): MessageKey | null {
    const a = detail.assignment;
    if (a.kind === "shoot")
        return detail.footage.some((f) => f.status === "ingested")
            ? null
            : "prod.submit.why.shoot";
    return (detail.editor?.workspace.sequence ?? []).length > 0
        ? null
        : "prod.submit.why.edit";
}

function ConfirmDate({
    detail,
    onChanged,
}: {
    detail: Detail;
    onChanged: () => void;
}) {
    const { t } = useI18n();
    const a = detail.assignment;
    const act = useAction(onChanged);
    return (
        <div
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="confirm-date"
        >
            <p className="text-13 text-ink-1">
                {t("prod.confirm.body", { date: a.proposed_on ?? "" })}
            </p>
            <button
                type="button"
                className={buttonCls}
                disabled={act.busy || !a.proposed_on}
                onClick={() => void act.run(() => confirmDate(a.id, a.proposed_on ?? ""))}
                data-testid="confirm-date-send"
            >
                {t("prod.confirm.send")}
            </button>
            <ErrorLine error={act.error} />
        </div>
    );
}

function Conversation({ detail, mine, staff, onChanged }: { detail: Detail; mine: boolean; staff: boolean; onChanged: () => void }) {
    const { t, formatDateTime } = useI18n();
    const a = detail.assignment;
    const act = useAction(onChanged);
    const ingested = detail.footage.filter((f) => f.status === "ingested");
    // The assignee asks, reports and notes; the producer answers, and an answer must rest on ingested footage of this assignment.
    const kinds: MessageKind[] = mine ? ["ask", "blocker", "note"] : ingested.length > 0 ? ["answer", "note"] : ["note"];
    const [kind, setKind] = useState<MessageKind>(kinds[0]!);
    const [grounded, setGrounded] = useState<string[]>([]);
    const [body, setBody] = useState("");
    const id = useId();
    const canWrite = (mine || staff) && a.status !== "cancelled";
    const needsGround = kind === "answer";
    const send = async (e: FormEvent) => {
        e.preventDefault();
        if (body.trim() === "" || (needsGround && grounded.length === 0)) return;
        if (await act.run(() => sendMessage(a.id, kind, body.trim(), needsGround ? grounded : []))) {
            setBody("");
            setGrounded([]);
        }
    };
    return (
        <Section id="conv-title" title={t("prod.conv")}>
            <p className="text-12 text-ink-3">{t("prod.conv.note")}</p>
            {detail.messages.length === 0 ? (
                <p className="text-13 text-ink-2" data-testid="conv-empty">{t("prod.conv.empty")}</p>
            ) : (
                <ol className="flex flex-col gap-2" data-testid="conv-list">
                    {detail.messages.map((m) => (
                        <li key={m.id} className="rounded-control border border-line bg-raised p-3">
                            <p className="text-12 text-ink-3">
                                {t(`prod.msg.${m.kind}` as MessageKey)} · <bdi>{m.author_role}</bdi>
                                {m.created_at ? ` · ${formatDateTime(m.created_at)}` : ""}
                            </p>
                            <p className="bidi-plain mt-1 whitespace-pre-wrap text-13 text-ink-1" dir="auto">{m.body}</p>
                            {m.grounded_on.length > 0 && <p className="mt-1 text-12 text-ink-3">{t("prod.msg.grounded", { count: m.grounded_on.length })}</p>}
                        </li>
                    ))}
                </ol>
            )}
            {canWrite ? (
                <form onSubmit={(e) => void send(e)} className="flex flex-col gap-2" data-testid="conv-form">
                    <fieldset className="flex flex-wrap gap-3">
                        <legend className="text-12 text-ink-3">{t("prod.conv.kind")}</legend>
                        {kinds.map((k) => (
                            <label key={k} className="flex items-center gap-1.5 text-13 text-ink-1">
                                <input type="radio" name={`${id}-kind`} value={k} checked={kind === k} onChange={() => setKind(k)} data-testid={`kind-${k}`} />
                                {t(`prod.msg.${k}` as MessageKey)}
                            </label>
                        ))}
                    </fieldset>
                    {!mine && ingested.length === 0 && <p className="text-12 text-ink-3" data-testid="no-answer-why">{t("prod.conv.noAnswer")}</p>}
                    {needsGround && (
                        <fieldset className="flex flex-col gap-1" data-testid="ground-list">
                            <legend className="text-12 text-ink-3">{t("prod.conv.ground")}</legend>
                            {ingested.map((f) => (
                                <label key={f.id} className="flex items-center gap-1.5 text-13 text-ink-1">
                                    <input type="checkbox" checked={grounded.includes(f.id)} onChange={(e) => setGrounded((g) => (e.target.checked ? [...g, f.id] : g.filter((x) => x !== f.id)))} />
                                    <bdi>{f.original_name}</bdi>
                                </label>
                            ))}
                        </fieldset>
                    )}
                    <label htmlFor={`${id}-body`} className="text-13 text-ink-2">{t("prod.conv.body")}</label>
                    <textarea id={`${id}-body`} rows={3} maxLength={2000} value={body} onChange={(e) => setBody(e.target.value)} className={fieldCls} dir="auto" data-testid="conv-body" />
                    <button type="submit" className={buttonCls} disabled={act.busy || body.trim() === "" || (needsGround && grounded.length === 0)} data-testid="conv-send">
                        {t(kind === "blocker" ? "prod.conv.sendBlocker" : "prod.conv.send")}
                    </button>
                    <ErrorLine error={act.error} />
                </form>
            ) : (
                <p className="text-12 text-ink-3">{t("prod.conv.closed")}</p>
            )}
        </Section>
    );
}
