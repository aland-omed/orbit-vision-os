import { useEffect, useId, useRef, useState, type FormEvent } from "react";
import {
    type Decision,
    REASON_CODES,
    type ReasonCode,
} from "../../api/director";
import { ApiError } from "../../api/http";
import { decideItem, type ReviewItem } from "../../api/portal";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import type { MessageKey } from "../../i18n/en";
import { draftKey, pendingKey, writeDraft } from "../../state/draftStorage";
import { buttonCls, fieldCls, primaryCls } from "../production/shared";

type Mode =
    | { step: "idle" }
    | { step: "form"; decision: Exclude<Decision, "approve"> }
    | { step: "confirm"; decision: Decision }
    | { step: "sending"; decision: Decision };

const NOTE_MAX = 2000;

/** Why the form cannot be sent yet, mirroring Laravel's rule: a rejection or revision needs a reason and a note. */
export function validateReview(
    decision: Decision,
    reason: ReasonCode | "",
    note: string,
): "reasonRequired" | "noteRequired" | "noteTooLong" | null {
    if (note.length > NOTE_MAX) return "noteTooLong";
    if (decision === "approve") return null;
    if (reason === "") return "reasonRequired";
    if (note.trim() === "") return "noteRequired";
    return null;
}

/**
 * One piece of work the client reviews, with its decision controls. A decision is final, so every choice goes through a
 * confirmation step; the write carries an Idempotency-Key kept in session storage until Laravel answers, so a reload or a
 * lost answer repeats the same decision instead of making a second one.
 */
