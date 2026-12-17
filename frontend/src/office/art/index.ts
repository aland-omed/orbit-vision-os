import cameraCart from "./camera-cart.svg?raw";
import chair from "./chair.svg?raw";
import characterBlocked from "./character-blocked.svg?raw";
import characterCelebrating from "./character-celebrating.svg?raw";
import characterIdle from "./character-idle.svg?raw";
import characterReviewing from "./character-reviewing.svg?raw";
import characterWalkingA from "./character-walking-a.svg?raw";
import characterWalkingB from "./character-walking-b.svg?raw";
import characterWorking from "./character-working.svg?raw";
import desk from "./desk.svg?raw";
import deskLit from "./desk-screen-lit.svg?raw";
import directorDesk from "./director-desk.svg?raw";
import directorDeskLit from "./director-desk-screen-lit.svg?raw";
import dossier from "./dossier.svg?raw";
import editBay from "./edit-bay.svg?raw";
import floor from "./floor.svg?raw";
import humanPlate from "./human-plate.svg?raw";
import ownerDesk from "./owner-desk.svg?raw";
import ownerDeskLit from "./owner-desk-lit.svg?raw";
import propChart from "./prop-chart.svg?raw";
import propClapper from "./prop-clapper.svg?raw";
import propClipboard from "./prop-clipboard.svg?raw";
import propGlobe from "./prop-globe.svg?raw";
import propHeadset from "./prop-headset.svg?raw";
import propLayouts from "./prop-layouts.svg?raw";
import propNotebook from "./prop-notebook.svg?raw";
import propPhone from "./prop-phone.svg?raw";
import propRoadmap from "./prop-roadmap.svg?raw";
import propSources from "./prop-sources.svg?raw";
import propSwatches from "./prop-swatches.svg?raw";
import propTablet from "./prop-tablet.svg?raw";
import reviewTable from "./review-table.svg?raw";
import thumbImage from "./thumb-image.svg?raw";
import thumbLayout from "./thumb-layout.svg?raw";
import thumbOther from "./thumb-other.svg?raw";
import thumbText from "./thumb-text.svg?raw";
import thumbVideo from "./thumb-video.svg?raw";

/**
 * The office art, authored as SVG (frontend/scripts/office-art.py computes the geometry) and
 * rasterized at 2× for retina by the PixiJS layer. Every file's viewBox puts the piece's floor
 * anchor at (0, 0), so the sprite anchor is read from the viewBox and nothing is hand-tuned.
 */
export const ART = {
    cameraCart,
    chair,
    characterBlocked,
    characterCelebrating,
    characterIdle,
    characterReviewing,
    characterWalkingA,
    characterWalkingB,
    characterWorking,
    desk,
    deskLit,
    directorDesk,
    directorDeskLit,
    dossier,
    editBay,
    floor,
    humanPlate,
    ownerDesk,
    ownerDeskLit,
    reviewTable,
} as const;

/** Artifact thumbnails drawn on a desk monitor (same box as desk.svg), by artifact kind group. */
export const THUMBS = {
    text: thumbText,
    image: thumbImage,
    layout: thumbLayout,
    video: thumbVideo,
    other: thumbOther,
} as const;
export type ThumbKey = keyof typeof THUMBS;

/** Artifact `kind` (docs/PROTOCOLS.md `artifact.created`) to its thumbnail. Unknown kinds draw the neutral one. */
export function thumbOf(kind: string | null): ThumbKey {
    switch (kind) {
        case "graphic":
        case "image":
        case "mood_board":
            return "image";
        case "carousel":
        case "layout":
        case "template":
            return "layout";
        case "video":
        case "shot_plan":
        case "video_brief":
            return "video";
        case "concept":
        case "script":
        case "caption":
        case "copy":
        case "plan":
        case "research":
        case "report":
            return "text";
        default:
            return "other";
    }
}

