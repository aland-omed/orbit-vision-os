import {
    createContext,
    type ReactNode,
    useContext,
    useId,
    useState,
} from "react";
import type {
    CountCounter,
    SpendCounter,
    UnavailableCounter,
} from "../../api/schemas";
import type { MessageKey } from "../../i18n/en";
import { en } from "../../i18n/en";
import { useI18n } from "../../i18n/i18n";
import type { CountersState, Parsed } from "../../state/counters";
import { Icon } from "../Icon";
import { PopoverPanel, usePopover } from "../Popover";

type CounterKey =
    "approvals_waiting" | "runs_active" | "ai_spend" | "production_load";

/**
 * Where a counter is drawn: the top-bar strip (1024 px and up; explanations are tooltips) or the
 * narrow layout's list (explanations are visible text, so nothing in it needs a hover or focus).
 */
type Layout = "strip" | "list";
const LayoutContext = createContext<Layout>("strip");

/** Test ids in the list get a `-row` suffix, so the strip's ids stay unique on the page. */
function useRowTestId(testId: string): string {
    return useContext(LayoutContext) === "list" ? `${testId}-row` : testId;
}

/**
 * One top-bar counter. Focusable when it has an explanation, so the explanation (unavailable
 * reason, budget detail) is reachable from the keyboard as well as on hover; it is the element's
 * accessible description. Escape hides it until the pointer or focus leaves.
 */
function CounterCell({
    label,
    value,
    detail,
    testId,
    muted = false,
    meter,
}: {
    label: string;
    value: ReactNode;
    detail?: ReactNode;
    testId: string;
    muted?: boolean;
    meter?: ReactNode;
}) {
    const tipId = useId();
    const [dismissed, setDismissed] = useState(false);
    const layout = useContext(LayoutContext);
    const rowTestId = useRowTestId(testId);
    if (layout === "list")
        return (
            <li
                className="relative flex flex-col gap-1 border-b border-line px-3 py-2.5 last:border-b-0"
                data-testid={rowTestId}
            >
                <span className="flex items-baseline justify-between gap-3">
                    <span className="min-w-0 text-13 text-ink-2">{label}</span>
                    <span
                        className={`shrink-0 text-14 font-semibold tabular-nums ${muted ? "font-normal text-ink-3" : "text-ink-1"}`}
                    >
                        {value}
                    </span>
                </span>
                {detail && (
                    <span className="block text-12 text-ink-3">{detail}</span>
                )}
                {meter}
            </li>
        );
    return (
        <div
            className="group relative flex h-10 min-w-0 shrink-0 flex-col justify-center rounded-chip px-3 outline-none transition-colors duration-(--dur-micro) ease-orbit hover:bg-raised focus-visible:bg-raised focus-visible:outline-2 focus-visible:outline-accent"
            tabIndex={detail ? 0 : undefined}
            aria-describedby={detail ? tipId : undefined}
            data-testid={testId}
            onKeyDown={(e) => {
                if (e.key === "Escape") setDismissed(true);
            }}
            onBlur={() => setDismissed(false)}
            onMouseLeave={() => setDismissed(false)}
        >
            <span className="truncate text-12 leading-none text-ink-3">
                {label}
            </span>
            <span
                className={`mt-1 truncate text-14 leading-none font-semibold tabular-nums ${muted ? "font-normal text-ink-3" : "text-ink-1"}`}
            >
                {value}
            </span>
            {meter}
            {detail && (
                <span
                    id={tipId}
                    role="tooltip"
                    data-dismissed={dismissed || undefined}
                    className="pointer-events-none invisible absolute top-full z-50 mt-2 w-72 rounded-card border border-line-strong bg-raised p-3 text-12 text-ink-2 opacity-0 shadow-low transition-opacity duration-(--dur-micro) ease-orbit group-hover:visible group-hover:opacity-100 group-focus-visible:visible group-focus-visible:opacity-100 data-dismissed:invisible! data-dismissed:opacity-0!"
                    style={{ insetInlineStart: 0 }}
                >
                    {detail}
                </span>
            )}
        </div>
    );
}

