import type { Locale } from "./i18n";

/** Plural messages per locale, selected with Intl.PluralRules (Arabic has six forms). */
type Forms = Partial<Record<Intl.LDMLPluralRule, string>> & { other: string };

export const PLURALS = {
    "office.stepsWaiting": {
        en: { one: "{count} step waiting", other: "{count} steps waiting" },
        ckb: {
            one: "{count} هەنگاو چاوەڕێیە",
            other: "{count} هەنگاو چاوەڕێن",
        },
        ar: {
            zero: "لا خطوات بالانتظار",
            one: "خطوة واحدة بالانتظار",
            two: "خطوتان بالانتظار",
            few: "{count} خطوات بالانتظار",
            many: "{count} خطوة بالانتظار",
            other: "{count} خطوة بالانتظار",
        },
    },
    "office.stepsOpen": {
        en: {
            one: "{count} step in progress",
            other: "{count} steps in progress",
        },
        ckb: {
            one: "{count} هەنگاو لە ئارادایە",
            other: "{count} هەنگاو لە ئارادان",
        },
        ar: {
            zero: "لا خطوات جارية",
            one: "خطوة واحدة جارية",
            two: "خطوتان جاريتان",
            few: "{count} خطوات جارية",
            many: "{count} خطوة جارية",
            other: "{count} خطوة جارية",
        },
    },
    "office.stepsWorking": {
        en: { one: "{count} step working", other: "{count} steps working" },
        ckb: {
            one: "{count} هەنگاو کار دەکات",
            other: "{count} هەنگاو کار دەکەن",
        },
        ar: {
            zero: "لا خطوات تعمل",
            one: "خطوة واحدة تعمل",
            two: "خطوتان تعملان",
            few: "{count} خطوات تعمل",
            many: "{count} خطوة تعمل",
            other: "{count} خطوة تعمل",
        },
    },
    "office.subagents": {
        en: { one: "{count} subagent", other: "{count} subagents" },
        ckb: { one: "{count} ژێرئاژانت", other: "{count} ژێرئاژانت" },
        ar: {
            zero: "لا وكلاء فرعيين",
            one: "وكيل فرعي واحد",
            two: "وكيلان فرعيان",
            few: "{count} وكلاء فرعيين",
            many: "{count} وكيلًا فرعيًا",
            other: "{count} وكيل فرعي",
        },
    },
    "office.approvalsWaiting": {
        en: {
            one: "{count} approval waiting",
            other: "{count} approvals waiting",
        },
        ckb: {
            one: "{count} پەسەندکردن چاوەڕێیە",
            other: "{count} پەسەندکردن چاوەڕێن",
        },
        ar: {
            zero: "لا موافقات بالانتظار",
            one: "موافقة واحدة بالانتظار",
            two: "موافقتان بالانتظار",
            few: "{count} موافقات بالانتظار",
            many: "{count} موافقة بالانتظار",
            other: "{count} موافقة بالانتظار",
        },
    },
} satisfies Record<string, Record<Locale, Forms>>;

export type PluralKey = keyof typeof PLURALS;

export function pluralMessage(
    locale: Locale,
    key: PluralKey,
    count: number,
    formatted: string,
): string {
    const forms: Forms = PLURALS[key][locale];
    // "-u-nu-latn" keeps Western digits; the plural category depends only on the number.
    const category = new Intl.PluralRules(locale).select(count);
    return (forms[category] ?? forms.other).replace("{count}", formatted);
}