/** One identity prop per role, drawn on its desk (static: identity, never status). */
export const PROPS = {
    chart: propChart,
    clapper: propClapper,
    clipboard: propClipboard,
    globe: propGlobe,
    headset: propHeadset,
    layouts: propLayouts,
    notebook: propNotebook,
    phone: propPhone,
    roadmap: propRoadmap,
    sources: propSources,
    swatches: propSwatches,
    tablet: propTablet,
} as const;
export type PropKey = keyof typeof PROPS;
export type ArtKey = keyof typeof ART;

/** Rasterization scale: 2× the logical size (docs/UI-UX.md). */
export const ART_RESOLUTION = 2;

export interface ViewBox {
    x: number;
    y: number;
    width: number;
    height: number;
}

export function viewBoxOf(svg: string): ViewBox {
    const m = /viewBox="([-\d.]+) ([-\d.]+) ([\d.]+) ([\d.]+)"/.exec(svg);
    if (!m) throw new Error("office art: SVG without a viewBox");
    return {
        x: Number(m[1]),
        y: Number(m[2]),
        width: Number(m[3]),
        height: Number(m[4]),
    };
}

/** Sprite anchor (0..1) that puts the SVG's (0, 0) on the sprite position. */
export function anchorOf(svg: string): { x: number; y: number } {
    const vb = viewBoxOf(svg);
    return { x: -vb.x / vb.width, y: -vb.y / vb.height };
}

/** Fills `{{name}}` tokens. Unknown tokens are an authoring error. */
export function fill(svg: string, tokens: Record<string, string>): string {
    return svg.replace(/\{\{(\w+)\}\}/g, (_, name: string) => {
        const value = tokens[name];
        if (value === undefined)
            throw new Error(`office art: missing token ${name}`);
        return value;
    });
}