/**
 * "Not available yet" on desktop; a short visible "Not yet" in the strip below 1100 px, never a
 * number. The narrow list always has room for the full words.
 */
function NotAvailable() {
    const { t } = useI18n();
    if (useContext(LayoutContext) === "list")
        return (
            <span className="inline-flex items-center gap-1.5 text-12">
                <span
                    className="size-1.5 rounded-full border border-ink-3"
                    aria-hidden="true"
                />
                {t("counter.notAvailable")}
            </span>
        );
    return (
        <span className="inline-flex items-center gap-1.5 text-12">
            <span
                className="size-1.5 rounded-full border border-ink-3"
                aria-hidden="true"
            />
            <span className="max-[1099px]:hidden">
                {t("counter.notAvailable")}
            </span>
            <span className="hidden max-[1099px]:inline">
                {t("counter.notYet")}
            </span>
        </span>
    );
}

function Unavailable({
    label,
    counter,
    counterKey,
    testId,
}: {
    label: string;
    counter: UnavailableCounter;
    counterKey: CounterKey;
    testId: string;
}) {
    const { t, tRich } = useI18n();
    // The API's reason is English; a counter we know gets the reason in the reader's language.
    const reasonKey = `counter.reason.${counterKey}`;
    const reason =
        reasonKey in en ? t(reasonKey as MessageKey) : counter.reason;
    return (
        <CounterCell
            label={label}
            testId={testId}
            muted
            value={<NotAvailable />}
            detail={
                <>
                    <span className="block text-ink-1">{reason}</span>
                    {counter.delivered_by !== null && (
                        <span className="mt-1 block">
                            {tRich("counter.arrivesWith", {
                                step: (
                                    <bdi>
                                        <code
                                            className="mx-0.5 rounded-chip bg-canvas px-1 py-px text-12 text-ink-1"
                                            dir="ltr"
                                        >
                                            {counter.delivered_by}
                                        </code>
                                    </bdi>
                                ),
                            })}
                        </span>
                    )}
                </>
            }
        />
    );
}

function Unreadable({ label, testId }: { label: string; testId: string }) {
    const { t } = useI18n();
    return (
        <CounterCell
            label={label}
            testId={testId}
            muted
            value={<NotAvailable />}
            detail={t("counter.unreadable")}
        />
    );
}

function CountCell({
    label,
    parsed,
    counterKey,
    testId,
    signalWhenPositive = false,
}: {
    label: string;
    parsed: Parsed<CountCounter>;
    counterKey: CounterKey;
    testId: string;
    signalWhenPositive?: boolean;
}) {
    const { formatNumber } = useI18n();
    if (!parsed.ok) return <Unreadable label={label} testId={testId} />;
    const c = parsed.value;
    if (!c.available)
        return (
            <Unavailable
                label={label}
                counter={c}
                counterKey={counterKey}
                testId={testId}
            />
        );
    return (
        <CounterCell
            label={label}
            testId={testId}
            value={
                <bdi
                    className={
                        signalWhenPositive && c.value > 0
                            ? "text-signal"
                            : undefined
                    }
                >
                    {formatNumber(c.value)}
                </bdi>
            }
        />
    );
}

