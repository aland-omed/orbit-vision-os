import { type FormEvent, useId, useState } from "react";
import { Navigate, useLocation } from "react-router";
import { ApiError } from "../api/http";
import { useAuth } from "../auth/auth";
import type { MessageKey } from "../i18n/en";
import { LOCALE_NAMES, LOCALES, useI18n } from "../i18n/i18n";
import { Logo } from "../ui/primitives";

const KNOWN_ERRORS = new Set([
    "invalid_credentials",
    "throttled",
    "network",
    "invalid_input",
    "csrf_mismatch",
]);

export function LoginPage() {
    const { t, locale, setLocale } = useI18n();
    const { status, signIn } = useAuth();
    const location = useLocation();
    const [email, setEmail] = useState("");
    const [password, setPassword] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const errorId = useId();

    const from = (location.state as { from?: string } | null)?.from ?? "/";
    if (status === "signed-in") return <Navigate to={from} replace />;

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(null);
        try {
            await signIn(email.trim(), password);
        } catch (err) {
            if (err instanceof ApiError && KNOWN_ERRORS.has(err.code))
                setError(t(`login.error.${err.code}` as MessageKey));
            else
                setError(
                    t("login.error.generic", {
                        message:
                            err instanceof Error ? err.message : String(err),
                    }),
                );
        } finally {
            setBusy(false);
        }
    };

    const field =
        "h-10 w-full rounded-chip border border-line bg-canvas px-3 text-14 text-ink-1 transition-colors duration-(--dur-micro) ease-orbit placeholder:text-ink-3 hover:border-line-strong focus-visible:border-accent/60 aria-invalid:border-danger/60";

    return (
        <div className="grid min-h-dvh grid-cols-1 bg-canvas lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
            <main className="flex flex-col justify-between px-8 py-8 sm:px-14">
                <Logo />
                <div className="w-full max-w-sm py-12">
                    <h1 className="text-24 font-semibold tracking-[-0.01em] text-ink-1">
                        {t("login.title")}
                    </h1>
                    <p className="mt-2 text-14 text-ink-2">
                        {t("login.subtitle")}
                    </p>
                    <form
                        className="mt-8 flex flex-col gap-4"
                        onSubmit={(e) => void submit(e)}
                        noValidate
                        aria-describedby={error ? errorId : undefined}
                    >
                        <label className="flex flex-col gap-1.5">
                            <span className="text-13 text-ink-2">
                                {t("login.email")}
                            </span>
                            <input
                                className={field}
                                type="email"
                                name="email"
                                autoComplete="username"
                                dir="ltr"
                                required
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                aria-invalid={error !== null}
                                data-testid="login-email"
                            />
                        </label>
                        <label className="flex flex-col gap-1.5">
                            <span className="text-13 text-ink-2">
                                {t("login.password")}
                            </span>
                            <input
                                className={field}
                                type="password"
                                name="password"
                                autoComplete="current-password"
                                dir="ltr"
                                required
                                value={password}
                                onChange={(e) => setPassword(e.target.value)}
                                aria-invalid={error !== null}
                                data-testid="login-password"
                            />
                        </label>
                        {error && (
                            <p
                                id={errorId}
                                role="alert"
                                className="rounded-chip border border-danger/35 bg-danger/10 px-3 py-2 text-13 text-danger"
                                data-testid="login-error"
                            >
                                {error}
                            </p>
                        )}
                        <button
                            type="submit"
                            aria-busy={busy}
                            disabled={busy}
                            data-testid="login-submit"
                            className="mt-2 h-10 rounded-chip bg-ink-1 px-4 text-14 font-semibold text-canvas transition-opacity duration-(--dur-micro) ease-orbit hover:opacity-90 aria-busy:opacity-70"
                        >
                            {busy ? t("login.submitting") : t("login.submit")}
                        </button>
                    </form>
                </div>
                <div
                    className="flex flex-wrap items-center gap-1"
                    role="group"
                    aria-label={t("user.language")}
                >
                    {LOCALES.map((l) => (
                        <button
                            key={l}
                            type="button"
                            lang={l}
                            aria-pressed={locale === l}
                            onClick={() => setLocale(l)}
                            className="rounded-chip px-2.5 py-1 text-12 text-ink-3 transition-colors duration-(--dur-micro) ease-orbit hover:text-ink-1 aria-pressed:bg-surface aria-pressed:text-ink-1"
                        >
                            {LOCALE_NAMES[l]}
                        </button>
                    ))}
                </div>
            </main>
            <aside
                className="relative hidden overflow-hidden border-s border-line bg-surface lg:block"
                aria-hidden="true"
            >
                <svg
                    className="absolute inset-0 size-full"
                    viewBox="0 0 800 900"
                    preserveAspectRatio="xMidYMid slice"
                >
                    <defs>
                        <pattern
                            id="grid"
                            width="48"
                            height="48"
                            patternUnits="userSpaceOnUse"
                        >
                            <path
                                d="M48 0H0V48"
                                fill="none"
                                stroke="var(--line)"
                            />
                        </pattern>
                    </defs>
                    <rect width="800" height="900" fill="url(#grid)" />
                    <g transform="translate(400 450)">
                        <ellipse
                            rx="300"
                            ry="122"
                            fill="none"
                            stroke="var(--line)"
                            transform="rotate(-24)"
                        />
                        <ellipse
                            rx="210"
                            ry="86"
                            fill="none"
                            stroke="var(--line)"
                            transform="rotate(-24)"
                            strokeDasharray="2 6"
                        />
                        <circle
                            r="64"
                            fill="var(--bg-2)"
                            stroke="var(--line-strong)"
                        />
                        <circle
                            r="28"
                            fill="var(--bg-0)"
                            stroke="var(--line)"
                        />
                        <circle cx="262" cy="-118" r="7" fill="var(--accent)" />
                        <circle cx="-192" cy="70" r="4" fill="var(--dept-management)" />
                        <circle cx="120" cy="96" r="4" fill="var(--dept-creative)" />
                        <circle cx="-60" cy="-96" r="4" fill="var(--dept-production)" />
                        <circle cx="190" cy="-4" r="4" fill="var(--dept-advertising)" />
                    </g>
                </svg>
                <p className="absolute start-10 bottom-10 text-12 text-ink-3">
                    {t("app.tagline")}
                </p>
            </aside>
        </div>
    );
}
