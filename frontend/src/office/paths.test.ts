import { describe, expect, it } from "vitest";
import { packShelves } from "./stage/atlas";
import { HUMAN_KEYS, ROLE_SEATS } from "./layout";
import {
    ANCHORS,
    anchorPoint,
    DIRECTOR_SLOTS,
    humanAnchor,
    pointAlong,
    REVIEW_SLOTS,
    route,
    routeLength,
    routeNodes,
    seatAnchor,
} from "./paths";
import { clampView, HOME, MAX_ZOOM, panView, zoomView } from "./viewport";

describe("path graph", () => {
    it("has an anchor for every seat, human, Director spot and review spot", () => {
        for (const key of Object.keys(ROLE_SEATS))
            expect(anchorPoint(seatAnchor(key)), key).not.toBeNull();
        for (const key of HUMAN_KEYS)
            expect(anchorPoint(humanAnchor(key)), key).not.toBeNull();
        for (let i = 0; i < DIRECTOR_SLOTS; i++)
            expect(anchorPoint(`director:${i}`)).not.toBeNull();
        for (let i = 0; i < REVIEW_SLOTS; i++)
            expect(anchorPoint(`review:${i}`)).not.toBeNull();
    });

    it("precomputes a route between every pair of anchors, starting and ending on them", () => {
        for (const a of ANCHORS)
            for (const b of ANCHORS) {
                const nodes = routeNodes(a, b);
                expect(nodes.length, `${a} -> ${b}`).toBeGreaterThan(0);
                expect(nodes[0]).toBe(a);
                expect(nodes[nodes.length - 1]).toBe(b);
            }
    });

    it("routes through hubs and the corridor, not straight across the floor", () => {
        const nodes = routeNodes(seatAnchor("researcher"), "director:0");
        expect(
            nodes.some(
                (n) => n.startsWith("hub:") || n.startsWith("corridor:"),
            ),
        ).toBe(true);
    });

    it("routes are symmetric in length", () => {
        const ab = routeLength(route(seatAnchor("writer"), "review:0"));
        const ba = routeLength(route("review:0", seatAnchor("writer")));
        expect(Math.abs(ab - ba)).toBeLessThan(0.001);
    });

    it("a walk ends exactly on its destination and starts on its origin", () => {
        const pts = route(seatAnchor("designer"), "director:2");
        const start = pointAlong(pts, 0);
        const end = pointAlong(pts, 1);
        expect(start.x).toBeCloseTo(
            anchorPoint(seatAnchor("designer"))?.x ?? NaN,
        );
        expect(end.x).toBeCloseTo(anchorPoint("director:2")?.x ?? NaN);
        expect(end.y).toBeCloseTo(anchorPoint("director:2")?.y ?? NaN);
        const mid = pointAlong(pts, 0.5);
        expect(Number.isFinite(mid.x + mid.y)).toBe(true);
    });
});

describe("atlas packing", () => {
    it("never overlaps, stays inside the page and uses extra pages when full", () => {
        const items = Array.from({ length: 60 }, (_, i) => ({
            id: `i${i}`,
            w: 40 + (i % 7) * 12,
            h: 50 + (i % 5) * 9,
        }));
        const { placed, pages } = packShelves(items, 256, 2);
        expect(placed).toHaveLength(60);
        expect(pages.length).toBeGreaterThan(1);
        for (const p of placed) {
            const page = pages[p.page];
            expect(p.x + p.w).toBeLessThanOrEqual(256);
            expect(p.y + p.h).toBeLessThanOrEqual(256);
            expect(page).toBeDefined();
        }
        for (let i = 0; i < placed.length; i++)
            for (let j = i + 1; j < placed.length; j++) {
                const a = placed[i];
                const b = placed[j];
                if (!a || !b || a.page !== b.page) continue;
                const apart =
                    a.x + a.w <= b.x ||
                    b.x + b.w <= a.x ||
                    a.y + a.h <= b.y ||
                    b.y + b.h <= a.y;
                expect(apart, `${a.id} vs ${b.id}`).toBe(true);
            }
    });
    it("refuses an item bigger than a page", () => {
        expect(() =>
            packShelves([{ id: "big", w: 300, h: 10 }], 256),
        ).toThrow();
    });
});

describe("zoom and pan", () => {
    it("zooms around a point and keeps the stage covering the viewport", () => {
        const v = zoomView(HOME, 2, 800, 450, 400, 225);
        expect(v.zoom).toBe(2);
        expect(v.x).toBe(-400);
        expect(v.y).toBe(-225);
        const corner = zoomView(HOME, 2, 800, 450, 0, 0);
        expect(corner).toEqual({ zoom: 2, x: 0, y: 0 });
    });
    it("clamps zoom and pan", () => {
        expect(zoomView(HOME, 9, 800, 450).zoom).toBe(MAX_ZOOM);
        expect(zoomView(HOME, 0.2, 800, 450).zoom).toBe(1);
        const z = zoomView(HOME, 2, 800, 450);
        expect(panView(z, 5000, 5000, 800, 450)).toEqual({
            zoom: 2,
            x: 0,
            y: 0,
        });
        expect(panView(z, -5000, -5000, 800, 450)).toEqual({
            zoom: 2,
            x: -800,
            y: -450,
        });
        expect(clampView({ zoom: 1, x: -50, y: -50 }, 800, 450)).toEqual(HOME);
    });
});
