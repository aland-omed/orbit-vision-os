import { describe, expect, it } from "vitest";
import { gestureAt, identitySeed } from "./atmosphere";

describe("decorative office gestures preserve business-state meaning", () => {
    it("never types or shows frustration for an idle role, regardless of time", () => {
        const gestures = new Set<string>();
        for (let ms = 0; ms < 100000; ms += 157) {
            const pose = gestureAt("researcher", "idle", ms, 900000);
            expect(["typingA", "typingB", "frustrated"]).not.toContain(pose);
            gestures.add(pose);
        }
        expect(gestures).toEqual(
            new Set(["rest", "coffee", "stretch", "ponder"]),
        );
    });
    it("keeps pause-only blocking and queued roles calm", () => {
        for (let ms = 0; ms < 50000; ms += 1097) {
            expect(gestureAt("writer", "blocked", ms, 900000, true)).toBe(
                "rest",
            );
            expect(gestureAt("writer", "queued", ms)).toBe("rest");
        }
    });
    it("reserves typing for actual work, with a fidget only after two minutes observed", () => {
        const phaseStart = 23000 - (identitySeed("designer") % 23000);
        expect(gestureAt("designer", "working", phaseStart, 119999)).toMatch(
            /^typing/,
        );
        expect(gestureAt("designer", "working", phaseStart, 120000)).toBe(
            "frustrated",
        );
        expect(gestureAt("designer", "blocked", phaseStart)).toBe("frustrated");
        expect(gestureAt("designer", "failed", phaseStart)).toBe("frustrated");
    });
});
