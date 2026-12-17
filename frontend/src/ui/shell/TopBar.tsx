import { useId, useState } from "react";
import { Link } from "react-router";
import { ApiError } from "../../api/http";
import { useAuth } from "../../auth/auth";
import { LOCALE_NAMES, LOCALES, useI18n } from "../../i18n/i18n";
import { useClients } from "../../state/clients";
import type { CountersState } from "../../state/counters";
import { Icon } from "../Icon";
import { PopoverPanel, usePopover } from "../Popover";
import { Logo } from "../primitives";
import { CounterDisclosure, CounterStrip } from "./Counters";

function ClientSwitcher() {
    const { t } = useI18n();
    const { clients, error, focusId, setFocusId, retry } = useClients();
    const id = useId();
    const loading = clients === null && error === null;
    return (
        <div className="relative flex min-w-0 items-center gap-2 max-sm:flex-1">
            <label htmlFor={id} className="sr-only">
                {t("client.label")}
            </label>
            <div className="relative flex items-center max-sm:min-w-0 max-sm:flex-1">
                <select
                    id={id}
                    data-testid="client-switcher"
                    className="h-8 max-w-52 min-w-32 cursor-pointer appearance-none truncate rounded-chip border border-line bg-surface ps-3 pe-8 text-13 text-ink-1 transition-colors duration-(--dur-micro) ease-orbit hover:border-line-strong aria-busy:cursor-progress max-[1279px]:max-w-40 max-[1099px]:max-w-32 max-[1099px]:min-w-24 max-sm:w-full max-sm:max-w-none max-sm:min-w-0"
                    value={focusId ?? ""}
                    onChange={(e) =>
                        setFocusId(
                            e.target.value === "" ? null : e.target.value,
                        )
                    }
                    aria-busy={loading}
                    aria-describedby={error ? `${id}-err` : undefined}
                >
                    {/* While loading or after a failed load the only choice is all clients, which is true. */}
                    <option value="">
                        {loading ? t("common.loading") : t("client.all")}
                    </option>
                    {clients?.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
                <Icon
                    name="chevronDown"
                    size={14}
                    className="pointer-events-none absolute end-2.5 text-ink-3"
                />
            </div>
            {error && (
                <span
                    id={`${id}-err`}
                    className="flex shrink-0 items-center gap-1.5 text-12 text-danger"
                    role="status"
                    data-testid="clients-error"
                >
                    <span
                        className="hidden size-1.5 rounded-full bg-danger max-sm:inline-block"
                        aria-hidden="true"
                    />
                    {/* Below 640 px the sentence stays for screen readers; the dot and Retry show. */}
                    <span className="max-sm:sr-only">{t("client.loadFailed")}</span>
                    <button
                        type="button"
                        onClick={retry}
                        className="rounded-chip border border-line px-1.5 py-0.5 text-12 text-ink-1 hover:bg-raised"
                    >
                        {t("client.retry")}
                    </button>
                </span>
            )}
            {clients !== null && clients.length === 0 && (
                <span className="text-12 text-ink-3 max-sm:sr-only">
                    {t("client.none")}
                </span>
            )}
        </div>
    );
}

export function PauseControl({
    paused,
    stale,
    setAiPaused,
}: {
    paused: boolean | null;
    /** The last counters refresh failed, so the shown state may be out of date. */
    stale: boolean;
    setAiPaused: (p: boolean) => Promise<boolean>;
}) {
    const { t } = useI18n();
    const { can } = useAuth();
    const [pending, setPending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const labelId = useId();
    const noteId = useId();
    const staleId = useId();
    const staleMark = stale ? (
        <span className="inline-flex items-center" data-testid="pause-stale">
            <span className="size-1.5 rounded-full bg-signal" aria-hidden="true" />
            <span id={staleId} className="sr-only">
                {t("pause.stale")}
            </span>
        </span>
    ) : null;

    if (paused === null) return null;
    const running = !paused;
    const stateLabel = running ? t("pause.on") : t("pause.off");

    if (!can("control-ai")) {
        // Read-only for everyone but the owner: shows the state and why it cannot be changed here.
        return (
            <div
                tabIndex={0}
                aria-describedby={stale ? `${noteId} ${staleId}` : noteId}
                className="group relative flex items-center gap-2 rounded-chip px-2 py-1 text-12 text-ink-2"
                data-testid="pause-readonly"
            >
                <Icon name="lock" size={14} className="text-ink-3" />
                <span>
                    <span className="max-sm:sr-only">{t("pause.label")}: </span>
                    <span className={running ? "text-ink-1" : "text-signal"}>
                        {stateLabel}
                    </span>
                </span>
                {staleMark}
                <span
                    id={noteId}
                    role="tooltip"
                    className="pointer-events-none invisible absolute end-0 top-full z-50 mt-2 w-60 rounded-card border border-line-strong bg-raised p-3 text-12 text-ink-2 opacity-0 shadow-low transition-opacity duration-(--dur-micro) ease-orbit group-hover:visible group-hover:opacity-100 group-focus-visible:visible group-focus-visible:opacity-100"
                >
                    {t("pause.readOnly")}
                </span>
            </div>
        );
    }

    const toggle = async () => {
        setPending(true);
        setError(null);
        try {
            await setAiPaused(running);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : String(err));
        } finally {
            setPending(false);
        }
    };

    // A switch named "AI work" whose checked state is "running": on = running, off = paused.
    return (
        <div className="relative flex items-center gap-2">
            <button
                type="button"
                role="switch"
                aria-checked={running}
                aria-labelledby={labelId}
                aria-busy={pending}
                aria-describedby={stale ? staleId : undefined}
                data-stale={stale || undefined}
                title={stale ? t("pause.stale") : running ? t("pause.hint.pause") : t("pause.hint.resume")}
                onClick={() => {
                    if (!pending) void toggle();
                }}
                data-testid="pause-switch"
                className="group flex h-8 shrink-0 items-center gap-2 rounded-chip border border-line bg-surface ps-2 pe-3 max-sm:pe-2 text-12 text-ink-2 transition-colors duration-(--dur-micro) ease-orbit hover:border-line-strong aria-busy:opacity-70"
            >
                <span
                    className={`relative h-4 w-7 rounded-full border transition-colors duration-(--dur-micro) ease-orbit ${running ? "border-accent/50 bg-accent/20" : "border-signal/60 bg-signal/20"}`}
                    aria-hidden="true"
                >
                    <span
                        className={`absolute top-1/2 size-2.5 -translate-y-1/2 rounded-full transition-[inset-inline-start] duration-(--dur-micro) ease-orbit ${running ? "bg-accent" : "bg-signal"}`}
                        style={{
                            insetInlineStart: running
                                ? "calc(100% - 13px)"
                                : "2px",
                        }}
                    />
                </span>
                <span>
                    <span id={labelId} className="max-[1099px]:sr-only">
                        {t("pause.label")}
                    </span>
                    <span aria-hidden="true" className="max-[1099px]:hidden">
                        :{" "}
                    </span>
                    {/* Below 640 px the track alone shows the state; the paused banner and the
                        counters list say it in words. */}
                    <span aria-hidden="true" className={`max-sm:hidden ${running ? "text-ink-1" : "font-medium text-signal"}`}>
                        {stateLabel}
                    </span>
                </span>
                {staleMark}
            </button>
            {error && (
                <span
                    role="alert"
                    className="absolute end-0 top-full z-50 mt-2 w-64 rounded-card border border-danger/40 bg-raised p-2.5 text-12 text-danger"
                >
                    {t("pause.failed", { message: error })}
                </span>
            )}
        </div>
    );
}

function UserMenu() {
    const { t, tMaybe, locale, setLocale } = useI18n();
    const { user, signOut } = useAuth();
    const { open, toggle, triggerRef, panelRef, panelId, triggerProps } =
        usePopover();
    if (!user) return null;
    const initials = user.name
        .split(/\s+/)
        .map((w) => w[0] ?? "")
        .join("")
        .slice(0, 2)
        .toUpperCase();

    return (
        <div className="relative shrink-0">
            <button
                ref={triggerRef}
                type="button"
                {...triggerProps}
                onClick={toggle}
                aria-label={`${t("user.menu")}: ${user.name}`}
                data-testid="user-menu"
                className="flex h-8 items-center gap-2 rounded-chip px-1.5 text-13 text-ink-2 transition-colors duration-(--dur-micro) ease-orbit hover:bg-raised aria-expanded:bg-raised"
            >
                <span
                    className="grid size-6 place-items-center rounded-full border border-line-strong bg-raised text-12 font-semibold text-ink-1"
                    aria-hidden="true"
                >
                    {initials}
                </span>
                <Icon name="chevronDown" size={14} className="text-ink-3" />
            </button>
            <PopoverPanel
                open={open}
                id={panelId}
                panelRef={panelRef}
                label={t("user.menu")}
                className="end-0 top-full mt-2 w-72 p-1.5"
            >
                <div className="border-b border-line px-2.5 pt-1.5 pb-2.5">
                    <p className="truncate text-14 font-medium text-ink-1">
                        <bdi>{user.name}</bdi>
                    </p>
                    <p className="truncate text-12 text-ink-3">
                        <bdi>{user.email}</bdi>
                    </p>
                    <p className="mt-1 text-12 text-ink-2">
                        {tMaybe(`user.role.${user.role}`, user.role)}
                    </p>
                </div>
                <fieldset className="border-b border-line px-1 py-2">
                    <legend className="flex items-center gap-1.5 px-1.5 pb-1 text-12 text-ink-3">
                        <Icon name="globe" size={14} />
                        {t("user.language")}
                    </legend>
                    {LOCALES.map((l) => (
                        <label
                            key={l}
                            lang={l}
                            dir={l === "en" ? "ltr" : "rtl"}
                            className="flex cursor-pointer items-center justify-between gap-2 rounded-chip px-2 py-1.5 text-13 text-ink-1 hover:bg-surface has-focus-visible:outline-2 has-focus-visible:outline-accent"
                        >
                            <span>{LOCALE_NAMES[l]}</span>
                            <input
                                type="radio"
                                name="locale"
                                value={l}
                                checked={locale === l}
                                onChange={() => setLocale(l)}
                                className="sr-only"
                                data-testid={`locale-${l}`}
                            />
                            {locale === l && (
                                <Icon
                                    name="check"
                                    size={14}
                                    className="text-accent"
                                />
                            )}
                        </label>
                    ))}
                    <p className="px-2 pt-1 text-12 text-ink-3">
                        {t("user.localeNote")}
                    </p>
                </fieldset>
                <button
                    type="button"
                    onClick={() => void signOut()}
                    data-testid="logout"
                    className="mt-1 flex w-full items-center gap-2 rounded-chip px-2.5 py-2 text-13 text-ink-1 transition-colors duration-(--dur-micro) ease-orbit hover:bg-surface"
                >
                    <Icon
                        name="logout"
                        size={16}
                        className="text-ink-3 rtl:-scale-x-100"
                    />
                    {t("user.logout")}
                </button>
            </PopoverPanel>
        </div>
    );
}

export function TopBar({
    counters,
    setAiPaused,
}: {
    counters: CountersState | null;
    setAiPaused: (p: boolean) => Promise<boolean>;
}) {
    const { t } = useI18n();
    return (
        // UI-UX "Narrow top bar". Below 1024 px the counters strip does not fit beside the pause
        // switch, so the counters move into a disclosure. Below 640 px also: the logo mark only,
        // the client select takes the free space, the pause switch shows its track. There the
        // disclosure wrapper is not positioned, so its panel spans the header.
        <header
            data-testid="top-bar"
            className="relative z-30 flex h-14 shrink-0 items-center gap-4 border-b border-line bg-canvas px-4 max-sm:gap-2 max-sm:px-3">
            <Link
                to="/"
                className="shrink-0 rounded-chip"
                aria-label={t("nav.home")}
            >
                <Logo compact />
            </Link>
            <span className="h-6 w-px shrink-0 bg-line max-sm:hidden" aria-hidden="true" />
            <ClientSwitcher />
            <div className="flex min-w-0 flex-1 items-center justify-center max-lg:hidden">
                {counters && <CounterStrip state={counters} />}
            </div>
            {counters && (
                <div className="flex shrink-0 sm:relative sm:ms-auto lg:hidden">
                    <CounterDisclosure state={counters} />
                </div>
            )}
            <PauseControl
                paused={counters?.counters?.aiPaused ?? null}
                stale={counters?.stale ?? false}
                setAiPaused={setAiPaused}
            />
            <UserMenu />
        </header>
    );
}
