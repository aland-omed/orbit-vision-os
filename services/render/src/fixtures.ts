import sharp from "sharp";
import { z } from "zod";
import { RenderRequestSchema, type RenderRequest } from "./contracts.js";
import { coverage } from "./fonts.js";
import { RenderError, type Renderer } from "./renderer.js";
import {
    TemplateInvalid,
    TemplateNotFound,
    readBlob,
    resolveCommit,
    templateKeys,
} from "./templates.js";

// Fixture runner, docs/API-CONTRACTS.md "Phase 3 templates". Runs every fixtures/<locale>.json of a
// template at every size of template.json, from the pinned commit, and compares with the goldens
// committed in the same folder.

export const LOCALES = ["ckb", "ar", "en"] as const;
export const KINDS = [
    "feed_post",
    "carousel_cover",
    "carousel_slide",
    "story",
    "reel_cover",
] as const;

/** Share of pixels allowed to differ by more than GOLDEN_CHANNEL_DELTA on any channel (0.01%). */
export const GOLDEN_TOLERANCE = 0.0001;
export const GOLDEN_CHANNEL_DELTA = 24;

export const TemplateMetaSchema = z.object({
    key: z.string().regex(/^[a-z0-9_]+$/),
    title: z.string().min(1).max(120),
    kind: z.enum(KINDS),
    sizes: z
        .array(
            z.object({
                w: z.number().int().min(64).max(4096),
                h: z.number().int().min(64).max(4096),
            }),
        )
        .min(1)
        .max(6),
    scale: z.number().int().min(1).max(3),
    locales: z.array(z.enum(LOCALES)).min(1),
    safe_zones: z.record(z.string(), z.number()).optional(),
});
export type TemplateMeta = z.infer<typeof TemplateMetaSchema>;

const FixtureFileSchema = z.object({
    locale: z.enum(LOCALES),
    dir: z.enum(["rtl", "ltr"]),
    params: RenderRequestSchema.shape.params,
});

export type GoldenResult = {
    present: boolean;
    differing_pixels: number;
    total_pixels: number;
    ratio: number;
    status: "pass" | "fail" | "missing";
};

export type FixtureResult = {
    locale: string;
    size: string;
    status: "pass" | "fail";
    failures: string[];
    warnings: string[];
    slot_integrity: {
        equal: boolean;
        slots: { param: string; equal: boolean }[];
    };
    fonts: { custom_only: boolean; system: string[] };
    glyphs: { missing: string[] };
    golden: GoldenResult;
    png_base64?: string;
};

export type FixtureRun = {
    template_key: string;
    template_version: string;
    status: "pass" | "fail";
    passed: number;
    total: number;
    chromium: string;
    results: FixtureResult[];
};

/** Pixels whose RGB channels differ by more than the delta. Different dimensions count as all differing. */
export async function pixelDiff(
    a: Buffer,
    b: Buffer,
    delta = GOLDEN_CHANNEL_DELTA,
): Promise<{ differing: number; total: number }> {
    const [ra, rb] = await Promise.all(
        [a, b].map((x) =>
            sharp(x).removeAlpha().raw().toBuffer({ resolveWithObject: true }),
        ),
    );
    if (!ra || !rb) throw new Error("unreachable");
    if (ra.info.width !== rb.info.width || ra.info.height !== rb.info.height) {
        const total = ra.info.width * ra.info.height;
        return { differing: total, total };
    }
    let differing = 0;
    for (let i = 0; i < ra.data.length; i += 3) {
        if (
            Math.max(
                Math.abs(ra.data[i]! - rb.data[i]!),
                Math.abs(ra.data[i + 1]! - rb.data[i + 1]!),
                Math.abs(ra.data[i + 2]! - rb.data[i + 2]!),
            ) > delta
        ) {
            differing++;
        }
    }
    return { differing, total: ra.data.length / 3 };
}

export async function readMeta(
    repo: string,
    commit: string,
    key: string,
): Promise<TemplateMeta> {
    const raw = await readBlob(repo, commit, `templates/${key}/template.json`);
    if (!raw)
        throw new TemplateNotFound(
            `templates/${key}/template.json does not exist at ${commit.slice(0, 12)}`,
        );
    let json: unknown;
    try {
        json = JSON.parse(raw.toString("utf8"));
    } catch {
        throw new TemplateInvalid(
            `templates/${key}/template.json is not valid JSON at ${commit.slice(0, 12)}`,
        );
    }
    const meta = TemplateMetaSchema.safeParse(json);
    if (!meta.success) {
        throw new TemplateInvalid(
            `templates/${key}/template.json: ${meta.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; ")}`,
        );
    }
    if (meta.data.key !== key)
        throw new TemplateInvalid(
            `templates/${key}/template.json names key ${meta.data.key}`,
        );
    return meta.data;
}

export async function listTemplates(repo: string, version: string) {
    const commit = await resolveCommit(repo, version);
    const out = [];
    for (const key of await templateKeys(repo, commit)) {
        const meta = await readMeta(repo, commit, key);
        const schema = JSON.parse(
            (
                await readBlob(
                    repo,
                    commit,
                    `templates/${key}/params.schema.json`,
                )
            )?.toString("utf8") ?? "null",
        ) as unknown;
        out.push({ ...meta, schema });
    }
    return { commit, templates: out };
}

export const sizeLabel = (w: number, h: number): string => `${w}x${h}`;
export const goldenPath = (key: string, locale: string, size: string): string =>
    `templates/${key}/goldens/${locale}-${size}.png`;

export type RunOptions = { includeImages?: boolean };

