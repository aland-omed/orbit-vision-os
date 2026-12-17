import { Link } from "react-router";
import { fetchCapacity } from "../api/production";
import { useI18n } from "../i18n/i18n";
import { LoadError, Loading, PageFrame, Section, useLoad } from "../ui/intel";
import { EmptyState } from "../ui/primitives";

/** Today as YYYY-MM-DD in the browser's calendar; the API turns it into the Monday of that week. */
const today = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};

/** Production (p4.producer): this week's capacity per videographer and editor, the numbers the Producer assigns against. */
export function ProducerPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-production"
            title={t("page.production")}
            about={t("page.production.about")}
            permission="view-office"
        >
            <CapacityBody />
            <p className="text-13 text-ink-2">
                {t("producer.assignmentsAt")}{" "}
                <Link
                    to="/videographer"
                    className="text-ink-1 underline underline-offset-2"
                >
                    {t("page.videographer")}
                </Link>
                {" · "}
                <Link
                    to="/editor"
                    className="text-ink-1 underline underline-offset-2"
                >
                    {t("page.editor")}
                </Link>
            </p>
        </PageFrame>
    );
}

function CapacityBody() {
    const { t } = useI18n();
    const week = today();
    const cap = useLoad(() => fetchCapacity(week), week);
    if (cap.error !== null) return <LoadError message={cap.error} />;
    if (cap.data === null) return <Loading />;
    return (
        <Section
            title={t("producer.week", { week: cap.data.week_start })}
            testId="producer-capacity"
        >
            {cap.data.people.length === 0 ? (
                <EmptyState icon="clients" title={t("producer.noPeople")}>
                    {t("producer.noPeopleBody")}
                </EmptyState>
            ) : (
                <table className="w-full text-start text-13">
                    <thead className="text-12 text-ink-3">
                        <tr>
                            <th className="py-2 text-start font-normal">
                                {t("producer.person")}
                            </th>
                            <th className="py-2 text-start font-normal">
                                {t("producer.available")}
                            </th>
                            <th className="py-2 text-start font-normal">
                                {t("producer.booked")}
                            </th>
                            <th className="py-2 text-start font-normal">
                                {t("producer.free")}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {cap.data.people.map((p) => (
                            <tr
                                key={p.user_id}
                                className="border-t border-line"
                                data-testid="producer-person"
                            >
                                <td className="py-2 text-ink-1">
                                    {p.name}{" "}
                                    <span className="text-12 text-ink-3">
                                        {t(
                                            `producer.role.${p.role === "editor" ? "editor" : "videographer"}`,
                                        )}
                                    </span>
                                </td>
                                <td className="py-2 text-ink-2">
                                    {t("producer.hours", {
                                        hours: p.available_hours,
                                    })}
                                </td>
                                <td className="py-2 text-ink-2">
                                    {t("producer.hours", {
                                        hours: p.booked_hours,
                                    })}
                                </td>
                                <td className="py-2 text-ink-1">
                                    {t("producer.hours", {
                                        hours: p.free_hours,
                                    })}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </Section>
    );
}
