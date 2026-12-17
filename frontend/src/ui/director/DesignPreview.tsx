import { type KeyboardEvent, useId, useRef, useState } from "react";
import type { DesignPreview } from "../../api/director";
import { studioImageUrl } from "../../api/graphics";
import { useI18n } from "../../i18n/i18n";
import type { MessageKey } from "../../i18n/en";

/** QA status of one slide, written from the stored check rows (never from a model). */
export function QaBadge({ qa }: { qa: { status: "pass" | "fail" | "not_run"; failed: readonly string[] } }) {
    const { t, tMaybe } = useI18n();
    const tone = qa.status === "fail" ? "text-danger" : qa.status === "pass" ? "text-ink-1" : "text-ink-3";
    return (
        <p className={`text-12 ${tone}`} data-testid="design-qa" data-status={qa.status}>
            {t(`design.qa.${qa.status}` as MessageKey)}
            {qa.failed.length > 0 && <>: {qa.failed.map((k) => tMaybe(`qa.check.${k}`, k)).join(", ")}</>}
        </p>
    );
}

/**
 * The design preview of a graphic approval (p3.studio_ui): size tabs over the stored compositions, one thumbnail per
 * locale, and the QA status of each slide. Images come from the authorised Studio image route.
 */
export function DesignPreviewView({ design }: { design: DesignPreview }) {
    const { t, formatNumber } = useI18n();
    const id = useId();
    const sizes = [...new Set(design.slides.flatMap((s) => s.sizes.map((z) => z.size)))];
    const [picked, setPicked] = useState<string | null>(null);
    const size = picked && sizes.includes(picked) ? picked : (sizes[0] ?? null);
    const refs = useRef<Record<string, HTMLButtonElement | null>>({});

    const onKey = (e: KeyboardEvent, index: number) => {
        const step = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
        if (step === 0) return;
        e.preventDefault();
        const rtl = document.documentElement.dir === "rtl";
        const next = sizes[(index + (rtl ? -step : step) + sizes.length) % sizes.length];
        if (next === undefined) return;
        setPicked(next);
        refs.current[next]?.focus();
    };

    return (
        <section className="mt-3 border-t border-line pt-2" aria-label={t("design.preview")} data-testid="approval-design">
            <h5 className="mb-1.5 text-12 font-medium text-ink-3">
                {t("design.preview")} · <bdi className="bidi-plain">{design.title}</bdi> · {t("design.version", { version: formatNumber(design.version) })}
            </h5>
            {design.caption && (
                <p className="bidi-plain mb-2 text-13 text-ink-2" dir="auto">
                    <bdi>{design.caption}</bdi>
                </p>
            )}
            {sizes.length === 0 ? (
                <p className="text-13 text-ink-2" data-testid="design-empty">
                    {t("design.noSizes")}
                </p>
            ) : (
                <>
                    <div role="tablist" aria-label={t("design.sizes")} className="mb-2 flex flex-wrap gap-1.5">
                        {sizes.map((z, i) => (
                            <button
                                key={z}
                                ref={(el) => {
                                    refs.current[z] = el;
                                }}
                                id={`${id}-tab-${z}`}
                                role="tab"
                                type="button"
                                aria-selected={size === z}
                                aria-controls={`${id}-panel`}
                                tabIndex={size === z ? 0 : -1}
                                onClick={() => setPicked(z)}
                                onKeyDown={(e) => onKey(e, i)}
                                className={`rounded-chip border px-2 py-1 text-12 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent ${size === z ? "border-accent" : "border-line-strong"}`}
                                data-testid="design-size-tab"
                            >
                                <bdi className="tabular-nums">{z}</bdi>
                            </button>
                        ))}
                    </div>
                    <div id={`${id}-panel`} role="tabpanel" aria-labelledby={size ? `${id}-tab-${size}` : undefined} className="flex flex-col gap-3">
                        {design.slides.map((slide, n) => {
                            const shown = slide.sizes.filter((z) => z.size === size);
                            return (
                                <div key={slide.artifact_id} data-testid="design-slide">
                                    <p className="mb-1 text-12 text-ink-2">
                                        {design.kind === "carousel" && <>{t("design.slide", { n: formatNumber(n + 1) })} · </>}
                                        <bdi className="bidi-plain">{slide.title}</bdi>
                                    </p>
                                    {shown.length === 0 ? (
                                        <p className="text-12 text-ink-3" data-testid="design-size-missing">
                                            {t("design.sizeMissing", { size: size ?? "" })}
                                        </p>
                                    ) : (
                                        <ul className="m-0 flex list-none flex-wrap gap-3 p-0">
                                            {shown.map((z) => (
                                                <li key={`${z.locale}-${z.asset_id}`} className="flex flex-col gap-1">
                                                    <img
                                                        src={studioImageUrl(z.asset_id)}
                                                        alt={t("design.alt", { title: slide.title, locale: t(`design.locale.${z.locale}` as MessageKey), size: z.size })}
                                                        width={z.width_px}
                                                        height={z.height_px}
                                                        loading="lazy"
                                                        className="max-h-44 w-auto max-w-full rounded-chip border border-line bg-raised object-contain"
                                                        style={{ aspectRatio: `${z.width_px} / ${z.height_px}` }}
                                                        data-testid="design-thumb"
                                                    />
                                                    <span className="text-12 text-ink-3">{t(`design.locale.${z.locale}` as MessageKey)}</span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <QaBadge qa={slide.qa} />
                                </div>
                            );
                        })}
                    </div>
                </>
            )}
        </section>
    );
}
