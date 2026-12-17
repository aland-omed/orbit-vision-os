import { describe, expect, it } from "vitest";
import { PAGES } from "../modules";
import { ar } from "./ar";
import { ckb } from "./ckb";
import { en, type MessageKey } from "./en";
import { translate } from "./i18n";

const placeholders = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

describe("catalogs", () => {
  for (const [name, catalog] of [["ckb", ckb], ["ar", ar]] as const) {
    it(`${name} translates every key with the same placeholders`, () => {
      for (const key of Object.keys(en) as MessageKey[]) {
        const value = catalog[key];
        expect(value, key).toBeTruthy();
        expect(placeholders(value), key).toEqual(placeholders(en[key]));
      }
    });
  }

  it("Sorani strings use Kurdish letters, not Arabic look-alikes", () => {
    const all = Object.values(ckb).join(" ");
    // Sorani uses ک (U+06A9) and ی (U+06CC); Arabic kaf (U+0643) and yeh (U+064A) would be wrong.
    expect(all).not.toMatch(/[كي]/);
    expect(all).toMatch(/[ڤۆێڕڵە]/);
  });

  it("every module page has a label and an explanation in each locale", () => {
    for (const page of PAGES) {
      expect(en[page.label]).toBeTruthy();
      expect(en[page.about]).toBeTruthy();
      expect(ckb[page.about]).not.toEqual(en[page.about]);
      expect(ar[page.about]).not.toEqual(en[page.about]);
    }
  });

  it("interpolates values", () => {
    expect(translate("en", "module.arrivesIn", { phase: 2, step: "p2.clients" })).toBe("Arrives in phase 2, step p2.clients");
    expect(translate("ckb", "module.arrivesIn", { phase: 2, step: "p2.clients" })).toContain("p2.clients");
  });
});

describe("plurals", () => {
  it("selects the CLDR plural form, including Arabic dual and few", async () => {
    const { pluralMessage } = await import("./plurals");
    expect(pluralMessage("en", "office.stepsWaiting", 1, "1")).toBe("1 step waiting");
    expect(pluralMessage("en", "office.stepsWaiting", 3, "3")).toBe("3 steps waiting");
    expect(pluralMessage("ar", "office.stepsWaiting", 2, "2")).toBe("خطوتان بالانتظار");
    expect(pluralMessage("ar", "office.stepsWaiting", 3, "3")).toBe("3 خطوات بالانتظار");
    expect(pluralMessage("ar", "office.stepsWaiting", 11, "11")).toBe("11 خطوة بالانتظار");
    expect(pluralMessage("ckb", "office.stepsWaiting", 3, "3")).toBe("3 هەنگاو چاوەڕێن");
  });
});

describe("locale storage", () => {
  it("applies the account locale without recording it as a choice on this device", async () => {
    const { render, act } = await import("@testing-library/react");
    const { I18nProvider, useI18n } = await import("./i18n");
    window.localStorage.removeItem("orbit.locale");
    let api: ReturnType<typeof useI18n> | null = null;
    function Probe() {
      api = useI18n();
      return null;
    }
    render(
      <I18nProvider>
        <Probe />
      </I18nProvider>,
    );
    act(() => api?.setLocale("ar", { persist: false }));
    expect(document.documentElement.dir).toBe("rtl");
    expect(window.localStorage.getItem("orbit.locale")).toBeNull();
    expect(api!.chosenOnDevice).toBe(false);
    act(() => api?.setLocale("ckb"));
    expect(window.localStorage.getItem("orbit.locale")).toBe("ckb");
    expect(api!.chosenOnDevice).toBe(true);
    window.localStorage.removeItem("orbit.locale");
  });
});
