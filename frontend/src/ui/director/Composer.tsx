import {
    type FormEvent,
    type KeyboardEvent,
    useId,
    useMemo,
    useState,
} from "react";
import { ATTACHMENTS_MAX, type Attachment, TEXT_MAX } from "../../api/director";
import { useI18n } from "../../i18n/i18n";
import { pendingApprovals } from "../../state/approvals";
import { useClients } from "../../state/clients";
import { openTurn } from "../../state/director";
import { useDirector } from "../../state/DirectorProvider";
import { useEventsOptional } from "../../state/EventsProvider";
import { useCountersContext } from "../../state/counters";
import { useStepName, useWhen, useWorkflowName } from "../panel/format";
import { PopoverPanel, usePopover } from "../Popover";

export interface AttachOption extends Attachment {
    label: string;
    detail: string | null;
}

/** What can be attached: only things this page shows (clients, runs, steps, approvals). */
export function useAttachOptions(): AttachOption[] {
    const { clients, nameOf } = useClients();
    const events = useEventsOptional();
    const { state } = useDirector();
    const { tMaybe, t } = useI18n();
    const workflow = useWorkflowName();
    const stepName = useStepName();
    const when = useWhen();
    return useMemo(() => {
        const out: AttachOption[] = [];
        for (const c of clients ?? [])
            out.push({ type: "client", id: c.id, label: c.name, detail: null });
        const runs = events?.state.activeRuns ?? [];
        for (const r of runs)
            out.push({
                type: "run",
                id: r.id,
                label: workflow(r.definition_key),
                // Runs of one workflow and client differ by their start time.
                detail: [nameOf(r.client_id), r.created_at ? when(r.created_at) : null].filter(Boolean).join(" · ") || null,
            });
        const seenSteps = new Set<string>();
        // Steps named in run cards of this conversation.
        for (const id of state.order) {
            for (const card of state.turns[id]?.cards ?? []) {
                if (card.type !== "run") continue;
                for (const s of card.run.steps) {
                    if (seenSteps.has(s.id)) continue;
                    seenSteps.add(s.id);
                    out.push({
                        type: "step",
                        id: s.id,
                        label: stepName(s.key),
                        detail: `${workflow(card.run.definition_key)}${card.run.client_name ? ` · ${card.run.client_name}` : ""}`,
                    });
                }
            }
        }
        const approvals = events ? pendingApprovals(events.state) : [];
        for (const a of approvals) {
            out.push({
                type: "approval",
                id: a.id,
                label: t("approval.title", {
                    kind: tMaybe(`approval.kind.${a.kind}`, a.kind),
                }),
                detail: [
                    a.role_key
                        ? tMaybe(`role.${a.role_key}`, a.role_key)
                        : null,
                    nameOf(a.client_id),
                ]
                    .filter(Boolean)
                    .join(" · "),
            });
            if (a.step_id && !seenSteps.has(a.step_id) && a.role_key) {
                seenSteps.add(a.step_id);
                out.push({
                    type: "step",
                    id: a.step_id,
                    label: tMaybe(`role.${a.role_key}`, a.role_key),
                    detail: t("approval.title", {
                        kind: tMaybe(`approval.kind.${a.kind}`, a.kind),
                    }),
                });
            }
        }
        return out;
    }, [clients, events, state, nameOf, workflow, stepName, when, t, tMaybe]);
}

function AttachmentChip({
    attachment,
    option,
    onRemove,
}: {
    attachment: Attachment;
    option: AttachOption | undefined;
    onRemove: () => void;
}) {
    const { t } = useI18n();
    const type = t(`director.attach.type.${attachment.type}`);
    const name = option
        ? option.label
        : `${type} (${t("director.attach.notListed")})`;
    return (
        <li
            className="inline-flex max-w-full items-center gap-1.5 rounded-chip border border-line bg-raised ps-2 pe-1 py-0.5 text-12 text-ink-1"
            data-testid="composer-attachment"
            data-type={attachment.type}
        >
            <span className="text-ink-3">{type}</span>
            <bdi className="bidi-plain truncate">{name}</bdi>
            <button
                type="button"
                onClick={onRemove}
                className="grid size-5 place-items-center rounded-chip text-ink-2 hover:bg-surface hover:text-ink-1"
                aria-label={t("director.composer.remove", { name })}
            >
                <span aria-hidden="true">×</span>
            </button>
        </li>
    );
}

const GROUPS = ["client", "run", "step", "approval"] as const;