function SpendCell({
    label,
    parsed,
    testId,
}: {
    label: string;
    parsed: Parsed<SpendCounter>;
    testId: string;
}) {
    const { t, formatUsd } = useI18n();
    const layout = useContext(LayoutContext);
    if (!parsed.ok) return <Unreadable label={label} testId={testId} />;
    const c = parsed.value;
    if (!c.available)
        return (
            <Unavailable
                label={label}
                counter={c}
                counterKey="ai_spend"
                testId={testId}
            />
        );
    const month = Number(c.month_usd);
    const budget = Number(c.month_budget_usd);
    const ratio = budget > 0 ? Math.min(1, month / budget) : 0;
    // Amber from 80 % of the monthly budget, red at or over it: colour carries meaning only.
    const tone =
        budget > 0 && month >= budget
            ? "var(--danger)"
            : ratio >= 0.8
              ? "var(--signal)"
              : "var(--text-3)";
    return (
        <CounterCell
            label={label}
            testId={testId}
            value={
                <span className="inline-flex items-baseline gap-1.5">
                    {layout === "list" && (
                        <span
                            className="rounded-chip border border-dashed border-line-strong px-1.5 text-12 font-normal text-ink-2"
                            data-testid="spend-estimate"
                        >
                            {t("common.estimate")}
                        </span>
                    )}
                    <span aria-hidden="true" className="text-ink-3">
                        ≈
                    </span>
                    {layout === "strip" && (
                        <span className="sr-only">{t("common.estimate")}</span>
                    )}
                    <bdi>{formatUsd(c.today_usd)}</bdi>
                    {layout === "strip" && (
                        <span className="hidden text-12 font-normal text-ink-3 xl:inline">
                            {t("counter.spendOfBudget", {
                                month: formatUsd(c.month_usd),
                                budget: formatUsd(c.month_budget_usd),
                            })}
                        </span>
                    )}
                </span>
            }
            meter={
                <span
                    className="absolute inset-x-3 bottom-0.5 h-px bg-line"
                    aria-hidden="true"
                >
                    <span
                        className="block h-px"
                        style={{
                            inlineSize: `${ratio * 100}%`,
                            background: tone,
                        }}
                    />
                </span>
            }
            detail={t("counter.spendDetail", {
                today: formatUsd(c.today_usd),
                month: formatUsd(c.month_usd),
                budget: formatUsd(c.month_budget_usd),
            })}
        />
    );
}

function StaleMark({
    readAt,
    error,
}: {
    readAt: Date | null;
    error: string | null;
}) {
    const { t, formatTime } = useI18n();
    return (
        <CounterCell
            label={t("counter.stale")}
            testId="counters-stale"
            muted
            value={
                <span
                    className="inline-block size-1.5 rounded-full bg-signal"
                    aria-hidden="true"
                />
            }
            detail={
                <span className="block">
                    {t("counter.staleDetail", {
                        time: readAt ? formatTime(readAt.toISOString()) : "–",
                    })}
                    {error && (
                        <bdi className="mt-1 block text-ink-1">{error}</bdi>
                    )}
                </span>
            }
        />
    );
}

type StripState = Pick<
    CountersState,
    "counters" | "error" | "stale" | "readAt"
>;

function Divider() {
    return useContext(LayoutContext) === "strip" ? (
        <span className="h-6 w-px shrink-0 bg-line" aria-hidden="true" />
    ) : null;
}

/** The four counters, then the stale mark; drawn as strip cells or list rows by the context. */
function CounterItems({ state }: { state: StripState }) {
    const { t } = useI18n();
    const { counters, error, stale, readAt } = state;
    if (!counters) return null;
    return (
        <>
            <CountCell
                label={t("counter.approvals")}
                parsed={counters.approvalsWaiting}
                counterKey="approvals_waiting"
                testId="counter-approvals"
                signalWhenPositive
            />
            <Divider />
            <CountCell
                label={t("counter.runs")}
                parsed={counters.runsActive}
                counterKey="runs_active"
                testId="counter-runs"
            />
            <Divider />
            <SpendCell
                label={t("counter.spend")}
                parsed={counters.aiSpend}
                testId="counter-spend"
            />
            <Divider />
            <CountCell
                label={t("counter.load")}
                parsed={counters.productionLoad}
                counterKey="production_load"
                testId="counter-load"
            />
            {stale && <StaleMark readAt={readAt} error={error} />}
        </>
    );
}

function CountersStatus({ error }: { error: string | null }) {
    const { t } = useI18n();
    return (
        <p className="px-3 text-12 text-ink-3" role="status">
            {error ? t("counter.loadFailed") : t("common.loading")}
        </p>
    );
}

export function CounterStrip({ state }: { state: StripState }) {
    const { t } = useI18n();
    const { counters, error, stale } = state;
    if (!counters) return <CountersStatus error={error} />;
    return (
        <div
            className={`flex min-w-0 items-center gap-1 ${stale ? "opacity-70" : ""}`}
            role="group"
            aria-label={t("counter.group")}
            data-stale={stale || undefined}
        >
            <CounterItems state={state} />
        </div>
    );
}

