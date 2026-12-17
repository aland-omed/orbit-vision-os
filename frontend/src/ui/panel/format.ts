import { useCallback } from "react";
import { AGENCY_TIME_ZONE, intlLocale, type Locale, useI18n } from "../../i18n/i18n";
import { shortToolName } from "../../office/officeReducer";

/** Sorani month names (Iraqi Kurdish usage), for engines without `ckb` calendar data. */
const CKB_MONTHS = [
    "کانوونی دووەم",
    "شوبات",
    "ئازار",
    "نیسان",
    "ئایار",
    "حوزەیران",
    "تەمموز",
    "ئاب",
    "ئەیلوول",
    "تشرینی یەکەم",
    "تشرینی دووەم",
    "کانوونی یەکەم",
] as const;

/** True when the engine has real month names for `locale` (not "M11" or a bare number). */
function hasMonthNames(locale: Locale): boolean {
    if (Intl.DateTimeFormat.supportedLocalesOf([locale]).length === 0)
        return false;
    const month = new Intl.DateTimeFormat(intlLocale(locale), { month: "long" })
        .formatToParts(new Date(Date.UTC(2026, 10, 15)))
        .find((p) => p.type === "month")?.value;
    return month !== undefined && !/^M?\d+$/.test(month);
}

/** Calendar parts of an instant on the agency clock (Asia/Baghdad). */
function agencyParts(d: Date): { y: number; m: number; d: number } {
    const parts = new Intl.DateTimeFormat("en-US-u-nu-latn", {
        timeZone: AGENCY_TIME_ZONE,
        year: "numeric",
        month: "numeric",
        day: "numeric",
    }).formatToParts(d);
    const get = (t: string) =>
        Number(parts.find((p) => p.type === t)?.value ?? 0);
    return { y: get("year"), m: get("month"), d: get("day") };
}

function sameDay(a: Date, b: Date): boolean {
    const x = agencyParts(a);
    const y = agencyParts(b);
    return x.y === y.y && x.m === y.m && x.d === y.d;
}

/**
 * When something happened, as short as it can be read: the time alone for today, the day and
 * month for this year, the full date otherwise. Western digits in every locale.
 */
export function formatWhen(
    locale: Locale,
    iso: string,
    now: Date = new Date(),
): string {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    const tag = intlLocale(locale);
    const time = new Intl.DateTimeFormat(tag, {
        timeZone: AGENCY_TIME_ZONE,
        hour: "2-digit",
        minute: "2-digit",
        hourCycle: "h23",
    }).format(d);
    if (sameDay(d, now)) return time;
    const ap = agencyParts(d);
    const thisYear = ap.y === agencyParts(now).y;
    if (locale === "ckb" && !hasMonthNames("ckb")) {
        const month = CKB_MONTHS[ap.m - 1] ?? "";
        return `${ap.d}ی ${month}${thisYear ? "" : ` ${ap.y}`}، ${time}`;
    }
    const date = new Intl.DateTimeFormat(tag, {
        timeZone: AGENCY_TIME_ZONE,
        day: "numeric",
        month: "short",
        ...(thisYear ? {} : { year: "numeric" }),
    }).format(d);
    return `${date}${locale === "en" ? "," : "،"} ${time}`;
}

export function useWhen(): (iso: string) => string {
    const { locale } = useI18n();
    return useCallback((iso: string) => formatWhen(locale, iso), [locale]);
}

/** A workflow's name: `ask_<role>` reads as "question to <role>"; others from `workflow.*`. */
export function useWorkflowName(): (key: string) => string {
    const { t, tMaybe } = useI18n();
    return useCallback(
        (key: string) => {
            const role = /^ask_([a-z_]+)$/.exec(key)?.[1];
            if (role)
                return t("workflow.ask", {
                    role: tMaybe(`role.${role}`, role),
                });
            return tMaybe(`workflow.${key}`, humanize(key));
        },
        [t, tMaybe],
    );
}

/** A step's name from `step.<key>`, or its key in words; never shown as a code. */
export function useStepName(): (key: string) => string {
    const { tMaybe } = useI18n();
    return useCallback(
        (key: string) => tMaybe(`step.${key}`, humanize(key)),
        [tMaybe],
    );
}

/** `summary_for_next_role` → "Summary for next role". */
export function humanize(key: string): string {
    const words = key.replace(/[_-]+/g, " ").trim();
    return words === "" ? key : words.charAt(0).toUpperCase() + words.slice(1);
}

/** `mcp__orbit__web_search` → `web_search`, as the office's tool chips show it. */
export const toolName = shortToolName;
