import { useState } from "react";
import { fetchPublications, type PublicationRow } from "../api/phase6";
import type { MessageKey } from "../i18n/en";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    ApprovalButtons,
    buttonClass,
    ModeBadge,
    Notice,
    Phase6Page,
} from "./phase6Shared";
import { useLoad } from "./templateStudioShared";

const QUEUE = new Set(["pending_approval", "scheduled", "publishing"]);

/** `published` is shown only when the post is live and the platform returned a post id; anything else is "not confirmed". */
export const publicationStatusKey = (
    p: Pick<PublicationRow, "status" | "mode" | "external_post_id">,
): string =>
    p.status === "published" && !(p.mode === "live" && p.external_post_id)
        ? "unconfirmed"
        : p.status;

/**
 * Publishing queue (p6.publishing). Reads the stored publications of one client. A post waits for the owner's approval
 * (an `external_approvals` row) or is covered by a standing policy; in test mode an approved post ends "recorded in
 * test mode, not posted". Nothing on this page reads as live unless the platform confirmed it.
 */
export function PublishingPage() {
    return (
        <Phase6Page pageId="publishing">
            {(clientId, canDecide) => (
                <PublishingBody clientId={clientId} canDecide={canDecide} />
            )}
        </Phase6Page>
    );
}

function PublishingBody({
    clientId,
    canDecide,
}: {
    clientId: string;
    canDecide: boolean;
}) {
    const { t } = useI18n();
    const [reload, setReload] = useState(0);
    const [notice, setNotice] = useState<string | null>(null);
    const load = useLoad(() => fetchPublications(clientId), clientId, reload);

    if (load.error)
        return (
            <EmptyState icon="system" title={t("p6.loadFailed")} tone="danger">
                <p className="bidi-plain">{load.error}</p>
            </EmptyState>
        );
    if (!load.data)
        return (
            <p className="text-13 text-ink-3" role="status">
                {t("common.loading")}
            </p>
        );

    const rows = load.data;
    const queue = rows
        .filter((p) => QUEUE.has(p.status))
        .sort((a, b) => a.scheduled_for.localeCompare(b.scheduled_for));
    const history = rows.filter((p) => !QUEUE.has(p.status));
    const anyTest = rows.some((p) => p.mode === "test");
    const done = (message: string | undefined) => {
        setNotice(message ?? null);
        setReload((n) => n + 1);
    };

    return (
        <div className="flex flex-col gap-6">
            {anyTest && (
                <Notice testId="pub-test-banner">
                    {t("p6.pub.testBanner")}
                </Notice>
            )}
            <div className="flex items-center gap-3">
                <button
                    type="button"
                    className={buttonClass}
                    onClick={() => setReload((n) => n + 1)}
                >
                    {t("p6.refresh")}
                </button>
                {notice && (
                    <p
                        className="text-13 text-ink-1"
                        role="status"
                        data-testid="pub-notice"
                    >
                        {notice}
                    </p>
                )}
            </div>
            <Section
                title={t("p6.pub.queue")}
                empty={t("p6.pub.emptyQueue")}
                testId="pub-queue"
                rows={queue}
                canDecide={canDecide}
                onDone={done}
            />
            <Section
                title={t("p6.pub.history")}
                empty={t("p6.pub.emptyHistory")}
                testId="pub-history"
                rows={history}
                canDecide={canDecide}
                onDone={done}
            />
        </div>
    );
}

function Section({
    title,
    empty,
    testId,
    rows,
    canDecide,
    onDone,
}: {
    title: string;
    empty: string;
    testId: string;
    rows: PublicationRow[];
    canDecide: boolean;
    onDone: (message: string | undefined) => void;
}) {
    return (
        <section
            aria-labelledby={`${testId}-h`}
            className="flex flex-col gap-3"
            data-testid={testId}
        >
            <h2 id={`${testId}-h`} className="text-16 font-semibold text-ink-1">
                {title}
            </h2>
            {rows.length === 0 ? (
                <p className="text-13 text-ink-3">{empty}</p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {rows.map((p) => (
                        <PublicationItem
                            key={p.id}
                            p={p}
                            canDecide={canDecide}
                            onDone={onDone}
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}

function PublicationItem({
    p,
    canDecide,
    onDone,
}: {
    p: PublicationRow;
    canDecide: boolean;
    onDone: (message: string | undefined) => void;
}) {
    const { t, tMaybe, formatDateTime } = useI18n();
    const status = publicationStatusKey(p);
    const gate: MessageKey | null =
        p.status === "pending_approval"
            ? "p6.pub.gate.approval"
            : p.status === "cancelled" && p.approval_id
              ? "p6.pub.gate.rejected"
              : p.policy_id
                ? "p6.pub.gate.policy"
                : p.approval_id
                  ? "p6.pub.gate.approved"
                  : null;
    const time = formatDateTime(p.scheduled_for);
    const vars = { platform: p.platform, format: p.format, time };

    return (
        <li
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="publication"
            data-status={p.status}
            data-mode={p.mode}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-14 font-semibold text-ink-1">
                    <bdi>{p.platform}</bdi> · <bdi>{p.format}</bdi>
                </h3>
                <span
                    className="text-13 font-medium text-ink-1"
                    data-testid="publication-status"
                >
                    {tMaybe(`p6.status.${status}`, p.status)}
                </span>
            </div>
            <p className="text-13 text-ink-2">
                {t("p6.pub.scheduledFor", { time })}
            </p>
            <ModeBadge
                mode={p.mode}
                reason={p.mode === "test" ? p.reason : undefined}
            />
            {gate && <p className="text-13 text-ink-2">{t(gate)}</p>}
            {p.mode === "test" &&
                (p.status === "scheduled" ||
                    p.status === "pending_approval") && (
                    <p className="text-12 text-ink-3">
                        {t("p6.pub.willRecord")}
                    </p>
                )}
            {p.would_send && p.would_send.length > 0 && (
                <details className="text-12 text-ink-2">
                    <summary className="cursor-pointer">
                        {t("p6.pub.requests", { count: p.would_send.length })}
                    </summary>
                    <pre
                        dir="ltr"
                        className="mt-2 overflow-x-auto rounded-control bg-canvas p-2 text-12"
                    >
                        {JSON.stringify(p.would_send, null, 2)}
                    </pre>
                </details>
            )}
            {p.last_error && (
                <p className="bidi-plain text-12 text-danger">
                    {t("p6.pub.error", { error: p.last_error })}
                </p>
            )}
            {p.status === "pending_approval" && p.approval_id && (
                <ApprovalButtons
                    approvalId={p.approval_id}
                    canDecide={canDecide}
                    approve={{
                        title: t("p6.pub.approve.title"),
                        body: t("p6.pub.approve.body", vars),
                    }}
                    reject={{
                        title: t("p6.pub.reject.title"),
                        body: t("p6.pub.reject.body", vars),
                    }}
                    onDone={onDone}
                    testId={`pub-${p.id}`}
                />
            )}
        </li>
    );
}
