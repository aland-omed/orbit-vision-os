import sharp, { type OverlayOptions, type Sharp } from "sharp";
import { z } from "zod";

// Pixel measurements for p3.qa (docs/API-CONTRACTS.md "Phase 3 QA"). The service measures; Laravel decides what the
// thresholds are and stores the result. Nothing here reads a template or touches the network.

const MAX_IMAGE_BYTES = 20 * 1024 * 1024;
const B64 = z
    .string()
    .min(8)
    .regex(/^[A-Za-z0-9+/]+={0,2}$/);

export const QaPixelsRequestSchema = z
    .object({
        image_base64: B64,
        expected: z
            .object({
                width: z.number().int().min(1).max(8192),
                height: z.number().int().min(1).max(8192),
            })
            .strict(),
        logo: z
            .object({
                image_base64: B64,
                box: z
                    .object({
                        x: z.number(),
                        y: z.number(),
                        width: z.number().positive(),
                        height: z.number().positive(),
                    })
                    .strict(),
                min_correlation: z.number().min(0).max(1),
                max_mad: z.number().min(0).max(1),
            })
            .strict()
            .optional(),
        colors: z
            .array(
                z
                    .object({
                        key: z.string().regex(/^[a-z_]{1,24}$/),
                        hex: z.string().regex(/^#[0-9a-fA-F]{6}$/),
                        max_delta_e: z.number().min(0).max(100),
                        min_coverage: z.number().min(0).max(1),
                    })
                    .strict(),
            )
            .max(8)
            .default([]),
    })
    .strict();
export type QaPixelsRequest = z.infer<typeof QaPixelsRequestSchema>;

export class QaInputError extends Error {}

// --- CIEDE2000 (Sharma, Wu, Dalal 2005) on sRGB (D65) ---------------------------------------------------------------

type Lab = readonly [number, number, number];

function srgbToLab(r: number, g: number, b: number): Lab {
    const lin = (c: number) => {
        const v = c / 255;
        return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    };
    const [R, G, B] = [lin(r), lin(g), lin(b)];
    const x = (0.4124564 * R + 0.3575761 * G + 0.1804375 * B) / 0.95047;
    const y = 0.2126729 * R + 0.7151522 * G + 0.072175 * B;
    const z = (0.0193339 * R + 0.119192 * G + 0.9503041 * B) / 1.08883;
    const f = (t: number) =>
        t > 216 / 24389 ? Math.cbrt(t) : ((24389 / 27) * t + 16) / 116;
    const [fx, fy, fz] = [f(x), f(y), f(z)];
    return [116 * fy - 16, 500 * (fx - fy), 200 * (fy - fz)];
}

const rad = (d: number) => (d * Math.PI) / 180;
const deg = (r: number) => (r * 180) / Math.PI;

export function deltaE2000(a: Lab, b: Lab): number {
    const [L1, a1, b1] = a;
    const [L2, a2, b2] = b;
    const C1 = Math.hypot(a1, b1);
    const C2 = Math.hypot(a2, b2);
    const Cbar = (C1 + C2) / 2;
    const G = 0.5 * (1 - Math.sqrt(Cbar ** 7 / (Cbar ** 7 + 25 ** 7)));
    const ap1 = (1 + G) * a1;
    const ap2 = (1 + G) * a2;
    const Cp1 = Math.hypot(ap1, b1);
    const Cp2 = Math.hypot(ap2, b2);
    const hp = (y: number, x: number) =>
        y === 0 && x === 0 ? 0 : (deg(Math.atan2(y, x)) + 360) % 360;
    const hp1 = hp(b1, ap1);
    const hp2 = hp(b2, ap2);
    const dLp = L2 - L1;
    const dCp = Cp2 - Cp1;
    let dhp = 0;
    if (Cp1 * Cp2 !== 0) {
        dhp = hp2 - hp1;
        if (dhp > 180) dhp -= 360;
        else if (dhp < -180) dhp += 360;
    }
    const dHp = 2 * Math.sqrt(Cp1 * Cp2) * Math.sin(rad(dhp / 2));
    const Lbp = (L1 + L2) / 2;
    const Cbp = (Cp1 + Cp2) / 2;
    let hbp = hp1 + hp2;
    if (Cp1 * Cp2 !== 0) {
        if (Math.abs(hp1 - hp2) > 180) hbp += hp1 + hp2 < 360 ? 360 : -360;
        hbp /= 2;
    }
    const T =
        1 -
        0.17 * Math.cos(rad(hbp - 30)) +
        0.24 * Math.cos(rad(2 * hbp)) +
        0.32 * Math.cos(rad(3 * hbp + 6)) -
        0.2 * Math.cos(rad(4 * hbp - 63));
    const dTheta = 30 * Math.exp(-(((hbp - 275) / 25) ** 2));
    const Rc = 2 * Math.sqrt(Cbp ** 7 / (Cbp ** 7 + 25 ** 7));
    const Sl = 1 + (0.015 * (Lbp - 50) ** 2) / Math.sqrt(20 + (Lbp - 50) ** 2);
    const Sc = 1 + 0.045 * Cbp;
    const Sh = 1 + 0.015 * Cbp * T;
    const Rt = -Math.sin(rad(2 * dTheta)) * Rc;
    return Math.sqrt(
        (dLp / Sl) ** 2 +
            (dCp / Sc) ** 2 +
            (dHp / Sh) ** 2 +
            Rt * (dCp / Sc) * (dHp / Sh),
    );
}

export function hexToLab(hex: string): Lab {
    const n = Number.parseInt(hex.slice(1), 16);
    return srgbToLab((n >> 16) & 255, (n >> 8) & 255, n & 255);
}

const toHex = (r: number, g: number, b: number) =>
    `#${[r, g, b].map((v) => v.toString(16).padStart(2, "0")).join("")}`;

// --- Image helpers --------------------------------------------------------------------------------------------------

function decodeBase64(b64: string, what: string): Buffer {
    const bytes = Buffer.from(b64, "base64");
    if (bytes.length === 0 || bytes.length > MAX_IMAGE_BYTES)
        throw new QaInputError(
            `${what} is empty or larger than ${MAX_IMAGE_BYTES} bytes`,
        );
    return bytes;
}

async function rawRgba(
    input: Sharp,
): Promise<{ data: Buffer; width: number; height: number }> {
    const { data, info } = await input
        .ensureAlpha()
        .raw()
        .toBuffer({ resolveWithObject: true });
    return { data, width: info.width, height: info.height };
}

async function open(
    bytes: Buffer,
    what: string,
): Promise<{ img: Sharp; width: number; height: number }> {
    try {
        const img = sharp(bytes, {
            limitInputPixels: 80_000_000,
            failOn: "error",
        });
        const meta = await img.metadata();
        if (!meta.width || !meta.height) throw new Error("no size");
        if ((meta.pages ?? 1) > 1) throw new Error("animated");
        return { img, width: meta.width, height: meta.height };
    } catch {
        throw new QaInputError(
            `${what} is not a single still image the service can decode`,
        );
    }
}

/** The most frequent colour of the pixels, 4 bits per channel buckets, averaged inside the winning bucket. */
function dominantColor(rgba: Buffer): [number, number, number] {
    const buckets = new Map<
        number,
        { n: number; r: number; g: number; b: number }
    >();
    for (let i = 0; i < rgba.length; i += 4) {
        if (rgba[i + 3]! < 128) continue;
        const key =
            ((rgba[i]! >> 4) << 8) |
            ((rgba[i + 1]! >> 4) << 4) |
            (rgba[i + 2]! >> 4);
        const e = buckets.get(key) ?? { n: 0, r: 0, g: 0, b: 0 };
        e.n++;
        e.r += rgba[i]!;
        e.g += rgba[i + 1]!;
        e.b += rgba[i + 2]!;
        buckets.set(key, e);
    }
    let best: { n: number; r: number; g: number; b: number } | undefined;
    for (const e of buckets.values()) if (!best || e.n > best.n) best = e;
    return best
        ? [
              Math.round(best.r / best.n),
              Math.round(best.g / best.n),
              Math.round(best.b / best.n),
          ]
        : [255, 255, 255];
}

const luminance = (r: number, g: number, b: number) =>
    (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;

/** Pearson correlation and mean absolute difference of two equal-length vectors. */
export function compare(
    a: Float64Array,
    b: Float64Array,
): { correlation: number; mad: number; stdA: number; stdB: number } {
    const n = a.length;
    let ma = 0;
    let mb = 0;
    for (let i = 0; i < n; i++) {
        ma += a[i]!;
        mb += b[i]!;
    }
    ma /= n;
    mb /= n;
    let sab = 0;
    let saa = 0;
    let sbb = 0;
    let mad = 0;
    for (let i = 0; i < n; i++) {
        const da = a[i]! - ma;
        const db = b[i]! - mb;
        sab += da * db;
        saa += da * da;
        sbb += db * db;
        mad += Math.abs(a[i]! - b[i]!);
    }
    const stdA = Math.sqrt(saa / n);
    const stdB = Math.sqrt(sbb / n);
    const correlation = saa === 0 || sbb === 0 ? 0 : sab / Math.sqrt(saa * sbb);
    return { correlation, mad: mad / n, stdA, stdB };
}

const GRID = 48;
/** Below this standard deviation (of 0..1 luminance) a picture is flat: correlation means nothing. */
const MIN_STD = 0.02;

async function thumbnail(img: Sharp): Promise<{ lum: Float64Array }> {
    const { data } = await rawRgba(
        img
            .resize(GRID, GRID, { fit: "fill", kernel: "lanczos3" })
            .flatten({ background: "#ffffff" }),
    );
    const lum = new Float64Array(GRID * GRID);
    for (let i = 0; i < GRID * GRID; i++)
        lum[i] = luminance(data[i * 4]!, data[i * 4 + 1]!, data[i * 4 + 2]!);
    return { lum };
}

async function evidencePng(img: Sharp): Promise<string> {
    const buf = await img
        .resize({
            width: 160,
            height: 160,
            fit: "inside",
            withoutEnlargement: true,
        })
        .png({ palette: true, colours: 64 })
        .toBuffer();
    return buf.toString("base64");
}

// --- Checks ---------------------------------------------------------------------------------------------------------

async function checkLogo(
    image: Buffer,
    size: { width: number; height: number },
    logo: NonNullable<QaPixelsRequest["logo"]>,
) {
    const x = Math.round(logo.box.x);
    const y = Math.round(logo.box.y);
    const w = Math.round(logo.box.width);
    const h = Math.round(logo.box.height);
    const inside =
        x >= 0 &&
        y >= 0 &&
        w >= 1 &&
        h >= 1 &&
        x + w <= size.width &&
        y + h <= size.height;
    const base = {
        box_inside_image: inside,
        background_hex: null as string | null,
        correlation: 0,
        mad: 1,
        crop_png_base64: null as string | null,
        expected_png_base64: null as string | null,
    };
    if (!inside) return { ...base, passed: false, reason: "box_outside_image" };

    const cropPng = await sharp(image)
        .extract({ left: x, top: y, width: w, height: h })
        .png()
        .toBuffer();
    const crop = await rawRgba(sharp(cropPng));
    const [br, bg, bb] = dominantColor(crop.data);
    const bgHex = toHex(br, bg, bb);

    const source = await open(decodeBase64(logo.image_base64, "logo"), "logo");
    // The template draws the logo with object-fit: contain, centred in its region; do the same, then lay it on the
    // background colour the crop actually has (a transparent logo shows whatever is behind it).
    const fitted = await source.img
        .resize(w, h, {
            fit: "contain",
            background: { r: 0, g: 0, b: 0, alpha: 0 },
        })
        .png()
        .toBuffer();
    const expectedPng = await sharp(fitted)
        .flatten({ background: { r: br, g: bg, b: bb } })
        .png()
        .toBuffer();

    const [a, b] = await Promise.all([
        thumbnail(sharp(cropPng)),
        thumbnail(sharp(expectedPng)),
    ]);
    const m = compare(a.lum, b.lum);
    const evidence = {
        crop_png_base64: await evidencePng(sharp(cropPng)),
        expected_png_base64: await evidencePng(sharp(expectedPng)),
    };
    const common = {
        ...base,
        background_hex: bgHex,
        correlation: round(m.correlation, 4),
        mad: round(m.mad, 4),
        ...evidence,
    };
    if (m.stdB < MIN_STD)
        return { ...common, passed: false, reason: "logo_low_contrast" };
    if (m.stdA < MIN_STD)
        return { ...common, passed: false, reason: "region_blank" };
    const passed =
        m.correlation >= logo.min_correlation && m.mad <= logo.max_mad;
    return {
        ...common,
        passed,
        reason: passed ? null : "logo_not_found_in_region",
    };
}

const round = (v: number, d: number) => Math.round(v * 10 ** d) / 10 ** d;

async function checkColors(image: Buffer, colors: QaPixelsRequest["colors"]) {
    if (colors.length === 0) return [];
    // Nearest-neighbour downsample keeps real colours (no blended values from anti-aliasing at the sampled points).
    const { data, width, height } = await rawRgba(
        sharp(image)
            .resize({ width: 540, withoutEnlargement: true, kernel: "nearest" })
            .flatten({ background: "#ffffff" }),
    );
    const counts = new Map<number, number>();
    for (let i = 0; i < data.length; i += 4) {
        const k = (data[i]! << 16) | (data[i + 1]! << 8) | data[i + 2]!;
        counts.set(k, (counts.get(k) ?? 0) + 1);
    }
    const total = width * height;
    const palette = [...counts.entries()].map(([k, n]) => ({
        k,
        n,
        lab: srgbToLab((k >> 16) & 255, (k >> 8) & 255, k & 255),
    }));
    return colors.map((c) => {
        const target = hexToLab(c.hex);
        let covered = 0;
        let nearest = { delta: Number.POSITIVE_INFINITY, k: 0 };
        for (const p of palette) {
            const d = deltaE2000(target, p.lab);
            if (d <= c.max_delta_e) covered += p.n;
            if (d < nearest.delta) nearest = { delta: d, k: p.k };
        }
        const coverage = covered / total;
        return {
            key: c.key,
            hex: c.hex.toLowerCase(),
            coverage: round(coverage, 5),
            nearest_hex: toHex(
                (nearest.k >> 16) & 255,
                (nearest.k >> 8) & 255,
                nearest.k & 255,
            ),
            nearest_delta_e: round(nearest.delta, 3),
            passed: coverage >= c.min_coverage && coverage > 0,
        };
    });
}

export async function measurePixels(req: QaPixelsRequest) {
    const bytes = decodeBase64(req.image_base64, "image");
    const { width, height } = await open(bytes, "image");
    return {
        dimensions: {
            width,
            height,
            matches:
                width === req.expected.width && height === req.expected.height,
        },
        logo: req.logo
            ? await checkLogo(bytes, { width, height }, req.logo)
            : null,
        colors: await checkColors(bytes, req.colors),
    };
}
