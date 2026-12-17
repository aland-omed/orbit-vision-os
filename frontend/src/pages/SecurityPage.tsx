import { Link } from "react-router";
import { useI18n } from "../i18n/i18n";
import { useCountersContext } from "../state/counters";
import { PageFrame, Section } from "../ui/intel";

/**
 * Security (p8.security): the controls the app has — the emergency stop and where credentials,
 * budgets and the audit trail live. The audit reports themselves are evidence files, not app data,
 * and the page says so instead of drawing them.
 */
export function SecurityPage() {
    const { t } = useI18n();
    const counters = useCountersContext();
    const paused = counters?.counters?.aiPaused ?? null;
    return (
        <PageFrame
            testId="module-security"
            title={t("page.security")}
            about={t("page.security.about")}
            permission="view-office"
        >
            <Section title={t("security.stop.title")} testId="security-stop">
                <p
                    className="text-13 text-ink-1"
                    data-paused={paused === null ? "unknown" : String(paused)}
                >
                    {paused === null
                        ? t("security.stop.unknown")
                        : paused
                          ? t("security.stop.paused")
                          : t("security.stop.running")}
                </p>
                <p className="text-13 text-ink-2">{t("security.stop.how")}</p>
            </Section>
            <Section title={t("security.where.title")}>
                <ul className="flex flex-col gap-2 text-13 text-ink-2">
                    <li>
                        <Link
                            to="/integrations"
                            className="text-ink-1 underline underline-offset-2"
                        >
                            {t("page.integrations")}
                        </Link>{" "}
                        — {t("security.where.integrations")}
                    </li>
                    <li>
                        <Link
                            to="/costs"
                            className="text-ink-1 underline underline-offset-2"
                        >
                            {t("page.costs")}
                        </Link>{" "}
                        — {t("security.where.costs")}
                    </li>
                    <li>
                        <Link
                            to="/history"
                            className="text-ink-1 underline underline-offset-2"
                        >
                            {t("page.history")}
                        </Link>{" "}
                        — {t("security.where.history")}
                    </li>
                </ul>
            </Section>
            <Section title={t("security.audits.title")}>
                <p className="text-13 text-ink-2">
                    {t("security.audits.body")}
                </p>
            </Section>
        </PageFrame>
    );
}
