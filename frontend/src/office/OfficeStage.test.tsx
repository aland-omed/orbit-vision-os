import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { I18nProvider } from "../i18n/i18n";
import {
    ART,
    anchorOf,
    BG_2,
    characterSvg,
    fill,
    mix,
    muted,
    PROPS,
    viewBoxOf,
} from "./art";
import { FIXTURE_EVENTS, FIXTURE_ROLES, fixtureSnapshot } from "./fixtures";
import {
    deskPoint,
    propPoint,
    ROLE_PROPS,
    ROLE_SEATS,
    SEAT_ORDER,
    seatPoint,
    STAGE_H,
    STAGE_W,
} from "./layout";
import { dossierAt, orbitEase } from "./motion";
import {
    initialOfficeState,
    officeReducer,
    type OfficeState,
} from "./officeReducer";
import { OfficeStage } from "./OfficeStage";

function officeAt(n: number, animateLast = false): OfficeState {
    let s = officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: fixtureSnapshot(),
    });
    FIXTURE_EVENTS.slice(0, n).forEach((row, i) => {
        s = officeReducer(s, {
            type: "event",
            row,
            animate: animateLast && i === n - 1,
        });
    });
    return s;
}

describe("OfficeStage overlays (jsdom: no WebGL, so the canvas reports unavailable)", () => {
    it("shows idle roles as a department tick, active and focused roles with their short label", () => {
        render(
            <I18nProvider initial="en">
                <OfficeStage
                    office={officeAt(13)}
                    onTransitionDone={() => undefined}
                    focusedRole="writer"
                />
            </I18nProvider>,
        );
        // Idle, not focused: no text.
        expect(screen.getByTestId("office-tag-researcher").textContent).toBe(
            "",
        );
        // Working: the short label.
        expect(screen.getByTestId("office-tag-strategist").textContent).toBe(
            "Strategist",
        );
        // Focused from the roster: the label and the outline marker, though idle.
        const writer = screen.getByTestId("office-tag-writer");
        expect(writer.textContent).toBe("Writer");
        expect(writer.dataset.focused).toBe("true");
        // The tool chip sits in the role's tag stack, under the tag.
        const stack = screen.getByTestId("office-stack-strategist");
        expect(
            stack.contains(screen.getByTestId("office-tool-strategist")),
        ).toBe(true);
    });

    it("gives overlay chips the page direction in Sorani; only the tool name stays left-to-right", () => {
        render(
            <I18nProvider initial="ckb">
                <OfficeStage
                    office={officeAt(13)}
                    onTransitionDone={() => undefined}
                />
            </I18nProvider>,
        );
        expect(
            screen.getByTestId("office-tag-strategist").getAttribute("dir"),
        ).toBe("rtl");
        const tool = screen.getByTestId("office-tool-strategist");
        expect(tool.getAttribute("dir")).toBe("rtl");
        expect(tool.querySelector("code")?.getAttribute("dir")).toBe("ltr");
        expect(
            screen
                .getByTestId("office-station-research_desk")
                .getAttribute("dir"),
        ).toBe("rtl");
        // The canvas itself never mirrors.
        expect(screen.getByTestId("office-canvas").getAttribute("dir")).toBe(
            "ltr",
        );
    });

    it("draws a paused role neutral (paused marker, no error marker) and an 'approval owed' chip", () => {
        const row = (
            seq: number,
            type: string,
            stepId: string,
            roleKey: string,
            payload: Record<string, unknown> = {},
        ) => ({
            seq,
            id: `ev-${seq}`,
            type,
            occurred_at: "2026-11-02T08:00:00Z",
            run_id: "run-p",
            step_id: stepId,
            role_key: roleKey,
            client_id: null,
            actor: "system",
            summary: type,
            payload,
            source: "laravel",
        });
        let s = officeReducer(initialOfficeState, {
            type: "snapshot",
            snapshot: { ...fixtureSnapshot(), last_seq: 1000 },
        });
        for (const r of [
            row(1001, "step.queued", "p-1", "researcher"),
            row(1002, "step.started", "p-1", "researcher"),
            row(1003, "step.blocked", "p-1", "researcher", {
                reason_code: "paused",
            }),
            row(1004, "step.queued", "p-2", "writer"),
            row(1005, "step.started", "p-2", "writer"),
            row(1006, "step.completed", "p-2", "writer"),
            row(1007, "step.awaiting_approval", "p-2", "writer", {
                step_id: "p-2",
                kind: "copy",
            }),
        ])
            s = officeReducer(s, { type: "event", row: r, animate: true });
        render(
            <I18nProvider initial="en">
                <OfficeStage office={s} onTransitionDone={() => undefined} />
            </I18nProvider>,
        );
        expect(screen.getByTestId("office-tag-researcher").dataset.state).toBe(
            "paused",
        );
        expect(screen.getByTestId("office-paused-researcher")).toBeTruthy();
        expect(screen.queryByTestId("office-blocked-researcher")).toBeNull();
        expect(screen.getByTestId("office-tag-writer").dataset.state).toBe(
            "idle",
        );
        expect(screen.getByTestId("office-owed-writer").dataset.kind).toBe(
            "copy",
        );
        expect(screen.getByTestId("office-announcement").textContent).toBe(
            "Writer finished a step that needs your approval.",
        );
    });

    it("draws tags, rings, tool chip, blocked marker and approval badge from the reducer state", () => {
        render(
            <I18nProvider initial="en">
                <OfficeStage
                    office={officeAt(13)}
                    onTransitionDone={() => undefined}
                />
            </I18nProvider>,
        );
        expect(screen.getByTestId("office-canvas").dataset.canvas).toBe(
            "unavailable",
        );
        expect(screen.getByTestId("office-tag-strategist").dataset.state).toBe(
            "working",
        );
        expect(screen.getByTestId("office-ring-strategist").dataset.state).toBe(
            "working",
        );
        expect(screen.getByTestId("office-tool-strategist").dataset.tool).toBe(
            "mcp__orbit__artifact_read",
        );
        expect(
            screen.getByTestId("office-blocked-designer").dataset.reason,
        ).toBe("budget");
        expect(screen.getByTestId("office-approval-badge").dataset.count).toBe(
            "1",
        );
        // Idle roles get no ring, and no other role is shown working.
        expect(screen.queryByTestId("office-ring-researcher")).toBeNull();
        expect(
            document.querySelectorAll(
                '[data-testid^="office-tag-"][data-state="working"]',
            ),
        ).toHaveLength(1);
        expect(
            document.querySelectorAll('[data-testid^="office-station-"]'),
        ).toHaveLength(7);
    });

    it("acknowledges queued transitions at once when there is no canvas to play them", () => {
        const done = vi.fn();
        const office = officeAt(10, true);
        expect(office.transitions.map((t) => t.id)).toEqual(["handoff:110"]);
        render(
            <I18nProvider initial="en">
                <OfficeStage office={office} onTransitionDone={done} />
            </I18nProvider>,
        );
        expect(done).toHaveBeenCalledWith("handoff:110");
        expect(screen.getByTestId("office-announcement").textContent).toBe(
            "Researcher handed a dossier to Strategist.",
        );
    });
});

