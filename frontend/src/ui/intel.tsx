import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type ReactNode,
} from "react";
import { ApiError } from "../api/http";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { useClients } from "../state/clients";
import { EmptyState } from "./primitives";

// Shared pieces of the Phase 7 intelligence pages (occasions, radar, lessons, evals).

export const buttonClass =
    "rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";
export const primaryClass =
    "rounded-chip bg-accent px-3 py-1.5 text-13 font-medium text-canvas hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";
export const fieldClass =
    "w-full rounded-chip border border-line-strong bg-surface px-3 py-1.5 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

export const errorText = (err: unknown): string =>
    err instanceof ApiError ? err.message : String(err);

/** Loads on mount and whenever `key` changes; `reload` fetches again after a write. */
export function useLoad<T>(load: (() => Promise<T>) | null, key: string) {
    const [state, setState] = useState<{
        data: T | null;
        error: string | null;
        loading: boolean;
    }>({ data: null, error: null, loading: load !== null });
    const loadRef = useRef(load);
    useEffect(() => {
        loadRef.current = load;
    });
    const [tick, setTick] = useState(0);
    useEffect(() => {
        const fn = loadRef.current;
        if (!fn) {
            setState({ data: null, error: null, loading: false });
            return;
        }
        let cancelled = false;
        setState((s) => ({ ...s, loading: true }));
        fn()
            .then(
                (data) =>
                    !cancelled &&
                    setState({ data, error: null, loading: false }),
            )
            .catch(
                (err: unknown) =>
                    !cancelled &&
                    setState({
                        data: null,
                        error: errorText(err),
                        loading: false,
                    }),
            );
        return () => {
            cancelled = true;
        };
    }, [key, tick]);
    const reload = useCallback(() => setTick((n) => n + 1), []);
    return { ...state, reload };
}

/** A write in flight: one idempotency key per attempt, so a retry of the same form repeats the same write. */
export function useAction() {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const run = useCallback(
        async <T,>(fn: (key: string) => Promise<T>): Promise<T | null> => {
            setBusy(true);
            setError(null);
            try {
                return await fn(crypto.randomUUID());
            } catch (err) {
                setError(errorText(err));
                return null;
            } finally {
                setBusy(false);
            }
        },
        [],
    );
    return { busy, error, run, clear: () => setError(null) };
}

export function PageFrame({
    testId,
    title,
    about,
    permission,
    children,
}: {
    testId: string;
    title: string;
    about: string;
    permission: string;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const { can } = useAuth();
    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid={testId}
        >
            <div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">
                        {title}
                    </h1>
                    <p className="max-w-[70ch] text-13 text-ink-2">{about}</p>
                </header>
                {can(permission) ? (
                    children
                ) : (
                    <EmptyState icon="lock" title={t("intel.noAccess")} />
                )}
            </div>
        </main>
    );
}

export function LoadError({ message }: { message: string }) {
    const { t } = useI18n();
    return (
        <EmptyState icon="system" title={t("intel.loadFailed")} tone="danger">
            <p className="bidi-plain">{message}</p>
        </EmptyState>
    );
}

export function Loading() {
    const { t } = useI18n();
    return (
        <p className="text-13 text-ink-3" role="status">
            {t("common.loading")}
        </p>
    );
}

export function ReadOnlyNote() {
    const { t } = useI18n();
    return (
        <p className="text-12 text-ink-3" data-testid="read-only-note">
            {t("intel.readOnly")}
        </p>
    );
}

/** Picks the client a per-client page reads; follows the shell's client focus when one is set. */
export function useClientChoice() {
    const { clients, focusId } = useClients();
    const [picked, setPicked] = useState<string | null>(null);
    const list = clients ?? [];
    const clientId = picked ?? focusId ?? list[0]?.id ?? null;
    return { clients, list, clientId, setPicked };
}

export function ClientPicker({
    clients,
    value,
    onChange,
}: {
    clients: { id: string; name: string }[];
    value: string | null;
    onChange: (id: string) => void;
}) {
    const { t } = useI18n();
    return (
        <label className="flex items-center gap-2 text-13 text-ink-2">
            {t("intel.client")}
            <select
                className={`${fieldClass} w-auto`}
                value={value ?? ""}
                onChange={(e) => onChange(e.target.value)}
                data-testid="client-picker"
            >
                {clients.map((c) => (
                    <option key={c.id} value={c.id}>
                        {c.name}
                    </option>
                ))}
            </select>
        </label>
    );
}

/** Renders the no-clients state, or the picker plus `children(clientId)`. */
export function PerClient({
    children,
}: {
    children: (clientId: string) => ReactNode;
}) {
    const { t } = useI18n();
    const { clients, list, clientId, setPicked } = useClientChoice();
    if (clients === null) return <Loading />;
    if (list.length === 0 || clientId === null)
        return (
            <EmptyState icon="clients" title={t("intel.noClients.title")}>
                {t("intel.noClients.body")}
            </EmptyState>
        );
    return (
        <>
            <ClientPicker
                clients={list}
                value={clientId}
                onChange={setPicked}
            />
            {children(clientId)}
        </>
    );
}

export function Section({
    title,
    children,
    testId,
}: {
    title: string;
    children: ReactNode;
    testId?: string;
}) {
    return (
        <section
            className="flex flex-col gap-3"
            data-testid={testId}
            aria-label={title}
        >
            <h2 className="text-16 font-semibold text-ink-1">{title}</h2>
            {children}
        </section>
    );
}

export const label = (
    t: (k: MessageKey) => string,
    prefix: string,
    value: string,
    fallback = value,
): string => {
    const key = `${prefix}.${value}` as MessageKey;
    const out = t(key);
    return out === key ? fallback : out;
};