function hex(color: string): [number, number, number] {
    const m = /^#([0-9a-f]{6})$/i.exec(color);
    if (!m?.[1]) throw new Error(`office art: not a hex color ${color}`);
    const n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

function toHex([r, g, b]: [number, number, number]): string {
    return `#${[r, g, b]
        .map((c) =>
            Math.round(Math.max(0, Math.min(255, c)))
                .toString(16)
                .padStart(2, "0"),
        )
        .join("")}`;
}

/** Linear mix of two hex colors; `t` = share of `b`. */
export function mix(a: string, b: string, t: number): string {
    const ca = hex(a);
    const cb = hex(b);
    return toHex([
        ca[0] + (cb[0] - ca[0]) * t,
        ca[1] + (cb[1] - ca[1]) * t,
        ca[2] + (cb[2] - ca[2]) * t,
    ]);
}

/** `--bg-2`: department accents are mixed over it so full `--accent` stays a status color. */
export const BG_2 = "#1A2029";

/**
 * Department accent on furniture, floor and dossier stripes: about 45 percent of the hue over
 * `--bg-2` (docs/UI-UX.md). Full `--accent` is reserved for working rings, lit screens and tool
 * chips, so the Research cyan never reads as live activity.
 */
export function muted(hue: string): string {
    return mix(hue, BG_2, 0.55);
}

export type CharacterPose =
    | "idle"
    | "working"
    | "blocked"
    | "reviewing"
    | "walkingA"
    | "walkingB"
    | "celebrating"
    | "coffee"
    | "stretch"
    | "ponder"
    | "frustrated"
    | "typingA"
    | "typingB";

export const CHARACTER_POSES: CharacterPose[] = [
    "idle",
    "working",
    "blocked",
    "reviewing",
    "walkingA",
    "walkingB",
    "celebrating",
    "coffee",
    "stretch",
    "ponder",
    "frustrated",
    "typingA",
    "typingB",
];

const POSE_SOURCE: Record<CharacterPose, string> = {
    idle: characterIdle,
    working: characterWorking,
    blocked: characterBlocked,
    reviewing: characterReviewing,
    walkingA: characterWalkingA,
    walkingB: characterWalkingB,
    celebrating: characterCelebrating,
    coffee: characterIdle,
    stretch: characterIdle,
    ponder: characterIdle,
    frustrated: characterBlocked,
    typingA: characterIdle,
    typingB: characterIdle,
};

/** Hair drawn around a head centred on (0, 0), radius 7. Colors are tokens of the variant. */
export const HAIR_STYLES = {
    short: (c: string) =>
        `<path d="M -7.2 -1 A 7.2 7.2 0 0 1 7.2 -1 L 6 -3 Q 0 -5 -6 -3 Z" fill="${c}"/>`,
    long: (c: string) =>
        `<path d="M -7.2 3 L -7.2 -1 A 7.2 7.2 0 0 1 7.2 -1 L 7.2 3 L 5.6 3 L 5.6 -3 Q 0 -5 -5.6 -3 L -5.6 3 Z" fill="${c}"/>`,
    bun: (c: string) =>
        `<path d="M -7.2 -1 A 7.2 7.2 0 0 1 7.2 -1 L 6 -3 Q 0 -5 -6 -3 Z" fill="${c}"/><circle cx="0" cy="-9" r="3.2" fill="${c}"/>`,
    cap: (c: string) =>
        `<path d="M -7.4 -2 A 7.4 7.4 0 0 1 7.4 -2 Z" fill="${c}"/><path d="M 2 -2 L 11 -1 L 2 0 Z" fill="${c}"/>`,
    curly: (c: string) =>
        `<circle cx="-4.6" cy="-4.6" r="3.2" fill="${c}"/><circle cx="0" cy="-6.4" r="3.4" fill="${c}"/><circle cx="4.6" cy="-4.6" r="3.2" fill="${c}"/><circle cx="-6" cy="-1" r="2.2" fill="${c}"/><circle cx="6" cy="-1" r="2.2" fill="${c}"/>`,
    bald: (c: string) =>
        `<path d="M -6.4 -2 Q 0 -4.2 6.4 -2 L 5.6 -3.2 Q 0 -5 -5.6 -3.2 Z" fill="${c}" fill-opacity="0.55"/>`,
} as const;
export type HairStyle = keyof typeof HAIR_STYLES;

/** What makes a figure itself: skin, hair color and style. Roles and humans each get their own. */
export interface FigureLook {
    skin: string;
    hair: string;
    style: HairStyle;
}

const SKIN_TONES = [
    ["#D8B596", "#BF9C7E"],
    ["#C58F6B", "#A9755A"],
    ["#8F6247", "#76503A"],
    ["#E6C3A5", "#CBA487"],
    ["#B07B58", "#946548"],
] as const;

/** One look per role and human: distinct at a glance without any text. */
export const FIGURE_LOOKS: Record<string, FigureLook> = {
    director: { skin: "0", hair: "#2A2230", style: "short" },
    account_lead: { skin: "3", hair: "#4A2F24", style: "long" },
    researcher: { skin: "1", hair: "#1E1A22", style: "curly" },
    strategist: { skin: "0", hair: "#6B5B4B", style: "bun" },
    ads_analyst: { skin: "2", hair: "#1E1A22", style: "short" },
    creative_director: { skin: "4", hair: "#2A2230", style: "long" },
    writer: { skin: "3", hair: "#7A4B2A", style: "cap" },
    localizer: { skin: "1", hair: "#2A2230", style: "bun" },
    designer: { skin: "4", hair: "#3B2A52", style: "curly" },
    template_studio: { skin: "2", hair: "#2A2230", style: "cap" },
    reviewer: { skin: "0", hair: "#8A8F99", style: "short" },
    producer: { skin: "1", hair: "#4A2F24", style: "long" },
    videographer: { skin: "2", hair: "#2A2230", style: "cap" },
    editor: { skin: "3", hair: "#1E1A22", style: "bald" },
};

export function lookOf(key: string): FigureLook {
    return FIGURE_LOOKS[key] ?? { skin: "0", hair: "#2A2230", style: "short" };
}

function skinPair(index: string): readonly [string, string] {
    return SKIN_TONES[Number(index)] ?? SKIN_TONES[0];
}

/**
 * Character colors: department hue (slightly darkened) for a role with a step, a desaturated slate for idle, so an
 * idle role never reads as busy at a glance.
 */
export function characterSvg(
    pose: CharacterPose,
    hue: string,
    look: FigureLook = lookOf(""),
    /** Desaturated slate body: the figure has no step (idle), whatever it is doing on the path. */
    calm: boolean = pose === "idle",
): string {
    // A role with a step keeps its department identity, darkened a quarter toward --bg-2 so a
    // Research character is never the exact cyan of a working ring.
    const body = calm ? mix(hue, "#4A505E", 0.7) : mix(hue, BG_2, 0.25);
    const [skin, skinD] = skinPair(look.skin);
    let source = POSE_SOURCE[pose];
    const mood = pose === "blocked" || pose === "frustrated";
    const eyes = mood
        ? '<path d="M-4-43l3 1m2 0l3-1" stroke="#392e34" stroke-width="1.1" stroke-linecap="round"/><path d="M-2-37q2-2 4 0" stroke="#6e4943" fill="none" stroke-width=".8"/>'
        : '<circle cx="-2.8" cy="-41" r=".7" fill="#302936"/><circle cx="2.8" cy="-41" r=".7" fill="#302936"/><path d="M-1.5-37.8q1.5 1 3 0" stroke="#8b5e51" stroke-width=".7" fill="none"/>';
    if (["stretch", "typingA", "typingB"].includes(pose)) {
        source = source.replace(/<rect x="-13.5"[^>]*\/>/, "");
    }
    if (["stretch", "coffee", "ponder", "typingA", "typingB"].includes(pose)) {
        source = source.replace(/<rect x="9.5"[^>]*\/>/, "");
    }
    let gesture = "";
    if (pose === "coffee")
        gesture =
            '<path d="M10-25L6-34" stroke="{{bodyDeep}}" stroke-width="5" stroke-linecap="round"/><rect x="1" y="-37" width="8" height="7" rx="2" fill="#ead7b8"/><path d="M9-36q5 0 2 4" fill="none" stroke="#ead7b8" stroke-width="1.5"/>';
    if (pose === "stretch")
        gesture =
            '<path d="M-10-30L-16-43M10-30L16-43" stroke="{{bodyDeep}}" stroke-width="5" stroke-linecap="round"/><circle cx="-16" cy="-44" r="2.3" fill="{{skin}}"/><circle cx="16" cy="-44" r="2.3" fill="{{skin}}"/>';
    if (pose === "ponder")
        gesture =
            '<path d="M10-25L8-37" stroke="{{bodyDeep}}" stroke-width="5" stroke-linecap="round"/><circle cx="7" cy="-37" r="2.2" fill="{{skin}}"/>';
    if (pose === "typingA" || pose === "typingB") {
        const d = pose === "typingA" ? 1 : -1;
        gesture = `<path d="M-10-27l5 ${7 + d}M10-27l-4 ${7 - d}" stroke="{{skin}}" stroke-width="3.2" stroke-linecap="round"/>`;
    }
    source = source.replace(
        "</svg>",
        `${eyes}${gesture}<path d="M-5-30l3 3 3-3" fill="none" stroke="#ffffff" stroke-opacity=".22" stroke-width=".8"/><path d="M-7-1h6M2-1h5" stroke="#161e2b" stroke-width="2.4" stroke-linecap="round"/></svg>`,
    );
    return fill(source, {
        body,
        bodyDeep: mix(body, "#0B0E13", 0.35),
        skin,
        skinD,
        hair: HAIR_STYLES[look.style](look.hair),
    });
}

/** Department hues of docs/UI-UX.md by API department name. */
export const DEPARTMENT_HEX: Record<string, string> = {
    Management: "#9B8CFF",
    "Research & Strategy": "#3DD6D0",
    Creative: "#FF8FAB",
    Production: "#F5A524",
    "Advertising & Analytics": "#6EC1FF",
};

export function departmentHex(department: string): string {
    return DEPARTMENT_HEX[department] ?? "#808999";
}
