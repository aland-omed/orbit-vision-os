import { useCallback, useState, type ReactNode } from "react";
import { ApiError } from "../../api/http";
import {
    type AssignmentStatus,
    type Footage,
    thumbnailUrl,
} from "../../api/production";
import { useI18n } from "../../i18n/i18n";
import type { MessageKey } from "../../i18n/en";
import { Icon, type IconName } from "../Icon";

export const buttonCls =
    "w-fit rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-12 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent aria-disabled:opacity-60";
export const primaryCls =
    "w-fit rounded-chip border border-accent bg-raised px-3 py-1.5 text-12 font-medium text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent aria-disabled:opacity-60";
export const fieldCls =
    "rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent";

const STATUS_ICON: Record<AssignmentStatus, IconName> = {
    assigned: "dot",
    accepted: "check",
    date_proposed: "history",
    blocked: "pause",
    in_progress: "play",
    submitted: "outputs",
    done: "check",
    cancelled: "close",
};

/** Status as an icon and its name, never colour alone. */
export function StatusChip({ status, testId = "assignment-status" }: { status: AssignmentStatus; testId?: string }) {
    const { t } = useI18n();
    return (
        <span
            className="inline-flex items-center gap-1.5 rounded-chip border border-line bg-raised px-2 py-0.5 text-12 text-ink-2"
            data-testid={testId}
            data-status={status}
        >
            <Icon name={STATUS_ICON[status]} size={12} aria-hidden="true" />
            {t(`prod.status.${status}` as MessageKey)}
        </span>
    );
}

/** Runs one write at a time: busy flag, the server's own refusal message, and a reload when it succeeds. */
export function useAction(onDone: () => void) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const run = useCallback(
        async (work: () => Promise<unknown>): Promise<boolean> => {
            setBusy(true);
            setError(null);
            try {
                await work();
                onDone();
                return true;
            } catch (err) {
                setError(err instanceof ApiError ? err.message : String(err));
                return false;
            } finally {
                setBusy(false);
            }
        },
        [onDone],
    );
    return { busy, error, run, clearError: () => setError(null) };
}

export function ErrorLine({ error }: { error: string | null }) {
    if (!error) return null;
    return (
        <p
            role="alert"
            className="bidi-plain text-13 text-danger"
            data-testid="action-error"
        >
            {error}
        </p>
    );
}

export function Section({
    id,
    title,
    children,
}: {
    id: string;
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className="flex flex-col gap-3 rounded-card border border-line bg-surface p-4"
        >
            <h3 id={id} className="text-14 font-medium text-ink-1">
                {title}
            </h3>
            {children}
        </section>
    );
}

export function Fact({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-0.5">
            <dt className="text-12 text-ink-3">{label}</dt>
            <dd className="text-13 text-ink-1">
                <bdi>{children}</bdi>
            </dd>
        </div>
    );
}

export const seconds = (ms: number) => Math.round(ms / 100) / 10;

/** Footage with only what ingestion measured: duration, size in pixels, codec. Anything missing is said to be unknown. */
export function FootageCard({
    footage,
    assignmentId,
}: {
    footage: Footage;
    assignmentId: string;
}) {
    const { t, formatNumber } = useI18n();
    const video = footage.metadata.video;
    return (
        <li
            className="flex gap-3 rounded-control border border-line bg-raised p-3"
            data-testid="footage-item"
            data-status={footage.status}
        >
            {footage.has_thumbnail ? (
                <img
                    src={thumbnailUrl(assignmentId, footage.id)}
                    alt=""
                    width={96}
                    height={54}
                    className="h-14 w-24 shrink-0 rounded-chip object-cover"
                />
            ) : (
                <span className="grid h-14 w-24 shrink-0 place-items-center rounded-chip border border-line text-12 text-ink-3">
                    {t("prod.footage.noThumb")}
                </span>
            )}
            <div className="flex min-w-0 flex-col gap-1">
                <p
                    className="bidi-plain truncate text-13 font-medium text-ink-1"
                    dir="auto"
                >
                    {footage.original_name}
                </p>
                <p className="text-12 text-ink-2" data-testid="footage-meta">
                    {footage.status === "ingested"
                        ? [
                              footage.duration_ms !== null
                                  ? t("prod.footage.duration", {
                                        seconds: formatNumber(
                                            seconds(footage.duration_ms),
                                        ),
                                    })
                                  : t("prod.footage.durationUnknown"),
                              video?.width && video.height
                                  ? `${formatNumber(video.width)}×${formatNumber(video.height)}`
                                  : t("prod.footage.sizeUnknown"),
                              video?.codec ?? null,
                          ]
                              .filter(Boolean)
                              .join(" · ")
                        : t(
                              `prod.footage.status.${footage.status}` as MessageKey,
                              { error: footage.ingest_error ?? "" },
                          )}
                </p>
                {footage.scene_tags.length > 0 && (
                    <ul
                        className="flex flex-wrap gap-1.5"
                        aria-label={t("prod.footage.tags")}
                    >
                        {footage.scene_tags.map((tag, i) => (
                            <li
                                key={i}
                                className="bidi-plain rounded-chip border border-line px-1.5 py-0.5 text-12 text-ink-2"
                            >
                                {tag.label}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </li>
    );
}

/** Flattens a brand-kit value into readable lines; the shape is the kit's own, so nothing is assumed about it. */
export function describeValue(value: unknown, prefix = ""): string[] {
    if (value === null || value === undefined || value === "") return [];
    if (
        typeof value === "string" ||
        typeof value === "number" ||
        typeof value === "boolean"
    )
        return [prefix ? `${prefix}: ${String(value)}` : String(value)];
    if (Array.isArray(value))
        return value.flatMap((v, i) =>
            describeValue(v, prefix ? `${prefix} ${i + 1}` : ""),
        );
    if (typeof value === "object")
        return Object.entries(value as Record<string, unknown>).flatMap(
            ([k, v]) => describeValue(v, prefix ? `${prefix} ${k}` : k),
        );
    return [];
}