export function Composer() {
    const { t } = useI18n();
    const director = useDirector();
    const { draft, setDraft, agent, state } = director;
    const counters = useCountersContext();
    const paused = counters?.counters?.aiPaused === true;
    const options = useAttachOptions();
    const { open: attachOpen, toggle, triggerRef, panelRef, panelId, triggerProps } = usePopover();
    const id = useId();
    const [sending, setSending] = useState(false);
    const [interrupting, setInterrupting] = useState(false);
    const [error, setError] = useState<{
        text: string;
        detail: string | null;
    } | null>(null);
    const open = openTurn(state);

    const find = (a: Attachment) =>
        options.find((o) => o.type === a.type && o.id === a.id);
    const full = draft.attachments.length >= ATTACHMENTS_MAX;

    const submit = async (e?: FormEvent) => {
        e?.preventDefault();
        if (sending) return;
        if (draft.text.trim() === "") {
            setError({ text: t("director.error.empty"), detail: null });
            return;
        }
        if (draft.text.length > TEXT_MAX) {
            setError({ text: t("director.error.tooLong"), detail: null });
            return;
        }
        setError(null);
        setSending(true);
        const res = await director.send();
        setSending(false);
        if (res.ok) return;
        if (res.code === "turn_in_progress" || res.code === "throttled")
            setError({ text: t(`director.error.${res.code}`), detail: null });
        else if (
            res.code === "invalid_input" ||
            res.code === "validation_failed" ||
            res.fields
        )
            setError({
                text: t("director.error.invalid"),
                detail:
                    Object.values(res.fields ?? {})
                        .flat()
                        .join(" ") || res.message,
            });
        else
            setError({
                text: t("director.error.generic"),
                detail: res.message,
            });
    };

    const interrupt = async () => {
        if (!open || interrupting) return;
        setInterrupting(true);
        const res = await director.interrupt(open.id);
        setInterrupting(false);
        if (!res.ok)
            setError({
                text: t("director.error.interrupt"),
                detail: res.message,
            });
    };

    const onKeyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        // Enter sends, Shift+Enter is a new line; never while an input method is composing.
        if (e.key === "Enter" && !e.shiftKey && !e.nativeEvent.isComposing) {
            e.preventDefault();
            void submit();
        }
    };

    const sendLabel = sending
        ? t("director.composer.sending")
        : paused || agent === "unreachable"
          ? t("director.composer.sendNotSent")
          : agent === "test_mode"
            ? t("director.composer.sendTestMode")
            : t("director.composer.send");

    return (
        <form
            onSubmit={(e) => void submit(e)}
            className="shrink-0 border-t border-line bg-surface px-4 pt-3 pb-4"
            data-testid="director-composer"
            noValidate
        >
            {/* What a message will meet, said before it is sent; neutral, never amber or red. */}
            {(paused || agent === "test_mode" || agent === "unreachable") && (
                <p
                    className="mb-2 rounded-chip border border-dashed border-line-strong px-2 py-1 text-12 text-ink-2"
                    data-testid="composer-note"
                    data-kind={paused ? "paused" : agent}
                >
                    {t(
                        paused
                            ? "director.note.paused"
                            : agent === "test_mode"
                              ? "director.note.test_mode"
                              : "director.note.unreachable",
                    )}
                </p>
            )}
            {open && (
                <p
                    className="mb-2 text-12 text-ink-2"
                    data-testid="composer-busy"
                >
                    {t("director.composer.busy")}
                </p>
            )}
            {draft.attachments.length > 0 && (
                <ul
                    className="mb-2 flex flex-wrap gap-1.5"
                    aria-label={t("director.attached")}
                >
                    {draft.attachments.map((a) => (
                        <AttachmentChip
                            key={`${a.type}:${a.id}`}
                            attachment={a}
                            option={find(a)}
                            onRemove={() =>
                                setDraft({
                                    ...draft,
                                    attachments: draft.attachments.filter(
                                        (x) =>
                                            !(
                                                x.type === a.type &&
                                                x.id === a.id
                                            ),
                                    ),
                                })
                            }
                        />
                    ))}
                </ul>
            )}
            <label htmlFor={`${id}-text`} className="sr-only">
                {t("director.composer.label")}
            </label>
            <textarea
                id={`${id}-text`}
                value={draft.text}
                onChange={(e) => setDraft({ ...draft, text: e.target.value })}
                onKeyDown={onKeyDown}
                rows={2}
                dir="auto"
                placeholder={t("director.composer.placeholder")}
                aria-describedby={`${id}-count`}
                className="bidi-plain block max-h-40 min-h-10 sm:min-h-16 w-full resize-y rounded-card border border-line-strong bg-raised px-3 py-2 text-14 text-ink-1 placeholder:text-ink-3"
                data-testid="composer-text"
            />
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <div className="relative">
                    <button
                        type="button"
                        ref={triggerRef}
                        {...triggerProps}
                        onClick={toggle}
                        className="rounded-chip border border-line px-2.5 py-1.5 text-13 text-ink-1 hover:bg-raised"
                        data-testid="composer-attach"
                    >
                        {t("director.composer.attach")}
                    </button>
                    <PopoverPanel
                        open={attachOpen}
                        id={panelId}
                        panelRef={panelRef}
                        label={t("director.composer.attachList")}
                        className="bottom-full start-0 mb-2 max-h-72 w-80 max-w-[calc(100vw-2rem)] overflow-y-auto p-2"
                    >
                        {full && (
                            <p className="px-2 py-1 text-12 text-ink-2">
                                {t("director.composer.attachLimit")}
                            </p>
                        )}
                        {options.length === 0 ? (
                            <p className="px-2 py-1 text-13 text-ink-2">
                                {t("director.composer.attachEmpty")}
                            </p>
                        ) : (
                            GROUPS.map((g) => {
                                const items = options.filter(
                                    (o) => o.type === g,
                                );
                                if (items.length === 0) return null;
                                return (
                                    <div
                                        key={g}
                                        role="group"
                                        aria-labelledby={`${id}-g-${g}`}
                                        className="mb-1"
                                    >
                                        <p
                                            id={`${id}-g-${g}`}
                                            className="px-2 pt-1 pb-0.5 text-12 font-medium text-ink-3"
                                        >
                                            {t(`director.attach.group.${g}`)}
                                        </p>
                                        <ul>
                                            {items.map((o) => {
                                                const chosen =
                                                    draft.attachments.some(
                                                        (a) =>
                                                            a.type === o.type &&
                                                            a.id === o.id,
                                                    );
                                                return (
                                                    <li
                                                        key={`${o.type}:${o.id}`}
                                                    >
                                                        <button
                                                            type="button"
                                                            aria-pressed={
                                                                chosen
                                                            }
                                                            onClick={() => {
                                                                if (chosen)
                                                                    setDraft({
                                                                        ...draft,
                                                                        attachments:
                                                                            draft.attachments.filter(
                                                                                (
                                                                                    a,
                                                                                ) =>
                                                                                    !(
                                                                                        a.type ===
                                                                                            o.type &&
                                                                                        a.id ===
                                                                                            o.id
                                                                                    ),
                                                                            ),
                                                                    });
                                                                else if (!full)
                                                                    setDraft({
                                                                        ...draft,
                                                                        attachments:
                                                                            [
                                                                                ...draft.attachments,
                                                                                {
                                                                                    type: o.type,
                                                                                    id: o.id,
                                                                                },
                                                                            ],
                                                                    });
                                                            }}
                                                            className="flex w-full flex-col items-start rounded-chip px-2 py-1 text-start text-13 text-ink-1 hover:bg-surface aria-pressed:bg-surface"
                                                            data-testid="attach-option"
                                                            data-type={o.type}
                                                        >
                                                            <span className="flex items-center gap-1.5">
                                                                <span
                                                                    className={`size-1.5 rounded-full ${chosen ? "bg-ink-1" : "border border-ink-3"}`}
                                                                    aria-hidden="true"
                                                                />
                                                                <bdi className="bidi-plain">
                                                                    {o.label}
                                                                </bdi>
                                                            </span>
                                                            {o.detail && (
                                                                <bdi className="bidi-plain ps-3 text-12 text-ink-3">
                                                                    {o.detail}
                                                                </bdi>
                                                            )}
                                                        </button>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    </div>
                                );
                            })
                        )}
                    </PopoverPanel>
                </div>
                <bdi
                    id={`${id}-count`}
                    className={`text-12 tabular-nums ${draft.text.length > TEXT_MAX ? "text-danger" : "text-ink-3"}`}
                >
                    {draft.text.length} / {TEXT_MAX}
                </bdi>
                <span className="ms-auto flex items-center gap-2">
                    {open && (
                        <button
                            type="button"
                            onClick={() => void interrupt()}
                            className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                            aria-busy={interrupting || undefined}
                            data-testid="director-interrupt"
                        >
                            {interrupting
                                ? t("director.composer.interrupting")
                                : t("director.composer.interrupt")}
                        </button>
                    )}
                    <button
                        type="submit"
                        className="rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 font-medium text-ink-1 hover:bg-canvas"
                        aria-busy={sending || undefined}
                        data-testid="composer-send"
                    >
                        {sendLabel}
                    </button>
                </span>
            </div>
            {error && (
                <p
                    role="alert"
                    className="mt-2 text-13 text-danger"
                    data-testid="composer-error"
                >
                    {error.text}
                    {error.detail && (
                        <>
                            {" "}
                            <bdi className="bidi-plain" lang="en">
                                {error.detail}
                            </bdi>
                        </>
                    )}
                </p>
            )}
        </form>
    );
}
