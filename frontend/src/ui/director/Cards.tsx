import type { ReactNode } from "react";
import type {
    AlertsCard,
    ApprovalCard,
    RunCard,
    SourcesCard,
    StatusCard,
    SystemCard,
} from "../../api/director";
import { useI18n } from "../../i18n/i18n";
import { useClients } from "../../state/clients";
import type { ShownCard } from "../../state/director";
import { departmentHue } from "../departments";
import { useStepName, useWorkflowName } from "../panel/format";
import { BlockerLine, StepStatus, When } from "../panel/PanelTabs";
import { RoleChip, StateBadge } from "../primitives";
import { type ApprovalSubject, ApprovalCardView } from "./ApprovalCard";

/** Row references for the hover title (docs/UI-UX.md: every card with data shows them). */
function refsTitle(label: string, refs: (string | null)[]): string {
    return `${label}:\n${refs.filter(Boolean).join("\n")}`;
}

function Frame({
    title,
    children,
    refs,
    type,
    tone = "plain",
}: {
    title: string;
    children: ReactNode;
    refs: (string | null)[];
    type: string;
    tone?: "plain" | "neutral";
}) {
    const { t } = useI18n();
    return (
        <article
            className={`rounded-card border bg-surface p-3 ${tone === "neutral" ? "border-dashed border-line-strong" : "border-line"}`}
            data-testid={`card-${type}`}
            data-card={type}
            title={refsTitle(t("card.refs"), refs)}
        >
            <h4 className="mb-2 text-13 font-semibold text-ink-1">{title}</h4>
            {children}
        </article>
    );
}

function StatusCardView({ card }: { card: StatusCard }) {
    const { t, tMaybe, formatNumber } = useI18n();
    return (
        <Frame
            title={t("card.status.title")}
            type="status"
            refs={[`event seq ${card.last_seq}`]}
        >
            <dl className="m-0 mb-3 flex flex-wrap gap-x-6 gap-y-1 text-13">
                <div className="flex items-baseline gap-2">
                    <dt className="text-12 text-ink-3">
                        {t("card.status.runsActive")}
                    </dt>
                    <dd className="m-0 tabular-nums text-ink-1">
                        <bdi>{formatNumber(card.runs_active)}</bdi>
                    </dd>
                </div>
                <div className="flex items-baseline gap-2">
                    <dt className="text-12 text-ink-3">
                        {t("card.status.approvalsWaiting")}
                    </dt>
                    <dd
                        className={`m-0 tabular-nums ${card.approvals_waiting > 0 ? "text-signal" : "text-ink-1"}`}
                    >
                        <bdi>{formatNumber(card.approvals_waiting)}</bdi>
                    </dd>
                </div>
            </dl>
            {card.ai_paused && (
                <p className="mb-2 inline-flex rounded-chip border border-dashed border-line-strong px-2 py-0.5 text-12 text-ink-2">
                    {t("card.status.aiPaused")}
                </p>
            )}
            {card.roles.length === 0 ? (
                <p className="text-13 text-ink-2">{t("card.status.noRoles")}</p>
            ) : (
                <ul className="grid grid-cols-[repeat(auto-fill,minmax(150px,1fr))] gap-x-4 gap-y-1.5">
                    {card.roles.map((r) => (
                        <li
                            key={r.key}
                            className="flex min-w-0 items-center gap-2"
                            data-role={r.key}
                            data-state={r.state}
                        >
                            <span
                                className="h-3 w-0.5 shrink-0 rounded-full"
                                style={{
                                    background: departmentHue(r.department),
                                }}
                                aria-hidden="true"
                            />
                            <span className="truncate text-13 text-ink-1">
                                {tMaybe(`role.${r.key}`, r.name)}
                            </span>
                            <StateBadge state={r.state} />
                        </li>
                    ))}
                </ul>
            )}
        </Frame>
    );
}

