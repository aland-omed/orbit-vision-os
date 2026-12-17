import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
} from "react";
import { fetchClients } from "../api/endpoints";
import { ApiError } from "../api/http";
import type { Client } from "../api/schemas";

interface ClientsValue {
    clients: Client[] | null;
    error: string | null;
    /** The client the views are focused on, or null for all clients. */
    focusId: string | null;
    focus: Client | null;
    setFocusId: (id: string | null) => void;
    nameOf: (id: string | null) => string | null;
    retry: () => void;
}

const ClientsContext = createContext<ClientsValue | null>(null);
const STORAGE_KEY = "orbit.clientFocus";

export function ClientsProvider({ children }: { children: ReactNode }) {
    const [clients, setClients] = useState<Client[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);
    const [focusId, setFocusState] = useState<string | null>(() => {
        try {
            return window.localStorage.getItem(STORAGE_KEY);
        } catch {
            return null;
        }
    });

    useEffect(() => {
        let cancelled = false;
        fetchClients()
            .then((list) => {
                if (cancelled) return;
                setClients(list);
                setError(null);
            })
            .catch((err: unknown) => {
                if (!cancelled)
                    setError(
                        err instanceof ApiError ? err.message : String(err),
                    );
            });
        return () => {
            cancelled = true;
        };
    }, [attempt]);

    const setFocusId = useCallback((id: string | null) => {
        setFocusState(id);
        try {
            if (id === null) window.localStorage.removeItem(STORAGE_KEY);
            else window.localStorage.setItem(STORAGE_KEY, id);
        } catch {
            // Storage unavailable: the focus lasts for this tab only.
        }
    }, []);

    const value = useMemo<ClientsValue>(() => {
        const focus = clients?.find((c) => c.id === focusId) ?? null;
        // A focus is applied only when the client is known: while loading, after a failed load, or
        // for a stored client this user cannot see, views show all clients instead of hiding rows.
        return {
            clients,
            error,
            focusId: focus?.id ?? null,
            focus,
            setFocusId,
            nameOf: (id) =>
                id === null
                    ? null
                    : (clients?.find((c) => c.id === id)?.name ?? null),
            retry: () => setAttempt((n) => n + 1),
        };
    }, [clients, error, focusId, setFocusId]);

    return (
        <ClientsContext.Provider value={value}>
            {children}
        </ClientsContext.Provider>
    );
}

export function useClients(): ClientsValue {
    const value = useContext(ClientsContext);
    if (!value) throw new Error("useClients outside ClientsProvider");
    return value;
}
