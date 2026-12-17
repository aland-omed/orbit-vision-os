import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
} from "react";
import {
    fetchMe,
    login as apiLogin,
    logout as apiLogout,
} from "../api/endpoints";
import { ApiError, onUnauthorized } from "../api/http";
import type { Me } from "../api/schemas";
import { clearAskStorage } from "../state/askStorage";
import { clearDraftStorage } from "../state/draftStorage";

export type AuthStatus =
    "checking" | "signed-in" | "signed-out" | "unreachable";

interface AuthValue {
    status: AuthStatus;
    user: Me | null;
    /** Resolves on success; rejects with ApiError carrying the API's error code. */
    signIn: (email: string, password: string) => Promise<void>;
    signOut: () => Promise<void>;
    can: (permission: string) => boolean;
    recheck: () => void;
}

const AuthContext = createContext<AuthValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
    const [status, setStatus] = useState<AuthStatus>("checking");
    const [user, setUser] = useState<Me | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let cancelled = false;
        fetchMe()
            .then((me) => {
                if (cancelled) return;
                setUser(me);
                setStatus("signed-in");
            })
            .catch((err: unknown) => {
                if (cancelled) return;
                setUser(null);
                setStatus(
                    err instanceof ApiError && err.status === 401
                        ? "signed-out"
                        : "unreachable",
                );
            });
        return () => {
            cancelled = true;
        };
    }, [attempt]);

    // A 401 from any request means the session ended (expired, logged out elsewhere).
    useEffect(
        () =>
            onUnauthorized(() => {
                clearAskStorage();
                clearDraftStorage();
                setUser(null);
                setStatus("signed-out");
            }),
        [],
    );

    const signIn = useCallback(async (email: string, password: string) => {
        const me = await apiLogin(email, password);
        setUser(me);
        setStatus("signed-in");
    }, []);

    const signOut = useCallback(async () => {
        try {
            await apiLogout();
        } finally {
            clearAskStorage();
            clearDraftStorage();
            setUser(null);
            setStatus("signed-out");
        }
    }, []);

    const value = useMemo<AuthValue>(
        () => ({
            status,
            user,
            signIn,
            signOut,
            can: (permission) =>
                user?.permissions.includes(permission) ?? false,
            recheck: () => {
                setStatus("checking");
                setAttempt((n) => n + 1);
            },
        }),
        [status, user, signIn, signOut],
    );

    return (
        <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
    );
}

export function useAuth(): AuthValue {
    const value = useContext(AuthContext);
    if (!value) throw new Error("useAuth outside AuthProvider");
    return value;
}
