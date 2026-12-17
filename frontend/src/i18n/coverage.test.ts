import { describe, expect, it } from "vitest";
import { coverageFor, coverageReport } from "./coverage";

describe("translation coverage", () => {
    const report = coverageReport();
    for (const locale of ["ckb", "ar"] as const) {
        it(`${locale} is at 100 percent`, () => {
            const c = report.locales[locale];
            expect({
                missing: c.missing,
                empty: c.empty,
                identical: c.identical,
                placeholderMismatch: c.placeholderMismatch,
            }).toEqual({
                missing: [],
                empty: [],
                identical: [],
                placeholderMismatch: [],
            });
            expect(c.percent).toBe(100);
        });
    }

    it("detects each failure kind", () => {
        const c = coverageFor(
            { a: "Hello {n}", b: "Two", c: "Three", d: "Four {x}" },
            { b: "", c: "Three", d: "چوار" },
        );
        expect(c.missing).toEqual(["a"]);
        expect(c.empty).toEqual(["b"]);
        expect(c.identical).toEqual(["c"]);
        expect(c.placeholderMismatch).toEqual(["d"]);
        expect(c.percent).toBe(0);
    });
});
