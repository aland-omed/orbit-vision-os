import {
    HUMAN_KEYS,
    type HumanKey,
    humanSeatPoint,
    iso,
    type Point,
    ROLE_SEATS,
    seatPoint,
} from "./layout";

/**
 * The office path graph (Phase 5, p5.movement). Characters never move on their own: a recorded
 * event queues a walk, and the walk follows a precomputed route over this graph between two
 * anchors. Routes are computed once at module load (Dijkstra from every anchor), so playing a
 * walk costs a lookup.
 *
 * Anchors are named strings:
 *   `seat:<role>`            a role's own seat
 *   `human:<key>`            a human avatar's seat
 *   `director:<n>`           a standing spot in the Director's office (a blocked role goes here)
 *   `review:<n>`             a standing spot at the review table
 * Every other node (`hub:*`, `corridor:*`) is a waypoint that no character stands on.
 */

export const SEAT = "seat";
export const DIRECTOR_SLOTS = 6;
export const REVIEW_SLOTS = 2;

type Grid = [number, number];

const WAYPOINTS: Record<string, Grid> = {
    "corridor:0": [3.9, 3.9],
    "corridor:1": [5.0, 5.0],
    "corridor:2": [6.2, 6.2],
    "hub:director": [3.4, 3.3],
    "hub:research": [3.1, 5.4],
    "hub:strategy": [4.2, 6.3],
    "hub:creative:0": [5.9, 4.7],
    "hub:creative:1": [7.4, 4.7],
    "hub:review": [8.4, 5.3],
    "hub:production": [5.0, 6.7],
    "hub:owner": [7.0, 6.9],
};

/** Standing spots in front of the Director's desk and review table. */
const SLOTS: Record<string, Grid> = {
    "director:0": [1.2, 2.7],
    "director:1": [1.7, 3.1],
    "director:2": [2.5, 3.2],
    "director:3": [3.1, 2.6],
    "director:4": [3.2, 1.9],
    "director:5": [0.9, 2.0],
    "review:0": [8.4, 5.9],
    "review:1": [9.2, 5.9],
};

const WAYPOINT_EDGES: [string, string][] = [
    ["corridor:0", "corridor:1"],
    ["corridor:1", "corridor:2"],
    ["corridor:0", "hub:director"],
    ["corridor:1", "hub:research"],
    ["hub:research", "hub:strategy"],
    ["corridor:1", "hub:strategy"],
    ["corridor:1", "hub:creative:0"],
    ["hub:creative:0", "hub:creative:1"],
    ["hub:creative:1", "hub:review"],
    ["corridor:1", "hub:production"],
    ["corridor:2", "hub:production"],
    ["corridor:2", "hub:owner"],
    ["hub:owner", "hub:review"],
];

function hubFor(grid: Grid, hubs: string[]): string {
    let best = hubs[0] ?? "corridor:1";
    let bestD = Number.POSITIVE_INFINITY;
    for (const h of hubs) {
        const w = WAYPOINTS[h];
        if (!w) continue;
        const d = Math.hypot(w[0] - grid[0], w[1] - grid[1]);
        if (d < bestD) {
            bestD = d;
            best = h;
        }
    }
    return best;
}

const STATION_HUBS: Record<string, string[]> = {
    director_office: ["hub:director"],
    research_desk: ["hub:research"],
    strategy_desk: ["hub:strategy"],
    creative_desk: ["hub:creative:0", "hub:creative:1"],
    review_table: ["hub:review"],
    production_corner: ["hub:production"],
    owner_desk: ["hub:owner"],
};

/** Stage position of a grid point for node coordinates. */
const pos = (g: Grid): Point => iso(g[0], g[1]);

interface Graph {
    nodes: Map<string, Point>;
    adj: Map<string, { to: string; w: number }[]>;
    anchors: string[];
}

function buildGraph(): Graph {
    const nodes = new Map<string, Point>();
    const adj = new Map<string, { to: string; w: number }[]>();
    const add = (id: string, p: Point) => {
        nodes.set(id, p);
        if (!adj.has(id)) adj.set(id, []);
    };
    const link = (a: string, b: string) => {
        const pa = nodes.get(a);
        const pb = nodes.get(b);
        if (!pa || !pb) return;
        const w = Math.hypot(pa.x - pb.x, pa.y - pb.y);
        adj.get(a)?.push({ to: b, w });
        adj.get(b)?.push({ to: a, w });
    };
    for (const [id, g] of Object.entries(WAYPOINTS)) add(id, pos(g));
    for (const [id, g] of Object.entries(SLOTS)) add(id, pos(g));
    for (const [a, b] of WAYPOINT_EDGES) link(a, b);

    const anchors: string[] = [...Object.keys(SLOTS)];
    for (const [id] of Object.entries(SLOTS)) {
        const grid = SLOTS[id];
        if (!grid) continue;
        const hub = id.startsWith("director")
            ? "hub:director"
            : hubFor(grid, STATION_HUBS.review_table ?? []);
        link(id, hub);
    }
    for (const [role, ref] of Object.entries(ROLE_SEATS)) {
        const p = seatPoint(role);
        if (!p) continue;
        const id = `${SEAT}:${role}`;
        add(id, p);
        anchors.push(id);
        const hubs = STATION_HUBS[ref.station] ?? ["corridor:1"];
        // The seat's hub is the nearest hub of its station, in stage pixels.
        let best = hubs[0] ?? "corridor:1";
        let bestD = Number.POSITIVE_INFINITY;
        for (const h of hubs) {
            const hp = nodes.get(h);
            if (!hp) continue;
            const d = Math.hypot(hp.x - p.x, hp.y - p.y);
            if (d < bestD) {
                bestD = d;
                best = h;
            }
        }
        link(id, best);
    }
    for (const key of HUMAN_KEYS) {
        const id = `human:${key}`;
        add(id, humanSeatPoint(key));
        anchors.push(id);
        link(id, "hub:production");
    }
    return { nodes, adj, anchors };
}

