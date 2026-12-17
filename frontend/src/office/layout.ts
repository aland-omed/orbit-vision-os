import type { PropKey } from "./art";
/**
 * Floor plan of the Living Office v0 (docs/UI-UX.md, "Living Office art rules").
 *
 * Everything here is in logical stage pixels on a 2:1 isometric grid (tile 96 x 48, the same
 * projection as frontend/scripts/office-art.py). The canvas is scaled to its container; DOM
 * overlays use the same numbers as percentages of the stage, so they stay on the art at every
 * size without measuring anything.
 *
 * The canvas never mirrors (docs/UI-UX.md, Localization), so these are physical coordinates.
 */

/** The stage is cropped to the floor and its low back walls (art/floor.svg). */
export const STAGE_W = 984;
export const STAGE_H = 568;

export const TILE_W = 96;
export const TILE_H = 48;
/** Screen position of grid origin (the top corner of the floor), as in art/floor.svg. */
const ORIGIN_X = 492;
const ORIGIN_Y = 64;

export interface Point {
    x: number;
    y: number;
}

/** Grid (gx, gy) to stage pixels. +gx runs down-right, +gy runs down-left. */
export function iso(gx: number, gy: number): Point {
    return {
        x: ORIGIN_X + ((gx - gy) * TILE_W) / 2,
        y: ORIGIN_Y + ((gx + gy) * TILE_H) / 2,
    };
}

export type StationId =
    | "director_office"
    | "research_desk"
    | "strategy_desk"
    | "creative_desk"
    | "review_table"
    | "production_corner"
    | "owner_desk";

export type FurnitureKind =
    | "desk"
    | "director_desk"
    | "review_table"
    | "owner_desk"
    | "chair"
    | "camera_cart"
    | "edit_bay";

export interface Furniture {
    kind: FurnitureKind;
    /** Grid position of the piece's footprint center (the SVG anchor). */
    at: [number, number];
}

export interface Seat {
    /** Grid position of the character's feet. */
    at: [number, number];
    /** Index into the station's `furniture` of the piece this seat works at. */
    desk: number;
}

export interface Station {
    id: StationId;
    /** Department hue of the furniture accents (drawn muted, see art `muted`). */
    hue: string;
    furniture: Furniture[];
    seats: Seat[];
    /** Grid point of the station's DOM label. */
    label: [number, number];
}

/** A seat behind a desk at (gx, gy): half a tile further back along gy. */
const behind = (gx: number, gy: number, desk: number): Seat => ({
    at: [gx, gy - 0.5],
    desk,
});

/**
 * Six stations around the central corridor (the gx = gy diagonal): Management at the top center,
 * Research & Strategy on the left wing, Creative and its review table on the right wing, the
 * owner's desk at the bottom center. Zones match the tints in art/floor.svg.
 */
export const STATIONS: Record<StationId, Station> = {
    director_office: {
        id: "director_office",
        hue: "#9B8CFF",
        furniture: [
            { kind: "director_desk", at: [1.9, 1.9] },
            { kind: "desk", at: [3.6, 0.8] },
        ],
        seats: [behind(1.9, 1.9, 0), behind(3.6, 0.8, 1)],
        label: [2.7, 2.9],
    },
    research_desk: {
        id: "research_desk",
        hue: "#3DD6D0",
        furniture: [{ kind: "desk", at: [1.2, 6.0] }],
        seats: [behind(1.2, 6.0, 0)],
        // Open floor to the right of the desk, toward the corridor: clear of the Researcher's halo
        // and the Strategy desks (labels are also obstacles in the overlay collision pass).
        label: [2.2, 5.2],
    },
    // Desks in a row keep gx + gy constant, so they line up horizontally on screen and their
    // name tags do not overlap.
    strategy_desk: {
        id: "strategy_desk",
        hue: "#3DD6D0",
        furniture: [
            { kind: "desk", at: [2.6, 8.4] },
            { kind: "desk", at: [3.8, 7.2] },
        ],
        seats: [behind(2.6, 8.4, 0), behind(3.8, 7.2, 1)],
        label: [3.6, 8.4],
    },
    // Two rows, 2 behind and 3 in front, 1.5 grid units apart along each row and offset by half
    // a desk, so no two characters (or their name tags) stand in the same column.
    creative_desk: {
        id: "creative_desk",
        hue: "#FF8FAB",
        furniture: [
            { kind: "desk", at: [5.75, 2.25] },
            { kind: "desk", at: [7.25, 0.75] },
            { kind: "desk", at: [6.0, 4.0] },
            { kind: "desk", at: [7.5, 2.5] },
            { kind: "desk", at: [9.0, 1.0] },
        ],
        seats: [
            behind(5.75, 2.25, 0),
            behind(7.25, 0.75, 1),
            behind(6.0, 4.0, 2),
            behind(7.5, 2.5, 3),
            behind(9.0, 1.0, 4),
        ],
        label: [10.1, 2.2],
    },
    review_table: {
        id: "review_table",
        hue: "#FF8FAB",
        furniture: [{ kind: "review_table", at: [9.4, 5.0] }],
        seats: [{ at: [9.0, 4.3], desk: 0 }],
        label: [9.9, 6.0],
    },
    // Neutral: amber is reserved for the approval badge and the "approval owed" chip.
    // The humans' corner: the Producer's desk, the editor's edit bay and the videographer's camera
    // cart. The two people are not roles; they appear only as avatars (see HUMAN_SEATS).
    production_corner: {
        id: "production_corner",
        hue: "#F5A524",
        furniture: [
            { kind: "desk", at: [7.0, 9.4] },
            { kind: "edit_bay", at: [5.7, 9.0] },
            { kind: "camera_cart", at: [5.7, 7.7] },
        ],
        seats: [
            behind(7.0, 9.4, 0),
            behind(5.7, 9.0, 1),
            { at: [5.1, 7.5], desk: 2 },
        ],
        label: [5.9, 6.9],
    },
    owner_desk: {
        id: "owner_desk",
        hue: "#5C6573",
        furniture: [
            { kind: "chair", at: [8.2, 7.55] },
            { kind: "owner_desk", at: [8.2, 8.2] },
        ],
        // The owner is the human user, not a role: the chair stays empty and no figure is drawn.
        seats: [],
        label: [8.6, 9.0],
    },
};

