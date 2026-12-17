import sharp, { type OverlayOptions, type Sharp } from "sharp";
import { describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { loadEnv } from "./env.js";
import {
    deltaE2000,
    hexToLab,
    measurePixels,
    QaPixelsRequestSchema,
} from "./qa.js";

// p3.qa pixel measurements. Every defect fixture below is crafted from the clean fixture by one change, and each must
// fail the check it targets while the clean fixture passes.

const BG = "#121417";
const GOLD = "#e8b04b";
const TEXT = "#f4efe6";

/** An asymmetric logo (a gold L with a notch and a dot) on a transparent 200x120 canvas: no symmetry to hide a shift. */
async function logoPng(variant: "brand" | "other" = "brand"): Promise<Buffer> {
    const svg =
        variant === "brand"
            ? `<svg xmlns="http://www.w3.org/2000/svg" width="200" height="120"><rect x="10" y="10" width="40" height="100" fill="#cccccc"/><rect x="10" y="70" width="120" height="40" fill="#cccccc"/><circle cx="160" cy="30" r="18" fill="#ffffff"/></svg>`
            : `<svg xmlns="http://www.w3.org/2000/svg" width="200" height="120"><circle cx="100" cy="60" r="50" fill="#2a9d8f"/><rect x="80" y="20" width="40" height="80" fill="#e63946"/></svg>`;
    return sharp(Buffer.from(svg)).png().toBuffer();
}

const BOX = { x: 40, y: 40, width: 200, height: 120 };

/** A 600x600 canvas in the brand background, a gold bar (the "primary") and light text block, the logo drawn at `at`. */
async function canvas(
    opts: {
        at?: { x: number; y: number };
        logo?: Buffer | null;
        primary?: string;
        background?: string;
        size?: number;
    } = {},
): Promise<Buffer> {
    const size = opts.size ?? 600;
    const layers: OverlayOptions[] = [
        {
            input: {
                create: {
                    width: 300,
                    height: 40,
                    channels: 3,
                    background: opts.primary ?? GOLD,
                },
            },
            left: 40,
            top: 480,
        },
        {
            input: {
                create: {
                    width: 260,
                    height: 30,
                    channels: 3,
                    background: TEXT,
                },
            },
            left: 40,
            top: 300,
        },
    ];
    if (opts.logo !== null) {
        const at = opts.at ?? { x: BOX.x, y: BOX.y };
        layers.push({
            input: opts.logo ?? (await logoPng()),
            left: at.x,
            top: at.y,
        });
    }
    return sharp({
        create: {
            width: size,
            height: size,
            channels: 3,
            background: opts.background ?? BG,
        },
    })
        .composite(layers)
        .png()
        .toBuffer();
}

const COLORS = [
    { key: "primary", hex: GOLD, max_delta_e: 3, min_coverage: 0.0002 },
    { key: "background", hex: BG, max_delta_e: 3, min_coverage: 0.05 },
    { key: "text", hex: TEXT, max_delta_e: 3, min_coverage: 0.0002 },
];

async function measure(
    image: Buffer,
    o: {
        logo?: Buffer;
        box?: typeof BOX;
        width?: number;
        height?: number;
        colors?: typeof COLORS;
    } = {},
) {
    const logo = o.logo ?? (await logoPng());
    return measurePixels(
        QaPixelsRequestSchema.parse({
            image_base64: image.toString("base64"),
            expected: { width: o.width ?? 600, height: o.height ?? 600 },
            logo: {
                image_base64: logo.toString("base64"),
                box: o.box ?? BOX,
                min_correlation: 0.9,
                max_mad: 0.1,
            },
            colors: o.colors ?? COLORS,
        }),
    );
}

describe("CIEDE2000", () => {
    it("matches the published test pairs of Sharma, Wu and Dalal (2005)", () => {
        expect(
            deltaE2000([50, 2.6772, -79.7751], [50, 0, -82.7485]),
        ).toBeCloseTo(2.0425, 3);
        expect(
            deltaE2000([50, 3.1571, -77.2803], [50, 0, -82.7485]),
        ).toBeCloseTo(2.8615, 3);
        expect(
            deltaE2000(
                [60.2574, -34.0099, 36.2677],
                [60.4626, -34.1751, 39.4387],
            ),
        ).toBeCloseTo(1.2644, 3);
        expect(deltaE2000([50, 2.5, 0], [73, 25, -18])).toBeCloseTo(27.1492, 3);
    });

    it("is zero for the same colour and large for a different hue", () => {
        expect(deltaE2000(hexToLab(GOLD), hexToLab(GOLD))).toBe(0);
        expect(deltaE2000(hexToLab(GOLD), hexToLab("#d62828"))).toBeGreaterThan(
            20,
        );
        expect(
            deltaE2000(hexToLab("#0b6e4f"), hexToLab("#0b6e50")),
        ).toBeLessThan(1);
    });
});

describe("pixel measurements", () => {
    it("passes the clean fixture: logo found in its box, brand colours present, size as expected", async () => {
        const m = await measure(await canvas());
        expect(m.dimensions).toEqual({
            width: 600,
            height: 600,
            matches: true,
        });
        expect(m.logo).toMatchObject({
            passed: true,
            reason: null,
            box_inside_image: true,
        });
        expect(m.logo!.correlation).toBeGreaterThanOrEqual(0.9);
        expect(m.logo!.crop_png_base64!.length).toBeGreaterThan(20);
        expect(m.colors.map((c) => [c.key, c.passed])).toEqual([
            ["primary", true],
            ["background", true],
            ["text", true],
        ]);
        expect(
            m.colors.find((c) => c.key === "primary")!.nearest_delta_e,
        ).toBeLessThan(0.5);
    });

    it("DEFECT wrong logo position: the logo is drawn 300 px away from its declared box", async () => {
        const m = await measure(await canvas({ at: { x: 340, y: 340 } }));
        expect(m.logo).toMatchObject({ passed: false, reason: "region_blank" });
    });

    it("DEFECT logo shifted by half its width: the box holds only part of it", async () => {
        const m = await measure(
            await canvas({ at: { x: BOX.x + 100, y: BOX.y } }),
        );
        expect(m.logo!.passed).toBe(false);
    });

    it("DEFECT wrong logo: another mark sits in the box", async () => {
        const m = await measure(await canvas({ logo: await logoPng("other") }));
        expect(m.logo).toMatchObject({
            passed: false,
            reason: "logo_not_found_in_region",
        });
        expect(m.logo!.correlation).toBeLessThan(0.9);
    });

    it("DEFECT missing logo: the box is empty", async () => {
        const m = await measure(await canvas({ logo: null }));
        expect(m.logo).toMatchObject({ passed: false, reason: "region_blank" });
    });

    it("DEFECT box outside the image is reported, not clamped", async () => {
        const m = await measure(await canvas(), {
            box: { x: 500, y: 500, width: 200, height: 120 },
        });
        expect(m.logo).toMatchObject({
            passed: false,
            reason: "box_outside_image",
            box_inside_image: false,
        });
    });

    it("DEFECT off-brand colour: the primary is red instead of the brand gold", async () => {
        const m = await measure(await canvas({ primary: "#d62828" }));
        const primary = m.colors.find((c) => c.key === "primary")!;
        expect(primary.passed).toBe(false);
        expect(primary.coverage).toBe(0);
        expect(primary.nearest_delta_e).toBeGreaterThan(3);
        expect(m.colors.find((c) => c.key === "background")!.passed).toBe(true);
    });

    it("DEFECT off-brand background", async () => {
        const m = await measure(await canvas({ background: "#1d3557" }));
        expect(m.colors.find((c) => c.key === "background")!.passed).toBe(
            false,
        );
    });

    it("DEFECT wrong size: the file is 600x600 but 540x675 was expected", async () => {
        const m = await measure(await canvas(), { width: 540, height: 675 });
        expect(m.dimensions).toEqual({
            width: 600,
            height: 600,
            matches: false,
        });
    });

    it("a colour that differs only slightly (delta E below the tolerance) still passes", async () => {
        const m = await measure(await canvas({ primary: "#e8b04c" }));
        expect(m.colors.find((c) => c.key === "primary")!.passed).toBe(true);
    });

    it("refuses an image that is not a decodable still", async () => {
        await expect(
            measurePixels(
                QaPixelsRequestSchema.parse({
                    image_base64: Buffer.from("not an image at all").toString(
                        "base64",
                    ),
                    expected: { width: 1, height: 1 },
                    colors: [],
                }),
            ),
        ).rejects.toThrow(/decode/);
    });
});

describe("POST /qa/pixels", () => {
    const env = loadEnv({ ORBIT_SERVICE_TOKEN: "t".repeat(64) });
    const headers = {
        authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}`,
        "content-type": "application/json",
    };

    it("needs the service token, validates the body and answers measurements in the envelope", async () => {
        const app = createApp(env);
        expect(
            (await app.request("/qa/pixels", { method: "POST", body: "{}" }))
                .status,
        ).toBe(401);
        expect(
            (
                await app.request("/qa/pixels", {
                    method: "POST",
                    headers,
                    body: JSON.stringify({ image_base64: "AAAAAAAA" }),
                })
            ).status,
        ).toBe(422);

        const body = {
            image_base64: (await canvas()).toString("base64"),
            expected: { width: 600, height: 600 },
            logo: {
                image_base64: (await logoPng()).toString("base64"),
                box: BOX,
                min_correlation: 0.9,
                max_mad: 0.1,
            },
            colors: COLORS,
        };
        const res = await app.request("/qa/pixels", {
            method: "POST",
            headers,
            body: JSON.stringify(body),
        });
        expect(res.status).toBe(200);
        const json = await res.json();
        expect(json).toMatchObject({
            ok: true,
            error: null,
            data: { dimensions: { matches: true }, logo: { passed: true } },
        });

        const bad = await app.request("/qa/pixels", {
            method: "POST",
            headers,
            body: JSON.stringify({
                ...body,
                image_base64: Buffer.from("garbage bytes!").toString("base64"),
            }),
        });
        expect(bad.status).toBe(422);
        expect((await bad.json()).error.code).toBe("invalid_input");
    });
});
