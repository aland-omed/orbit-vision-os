import { z } from "zod";
import { api } from "./http";

// Template registry (p3.templates, docs/API-CONTRACTS.md "Phase 3 templates"). Reads only.

const status = z.enum(["pending", "pass", "fail", "error"]);

const versionSummary = z.object({
    id: z.string(),
    version: z.number().int(),
    commit_sha: z.string(),
    source: z.enum(["seed", "codex"]),
    fixture_status: status,
    fixtures_passed: z.number().int(),
    fixtures_total: z.number().int(),
    fixture_ran_at: z.string().nullable(),
    merged_at: z.string().nullable(),
});

const size = z.object({ w: z.number().int(), h: z.number().int() });

const template = z.object({
    id: z.string(),
    key: z.string(),
    name: z.string(),
    kind: z.string(),
    client_id: z.string().nullable(),
    sizes: z.array(size),
    locales: z.array(z.string()),
});

export const templateListSchema = z.object({
    templates: z.array(template.extend({ latest_version: versionSummary.nullable() })),
});
export type TemplateList = z.infer<typeof templateListSchema>;
export type TemplateRow = TemplateList["templates"][number];

const result = z.object({
    locale: z.string(),
    size: z.string(),
    status: z.enum(["pass", "fail"]),
    failures: z.array(z.string()),
    warnings: z.array(z.string()),
    golden_status: z.enum(["pass", "fail", "missing"]),
    golden_ratio: z.number().nullable(),
    image: z.boolean(),
});

export const templateDetailSchema = z.object({
    template,
    versions: z.array(
        versionSummary.extend({
            error: z.string().nullable(),
            chromium: z.string().nullable(),
            results: z.array(result),
        }),
    ),
});
export type TemplateDetail = z.infer<typeof templateDetailSchema>;
export type TemplateVersionDetail = TemplateDetail["versions"][number];
export type FixtureResult = z.infer<typeof result>;

export const fetchTemplates = () => api("/templates", templateListSchema);
export const fetchTemplate = (id: string) => api(`/templates/${encodeURIComponent(id)}`, templateDetailSchema);
export const fixtureImageUrl = (versionId: string, locale: string, size: string) =>
    `/api/v1/template-versions/${encodeURIComponent(versionId)}/fixtures/${encodeURIComponent(locale)}/${encodeURIComponent(size)}/image`;