describe("office layout and art", () => {
    it("reserves full accent and amber: muted department accents, neutral owner zone and dossier", () => {
        expect(muted("#3DD6D0")).toBe(mix("#3DD6D0", BG_2, 0.55));
        expect(ART.floor.toUpperCase()).not.toContain("#3DD6D0");
        expect(ART.floor.toUpperCase()).not.toContain("#F5A524");
        expect(ART.dossier.toUpperCase()).not.toContain("#F5A524");
        expect(ART.dossier).toContain("{{hue}}");
        expect(ART.ownerDesk.toUpperCase()).not.toContain("#4A3A1E");
        // The floor's viewBox is the cropped stage.
        expect(viewBoxOf(ART.floor)).toMatchObject({
            width: STAGE_W,
            height: STAGE_H,
        });
    });

    it("gives every role one identity prop on its desk, and a seat order for the keyboard", () => {
        const keys = FIXTURE_ROLES.map((r) => r.key).sort();
        expect(Object.keys(ROLE_PROPS).sort()).toEqual(keys);
        expect(new Set(Object.values(ROLE_PROPS)).size).toBe(12);
        for (const key of keys) {
            const prop = ROLE_PROPS[key];
            expect(prop && PROPS[prop]).toBeTruthy();
            const p = propPoint(key);
            expect(p).toBeTruthy();
            if (!p) continue;
            expect(p.x).toBeGreaterThan(0);
            expect(p.x).toBeLessThan(STAGE_W);
            expect(p.y).toBeGreaterThan(0);
            expect(p.y).toBeLessThan(STAGE_H);
        }
        expect([...SEAT_ORDER].sort()).toEqual(keys);
        expect(SEAT_ORDER[0]).toBe("director");
    });

    it("seats all twelve roles inside the stage, each at its own spot", () => {
        const keys = FIXTURE_ROLES.map((r) => r.key);
        expect(Object.keys(ROLE_SEATS).sort()).toEqual([...keys].sort());
        const spots = new Set<string>();
        for (const key of keys) {
            const p = seatPoint(key);
            const d = deskPoint(key);
            expect(p && d).toBeTruthy();
            if (!p) continue;
            expect(p.x).toBeGreaterThan(0);
            expect(p.x).toBeLessThan(STAGE_W);
            expect(p.y).toBeGreaterThan(60);
            expect(p.y).toBeLessThan(STAGE_H);
            spots.add(`${Math.round(p.x)},${Math.round(p.y)}`);
        }
        expect(spots.size).toBe(12);
    });

    it("reads anchors from viewBoxes and fills tokens", () => {
        const svg = '<svg viewBox="-64 -66 128 96">{{hue}}</svg>';
        expect(viewBoxOf(svg)).toEqual({
            x: -64,
            y: -66,
            width: 128,
            height: 96,
        });
        expect(anchorOf(svg)).toEqual({ x: 0.5, y: 66 / 96 });
        expect(fill(svg, { hue: "#FFFFFF" })).toContain("#FFFFFF");
        expect(() => fill(svg, {})).toThrow(/missing token hue/);
        expect(mix("#000000", "#FFFFFF", 0.5)).toBe("#808080");
        // Idle characters are desaturated; working ones carry the department hue, darkened so a
        // Research character is never the exact cyan of a working ring.
        expect(characterSvg("working", "#3DD6D0")).toContain(
            mix("#3DD6D0", BG_2, 0.25),
        );
        expect(characterSvg("working", "#3DD6D0")).not.toContain("#3DD6D0");
        expect(characterSvg("idle", "#3DD6D0")).not.toContain('fill="#3DD6D0"');
    });

    it("eases the 400 ms dossier slide from desk to desk", () => {
        expect(orbitEase(0)).toBe(0);
        expect(orbitEase(1)).toBe(1);
        expect(orbitEase(0.5)).toBeGreaterThan(0.8); // fast start, soft landing
        const from = { x: 0, y: 0 };
        const to = { x: 100, y: 50 };
        expect(dossierAt(from, to, 0)).toMatchObject({
            x: 0,
            y: 0,
            done: false,
        });
        expect(dossierAt(from, to, 400)).toMatchObject({
            x: 100,
            y: 50,
            done: true,
        });
        expect(dossierAt(from, to, 200).y).toBeLessThan(50); // lifted mid-flight
    });
});
