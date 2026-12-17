import { useEffect } from "react";
import { Outlet, useLocation, useSearchParams } from "react-router";
import { useAuth } from "../auth/auth";
import { isLocale, useI18n } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { CountersProvider, useCounters } from "../state/counters";
import { EventsProvider, useEventsOptional } from "../state/EventsProvider";
import { Icon } from "../ui/Icon";
import { NavRail } from "../ui/shell/NavRail";
import { TopBar } from "../ui/shell/TopBar";

function ShellFrame() {
    const { t } = useI18n();
    const { can } = useAuth();
    const events = useEventsOptional();
    const office = can("view-office");
    const counters = useCounters(events?.state.countersDirtySeq ?? 0, office);
    const paused = counters.counters?.aiPaused === true;
    const location = useLocation();
    const [params] = useSearchParams();
    const fullOffice = location.pathname === "/" && params.get("office") === "full";

    return (
        <CountersProvider value={counters}>
            <div className="flex h-dvh flex-col overflow-hidden bg-canvas text-ink-1">
                <a
                    href="#main"
                    className="sr-only z-50 rounded-chip bg-raised px-3 py-2 text-13 focus:not-sr-only focus:absolute focus:start-3 focus:top-3"
                >
                    {t("common.skipToContent")}
                </a>
                {!fullOffice && <TopBar
                    counters={office ? counters : null}
                    setAiPaused={counters.setAiPaused}
                />}
                {paused && (
                    <div
                        role="status"
                        className="flex min-h-8 shrink-0 items-center gap-2 border-b border-signal/30 bg-signal/10 px-4 py-1 text-13 text-signal"
                        data-testid="paused-banner"
                    >
                        <Icon name="pause" size={14} className="shrink-0" />
                        {t("pause.banner")}
                    </div>
                )}
                <div className="flex min-h-0 flex-1">
                    {!fullOffice && <NavRail />}
                    <Outlet />
                </div>
            </div>
        </CountersProvider>
    );
}

/** Signed-in layout: providers for clients and the event stream, top bar, rail and the page. */
export function AppShell() {
    const { can, user } = useAuth();
    const { setLocale, chosenOnDevice } = useI18n();

    // The account's locale applies until the person picks one on this device; applying it is not
    // a choice, so it is not stored.
    useEffect(() => {
        if (!chosenOnDevice && isLocale(user?.locale))
            setLocale(user.locale, { persist: false });
    }, [user?.locale, chosenOnDevice, setLocale]);

    const frame = (
        <ClientsProvider>
            <ShellFrame />
        </ClientsProvider>
    );
    return can("view-office") ? (
        <EventsProvider>{frame}</EventsProvider>
    ) : (
        frame
    );
}
