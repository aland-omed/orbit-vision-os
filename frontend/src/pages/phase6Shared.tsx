import { type ReactNode, useEffect, useId, useRef, useState } from "react";
import { fetchClients } from "../api/endpoints";
import { decideExternalApproval } from "../api/phase6";
import { ApiError } from "../api/http";
import { useAuth } from "../auth/auth";
import type { MessageKey } from "../i18n/en";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import { Icon } from "../ui/Icon";
import { useLoad } from "./templateStudioShared";

export const controlClass =
    "rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent";
export const buttonClass =
    "w-fit rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-12 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent disabled:cursor-not-allowed disabled:opacity-60";

export const errorText = (err: unknown): string =>
    err instanceof ApiError ? err.message : String(err);

/**
 * The shared frame of the Phase 6 pages (Publishing, Ads, Analytics, Reports): the page title, the access check
 * (the API needs `control-ai` and `view` on the client), and one client at a time. `canDecide` is the permission
 * the API requires to decide a publish, ad change or report approval.
 */
export function Phase6Page({
    pageId,
    children,
}: {
    pageId: "publishing" | "advertising" | "analytics" | "reports";
    children: (clientId: string, canDecide: boolean) => ReactNode;
}) {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("control-ai");
    const clients = useLoad(
        allowed ? fetchClients : null,
        allowed ? "clients" : "off",
    );
    const [clientId, setClientId] = useState<string | null>(null);
    const chosen = clientId ?? clients.data?.[0]?.id ?? null;

    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid={`module-${pageId}`}
        >
            <div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">
                        {t(`page.${pageId}` as MessageKey)}
                    </h1>
                    <p className="max-w-[70ch] text-13 text-ink-2">
                        {t(`p6.${shortKey(pageId)}.intro` as MessageKey)}
                    </p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("p6.noAccess")} />
                ) : clients.error ? (
                    <EmptyState
                        icon="system"
                        title={t("p6.loadFailed")}
                        tone="danger"
                    >
                        <p className="bidi-plain">{clients.error}</p>
                    </EmptyState>
                ) : !clients.data ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : clients.data.length === 0 || chosen === null ? (
                    <EmptyState icon="dot" title={t("p6.noClients")}>
                        {t("p6.noClients.why")}
                    </EmptyState>
                ) : (
                    <>
                        <label className="flex w-fit flex-col gap-1 text-12 text-ink-3">
                            {t("p6.client")}
                            <select
                                className={controlClass}
                                value={chosen}
                                onChange={(e) => setClientId(e.target.value)}
                                data-testid="p6-client"
                            >
                                {clients.data.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {children(chosen, can("approve-publish-ads"))}
                    </>
                )}
            </div>
        </main>
    );
}

const shortKey = (id: string) =>
    ({
        publishing: "pub",
        advertising: "ads",
        analytics: "an",
        reports: "rep",
    })[id] ?? id;

/** The test-mode label. It states the reason the account is not live when it is known. */
export function ModeBadge({
    mode,
    reason,
}: {
    mode: "live" | "test";
    reason?: string | null;
}) {
    const { t, tMaybe } = useI18n();
    if (mode === "live")
        return (
            <span
                className="inline-flex items-center gap-1.5 rounded-chip border border-line bg-raised px-2 py-0.5 text-12 font-medium text-ink-1"
                data-testid="mode-live"
            >
                {t("p6.mode.live")}
            </span>
        );
    return (
        <span className="inline-flex flex-wrap items-center gap-1.5">
            <span
                className="inline-flex items-center gap-1.5 rounded-chip border border-signal/50 bg-signal/10 px-2 py-0.5 text-12 font-medium text-signal"
                data-testid="mode-test"
            >
                <Icon name="dot" size={10} />
                {t("p6.mode.test")}
            </span>
            {reason !== undefined && (
                <span className="text-12 text-ink-3">
                    {tMaybe(
                        `p6.reason.${reason ?? "unknown"}`,
                        t("p6.reason.unknown"),
                    )}
                </span>
            )}
        </span>
    );
}

/** A banner for data that is not real performance or not sent: shown plainly, never as a footnote. */
export function Notice({
    children,
    testId,
}: {
    children: ReactNode;
    testId?: string;
}) {
    return (
        <div
            className="flex items-start gap-2 rounded-card border border-signal/40 bg-signal/10 px-4 py-3 text-13 text-ink-1"
            role="note"
            data-testid={testId}
        >
            <span className="mt-1 text-signal">
                <Icon name="dot" size={10} />
            </span>
            <div>{children}</div>
        </div>
    );
}

