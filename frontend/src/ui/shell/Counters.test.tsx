import { fireEvent, render, screen, within } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { I18nProvider, type Locale } from "../../i18n/i18n";
import type { Counters, CountersState } from "../../state/counters";
import { CounterDisclosure, CounterStrip } from "./Counters";

const counters: Counters = {
    aiPaused: false,
    approvalsWaiting: {
        ok: true,
        value: {
            available: false,
            reason: "Approvals arrive with the approval step.",
            delivered_by: "p1.approval",
        },
    },
    runsActive: { ok: true, value: { available: true, value: 3 } },
    aiSpend: {
        ok: true,
        value: {
            available: true,
            today_usd: "0.004200",
            month_usd: "12.500000",
            month_budget_usd: "100.000000",
            estimate: true,
        },
    },
    productionLoad: { ok: false },
};

function renderStrip(
    state: Partial<CountersState> = {},
    locale: Locale = "en",
) {
    return render(
        <I18nProvider initial={locale}>
            <CounterStrip
                state={{
                    counters,
                    error: null,
                    stale: false,
                    readAt: new Date("2026-11-02T07:00:00Z"),
                    ...state,
                }}
            />
        </I18nProvider>,
    );
}

const tipOf = (cell: HTMLElement) =>
    document.getElementById(cell.getAttribute("aria-describedby") ?? "");

describe("CounterStrip", () => {
    it("shows an unavailable counter as a muted state with its reason and step, never a number", () => {
        renderStrip();
        const cell = screen.getByTestId("counter-approvals");
        const shown = cell.cloneNode(true) as HTMLElement;
        shown.querySelector("[role=tooltip]")?.remove();
        expect(shown.textContent).toBe(
            "Approvals waitingNot available yetNot yet",
        );
        expect(shown.textContent).not.toMatch(/\d/);
        // The explanation is the accessible description, reachable by keyboard focus.
        expect(cell.getAttribute("tabindex")).toBe("0");
        expect(tipOf(cell)?.textContent).toContain(
            "Approvals arrive with the approval step.",
        );
        expect(tipOf(cell)?.textContent).toContain("p1.approval");
    });

    it("gives the reason in the reader's language", () => {
        renderStrip({}, "ar");
        expect(
            tipOf(screen.getByTestId("counter-approvals"))?.textContent,
        ).toContain("تصل الموافقات مع خطوة الموافقات.");
    });

    it("shows spend as not available, without a step, when the budget is invalid", () => {
        renderStrip({
            counters: {
                ...counters,
                aiSpend: {
                    ok: true,
                    value: {
                        available: false,
                        reason: "The configured monthly budget is not a valid amount.",
                        delivered_by: null,
                    },
                },
            },
        });
        const cell = screen.getByTestId("counter-spend");
        expect(within(cell).getByText("Not available yet")).toBeTruthy();
        expect(tipOf(cell)?.textContent).toContain("not a valid amount");
        expect(tipOf(cell)?.textContent).not.toContain("Arrives with step");
        expect(cell.textContent).not.toContain("$");
    });

    it("renders a count with tabular numerals", () => {
        renderStrip();
        const cell = screen.getByTestId("counter-runs");
        expect(cell.textContent).toContain("3");
        expect(cell.querySelector(".tabular-nums")).not.toBeNull();
    });

    it("labels spend as an estimate and shows sub-cent spend instead of $0.00", () => {
        renderStrip();
        const cell = screen.getByTestId("counter-spend");
        expect(within(cell).getByText("Estimate")).toBeTruthy();
        expect(cell.textContent).toContain("$0.0042");
        expect(cell.textContent).toContain("$12.50");
    });

    it("shows an unreadable counter as not available", () => {
        renderStrip();
        expect(tipOf(screen.getByTestId("counter-load"))?.textContent).toBe(
            "This counter could not be read.",
        );
    });

    it("keeps the last values when a refresh fails and marks them stale", () => {
        renderStrip({
            stale: true,
            error: "The Orbit server could not be reached.",
        });
        expect(screen.getByTestId("counter-runs").textContent).toContain("3");
        const mark = screen.getByTestId("counters-stale");
        expect(mark.textContent).toContain("Not refreshed");
        expect(tipOf(mark)?.textContent).toContain("could not be reached");
        expect(screen.getByRole("group").getAttribute("data-stale")).toBe(
            "true",
        );
    });

    it("hides the explanation on Escape until focus leaves", () => {
        renderStrip();
        const cell = screen.getByTestId("counter-approvals");
        cell.focus();
        fireEvent.keyDown(cell, { key: "Escape" });
        expect(tipOf(cell)?.hasAttribute("data-dismissed")).toBe(true);
        fireEvent.blur(cell);
        expect(tipOf(cell)?.hasAttribute("data-dismissed")).toBe(false);
    });
});

function renderDisclosure(
    state: Partial<CountersState> = {},
    locale: Locale = "en",
    withStrip = false,
) {
    const full = {
        counters,
        error: null,
        stale: false,
        readAt: new Date("2026-11-02T07:00:00Z"),
        ...state,
    };
    return render(
        <I18nProvider initial={locale}>
            {withStrip && <CounterStrip state={full} />}
            <CounterDisclosure state={full} />
        </I18nProvider>,
    );
}

const toggleOf = () => screen.getByTestId("counters-toggle");
const panelOf = () =>
    document.getElementById(toggleOf().getAttribute("aria-controls") ?? "")!;

