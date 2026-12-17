import { describe, expect, it } from "vitest";
import { addDays, addMonths, monthGrid, startOfWeek, weekDays, weekStartFor } from "./calendarDates";

describe("calendar dates", () => {
    it("starts the week on Monday in LTR and on Saturday in RTL", () => {
        expect(weekStartFor("ltr")).toBe(1);
        expect(weekStartFor("rtl")).toBe(6);
        // 2026-11-04 is a Wednesday.
        expect(startOfWeek("2026-11-04", 1)).toBe("2026-11-02");
        expect(startOfWeek("2026-11-04", 6)).toBe("2026-10-31");
        expect(weekDays("2026-11-07", 6)).toEqual(["2026-11-07", "2026-11-08", "2026-11-09", "2026-11-10", "2026-11-11", "2026-11-12", "2026-11-13"]);
    });

    it("builds whole weeks around a month, across year ends and leap days", () => {
        const nov = monthGrid("2026-11-15", 1);
        expect(nov[0]![0]).toBe("2026-10-26");
        expect(nov.at(-1)!.at(-1)).toBe("2026-12-06");
        expect(monthGrid("2026-11-15", 6)[0]![0]).toBe("2026-10-31");
        expect(addDays("2028-02-28", 2)).toBe("2028-03-01");
        expect(addMonths("2026-12-20", 1)).toBe("2027-01-01");
        expect(addMonths("2026-01-31", 1)).toBe("2026-02-01");
        expect(monthGrid("2026-02-10", 1).every((w) => w.length === 7)).toBe(true);
    });
});