export function SourceBadge({ source }: { source: string }) {
    const { tMaybe } = useI18n();
    const fixture = source === "recorded_fixture";
    return (
        <span
            className={`inline-flex rounded-chip border px-2 py-0.5 text-12 ${fixture ? "border-signal/50 bg-signal/10 text-signal" : "border-line bg-raised text-ink-2"}`}
            data-testid={`source-${source}`}
        >
            {tMaybe(`p6.source.${source}`, source)}
        </span>
    );
}

/**
 * An action that needs a deliberate second click. The request key is made when the confirmation opens and kept
 * through a failed attempt, so retrying sends the same key and the server never does the action twice. A new key
 * is made only after success or cancel. Escape cancels.
 */
export function ConfirmAction({
    label,
    title,
    body,
    tone = "neutral",
    run,
    onDone,
    testId,
}: {
    label: string;
    title: string;
    body: string;
    tone?: "neutral" | "danger";
    run: (idempotencyKey: string) => Promise<string | undefined>;
    onDone: (message: string | undefined) => void;
    testId: string;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const key = useRef<string>(crypto.randomUUID());
    const titleId = useId();
    const confirmRef = useRef<HTMLButtonElement>(null);
    const openRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (open) confirmRef.current?.focus();
    }, [open]);

    const close = () => {
        setOpen(false);
        setError(null);
        key.current = crypto.randomUUID();
        openRef.current?.focus();
    };
    const confirm = async () => {
        setBusy(true);
        setError(null);
        try {
            const message = await run(key.current);
            setOpen(false);
            key.current = crypto.randomUUID();
            onDone(message);
        } catch (err) {
            setError(errorText(err));
        } finally {
            setBusy(false);
        }
    };

    if (!open)
        return (
            <button
                ref={openRef}
                type="button"
                className={buttonClass}
                onClick={() => setOpen(true)}
                data-testid={`${testId}-open`}
            >
                {label}
            </button>
        );
    return (
        <div
            role="group"
            aria-labelledby={titleId}
            className={`flex max-w-md flex-col gap-2 rounded-card border bg-surface p-3 ${tone === "danger" ? "border-danger/60" : "border-line-strong"}`}
            onKeyDown={(e) => {
                if (e.key === "Escape") {
                    e.stopPropagation();
                    close();
                }
            }}
            data-testid={`${testId}-confirm`}
        >
            <p id={titleId} className="text-13 font-medium text-ink-1">
                {title}
            </p>
            <p className="text-12 text-ink-2">{body}</p>
            <p className="text-12 text-ink-3">{t("p6.keyNote")}</p>
            {error && (
                <p
                    className="bidi-plain text-12 text-danger"
                    role="alert"
                    data-testid={`${testId}-error`}
                >
                    {error}
                </p>
            )}
            <div className="flex gap-2">
                <button
                    ref={confirmRef}
                    type="button"
                    className={buttonClass}
                    disabled={busy}
                    onClick={() => void confirm()}
                    data-testid={`${testId}-go`}
                >
                    {busy ? t("p6.working") : t("p6.confirm")}
                </button>
                <button
                    type="button"
                    className={buttonClass}
                    disabled={busy}
                    onClick={close}
                    data-testid={`${testId}-cancel`}
                >
                    {t("p6.cancel")}
                </button>
            </div>
        </div>
    );
}

/** Approve and reject for an `external_approvals` row, each behind its own confirmation and request key. */
export function ApprovalButtons({
    approvalId,
    canDecide,
    approve,
    reject,
    onDone,
    testId,
}: {
    approvalId: string;
    canDecide: boolean;
    approve: { title: string; body: string };
    reject: { title: string; body: string };
    onDone: (message: string | undefined) => void;
    testId: string;
}) {
    const { t } = useI18n();
    if (!canDecide)
        return (
            <p className="text-12 text-ink-3" data-testid={`${testId}-nopermission`}>
                {t("p6.noDecisionPermission")}
            </p>
        );
    return (
        <div className="flex flex-wrap items-start gap-2">
            <ConfirmAction
                label={t("p6.approve")}
                title={approve.title}
                body={approve.body}
                testId={`${testId}-approve`}
                run={async (key) => {
                    await decideExternalApproval(approvalId, "approve", null, key);
                    return t("p6.decision.approved");
                }}
                onDone={onDone}
            />
            <ConfirmAction
                label={t("p6.reject")}
                title={reject.title}
                body={reject.body}
                tone="danger"
                testId={`${testId}-reject`}
                run={async (key) => {
                    await decideExternalApproval(approvalId, "reject", null, key);
                    return t("p6.decision.rejected");
                }}
                onDone={onDone}
            />
        </div>
    );
}