/**
 * The same counters as a list, for the narrow top bar's disclosure. Every explanation is visible
 * text; the AI pause state is a row, so the list says everything the wide bar says.
 */
export function CounterList({ state }: { state: StripState }) {
    const { t } = useI18n();
    const { counters, error, stale } = state;
    if (!counters) return <CountersStatus error={error} />;
    return (
        <LayoutContext value="list">
            <ul data-stale={stale || undefined} data-testid="counters-list">
                <CounterItems state={state} />
                <li
                    className="flex items-baseline justify-between gap-3 px-3 py-2.5"
                    data-testid="counter-paused-row"
                >
                    <span className="text-13 text-ink-2">
                        {t("pause.label")}
                    </span>
                    <span className="inline-flex items-center gap-1.5 text-14 text-ink-1">
                        {counters.aiPaused && (
                            <Icon
                                name="pause"
                                size={14}
                                className="text-ink-2"
                            />
                        )}
                        {counters.aiPaused ? t("pause.off") : t("pause.on")}
                    </span>
                </li>
            </ul>
        </LayoutContext>
    );
}

/**
 * Below 1024 px the strip does not fit: a disclosure button opens the counters as a list. The
 * button carries only marks that come from the counters themselves: approvals waiting when that
 * counter is available and above zero, the stale dot, and the pause icon while AI work is paused.
 * Below 640 px the panel is positioned against the top bar, full width; from 640 px it is 320 px
 * wide under the button.
 */
export function CounterDisclosure({ state }: { state: StripState }) {
    const { t, formatNumber } = useI18n();
    const { open, toggle, triggerRef, panelRef, panelId, triggerProps } =
        usePopover();
    const { counters, stale } = state;
    const approvals = counters?.approvalsWaiting;
    const waiting =
        approvals?.ok && approvals.value.available && approvals.value.value > 0
            ? approvals.value.value
            : null;
    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                {...triggerProps}
                onClick={toggle}
                data-testid="counters-toggle"
                data-stale={stale || undefined}
                className="flex h-8 shrink-0 items-center gap-1.5 rounded-chip border border-line bg-surface ps-2 pe-1.5 text-12 text-ink-2 transition-colors duration-(--dur-micro) ease-orbit hover:border-line-strong aria-expanded:bg-raised"
            >
                <Icon name="gauge" size={16} className="text-ink-2" />
                <span className="sr-only">{t("counter.group")}</span>
                {waiting !== null && (
                    <span className="font-semibold text-signal tabular-nums">
                        <bdi aria-hidden="true">{formatNumber(waiting)}</bdi>
                        <span className="sr-only">
                            {`, ${t("counter.approvals")}: ${formatNumber(waiting)}`}
                        </span>
                    </span>
                )}
                {counters?.aiPaused && (
                    <span
                        className="inline-flex"
                        data-testid="counters-toggle-paused"
                    >
                        <Icon name="pause" size={14} className="text-ink-2" />
                        <span className="sr-only">{`, ${t("pause.label")}: ${t("pause.off")}`}</span>
                    </span>
                )}
                {stale && (
                    <span className="inline-flex items-center">
                        <span
                            className="size-1.5 rounded-full bg-signal"
                            aria-hidden="true"
                        />
                        <span className="sr-only">{`, ${t("counter.stale")}`}</span>
                    </span>
                )}
                <Icon name="chevronDown" size={14} className="text-ink-3" />
            </button>
            <PopoverPanel
                open={open}
                id={panelId}
                panelRef={panelRef}
                label={t("counter.group")}
                className="inset-x-2 top-full mt-1 max-h-[calc(100dvh-4.5rem)] overflow-y-auto py-1 sm:inset-x-auto sm:end-0 sm:mt-3 sm:w-80"
            >
                <CounterList state={state} />
            </PopoverPanel>
        </>
    );
}
