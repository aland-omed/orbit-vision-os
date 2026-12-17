import { useState } from "react";
import {
    type AdChangeRow,
    type AdsData,
    applyAdChange,
    type Campaign,
    fetchAds,
} from "../api/phase6";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    ApprovalButtons,
    ConfirmAction,
    ModeBadge,
    Notice,
    Phase6Page,
    SourceBadge,
} from "./phase6Shared";
import { useLoad } from "./templateStudioShared";

/** `applied` is shown only for a change that really reached the platform (mode live); anything else is "not confirmed". */
export const adStatusKey = (c: Pick<AdChangeRow, "status" | "mode">): string =>
    c.status === "applied" && c.mode !== "live" ? "unconfirmed" : c.status;

/**
 * Advertising (p6.ads). Accounts, campaigns (each labelled live or sample), authorized ceilings, anomalies flagged by
 * code, and the proposed changes. A change moves only through the owner's approval and a separate apply, which Laravel
 * re-checks; with writes off the apply is recorded as a test and the page says nothing changed on the platform.
 */
export function AdsPage() {
    return (
        <Phase6Page pageId="advertising">
            {(clientId, canDecide) => (
                <AdsBody clientId={clientId} canDecide={canDecide} />
            )}
        </Phase6Page>
    );
}

function AdsBody({
    clientId,
    canDecide,
}: {
    clientId: string;
    canDecide: boolean;
}) {
    const { t } = useI18n();
    const [reload, setReload] = useState(0);
    const [notice, setNotice] = useState<string | null>(null);
    const load = useLoad(() => fetchAds(clientId), clientId, reload);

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
    const data = load.data;
    const done = (message: string | undefined) => {
        setNotice(message ?? null);
        setReload((n) => n + 1);
    };

    return (
        <div className="flex flex-col gap-6">
            {data.accounts.some((a) => !a.writes_enabled) && (
                <Notice testId="ads-test-banner">
                    {t("p6.ads.testBanner")}
                </Notice>
            )}
            {data.notice && (
                <Notice testId="ads-notice">
                    <span className="bidi-plain">{data.notice}</span>
                </Notice>
            )}
            {notice && (
                <p
                    className="text-13 text-ink-1"
                    role="status"
                    data-testid="ads-result"
                >
                    {notice}
                </p>
            )}
            <Accounts data={data} />
            <Campaigns data={data} />
            <Anomalies data={data} />
            <Changes
                data={data}
                clientId={clientId}
                canDecide={canDecide}
                onDone={done}
            />
        </div>
    );
}