export const STATION_ORDER: StationId[] = [
    "director_office",
    "research_desk",
    "strategy_desk",
    "creative_desk",
    "review_table",
    "production_corner",
    "owner_desk",
];

/**
 * The twelve runtime roles (docs/AGENTS.md) on the six v0 stations. docs/UI-UX.md fixes the
 * Director at the top center, the review table in Creative and the Template Studio beside the
 * Designer; the rest is a v0 choice until the full floor plan (Production corner, Advertising
 * zone) arrives in Phase 5:
 *
 * - Account Lead shares the Director's office (Management).
 * - Ads & Analytics sits at the Strategy desk: its recommendations feed strategy, and v0 has no
 *   Advertising zone.
 * - Producer sits in the production corner (Phase 5) with the videographer and the editor.
 * - Creative Director, Writer, Localizer, Designer and Template Studio share the Creative desk,
 *   Template Studio in the seat next to the Designer.
 * - Quality Reviewer sits at the review table.
 *
 * The owner's chair stays empty: the office shows no figure for a human, only the approval badge
 * on the owner's desk. A role key not listed here is shown in the list but has no seat.
 */
export const ROLE_SEATS: Record<string, { station: StationId; seat: number }> =
    {
        director: { station: "director_office", seat: 0 },
        account_lead: { station: "director_office", seat: 1 },
        researcher: { station: "research_desk", seat: 0 },
        strategist: { station: "strategy_desk", seat: 0 },
        ads_analyst: { station: "strategy_desk", seat: 1 },
        creative_director: { station: "creative_desk", seat: 0 },
        writer: { station: "creative_desk", seat: 1 },
        localizer: { station: "creative_desk", seat: 2 },
        designer: { station: "creative_desk", seat: 3 },
        template_studio: { station: "creative_desk", seat: 4 },
        reviewer: { station: "review_table", seat: 0 },
        producer: { station: "production_corner", seat: 0 },
    };

/**
 * The two humans of the production team. They are not roles and have no run steps: an avatar is
 * drawn at their seat, marked as a person, and changes only on a recorded assignment event
 * (docs/PROTOCOLS.md, `assignment.*`).
 */
export type HumanKey = "videographer" | "editor";
export const HUMAN_KEYS: HumanKey[] = ["videographer", "editor"];
export const HUMAN_SEATS: Record<
    HumanKey,
    { station: StationId; seat: number }
> = {
    editor: { station: "production_corner", seat: 1 },
    videographer: { station: "production_corner", seat: 2 },
};

export function humanSeatPoint(key: HumanKey): Point {
    const ref = HUMAN_SEATS[key];
    const seat = STATIONS[ref.station].seats[ref.seat];
    return seat ? iso(seat.at[0], seat.at[1]) : iso(5.5, 8);
}

/** Department of each runtime role (config/orbit.php), only to rasterize the art ahead of the first snapshot. */
export const ROLE_DEPARTMENT: Record<string, string> = {
    director: "Management",
    account_lead: "Management",
    researcher: "Research & Strategy",
    strategist: "Research & Strategy",
    creative_director: "Creative",
    writer: "Creative",
    localizer: "Creative",
    designer: "Creative",
    reviewer: "Creative",
    template_studio: "Creative",
    producer: "Production",
    ads_analyst: "Advertising & Analytics",
};

