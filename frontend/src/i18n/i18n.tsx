import {
    createContext,
    Fragment,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
} from "react";
import { ar } from "./ar";
import { ckb } from "./ckb";
import { en, type MessageKey, type Messages } from "./en";
import { type PluralKey, pluralMessage } from "./plurals";

export const LOCALES = ["en", "ckb", "ar"] as const;
export type Locale = (typeof LOCALES)[number];

const catalogs: Record<Locale, Messages> = { en, ckb, ar };

/** Each locale's own name, shown in the switcher regardless of the current language. */
export const LOCALE_NAMES: Record<Locale, string> = {
    en: "English",
    ckb: "کوردی (سۆرانی)",
    ar: "العربية",
};

export const RTL_LOCALES: ReadonlySet<Locale> = new Set(["ckb", "ar"]);
const STORAGE_KEY = "orbit.locale";

export function isLocale(value: unknown): value is Locale {
    return (
        typeof value === "string" &&
        (LOCALES as readonly string[]).includes(value)
    );
}

export type Translate = (
    key: MessageKey,
    values?: Record<string, string | number>,
) => string;

export function translate(
    locale: Locale,
    key: MessageKey,
    values?: Record<string, string | number>,
): string {
    const template = catalogs[locale][key] ?? en[key] ?? key;
    if (!values) return template;
    return template.replace(/\{(\w+)\}/g, (match, name: string) =>
        name in values ? String(values[name]) : match,
    );
}

/** Western Arabic digits in every locale (the agency default, docs/UI-UX.md and rtl-rendering). */
/** The agency's clock. Every displayed time uses it, whatever the viewing device's timezone. */
export const AGENCY_TIME_ZONE = "Asia/Baghdad";

export function intlLocale(locale: Locale): string {
    return `${locale}-u-nu-latn`;
}

interface I18nValue {
    locale: Locale;
    dir: "ltr" | "rtl";
    /** A choice made on this device (persisted); the account's locale is applied with `persist: false`. */
    setLocale: (locale: Locale, options?: { persist?: boolean }) => void;
    /** True when the person picked a language on this device. */
    chosenOnDevice: boolean;
    t: Translate;
    /** Like `t`, but placeholders may be React nodes (a code chip, a link). */
    tRich: (key: MessageKey, values: Record<string, ReactNode>) => ReactNode;
    /** Translation when the key exists, otherwise the fallback (role and department names from rows). */
    tMaybe: (key: string, fallback: string) => string;
    /** Plural-aware message (Intl.PluralRules): `{count}` is the formatted number. */
    tCount: (key: PluralKey, count: number) => string;
    formatTime: (iso: string) => string;
    formatDateTime: (iso: string) => string;
    formatUsd: (decimal: string) => string;
    formatNumber: (n: number, fractionDigits?: number) => string;
}

const I18nContext = createContext<I18nValue | null>(null);

function storedLocale(): Locale | null {
    try {
        const value = window.localStorage.getItem(STORAGE_KEY);
        return isLocale(value) ? value : null;
    } catch {
        return null;
    }
}

export function I18nProvider({
    children,
    initial,
}: {
    children: ReactNode;
    initial?: Locale;
}) {
    const [locale, setLocaleState] = useState<Locale>(
        () => initial ?? storedLocale() ?? "en",
    );
    const dir = RTL_LOCALES.has(locale) ? "rtl" : "ltr";

    useEffect(() => {
        document.documentElement.lang = locale;
        document.documentElement.dir = dir;
    }, [locale, dir]);

    const [chosenOnDevice, setChosen] = useState(() => storedLocale() !== null);
    const setLocale = useCallback((next: Locale, options?: { persist?: boolean }) => {
        setLocaleState(next);
        if (options?.persist === false) return;
        setChosen(true);
        try {
            window.localStorage.setItem(STORAGE_KEY, next);
        } catch {
            // Storage can be unavailable (private mode); the choice then lasts for this tab only.
        }
    }, []);

    const value = useMemo<I18nValue>(() => {
        const tag = intlLocale(locale);
        const time = new Intl.DateTimeFormat(tag, {
            timeZone: AGENCY_TIME_ZONE,
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
            hourCycle: "h23",
        });
        const dateTime = new Intl.DateTimeFormat(tag, {
            timeZone: AGENCY_TIME_ZONE,
            year: "numeric",
            month: "short",
            day: "2-digit",
            hour: "2-digit",
            minute: "2-digit",
            hourCycle: "h23",
        });
        const number = new Intl.NumberFormat(tag);
        // USD is written "$1,234.56" in every locale (the agency bills in dollars), as an isolated
        // left-to-right run so it reads correctly inside Sorani and Arabic sentences.
        const usd = new Intl.NumberFormat("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const usdFine = new Intl.NumberFormat("en-US", { minimumFractionDigits: 4, maximumFractionDigits: 4 });
        const dollars = (n: number, f: Intl.NumberFormat) => `\u2066${n < 0 ? "-" : ""}$${f.format(Math.abs(n))}\u2069`;
        const safeDate = (iso: string, f: Intl.DateTimeFormat) => {
            const d = new Date(iso);
            return Number.isNaN(d.getTime()) ? iso : f.format(d);
        };
        return {
            locale,
            dir,
            setLocale,
            chosenOnDevice,
            t: (key, values) => translate(locale, key, values),
            tRich: (key, values) => {
                const template = translate(locale, key);
                const parts = template.split(/(\{\w+\})/g);
                return parts.map((part, i) => {
                    const name = /^\{(\w+)\}$/.exec(part)?.[1];
                    return <Fragment key={i}>{name !== undefined && name in values ? values[name] : part}</Fragment>;
                });
            },
            tMaybe: (key, fallback) =>
                key in en ? translate(locale, key as MessageKey) : fallback,
            formatTime: (iso) => safeDate(iso, time),
            formatDateTime: (iso) => safeDate(iso, dateTime),
            formatUsd: (decimal) => {
                const n = Number(decimal);
                if (!Number.isFinite(n)) return decimal;
                // Sub-cent amounts are real spend; show them instead of rounding to $0.00.
                return n !== 0 && Math.abs(n) < 0.01 ? dollars(n, usdFine) : dollars(n, usd);
            },
            formatNumber: (n, fractionDigits) =>
                fractionDigits === undefined
                    ? number.format(n)
                    : new Intl.NumberFormat(tag, {
                          minimumFractionDigits: fractionDigits,
                          maximumFractionDigits: fractionDigits,
                      }).format(n),
            tCount: (key, count) => pluralMessage(locale, key, count, number.format(count)),
        };
    }, [locale, dir, setLocale, chosenOnDevice]);

    return (
        <I18nContext.Provider value={value}>{children}</I18nContext.Provider>
    );
}

export function useI18n(): I18nValue {
    const value = useContext(I18nContext);
    if (!value) throw new Error("useI18n outside I18nProvider");
    return value;
}
