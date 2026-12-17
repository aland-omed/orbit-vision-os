// Calendar date math on plain YYYY-MM-DD strings (no clock time, no time zone): the same days the API stores.

export type WeekStart = 0 | 1 | 6;

const pad = (n: number) => String(n).padStart(2, "0");

export const toIso = (d: Date) => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;

export const parseIso = (iso: string) => {
    const [y, m, d] = iso.split("-").map(Number) as [number, number, number];
    return new Date(Date.UTC(y, m - 1, d));
};

export const addDays = (iso: string, days: number) => {
    const d = parseIso(iso);
    d.setUTCDate(d.getUTCDate() + days);
    return toIso(d);
};

/** First day of the month containing `iso`, moved by `months`. */
export const addMonths = (iso: string, months: number) => {
    const d = parseIso(iso);
    return toIso(new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + months, 1)));
};

/** In RTL locales (Kurdish Sorani, Arabic) the week starts on Saturday; otherwise on Monday. */
export const weekStartFor = (dir: "ltr" | "rtl"): WeekStart => (dir === "rtl" ? 6 : 1);

export const startOfWeek = (iso: string, weekStart: WeekStart) => {
    const dow = parseIso(iso).getUTCDay();
    return addDays(iso, -((dow - weekStart + 7) % 7));
};

/** Seven consecutive days from the week start. */
export const weekDays = (iso: string, weekStart: WeekStart) => {
    const first = startOfWeek(iso, weekStart);
    return Array.from({ length: 7 }, (_, i) => addDays(first, i));
};

/** Whole weeks covering the month of `iso`. */
export const monthGrid = (iso: string, weekStart: WeekStart) => {
    const first = addMonths(iso, 0);
    const last = addDays(addMonths(iso, 1), -1);
    const weeks: string[][] = [];
    for (let day = startOfWeek(first, weekStart); day <= last; day = addDays(day, 7)) weeks.push(weekDays(day, weekStart));
    return weeks;
};

export const sameMonth = (a: string, b: string) => a.slice(0, 7) === b.slice(0, 7);