describe("CounterDisclosure (top bar below 640 px)", () => {
    it("is a closed disclosure until the button is pressed, then lists the counters", () => {
        renderDisclosure();
        expect(toggleOf().getAttribute("aria-expanded")).toBe("false");
        expect(panelOf().hidden).toBe(true);
        fireEvent.click(toggleOf());
        expect(toggleOf().getAttribute("aria-expanded")).toBe("true");
        expect(panelOf().hidden).toBe(false);
        expect(panelOf().getAttribute("aria-label")).toBe("Agency counters");
        const rows = within(panelOf()).getAllByRole("listitem");
        expect(rows.map((r) => r.dataset.testid)).toEqual([
            "counter-approvals-row",
            "counter-runs-row",
            "counter-spend-row",
            "counter-load-row",
            "counter-paused-row",
        ]);
    });

    it("says Not available yet in full with the reason and step as visible text, never a number", () => {
        renderDisclosure();
        const row = screen.getByTestId("counter-approvals-row");
        expect(row.textContent).toContain("Not available yet");
        expect(row.textContent).not.toContain("Not yet");
        expect(row.textContent).toContain(
            "Approvals arrive with the approval step.",
        );
        expect(row.textContent).toContain("p1.approval");
        expect(row.textContent?.replace("p1.approval", "")).not.toMatch(/\d/);
        // Visible text, not a tooltip: nothing in the list needs hover or focus.
        expect(within(panelOf()).queryAllByRole("tooltip")).toHaveLength(0);
        expect(row.getAttribute("tabindex")).toBeNull();
        expect(screen.getByTestId("counter-load-row").textContent).toContain(
            "This counter could not be read.",
        );
    });

    it("marks spend as an estimate in words and with ≈, with the month against the budget", () => {
        renderDisclosure();
        const row = screen.getByTestId("counter-spend-row");
        expect(within(row).getByTestId("spend-estimate").textContent).toBe(
            "Estimate",
        );
        expect(row.textContent).toContain("≈");
        expect(row.textContent).toContain("$0.0042");
        expect(row.textContent).toContain("$12.50");
        expect(row.textContent).toContain("$100.00");
    });

    it("keeps the last values when stale, says so in the list and marks the button", () => {
        renderDisclosure({
            stale: true,
            error: "The Orbit server could not be reached.",
        });
        expect(toggleOf().getAttribute("data-stale")).toBe("true");
        expect(toggleOf().textContent).toContain("Not refreshed");
        expect(
            screen.getByTestId("counters-list").getAttribute("data-stale"),
        ).toBe("true");
        expect(screen.getByTestId("counter-runs-row").textContent).toContain(
            "3",
        );
        const stale = screen.getByTestId("counters-stale-row");
        expect(stale.textContent).toContain("Not refreshed");
        expect(stale.textContent).toContain("could not be reached");
    });

    it("shows the AI pause state in the list and on the button while paused", () => {
        renderDisclosure({ counters: { ...counters, aiPaused: true } });
        expect(screen.getByTestId("counter-paused-row").textContent).toBe(
            "AI workPaused",
        );
        expect(screen.getByTestId("counters-toggle-paused").textContent).toBe(
            ", AI work: Paused",
        );
    });

    it("says Allowed when AI work is not paused, with no pause mark on the button", () => {
        renderDisclosure();
        expect(screen.getByTestId("counter-paused-row").textContent).toBe(
            "AI workAllowed",
        );
        expect(screen.queryByTestId("counters-toggle-paused")).toBeNull();
    });

    it("puts approvals waiting on the button only when that counter is available and above zero", () => {
        const { unmount } = renderDisclosure();
        expect(toggleOf().textContent).not.toMatch(/\d/);
        unmount();
        renderDisclosure({
            counters: {
                ...counters,
                approvalsWaiting: {
                    ok: true,
                    value: { available: true, value: 2 },
                },
            },
        });
        expect(toggleOf().textContent).toContain("2");
        expect(toggleOf().querySelector(".text-signal")).not.toBeNull();
    });

    it("closes on Escape and returns focus to the button", () => {
        renderDisclosure();
        toggleOf().focus();
        fireEvent.click(toggleOf());
        expect(panelOf().hidden).toBe(false);
        fireEvent.keyDown(document, { key: "Escape" });
        expect(panelOf().hidden).toBe(true);
        expect(document.activeElement).toBe(toggleOf());
    });

    it("says loading, or that the counters failed, before the first read", () => {
        const { unmount } = renderDisclosure({ counters: null });
        fireEvent.click(toggleOf());
        expect(within(panelOf()).getByRole("status").textContent).toBe(
            "Loading",
        );
        unmount();
        renderDisclosure({ counters: null, error: "down" });
        fireEvent.click(toggleOf());
        expect(within(panelOf()).getByRole("status").textContent).toBe(
            "Counters could not be loaded.",
        );
    });

    it("reads in Arabic, right to left, with the full not-available words", () => {
        renderDisclosure({}, "ar");
        expect(
            screen.getByTestId("counter-approvals-row").textContent,
        ).toContain("غير متاح بعد");
        expect(screen.getByTestId("counter-spend-row").textContent).toContain(
            "تقدير",
        );
        expect(toggleOf().textContent).toContain("عدّادات الوكالة");
    });

    it("never repeats a test id of the strip when both are mounted", () => {
        renderDisclosure({ stale: true }, "en", true);
        const ids = [...document.querySelectorAll("[data-testid]")].map((el) =>
            el.getAttribute("data-testid"),
        );
        expect(new Set(ids).size).toBe(ids.length);
    });
});
