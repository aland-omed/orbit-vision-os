import { render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import type { HandoffEntry, HistoryStep } from "../../api/roles";
import { I18nProvider } from "../../i18n/i18n";
import {
    askKey,
    clearAskStorage,
    readAsk,
    writeAsk,
} from "../../state/askStorage";
import { formatWhen } from "./format";
import { OutputView } from "./OutputView";
import { groupByRun, mergeHistory } from "./PanelTabs";

const h = (id: string): HistoryStep => ({
    step_id: id,
    run_id: "r",
    client_name: null,
    definition_key: "occasion_brief",
    step_key: "research",
    status: "completed",
    attempt: 1,
    started_at: null,
    ended_at: null,
    duration_s: null,
});

describe("History pages merged by cursor", () => {
    it("keeps older pages after a first-page refresh, without duplicates, and follows the last cursor", () => {
        const older = new Map([
            ["h2", { steps: [h("h3"), h("h4")], next_before: "h4" }],
        ]);
        // A refresh moved h2 out of the first page and added h0 at the top.
        const merged = mergeHistory(
            { steps: [h("h0"), h("h1"), h("h3")], next_before: "h3" },
            older,
            ["h2"],
        );
        expect(merged.steps.map((s) => s.step_id)).toEqual([
            "h0",
            "h1",
            "h3",
            "h4",
        ]);
        expect(merged.next).toBe("h4");
    });

    it("the same cursor loaded twice is one page", () => {
        const older = new Map([
            ["h2", { steps: [h("h3")], next_before: null }],
        ]);
        const merged = mergeHistory(
            { steps: [h("h1")], next_before: "h2" },
            older,
            ["h2", "h2"],
        );
        expect(merged.steps.map((s) => s.step_id)).toEqual(["h1", "h3"]);
        expect(merged.next).toBeNull();
    });
});

describe("handoffs grouped by run", () => {
    it("one group per run, in the order the API listed them", () => {
        const x = (id: string, run: string | null) =>
            ({ id, run_id: run }) as HandoffEntry;
        expect(
            groupByRun([
                x("a", "r1"),
                x("b", "r2"),
                x("c", "r1"),
                x("d", null),
            ]).map((g) => g.map((e) => e.id)),
        ).toEqual([["a", "c"], ["b"], ["d"]]);
    });
});

describe("formatWhen", () => {
    const now = new Date(2026, 10, 2, 15, 0);
    it("today: the time alone", () => {
        expect(
            formatWhen("en", new Date(2026, 10, 2, 9, 5).toISOString(), now),
        ).toBe("09:05");
    });
    it("this year: day and month without the year", () => {
        const text = formatWhen(
            "en",
            new Date(2026, 9, 28, 9, 5).toISOString(),
            now,
        );
        expect(text).toContain("Oct");
        expect(text).not.toContain("2026");
    });
    it("another year: with the year; Sorani gets real month names", () => {
        expect(
            formatWhen("en", new Date(2025, 2, 21, 9, 5).toISOString(), now),
        ).toContain("2025");
        const ckb = formatWhen(
            "ckb",
            new Date(2025, 2, 21, 9, 5).toISOString(),
            now,
        );
        expect(ckb).toContain("ئازار");
        expect(ckb).not.toMatch(/M\d/);
    });
});

describe("ask storage", () => {
    afterEach(() => window.sessionStorage.clear());
    it("is namespaced by user and role, and cleared on sign-out without touching other keys", () => {
        writeAsk("pending", 1, "researcher", { body: "b", key: "k" });
        writeAsk("draft", 2, "researcher", { question: "q", client: "" });
        window.sessionStorage.setItem("orbit.other", "keep");
        expect(askKey("pending", 1, "researcher")).toBe(
            "orbit.ask.pending.1.researcher",
        );
        expect(readAsk("pending", 2, "researcher")).toBeNull();
        clearAskStorage();
        expect(readAsk("pending", 1, "researcher")).toBeNull();
        expect(readAsk("draft", 2, "researcher")).toBeNull();
        expect(window.sessionStorage.getItem("orbit.other")).toBe("keep");
    });
});

describe("OutputView", () => {
    it("Yes/No, None, localized labels, and a field named truncated is still shown", () => {
        render(
            <I18nProvider initial="en">
                <OutputView
                    output={{
                        approved: true,
                        notes: "",
                        sources: [],
                        truncated: false,
                    }}
                    truncated={false}
                />
            </I18nProvider>,
        );
        expect(screen.getByText("Approved")).toBeTruthy();
        expect(screen.getByText("Yes")).toBeTruthy();
        expect(screen.getAllByText("None")).toHaveLength(2);
        expect(screen.getByText("Truncated")).toBeTruthy();
        expect(screen.getByText("No")).toBeTruthy();
        expect(screen.queryByTestId("output-truncated")).toBeNull();
    });

    it("Sorani: localized Yes", () => {
        render(
            <I18nProvider initial="ckb">
                <OutputView output={{ approved: true }} truncated={false} />
            </I18nProvider>,
        );
        expect(screen.getByText("بەڵێ")).toBeTruthy();
    });
});