export async function runFixtures(
    renderer: Renderer,
    repo: string,
    key: string,
    version: string,
    options: RunOptions = {},
): Promise<FixtureRun & { renders: Map<string, Buffer> }> {
    const commit = await resolveCommit(repo, version);
    const meta = await readMeta(repo, commit, key);
    const results: FixtureResult[] = [];
    const renders = new Map<string, Buffer>();

    for (const locale of meta.locales) {
        const raw = await readBlob(
            repo,
            commit,
            `templates/${key}/fixtures/${locale}.json`,
        );
        const labels = meta.sizes.map((s) => sizeLabel(s.w, s.h));
        const failAll = (failure: string): void => {
            for (const size of labels) {
                results.push({
                    locale,
                    size,
                    status: "fail",
                    failures: [failure],
                    warnings: [],
                    slot_integrity: { equal: false, slots: [] },
                    fonts: { custom_only: false, system: [] },
                    glyphs: { missing: [] },
                    golden: {
                        present: false,
                        differing_pixels: 0,
                        total_pixels: 0,
                        ratio: 1,
                        status: "missing",
                    },
                });
            }
        };
        if (!raw) {
            failAll(`fixtures/${locale}.json does not exist`);
            continue;
        }
        let json: unknown;
        try {
            json = JSON.parse(raw.toString("utf8"));
        } catch {
            failAll(`fixtures/${locale}.json is not valid JSON`);
            continue;
        }
        const parsed = FixtureFileSchema.safeParse(json);
        if (!parsed.success || parsed.data.locale !== locale) {
            failAll(
                `fixtures/${locale}.json is invalid: ${parsed.success ? "locale mismatch" : parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; ")}`,
            );
            continue;
        }
        const fixture = parsed.data;
        const { colors: _colors, layout: _layout, ...slots } = fixture.params;
        const request: RenderRequest = RenderRequestSchema.parse({
            template_key: key,
            template_version: commit,
            params: fixture.params,
            sizes: meta.sizes.map((s) => ({
                w: s.w,
                h: s.h,
                scale: meta.scale,
            })),
            locale,
            dir: fixture.dir,
        });

        // Text coverage per slot, against the family the template asks for first for that direction.
        const missing = new Set<string>();
        for (const [param, slot] of Object.entries(slots)) {
            const families = slot.dir === "rtl" ? ["Vazirmatn"] : ["Inter"];
            for (const row of coverage(slot.text, families))
                for (const ch of row.missing)
                    missing.add(`${param}: ${row.family} lacks ${ch}`);
        }

        let response;
        try {
            response = await renderer.render(request);
        } catch (e) {
            failAll(
                e instanceof RenderError
                    ? `${e.code}: ${e.message}`
                    : `render_failed: ${String(e)}`,
            );
            continue;
        }

        const systemFonts = [
            ...new Set(
                response.fonts_used.flatMap((s) =>
                    s.fonts
                        .filter((f) => !f.custom)
                        .map((f) => `${s.param}: ${f.family}`),
                ),
            ),
        ];
        const slotIntegrity = response.a11y_text.map(({ param, text }) => ({
            param,
            equal:
                text.normalize("NFC") ===
                (slots[param]?.text.normalize("NFC") ?? ""),
        }));
        for (const output of response.outputs) {
            const size = output.size.replace(/@\d+$/, "");
            const png = Buffer.from(output.png_base64, "base64");
            renders.set(`${locale}-${size}`, png);
            const failures: string[] = [];
            const equal =
                slotIntegrity.every((s) => s.equal) &&
                slotIntegrity.length === Object.keys(slots).length;
            if (!equal)
                failures.push(
                    "rendered slot text differs from the fixture text",
                );
            // Warnings are prefixed with the size when several are rendered; unprefixed ones apply to all.
            const own = response.warnings.filter(
                (w) =>
                    w.startsWith(`${output.size}: `) ||
                    !/^\d+x\d+@\d+: /.test(w),
            );
            for (const w of own) failures.push(`warning: ${w}`);
            if (systemFonts.length)
                failures.push(`system font used: ${systemFonts.join(", ")}`);
            if (missing.size)
                failures.push(`glyph coverage: ${[...missing].join("; ")}`);

            let golden: GoldenResult;
            const stored = await readBlob(
                repo,
                commit,
                goldenPath(key, locale, size),
            );
            if (!stored) {
                golden = {
                    present: false,
                    differing_pixels: 0,
                    total_pixels: output.width_px * output.height_px,
                    ratio: 1,
                    status: "missing",
                };
                failures.push("no golden stored for this fixture");
            } else {
                const { differing, total } = await pixelDiff(png, stored);
                const ratio = differing / total;
                golden = {
                    present: true,
                    differing_pixels: differing,
                    total_pixels: total,
                    ratio,
                    status: ratio <= GOLDEN_TOLERANCE ? "pass" : "fail",
                };
                if (golden.status === "fail")
                    failures.push(
                        `golden differs: ${differing} of ${total} pixels (${(ratio * 100).toFixed(4)}%)`,
                    );
            }
            const result: FixtureResult = {
                locale,
                size,
                status: failures.length ? "fail" : "pass",
                failures,
                warnings: own,
                slot_integrity: { equal, slots: slotIntegrity },
                fonts: {
                    custom_only: systemFonts.length === 0,
                    system: systemFonts,
                },
                glyphs: { missing: [...missing] },
                golden,
            };
            if (options.includeImages)
                result.png_base64 = png.toString("base64");
            results.push(result);
        }
    }

    const passed = results.filter((r) => r.status === "pass").length;
    return {
        template_key: key,
        template_version: commit,
        status:
            results.length > 0 && passed === results.length ? "pass" : "fail",
        passed,
        total: results.length,
        chromium: await renderer.chromiumVersion(),
        results,
        renders,
    };
}
