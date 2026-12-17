import { fetchResearchTasks } from "../api/research";
import { useI18n } from "../i18n/i18n";
import { LoadError, Loading, PageFrame, useLoad } from "../ui/intel";
import { EmptyState } from "../ui/primitives";

/** Research (p7.radar): the structured research tasks per sector, as stored. */
export function ResearchPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-research"
            title={t("page.research")}
            about={t("page.research.about")}
            permission="control-ai"
        >
            <ResearchBody />
        </PageFrame>
    );
}

function ResearchBody() {
    const { t, formatDateTime } = useI18n();
    const list = useLoad(fetchResearchTasks, "research-tasks");
    if (list.error !== null) return <LoadError message={list.error} />;
    if (list.data === null) return <Loading />;
    if (list.data.length === 0)
        return (
            <EmptyState icon="clients" title={t("research.empty")}>
                {t("research.emptyBody")}
            </EmptyState>
        );
    return (
        <ul className="flex flex-col gap-3" data-testid="research-tasks">
            {list.data.map((task) => (
                <li
                    key={task.id}
                    className="rounded-card border border-line bg-surface p-4"
                    data-testid="research-task"
                >
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2
                            className="text-14 font-semibold text-ink-1"
                            dir="auto"
                        >
                            {task.title}
                        </h2>
                        <span className="rounded-chip border border-line px-2 py-0.5 text-12 text-ink-2">
                            {t(`research.status.${task.status}`)}
                        </span>
                    </div>
                    <p className="mt-1 text-12 text-ink-3">
                        {t("research.meta", {
                            sector: task.sector,
                            due: formatDateTime(task.due_at),
                        })}
                    </p>
                    <p
                        className="mt-2 text-13 whitespace-pre-wrap text-ink-2"
                        dir="auto"
                    >
                        {task.instructions}
                    </p>
                </li>
            ))}
        </ul>
    );
}
