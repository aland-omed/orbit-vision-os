import { useCallback, useState } from "react";
import {
    fetchPortalPacks,
    type ReviewItem,
    type ReviewPack,
} from "../api/portal";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";
import { ReviewItemCard } from "../ui/review/ReviewItemCard";
import { useLoad } from "./templateStudioShared";

/**
 * Client review (p4.client_approvals): the review packs sent to the signed-in client viewer's own client, with a
 * decision for each item. Laravel scopes every row to that client; this page adds nothing to what the API returns.
 */
export function ClientReview() {
    const { t } = useI18n();
    const { user, can } = useAuth();
    const viewer = user?.role === "client_viewer" && can("approve-creative");
    const [reload, setReload] = useState(0);
    const list = useLoad(
        viewer ? fetchPortalPacks : null,
        viewer ? "packs" : "off",
        reload,
    );
    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid="module-review"
        >
            <div className="mx-auto flex max-w-3xl flex-col gap-6 px-8 py-10">
                <header>
                    <h1 className="text-32 font-semibold text-ink-1">
                        {t("page.review")}
                    </h1>
                    <p className="mt-2 text-13 text-ink-2">
                        {t("page.review.about")}
                    </p>
                </header>
                {!viewer ? (
                    <EmptyState icon="lock" title={t("review.staff")}>
                        {t("review.staff.why")}
                    </EmptyState>
                ) : list.error ? (
                    <EmptyState
                        icon="system"
                        title={t("review.loadFailed")}
                        tone="danger"
                    >
                        <p className="bidi-plain">{list.error}</p>
                    </EmptyState>
                ) : !list.data ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : list.data.length === 0 ? (
                    <EmptyState icon="dot" title={t("review.empty")}>
                        {t("review.empty.why")}
                    </EmptyState>
                ) : (
                    <Packs
                        packs={list.data}
                        onChanged={() => setReload((n) => n + 1)}
                    />
                )}
            </div>
        </main>
    );
}

function Packs({
    packs,
    onChanged,
}: {
    packs: ReviewPack[];
    onChanged: () => void;
}) {
    const { t } = useI18n();
    // A decided item replaces its row at once; the pack's own status (and its other items) come from the next read.
    const [decided, setDecided] = useState<Record<string, ReviewItem>>({});
    const onDecided = useCallback(
        (item: ReviewItem) => {
            setDecided((d) => ({ ...d, [item.id]: item }));
            onChanged();
        },
        [onChanged],
    );
    return (
        <div className="flex flex-col gap-6" data-testid="review-packs">
            {packs.map((p) => (
                <section
                    key={p.id}
                    aria-labelledby={`pack-${p.id}`}
                    className="flex flex-col gap-3"
                    data-testid="review-pack"
                    data-status={p.status}
                >
                    <div className="flex flex-wrap items-center gap-3">
                        <h2
                            id={`pack-${p.id}`}
                            className="bidi-plain text-20 font-semibold text-ink-1"
                            dir="auto"
                        >
                            {p.title}
                        </h2>
                        <span className="rounded-chip border border-line bg-raised px-2 py-0.5 text-12 text-ink-2">
                            {t(`review.pack.${p.status}` as MessageKey)}
                        </span>
                    </div>
                    <ul className="flex flex-col gap-3">
                        {p.items.map((i) => (
                            <ReviewItemCard
                                key={i.id}
                                item={decided[i.id] ?? i}
                                open={p.status === "sent"}
                                onDecided={onDecided}
                            />
                        ))}
                    </ul>
                </section>
            ))}
        </div>
    );
}
