import type { ReactNode } from "react";

/**
 * One geometric glyph per runtime role (docs/AGENTS.md), drawn on a 20 px grid with 1.5 px strokes.
 * The same identity will be used by the office avatars; colour comes from the department hue.
 */
const GLYPHS: Record<string, ReactNode> = {
    // Director: the orbit mark, a centre with a ring.
    director: (
        <>
            <circle cx="10" cy="10" r="2.5" fill="currentColor" stroke="none" />
            <circle cx="10" cy="10" r="6" />
        </>
    ),
    // Account lead: two overlapping circles, the agency and the client.
    account_lead: (
        <>
            <circle cx="7.5" cy="10" r="4" />
            <circle cx="12.5" cy="10" r="4" />
        </>
    ),
    // Researcher: a lens.
    researcher: (
        <>
            <circle cx="8.5" cy="8.5" r="4.25" />
            <path d="m11.75 11.75 4 4" />
        </>
    ),
    // Strategist: a route between two points.
    strategist: (
        <>
            <circle cx="5" cy="14.5" r="1.75" />
            <circle cx="15" cy="5.5" r="1.75" />
            <path d="M6.5 13.25c3-.5 1.5-5.5 4.5-6.5 1-.33 1.75-.5 2.5-.75" />
        </>
    ),
    // Creative director: a four-point spark.
    creative_director: (
        <path d="M10 3.5c.6 3.5 2.9 5.9 6.5 6.5-3.6.6-5.9 2.9-6.5 6.5-.6-3.6-2.9-5.9-6.5-6.5 3.6-.6 5.9-3 6.5-6.5z" />
    ),
    // Writer: lines of text with a short last line.
    writer: <path d="M4.5 6h11M4.5 10h11M4.5 14h6.5" />,
    // Localizer: two script directions meeting.
    localizer: (
        <>
            <path d="M3.5 7.5h8m-2.5-2.5 2.5 2.5-2.5 2.5" />
            <path d="M16.5 12.5h-8m2.5-2.5-2.5 2.5 2.5 2.5" />
        </>
    ),
    // Graphic designer: a frame with a shape inside.
    designer: (
        <>
            <rect x="3.75" y="3.75" width="12.5" height="12.5" rx="2" />
            <circle cx="12" cy="8" r="1.75" />
            <path d="m3.75 14 4-4 4.5 4.5" />
        </>
    ),
    // Quality reviewer: a check inside a ring.
    reviewer: (
        <>
            <circle cx="10" cy="10" r="6.25" />
            <path d="m7.25 10.25 1.9 1.9 3.6-3.9" />
        </>
    ),
    // Producer: a camera body.
    producer: (
        <>
            <rect x="3" y="6.25" width="9.5" height="7.5" rx="1.5" />
            <path d="m12.5 9 4.5-2.25v6.5L12.5 11" />
        </>
    ),
    // Ads and analytics: rising bars.
    ads_analyst: <path d="M5 15.5v-3.5M10 15.5v-7M15 15.5V4.5" />,
    // Template studio: a layout grid.
    template_studio: (
        <>
            <rect x="3.75" y="3.75" width="12.5" height="12.5" rx="1.5" />
            <path d="M3.75 8.25h12.5M8.25 8.25v8" />
        </>
    ),
};

export function RoleGlyph({
    roleKey,
    size = 16,
}: {
    roleKey: string;
    size?: number;
}) {
    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 20 20"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.5"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
            focusable="false"
        >
            {GLYPHS[roleKey] ?? (
                <circle
                    cx="10"
                    cy="10"
                    r="3"
                    fill="currentColor"
                    stroke="none"
                />
            )}
        </svg>
    );
}

export const ROLE_GLYPH_KEYS = Object.keys(GLYPHS);