/** Each role's identity prop (art/prop-*.svg), on its desk. Static: identity, never status. */
export const ROLE_PROPS: Record<string, PropKey> = {
    director: "headset",
    account_lead: "phone",
    researcher: "sources",
    strategist: "roadmap",
    ads_analyst: "chart",
    creative_director: "swatches",
    writer: "notebook",
    localizer: "globe",
    designer: "tablet",
    template_studio: "layouts",
    reviewer: "clipboard",
    producer: "clapper",
};

/** Desk-top height (stage px) of each furniture kind, where props stand. */
export const SURFACE_Z: Record<FurnitureKind, number> = {
    desk: 26,
    director_desk: 28,
    review_table: 21,
    owner_desk: 28,
    chair: 14,
    camera_cart: 13,
    edit_bay: 26,
};

/** Where a role's prop stands: the right-hand back corner of its desk top, clear of the monitor. */
export function propPoint(roleKey: string): Point | null {
    const desk = deskOf(roleKey);
    if (!desk) return null;
    const [gx, gy] = desk.furniture.at;
    const wide = desk.furniture.kind === "director_desk";
    const table = desk.furniture.kind === "review_table";
    const p = table
        ? iso(gx - 0.35, gy + 0.2)
        : iso(gx + (wide ? 0.32 : 0.36), gy + (wide ? 0.18 : -0.12));
    return { x: p.x, y: p.y - SURFACE_Z[desk.furniture.kind] };
}

/** Roles in seat order (station by station, seat by seat): the keyboard order of the office. */
export const SEAT_ORDER: string[] = STATION_ORDER.flatMap((station) =>
    Object.entries(ROLE_SEATS)
        .filter(([, ref]) => ref.station === station)
        .sort((a, b) => a[1].seat - b[1].seat)
        .map(([key]) => key),
);

export function stationOf(roleKey: string): StationId | null {
    return ROLE_SEATS[roleKey]?.station ?? null;
}

function seatOf(roleKey: string): { station: Station; seat: Seat } | null {
    const ref = ROLE_SEATS[roleKey];
    if (!ref) return null;
    const station = STATIONS[ref.station];
    const seat = station.seats[ref.seat];
    return seat ? { station, seat } : null;
}

/** Feet anchor of a role's character in stage pixels, or null for a role without a seat. */
export function seatPoint(roleKey: string): Point | null {
    const found = seatOf(roleKey);
    return found ? iso(found.seat.at[0], found.seat.at[1]) : null;
}

/** The furniture a role works at; its screen lights up while the role has a running step. */
export function deskOf(
    roleKey: string,
): { station: StationId; index: number; furniture: Furniture } | null {
    const found = seatOf(roleKey);
    const furniture = found?.station.furniture[found.seat.desk];
    return found && furniture
        ? { station: found.station.id, index: found.seat.desk, furniture }
        : null;
}

/** Where a dossier leaves from or lands: the top of the role's desk. */
export function deskPoint(roleKey: string): Point | null {
    const desk = deskOf(roleKey);
    if (!desk) return null;
    const p = iso(desk.furniture.at[0], desk.furniture.at[1]);
    return { x: p.x, y: p.y - 30 };
}

/** Where a brief lands for a human: the top of their furniture (edit bay or camera cart). */
export function humanDeskPoint(key: HumanKey): Point {
    const ref = HUMAN_SEATS[key];
    const station = STATIONS[ref.station];
    const seat = station.seats[ref.seat];
    const furniture = seat ? station.furniture[seat.desk] : undefined;
    const p = furniture
        ? iso(furniture.at[0], furniture.at[1])
        : humanSeatPoint(key);
    return { x: p.x, y: p.y - 30 };
}

/** The owner's desk top, where an approval dossier lands and the lit tray glows. */
export function ownerDeskPoint(): Point {
    const desk = STATIONS.owner_desk.furniture.find(
        (f) => f.kind === "owner_desk",
    );
    const p = desk ? iso(desk.at[0], desk.at[1]) : iso(8.2, 8.2);
    return { x: p.x + 14, y: p.y - 32 };
}

export function stationLabelPoint(id: StationId): Point {
    const [gx, gy] = STATIONS[id].label;
    return iso(gx, gy);
}

/** The owner's approval badge: above the approvals tray on the owner's desk. */
export function ownerBadgePoint(): Point {
    const desk = STATIONS.owner_desk.furniture.find(
        (f) => f.kind === "owner_desk",
    );
    const p = desk ? iso(desk.at[0], desk.at[1]) : iso(8.2, 8.2);
    return { x: p.x + 14, y: p.y - 62 };
}

/** Percent of the stage, for DOM overlays. */
export function pct(p: Point): { left: string; top: string } {
    return {
        left: `${(p.x / STAGE_W) * 100}%`,
        top: `${(p.y / STAGE_H) * 100}%`,
    };
}
