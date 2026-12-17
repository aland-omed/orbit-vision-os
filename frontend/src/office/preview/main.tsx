import { StrictMode, useCallback, useEffect, useReducer } from "react";
import { createRoot } from "react-dom/client";
import { I18nProvider, isLocale } from "../../i18n/i18n";
import "../../styles/app.css";
import { FIXTURE_EVENTS, FIXTURE_EVENTS_P5, fixtureSnapshot } from "../fixtures";
import { OfficeStage } from "../OfficeStage";
import { initialOfficeState, officeReducer } from "../officeReducer";

/**
 * Development-only preview of the office with scripted fixture events (no backend). Used to
 * render the stage for evidence screenshots while the test-only event endpoint does not exist.
 *
 *   /office-preview.html?at=8        apply the first 8 fixture events at once (no animation)
 *   /office-preview.html?play=1200   then apply the rest live, one every 1200 ms (animated)
 *   window.__officePreview.next()    apply the next fixture event live
 *   /office-preview.html?busy=1      every role working in the fixture snapshot (worst case for tag
 *                                    collisions; a layout check, not a state anyone saw)
 */
const params = new URLSearchParams(window.location.search);
// `?script=p5` plays the Phase 5 story (review table, Director's office, consultation, brief).
const P5 = params.get("script") === "p5";
const SCRIPT = P5 ? FIXTURE_EVENTS_P5 : FIXTURE_EVENTS;
const AT = Math.max(0, Math.min(SCRIPT.length, Number(params.get("at") ?? 0)));
const PLAY = Number(params.get("play") ?? 0);
const LOCALE = params.get("locale");
const BUSY = params.get("busy") === "1";

interface PreviewState {
    office: ReturnType<typeof officeReducer>;
    next: number;
}

type PreviewAction = { type: "next" } | { type: "done"; id: string };

function init(): PreviewState {
    const snap = fixtureSnapshot(P5 ? 200 : 100);
    let office = officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: BUSY
            ? {
                  ...snap,
                  roles: snap.roles.map((r) => ({
                      ...r,
                      state: "working" as const,
                      active_steps: 1,
                  })),
              }
            : snap,
    });
    for (const row of SCRIPT.slice(0, AT))
        office = officeReducer(office, { type: "event", row });
    return { office, next: AT };
}

function reducer(state: PreviewState, action: PreviewAction): PreviewState {
    if (action.type === "done")
        return {
            ...state,
            office: officeReducer(state.office, {
                type: "transitionDone",
                id: action.id,
            }),
        };
    const row = SCRIPT[state.next];
    if (!row) return state;
    return {
        office: officeReducer(state.office, {
            type: "event",
            row,
            animate: true,
        }),
        next: state.next + 1,
    };
}

declare global {
    interface Window {
        __officePreview?: { next: () => void; remaining: () => number };
    }
}

function Preview() {
    const [state, dispatch] = useReducer(reducer, undefined, init);
    const onDone = useCallback(
        (id: string) => dispatch({ type: "done", id }),
        [],
    );
    const last = SCRIPT[state.next - 1];

    useEffect(() => {
        window.__officePreview = {
            next: () => dispatch({ type: "next" }),
            remaining: () => SCRIPT.length - state.next,
        };
    }, [state.next]);

    useEffect(() => {
        if (!(PLAY > 0) || state.next >= SCRIPT.length) return;
        const timer = window.setTimeout(() => dispatch({ type: "next" }), PLAY);
        return () => window.clearTimeout(timer);
    }, [state.next]);

    return (
        <main className="min-h-dvh bg-canvas p-4 text-ink-1">
            <p
                className="mb-3 inline-flex rounded-chip border border-signal/50 px-2 py-1 text-12 text-signal"
                data-testid="fixture-banner"
                // English-only developer text: keeps its own direction in Sorani and Arabic previews.
                dir="ltr"
            >
                Fixture preview: scripted events from src/office/fixtures.ts, no
                backend. Not live data.
            </p>
            <OfficeStage office={state.office} onTransitionDone={onDone} />
            <p
                className="mt-3 text-12 text-ink-3 tabular-nums"
                data-testid="fixture-last"
            >
                {last
                    ? `seq ${last.seq} · ${last.type} · ${last.summary}`
                    : "snapshot only"}
            </p>
        </main>
    );
}

const root = document.getElementById("root");
if (!root) throw new Error("#root missing");
createRoot(root).render(
    <StrictMode>
        <I18nProvider initial={isLocale(LOCALE) ? LOCALE : "en"}>
            <Preview />
        </I18nProvider>
    </StrictMode>,
);
