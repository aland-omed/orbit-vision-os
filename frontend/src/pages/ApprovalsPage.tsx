import { useI18n } from "../i18n/i18n";
import { pendingApprovals } from "../state/approvals";
import { useClients } from "../state/clients";
import { useEventsOptional } from "../state/EventsProvider";
import { ApprovalCardView } from "../ui/director/ApprovalCard";
import { PageFrame } from "../ui/intel";
import { EmptyState } from "../ui/primitives";
import { subjectFromPending } from "../ui/shell/DirectorPane";

/** Approvals (p1.approval): every approval waiting for a decision, from the office snapshot and approval events. */
export function ApprovalsPage() {
    const { t } = useI18n();
    const events = useEventsOptional();
    const { nameOf } = useClients();
    const list = events ? pendingApprovals(events.state) : [];
    return (
        <PageFrame
            testId="module-approvals"
            title={t("page.approvals")}
            about={t("page.approvals.about")}
            permission="view-office"
        >
            {list.length === 0 ? (
                <EmptyState icon="work" title={t("approvalsPage.empty")}>
                    {t("approvalsPage.emptyBody")}
                </EmptyState>
            ) : (
                <ul
                    className="flex flex-col gap-4"
                    data-testid="approvals-list"
                    data-count={list.length}
                >
                    {list.map((a) => (
                        <li key={a.id} data-approval-id={a.id}>
                            <ApprovalCardView
                                subject={subjectFromPending(
                                    a,
                                    nameOf(a.client_id),
                                )}
                            />
                        </li>
                    ))}
                </ul>
            )}
        </PageFrame>
    );
}
