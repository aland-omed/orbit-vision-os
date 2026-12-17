import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import * as fontkit from "fontkit";

export const FONTS_DIR = fileURLToPath(new URL("../fonts", import.meta.url));

/** Self-hosted OFL fonts (rtl-rendering skill). Variable fonts cover every weight. */
export const FONT_FACES = [
    { family: "Inter", file: "InterVariable.ttf", weights: "100 900" },
    { family: "Vazirmatn", file: "VazirmatnVariable.ttf", weights: "100 900" },
    {
        family: "Noto Naskh Arabic",
        file: "NotoNaskhArabicVariable.ttf",
        weights: "400 700",
    },
    {
        family: "Noto Sans Arabic",
        file: "NotoSansArabicVariable.ttf",
        weights: "100 900",
    },
] as const;

export const FONT_ORIGIN = "https://render.local";

/** Kurdish Sorani letters that general Arabic fonts often miss. */
export const KURDISH_LETTERS = [
    { char: "ڤ", codePoint: 0x06a4 },
    { char: "ۆ", codePoint: 0x06c6 },
    { char: "ێ", codePoint: 0x06ce },
    { char: "ڕ", codePoint: 0x0695 },
    { char: "ڵ", codePoint: 0x06b5 },
    { char: "ە", codePoint: 0x06d5 },
] as const;

export function fontFaceCss(): string {
    return FONT_FACES.map(
        (f) =>
            `@font-face{font-family:"${f.family}";src:url("${FONT_ORIGIN}/fonts/${f.file}") format("truetype");font-weight:${f.weights};font-display:block;}`,
    ).join("\n");
}

export function fontFile(name: string): Buffer | null {
    const face = FONT_FACES.find((f) => f.file === name);
    return face ? readFileSync(join(FONTS_DIR, face.file)) : null;
}

function openFont(file: string, dir: string = FONTS_DIR): fontkit.Font {
    const font = fontkit.create(readFileSync(join(dir, file)));
    if ("fonts" in font)
        throw new Error(`${file} is a collection; expected a single font`);
    return font;
}

export type CoverageRow = {
    family: string;
    file: string;
    missing: string[];
    checked: number;
};

/** Characters of `text` (excluding whitespace) that the font has no glyph for. */
export function coverage(
    text: string,
    families: readonly string[] = FONT_FACES.map((f) => f.family),
): CoverageRow[] {
    const chars = [
        ...new Set([...text.normalize("NFC")].filter((c) => !/\s/u.test(c))),
    ];
    return FONT_FACES.filter((f) => families.includes(f.family)).map((f) => {
        const font = openFont(f.file);
        const missing = chars.filter(
            (c) => !font.hasGlyphForCodePoint(c.codePointAt(0) ?? 0),
        );
        return {
            family: f.family,
            file: f.file,
            missing,
            checked: chars.length,
        };
    });
}

/** cmap report for the six Kurdish letters in every font file that is present. */
export function kurdishCmapReport(
    dir: string = FONTS_DIR,
): {
    family: string;
    file: string;
    letters: { char: string; codePoint: string; glyph: boolean }[];
}[] {
    return FONT_FACES.filter((f) => existsSync(join(dir, f.file))).flatMap(
        (f) => {
            let font: fontkit.Font;
            try {
                font = openFont(f.file, dir);
            } catch {
                return []; // unreadable or corrupt: reported as missing Kurdish letters, not a crash
            }
            return [
                {
                    family: f.family,
                    file: f.file,
                    letters: KURDISH_LETTERS.map((l) => ({
                        char: l.char,
                        codePoint: `U+${l.codePoint.toString(16).toUpperCase().padStart(4, "0")}`,
                        glyph: font.hasGlyphForCodePoint(l.codePoint),
                    })),
                },
            ];
        },
    );
}