function Accounts({ data }: { data: AdsData }) {
    const { t } = useI18n();
    return (
        <section
            aria-labelledby="ads-accounts-h"
            className="flex flex-col gap-3"
            data-testid="ads-accounts"
        >
            <h2
                id="ads-accounts-h"
                className="text-16 font-semibold text-ink-1"
            >
                {t("p6.ads.accounts")}
            </h2>
            <ul className="grid gap-3 md:grid-cols-2">
                {data.accounts.map((a) => (
                    <li
                        key={a.id}
                        className="flex flex-col gap-1 rounded-card border border-line bg-surface p-4"
                        data-testid="ads-account"
                    >
                        <h3 className="text-14 font-semibold text-ink-1">
                            <bdi>{a.name}</bdi> · <bdi>{a.platform}</bdi>
                        </h3>
                        {!a.writes_enabled && <ModeBadge mode="test" />}
                        <p className="text-12 text-ink-2">
                            {a.writes_enabled
                                ? t("p6.ads.writesOn")
                                : t("p6.ads.writesOff")}
                        </p>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Campaigns({ data }: { data: AdsData }) {
    const { t } = useI18n();
    const ceilingOf = (c: Campaign) =>
        data.budgets.find((b) => b.campaign_id === c.id) ??
        data.budgets.find(
            (b) =>
                b.campaign_id === null && b.ad_account_id === c.ad_account_id,
        );
    return (
        <section
            aria-labelledby="ads-campaigns-h"
            className="flex flex-col gap-3"
            data-testid="ads-campaigns"
        >
            <h2
                id="ads-campaigns-h"
                className="text-16 font-semibold text-ink-1"
            >
                {t("p6.ads.campaigns")}
            </h2>
            {data.campaigns.length === 0 ? (
                <p className="text-13 text-ink-3">{t("p6.ads.noCampaigns")}</p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {data.campaigns.map((c) => {
                        const ceiling = ceilingOf(c);
                        return (
                            <li
                                key={c.id}
                                className="flex flex-col gap-1.5 rounded-card border border-line bg-surface p-4"
                                data-testid="ads-campaign"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="text-14 font-semibold text-ink-1">
                                        <bdi>{c.name}</bdi>
                                    </h3>
                                    <SourceBadge source={c.source} />
                                </div>
                                <p className="text-13 text-ink-2">
                                    <bdi>{c.status}</bdi> ·{" "}
                                    {t("p6.ads.budget", {
                                        amount: c.daily_budget,
                                    })}
                                </p>
                                <p className="text-12 text-ink-3">
                                    {ceiling
                                        ? t("p6.ads.ceiling", {
                                              amount: ceiling.ceiling_amount,
                                              currency: ceiling.currency,
                                          })
                                        : t("p6.ads.noCeiling")}
                                </p>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

function Anomalies({ data }: { data: AdsData }) {
    const { t } = useI18n();
    return (
        <section
            aria-labelledby="ads-anomalies-h"
            className="flex flex-col gap-2"
            data-testid="ads-anomalies"
        >
            <h2
                id="ads-anomalies-h"
                className="text-16 font-semibold text-ink-1"
            >
                {t("p6.ads.anomalies")}
            </h2>
            {data.anomalies.length === 0 ? (
                <p className="text-13 text-ink-3">{t("p6.ads.noAnomalies")}</p>
            ) : (
                <ul className="flex flex-col gap-1 text-13 text-ink-2">
                    {data.anomalies.map((a, i) => (
                        <li key={i} dir="ltr" className="text-start">
                            {Object.entries(a)
                                .map(
                                    ([k, v]) =>
                                        `${k}: ${typeof v === "string" || typeof v === "number" || typeof v === "boolean" ? String(v) : JSON.stringify(v)}`,
                                )
                                .join(" · ")}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function Changes({
    data,
    clientId,
    canDecide,
    onDone,
}: {
    data: AdsData;
    clientId: string;
    canDecide: boolean;
    onDone: (message: string | undefined) => void;
}) {
    const { t } = useI18n();
    return (
        <section
            aria-labelledby="ads-changes-h"
            className="flex flex-col gap-3"
            data-testid="ads-changes"
        >
            <h2 id="ads-changes-h" className="text-16 font-semibold text-ink-1">
                {t("p6.ads.changes")}
            </h2>
            {data.changes.length === 0 ? (
                <p className="text-13 text-ink-3">{t("p6.ads.noChanges")}</p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {data.changes.map((c) => (
                        <ChangeItem
                            key={c.id}
                            c={c}
                            data={data}
                            clientId={clientId}
                            canDecide={canDecide}
                            onDone={onDone}
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}

function ChangeItem({
    c,
    data,
    clientId,
    canDecide,
    onDone,
}: {
    c: AdChangeRow;
    data: AdsData;
    clientId: string;
    canDecide: boolean;
    onDone: (message: string | undefined) => void;
}) {
    const { t, tMaybe } = useI18n();
    const campaign =
        data.campaigns.find((x) => x.id === c.campaign_id)?.name ??
        c.campaign_id;
    const kind = tMaybe(`p6.ads.kind.${c.kind}`, c.kind);
    const vars = { kind, campaign };
    const from = c.proposed["from_daily_budget"];
    const to = c.proposed["to_daily_budget"];

    return (
        <li
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="ad-change"
            data-status={c.status}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-14 font-semibold text-ink-1">
                    {kind} · <bdi>{campaign}</bdi>
                </h3>
                <span
                    className="text-13 font-medium text-ink-1"
                    data-testid="ad-change-status"
                >
                    {tMaybe(`p6.ads.status.${adStatusKey(c)}`, c.status)}
                </span>
            </div>
            {typeof from === "string" && typeof to === "string" && (
                <p className="text-13 text-ink-2">
                    {t("p6.ads.change.budget", { from, to })}
                </p>
            )}
            {c.reason && (
                <p className="bidi-plain text-13 text-ink-2">
                    {t("p6.ads.reason", { reason: c.reason })}
                </p>
            )}
            {c.status === "test_recorded" && <ModeBadge mode="test" />}
            {c.last_error && (
                <p className="bidi-plain text-12 text-danger">{c.last_error}</p>
            )}
            {c.status === "proposed" && c.approval_id && (
                <ApprovalButtons
                    approvalId={c.approval_id}
                    canDecide={canDecide}
                    approve={{
                        title: t("p6.ads.approve.title"),
                        body: t("p6.ads.approve.body", vars),
                    }}
                    reject={{
                        title: t("p6.ads.reject.title"),
                        body: t("p6.ads.reject.body", vars),
                    }}
                    onDone={onDone}
                    testId={`ad-${c.id}`}
                />
            )}
            {c.status === "approved" && canDecide && (
                <ConfirmAction
                    label={t("p6.ads.apply")}
                    title={t("p6.ads.apply.title")}
                    body={t("p6.ads.apply.body", vars)}
                    testId={`ad-${c.id}-apply`}
                    run={async (key) => {
                        const { change } = await applyAdChange(
                            clientId,
                            c.id,
                            key,
                        );
                        return change.status === "test_recorded"
                            ? t("p6.ads.result.test_recorded")
                            : change.status === "applied"
                              ? t("p6.ads.result.applied")
                              : t("p6.ads.result.other", {
                                    status: change.status,
                                });
                    }}
                    onDone={onDone}
                />
            )}
        </li>
    );
}