function RunCardView({ card }: { card: RunCard }) {
    const { t, tMaybe } = useI18n();
    const workflow = useWorkflowName();
    const stepName = useStepName();
    const run = card.run;
    return (
        <Frame
            title={t(`card.run.${card.action}`)}
            type="run"
            refs={[`run ${run.id}`, ...run.steps.map((s) => `step ${s.id}`)]}
        >
            <p className="mb-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-13">
                <span className="text-ink-1">
                    {workflow(run.definition_key)}
                </span>
                {run.client_name && (
                    <bdi className="bidi-plain text-ink-2">
                        {run.client_name}
                    </bdi>
                )}
                <StepStatus status={run.status} />
                {run.created_at && (
                    <When iso={run.created_at} className="text-12 text-ink-3" />
                )}
            </p>
            {run.outcome && (
                <p className="mb-2 text-13 text-ink-1">
                    {t(`card.run.outcome.${run.outcome}`)}
                </p>
            )}
            {run.steps.length === 0 ? (
                <p className="text-13 text-ink-2">{t("card.run.noSteps")}</p>
            ) : (
                <ol className="flex flex-col gap-1.5">
                    {run.steps.map((s) => (
                        <li
                            key={s.id}
                            className="flex flex-wrap items-center gap-2 text-13"
                            data-step-id={s.id}
                            data-status={s.status}
                        >
                            <span className="text-ink-1">
                                {stepName(s.key)}
                            </span>
                            <RoleChip
                                roleKey={s.role_key}
                                name={s.role_key}
                                department={null}
                            />
                            <StepStatus status={s.status} />
                            {s.attempt > 1 && (
                                <span className="text-12 text-ink-3">
                                    {t("card.run.attempt", { n: s.attempt })}
                                </span>
                            )}
                            {s.awaiting_approval_kind && (
                                <span className="text-12 text-signal">
                                    {t("panel.approvalOwed", {
                                        kind: tMaybe(
                                            `approval.kind.${s.awaiting_approval_kind}`,
                                            s.awaiting_approval_kind,
                                        ),
                                    })}
                                </span>
                            )}
                        </li>
                    ))}
                </ol>
            )}
        </Frame>
    );
}

function safeUrl(ref: string): string | null {
    try {
        const url = new URL(ref);
        return url.protocol === "https:" || url.protocol === "http:"
            ? url.href
            : null;
    } catch {
        return null;
    }
}

