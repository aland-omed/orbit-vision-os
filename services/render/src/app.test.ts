import { copyFileSync, mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { loadEnv } from "./env.js";
import { FONTS_DIR } from "./fonts.js";
import { Renderer } from "./renderer.js";

const env = loadEnv({ ORBIT_SERVICE_TOKEN: "t".repeat(64) });

describe("render service app", () => {
  it("rejects requests without the service token", async () => {
    const res = await createApp(env).request("/health");
    expect(res.status).toBe(401);
  });

  it("reports the Chromium version and each font with its Kurdish coverage", async () => {
    const res = await createApp(env).request("/health", {
      headers: { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}` },
    });
    expect(res.status).toBe(200);
    const body = await res.json();
    expect(body).toMatchObject({ status: "ok", service: "render" });
    expect(body.chromium).toMatch(/^\d+\./);
    expect(body.fonts).toHaveLength(4);
    expect(body.fonts.filter((f: { family: string }) => f.family !== "Inter").every((f: { present: boolean; kurdish_letters: boolean }) => f.present && f.kurdish_letters)).toBe(true);
  });

  it("reports degraded, not an error, when a font is missing or corrupt", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-fonts-"));
    copyFileSync(join(FONTS_DIR, "InterVariable.ttf"), join(dir, "InterVariable.ttf"));
    copyFileSync(join(FONTS_DIR, "Inter-OFL.txt"), join(dir, "VazirmatnVariable.ttf")); // not a font
    const renderer = new Renderer(env.TEMPLATES_REPO_PATH, 1);
    try {
      const res = await createApp(env, renderer, { fontsDir: dir }).request("/health", {
        headers: { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}` },
      });
      expect(res.status).toBe(200);
      const body = await res.json();
      expect(body.status).toBe("degraded");
      expect(body.fonts.find((f: { family: string }) => f.family === "Noto Naskh Arabic").present).toBe(false);
      expect(body.fonts.find((f: { family: string }) => f.family === "Vazirmatn").kurdish_letters).toBe(false);
    } finally {
      await renderer.close();
      rmSync(dir, { recursive: true, force: true });
    }
  });
});
