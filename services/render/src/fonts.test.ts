import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { coverage, fontFaceCss, kurdishCmapReport } from "./fonts.js";

const fixture = (name: string) => JSON.parse(readFileSync(new URL(`../fixtures/${name}.json`, import.meta.url), "utf8")) as {
  params: Record<string, { text: string; dir: string }>;
};

describe("fonts", () => {
  it("has glyphs for ڤ ۆ ێ ڕ ڵ ە in every Arabic-script font", () => {
    const report = kurdishCmapReport().filter((r) => r.family !== "Inter");
    expect(report.map((r) => r.family)).toEqual(["Vazirmatn", "Noto Naskh Arabic", "Noto Sans Arabic"]);
    for (const row of report) {
      expect(row.letters.filter((l) => !l.glyph), row.family).toEqual([]);
    }
  });

  it("covers every character of every fixture with the slot's primary font", () => {
    for (const name of ["ckb", "ar", "en", "mixed"]) {
      for (const [param, slot] of Object.entries(fixture(name).params)) {
        const family = slot.dir === "rtl" ? "Vazirmatn" : "Inter";
        const [row] = coverage(slot.text, [family]);
        expect(row?.missing, `${name}.${param} in ${family}`).toEqual([]);
      }
    }
  });

  it("serves fonts only from the render origin", () => {
    const css = fontFaceCss();
    expect(css.match(/@font-face/g)).toHaveLength(4);
    expect(css).not.toMatch(/https?:\/\/(?!render\.local)/);
  });
});
