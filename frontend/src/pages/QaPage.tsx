import { useI18n } from "../i18n/i18n";
import { PageFrame } from "../ui/intel";
import { QaStudio } from "./QaStudio";

/** QA (p3.qa): the same check results, findings and revision history the Creative page shows, on their own page. */
export function QaPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-qa"
            title={t("page.qa")}
            about={t("page.qa.about")}
            permission="view-office"
        >
            <QaStudio />
        </PageFrame>
    );
}