export function ReviewItemCard({
    item,
    open,
    onDecided,
}: {
    item: ReviewItem;
    open: boolean;
    onDecided: (item: ReviewItem) => void;
}) {
    const { t, tMaybe } = useI18n();
    const { user } = useAuth();
    const userId = user?.id ?? "anonymous";
    const [mode, setMode] = useState<Mode>({ step: "idle" });
    const [reason, setReason] = useState<ReasonCode | "">("");
    const [note, setNote] = useState("");
    const [error, setError] = useState<string | null>(null);
    const id = useId();
    const confirmRef = useRef<HTMLParagraphElement>(null);
    const reasonRef = useRef<HTMLSelectElement>(null);
    const pending = item.status === "pending";

    useEffect(() => {
        if (mode.step === "confirm") confirmRef.current?.focus();
        if (mode.step === "form") reasonRef.current?.focus();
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
        const problem = validateReview(mode.decision, reason, note);
        if (problem)
            return setError(t(`review.error.${problem}` as MessageKey));
        setError(null);
        setMode({ step: "confirm", decision: mode.decision });
    };

    const send = async (decision: Decision) => {
        const body = {
            decision,
            reason_code: decision === "approve" ? null : (reason as ReasonCode),
            note: decision === "approve" ? null : note.trim(),
        };
        const storage = draftKey("approval", "review-pending", userId, item.id);
        const key = pendingKey(storage, JSON.stringify(body));
        setMode({ step: "sending", decision });
        setError(null);
        try {
            const res = await decideItem(item.id, body, key);
            writeDraft(storage, null);
            onDecided(res.item);
            setMode({ step: "idle" });
        } catch (err) {
            // A refusal is an answer: the same key must not be replayed against a changed form.
            if (
                err instanceof ApiError &&
                err.status >= 400 &&
                err.status < 500
            )
                writeDraft(storage, null);
            setError(
                err instanceof ApiError
                    ? err.message
                    : t("review.error.network"),
            );
            setMode({
                step: decision === "approve" ? "idle" : "form",
                ...(decision === "approve" ? {} : { decision }),
            } as Mode);
        }
    };

    const kind = item.kind
        ? tMaybe(`review.kind.${item.kind}`, item.kind.replace(/_/g, " "))
        : "";
    const preview = Object.entries(item.preview ?? {});
    return (
        <li
            className="flex flex-col gap-3 rounded-card border border-line bg-surface p-4"
            data-testid="review-item"
            data-status={item.status}
        >
            <div className="flex flex-wrap items-center gap-2">
                <h4
                    className="bidi-plain text-14 font-medium text-ink-1"
                    dir="auto"
                >
                    {item.title ?? kind}
                </h4>
                <span className="text-12 text-ink-3">
                    {t("review.version", { kind, version: item.version })}
                </span>
                <span
                    className="ms-auto rounded-chip border border-line bg-raised px-2 py-0.5 text-12 text-ink-2"
                    data-testid="review-status"
                >
                    {t(`review.status.${item.status}` as MessageKey)}
                </span>
            </div>
            {preview.length === 0 ? (
                <p
                    className="text-13 text-ink-2"
                    data-testid="review-no-preview"
                >
                    {t("review.noPreview")}
                </p>
            ) : (
                <dl className="grid gap-2">
                    {preview.map(([k, v]) => (
                        <div key={k}>
                            <dt className="text-12 text-ink-3">
                                {tMaybe(`review.field.${k}`, k)}
                            </dt>
                            <dd
                                className="bidi-plain whitespace-pre-wrap text-13 text-ink-1"
                                dir="auto"
                            >
                                {v}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
            {!pending && (
                <div
                    className="text-13 text-ink-2"
                    data-testid="review-decided"
                >
                    {item.reason_code && (
                        <p>
                            {t("review.reason", {
                                reason: tMaybe(
                                    `approval.reasonCode.${item.reason_code}`,
                                    item.reason_code,
                                ),
                            })}
                        </p>
                    )}
                    {item.note && (
                        <p className="bidi-plain" dir="auto">
                            {item.note}
                        </p>
                    )}
                </div>
            )}
            {pending && !open && (
                <p className="text-12 text-ink-2">{t("review.notOpen")}</p>
            )}
            {pending && open && mode.step === "idle" && (
                <div
                    className="flex flex-wrap gap-2"
                    role="group"
                    aria-label={t("review.decide")}
                >
                    <button
                        type="button"
                        className={primaryCls}
                        onClick={() => choose("approve")}
                        data-testid="decide-approve"
                    >
                        {t("review.approve")}
                    </button>
                    <button
                        type="button"
                        className={buttonCls}
                        onClick={() => choose("revise")}
                        data-testid="decide-revise"
                    >
                        {t("review.revise")}
                    </button>
                    <button
                        type="button"
                        className={buttonCls}
                        onClick={() => choose("reject")}
                        data-testid="decide-reject"
                    >
                        {t("review.reject")}
                    </button>
                </div>
            )}
            {mode.step === "form" && (
                <form
                    onSubmit={onContinue}
                    className="flex flex-col gap-3"
                    data-testid="review-form"
                >
                    <p className="text-12 text-ink-2">
                        {t(
                            mode.decision === "reject"
                                ? "review.hint.reject"
                                : "review.hint.revise",
                        )}
                    </p>
                    <label
                        htmlFor={`${id}-reason`}
                        className="flex flex-col gap-1 text-13 text-ink-2"
                    >
                        {t("approval.reason")}
                        <select
                            id={`${id}-reason`}
                            ref={reasonRef}
                            value={reason}
                            onChange={(e) =>
                                setReason(e.target.value as ReasonCode | "")
                            }
                            className={fieldCls}
                            data-testid="review-reason"
                        >
                            <option value="">{t("approval.reasonPick")}</option>
                            {REASON_CODES.map((c) => (
                                <option key={c} value={c}>
                                    {t(
                                        `approval.reasonCode.${c}` as MessageKey,
                                    )}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label
                        htmlFor={`${id}-note`}
                        className="flex flex-col gap-1 text-13 text-ink-2"
                    >
                        {t("review.note")}
                        <textarea
                            id={`${id}-note`}
                            rows={3}
                            maxLength={NOTE_MAX}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            className={fieldCls}
                            dir="auto"
                            data-testid="review-note"
                        />
                    </label>
                    <div className="flex gap-2">
                        <button
                            type="submit"
                            className={primaryCls}
                            data-testid="review-continue"
                        >
                            {t("approval.continue")}
                        </button>
                        <button
                            type="button"
                            className={buttonCls}
                            onClick={() => {
                                setMode({ step: "idle" });
                                setError(null);
                            }}
                        >
                            {t("approval.cancel")}
                        </button>
                    </div>
                </form>
            )}
            {(mode.step === "confirm" || mode.step === "sending") && (
                <div
                    className="flex flex-col gap-2"
                    data-testid="review-confirm"
                >
                    <p
                        ref={confirmRef}
                        tabIndex={-1}
                        className="text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent"
                    >
                        {t(`review.confirm.${mode.decision}` as MessageKey)}
                    </p>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            className={primaryCls}
                            disabled={mode.step === "sending"}
                            onClick={() => void send(mode.decision)}
                            data-testid="review-confirm-yes"
                        >
                            {mode.step === "sending"
                                ? t("approval.sending")
                                : t(
                                      `review.confirmYes.${mode.decision}` as MessageKey,
                                  )}
                        </button>
                        <button
                            type="button"
                            className={buttonCls}
                            disabled={mode.step === "sending"}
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
                    </div>
                </div>
            )}
            {error && (
                <p
                    role="alert"
                    className="bidi-plain text-13 text-danger"
                    data-testid="review-error"
                >
                    {error}
                </p>
            )}
        </li>
    );
}
