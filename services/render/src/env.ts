import { fileURLToPath } from "node:url";
import { z } from "zod";

export const EnvSchema = z.object({
  RENDER_PORT: z.coerce.number().int().positive().default(4200),
  ORBIT_SERVICE_TOKEN: z.string().min(32),
  RENDER_POOL_SIZE: z.coerce.number().int().min(1).max(8).default(2),
  // Comma-separated https origins asset URLs may point to (the app's storage origin). Empty: no asset can be bound.
  RENDER_ASSET_ORIGINS: z
    .string()
    .default("")
    .transform((v, ctx) => {
      const origins: string[] = [];
      for (const part of v.split(",").map((x) => x.trim()).filter(Boolean)) {
        try {
          const url = new URL(part);
          if (url.protocol !== "https:") throw new Error("not https");
          origins.push(url.origin);
        } catch {
          ctx.addIssue({ code: "custom", message: `${part} is not an https origin` });
        }
      }
      return origins;
    }),
  TEMPLATES_REPO_PATH: z.string().default(fileURLToPath(new URL("../../templates-repo", import.meta.url))),
});

export type Env = z.infer<typeof EnvSchema>;

export function loadEnv(source: NodeJS.ProcessEnv = process.env): Env {
  const parsed = EnvSchema.safeParse(source);
  if (!parsed.success) {
    const keys = parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`);
    throw new Error(`services/render/.env is invalid: ${keys.join("; ")}`);
  }
  return parsed.data;
}