function SourcesCardView({ card }: { card: SourcesCard }) {
    const { t , tRich } = useI18n();
    return (
        <Frame
            title={t("card.sources.title")}
            type="sources"
            refs={card.refs.map((r) => `${r.kind} ${r.ref}`)}
        >
            {card.stub && (
                <p
                    className="mb-2 rounded-chip border border-dashed border-line-strong px-2 py-1 text-12 text-ink-2"
                    data-testid="sources-stub"
                >
                    {t("card.sources.stub")}
                </p>
            )}
            {card.refs.length === 0 ? (
                <p className="text-13 text-ink-2">{t("card.sources.empty")}</p>
            ) : (
                <ul className="flex flex-col gap-1.5">
                    {card.refs.map((r) => {
                        const href = r.kind === "url" ? safeUrl(r.ref) : null;
                        return (
                            <li
                                key={`${r.kind}:${r.ref}`}
                                className="flex flex-wrap items-baseline gap-x-2 text-13"
                            >
                                <span className="text-12 text-ink-3">
                                    {t(`card.sources.kind.${r.kind}`)}
                                </span>
                                {href ? (
                                    <a
                                        href={href}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-ink-1 underline underline-offset-2"
                                    >
                                        <bdi className="bidi-plain">
                                            {r.label}
                                        </bdi>
                                    </a>
                                ) : (
                                    <bdi className="bidi-plain text-ink-1">
                                        {r.label}
                                    </bdi>
                                )}
                                {r.fetched_at && (
                                    <span className="text-12 text-ink-3">
                                        {tRich("card.sources.fetched", {
                                            when: <When iso={r.fetched_at} />,
                                        })}
                                    </span>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {card.note && (
                <p className="bidi-plain mt-2 text-12 text-ink-2">
                    <bdi>{card.note}</bdi>
                </p>
            )}
        </Frame>
    );
}

function AlertsCardView({ card }: { card: AlertsCard }) {
    const { t, tMaybe } = useI18n();
    const { nameOf } = useClients();
    return (
        <Frame
            title={t("card.alerts.title")}
            type="alerts"
            refs={card.alerts.map((a) => `blocker ${a.id} · step ${a.step_id}`)}
        >
            {card.alerts.length === 0 ? (
                <p className="text-13 text-ink-2">{t("card.alerts.empty")}</p>
            ) : (
                <ul className="flex flex-col gap-2">
                    {card.alerts.map((a) => (
                        <li key={a.id} className="flex flex-col gap-1 text-13">
                            <span className="flex flex-wrap items-center gap-2">
                                <span className="text-ink-1">
                                    {tMaybe(`role.${a.role_key}`, a.role_key)}
                                </span>
                                {a.client_id && nameOf(a.client_id) && (
                                    <bdi className="bidi-plain text-ink-2">
                                        {nameOf(a.client_id)}
                                    </bdi>
                                )}
                                {a.created_at && (
                                    <When
                                        iso={a.created_at}
                                        className="text-12 text-ink-3"
                                    />
                                )}
                            </span>
                            <BlockerLine
                                blocker={{
                                    reason_code: a.reason_code,
                                    detail: null,
                                }}
                            />
                            <bdi className="bidi-plain text-12 text-ink-2">
                                {a.summary}
                            </bdi>
                        </li>
                    ))}
                </ul>
            )}
            {card.note && (
                <p className="bidi-plain mt-2 text-12 text-ink-2">
                    <bdi>{card.note}</bdi>
                </p>
            )}
        </Frame>
    );
}

/**
 * Laravel's own system card (test mode, not reachable, paused, failures). The title is localized
 * by code; the sentence is Laravel's wording, shown as written (English) in a neutral dashed box.
 */
export function SystemCardView({ card }: { card: SystemCard }) {
    const { t } = useI18n();
    return (
        <article
            className="rounded-card border border-dashed border-line-strong bg-surface p-3"
            data-testid="card-system"
            data-card="system"
            data-code={card.code}
            data-test-mode={card.test_mode || undefined}
            role="note"
            aria-labelledby={`system-${card.card_id}`}
        >
            <h4
                id={`system-${card.card_id}`}
                className="mb-1 flex flex-wrap items-center gap-2 text-13 font-semibold text-ink-2"
            >
                {t(`director.system.${card.code}`)}
                {card.test_mode && (
                    <span
                        className="rounded-chip border border-dashed border-line-strong px-1.5 py-px text-12 font-medium text-ink-2"
                        data-testid="test-mode-chip"
                    >
                        {t("director.state.test_mode")}
                    </span>
                )}
            </h4>
            <p className="text-13 text-ink-2" lang="en" dir="ltr">
                {card.message}
            </p>
            <p className="mt-1 text-12 text-ink-3">
                {t("director.turn.laravel")}
            </p>
        </article>
    );
}

export function approvalSubjectFromCard(card: ApprovalCard): ApprovalSubject {
    const a = card.approval;
    return {
        id: a.id,
        kind: a.kind,
        status: a.status,
        runId: a.run_id,
        stepId: a.step_id,
        stepKey: a.step_key,
        definitionKey: null,
        roleKey: a.role_key,
        clientName: a.client_name,
        round: a.round,
        summary: a.summary,
        createdAt: a.created_at,
        actions: card.actions,
        reasonCodes: card.reason_codes,
        concepts: card.concepts,
        design: card.design ?? null,
    };
}

export function CardView({ card }: { card: ShownCard }) {
    const { t } = useI18n();
    switch (card.type) {
        case "status":
            return <StatusCardView card={card} />;
        case "run":
            return <RunCardView card={card} />;
        case "approval":
            return <ApprovalCardView subject={approvalSubjectFromCard(card)} />;
        case "sources":
            return <SourcesCardView card={card} />;
        case "alerts":
            return <AlertsCardView card={card} />;
        case "system":
            return <SystemCardView card={card} />;
        case "unreadable":
            return (
                <p
                    className="rounded-card border border-dashed border-line-strong px-3 py-2 text-13 text-ink-2"
                    data-testid="card-unreadable"
                >
                    {t("card.unreadable")}
                </p>
            );
    }
}