const GRAPH = buildGraph();

function dijkstra(source: string): Map<string, string[]> {
    const dist = new Map<string, number>([[source, 0]]);
    const prev = new Map<string, string>();
    const open = new Set<string>([source]);
    const done = new Set<string>();
    while (open.size > 0) {
        let u: string | null = null;
        let best = Number.POSITIVE_INFINITY;
        for (const id of open) {
            const d = dist.get(id) ?? Number.POSITIVE_INFINITY;
            if (d < best) {
                best = d;
                u = id;
            }
        }
        if (u === null) break;
        open.delete(u);
        done.add(u);
        for (const edge of GRAPH.adj.get(u) ?? []) {
            if (done.has(edge.to)) continue;
            const alt = best + edge.w;
            if (alt < (dist.get(edge.to) ?? Number.POSITIVE_INFINITY)) {
                dist.set(edge.to, alt);
                prev.set(edge.to, u);
                open.add(edge.to);
            }
        }
    }
    const routes = new Map<string, string[]>();
    for (const target of GRAPH.anchors) {
        if (!dist.has(target)) continue;
        const path = [target];
        let cur = target;
        while (cur !== source) {
            const p = prev.get(cur);
            if (p === undefined) break;
            path.unshift(p);
            cur = p;
        }
        routes.set(target, path);
    }
    return routes;
}

/** Precomputed at load: ROUTES[from][to] is the node list from one anchor to another. */
const ROUTES: Map<string, Map<string, string[]>> = new Map(
    GRAPH.anchors.map((a) => [a, dijkstra(a)]),
);

export const ANCHORS: readonly string[] = GRAPH.anchors;

export const seatAnchor = (role: string): string => `${SEAT}:${role}`;
export const humanAnchor = (key: HumanKey): string => `human:${key}`;

/** Stage position of an anchor, or null when it does not exist. */
export function anchorPoint(anchor: string): Point | null {
    return GRAPH.nodes.get(anchor) ?? null;
}

/** The node ids of the precomputed route, both ends included. Empty when either anchor is unknown. */
export function routeNodes(from: string, to: string): string[] {
    if (from === to) return GRAPH.nodes.has(from) ? [from] : [];
    return ROUTES.get(from)?.get(to) ?? [];
}

/** The route as stage points (first = `from`, last = `to`). */
export function route(from: string, to: string): Point[] {
    const points: Point[] = [];
    for (const id of routeNodes(from, to)) {
        const p = GRAPH.nodes.get(id);
        if (p) points.push(p);
    }
    return points;
}

export function routeLength(points: Point[]): number {
    let total = 0;
    for (let i = 1; i < points.length; i++) {
        const a = points[i - 1];
        const b = points[i];
        if (a && b) total += Math.hypot(b.x - a.x, b.y - a.y);
    }
    return total;
}

/** Position at progress `t` (0..1) along the route by length; the heading says which way a figure faces. */
export function pointAlong(
    points: Point[],
    t: number,
): Point & { dx: number; dy: number } {
    const first = points[0];
    if (!first) return { x: 0, y: 0, dx: 0, dy: 0 };
    const total = routeLength(points);
    if (total === 0 || t <= 0) {
        const second = points[1];
        return {
            ...first,
            dx: second ? second.x - first.x : 0,
            dy: second ? second.y - first.y : 0,
        };
    }
    let remaining = Math.min(1, t) * total;
    for (let i = 1; i < points.length; i++) {
        const a = points[i - 1];
        const b = points[i];
        if (!a || !b) continue;
        const len = Math.hypot(b.x - a.x, b.y - a.y);
        if (remaining <= len || i === points.length - 1) {
            const f = len === 0 ? 1 : Math.min(1, remaining / len);
            return {
                x: a.x + (b.x - a.x) * f,
                y: a.y + (b.y - a.y) * f,
                dx: b.x - a.x,
                dy: b.y - a.y,
            };
        }
        remaining -= len;
    }
    const last = points[points.length - 1] ?? first;
    return { ...last, dx: 0, dy: 0 };
}

/** Where a role stands in the Director's office: a stable slot by rank among the roles sent there. */
export const directorAnchor = (rank: number): string =>
    `director:${rank % DIRECTOR_SLOTS}`;
export const reviewAnchor = (rank: number): string =>
    `review:${rank % REVIEW_SLOTS}`;
