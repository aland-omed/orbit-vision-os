import type { SVGProps } from "react";

/** A small set of geometric line icons, 1.5 px strokes on a 20 px grid. Decorative by default. */
const paths = {
    home: (
        <>
            <circle cx="10" cy="10" r="2.25" />
            <ellipse
                cx="10"
                cy="10"
                rx="7.25"
                ry="3.75"
                transform="rotate(-24 10 10)"
            />
        </>
    ),
    work: (
        <>
            <rect x="3" y="4" width="14" height="12" rx="2" />
            <path d="M3 8h14M7 12h3" />
        </>
    ),
    clients: (
        <>
            <circle cx="7.5" cy="7.5" r="2.5" />
            <circle cx="13.5" cy="9" r="2" />
            <path d="M3.5 15.5c.6-2.3 2.2-3.5 4-3.5s3.4 1.2 4 3.5M12.5 15.5c.3-1.4 1.3-2.5 3.5-2.5" />
        </>
    ),
    studio: (
        <>
            <path d="M4 16 15.5 4.5l-.2 3.2L5.5 17.5z" />
            <path d="M13 4h3v3" />
            <circle cx="5.5" cy="5.5" r="1.5" />
        </>
    ),
    production: (
        <>
            <rect x="2.75" y="6" width="10" height="8" rx="1.5" />
            <path d="m12.75 9 4.5-2.5v7L12.75 11" />
        </>
    ),
    growth: (
        <>
            <path d="M3 15.5 8 10.5l3 3 6-7" />
            <path d="M13 6.5h4v4" />
        </>
    ),
    system: (
        <>
            <circle cx="10" cy="10" r="2.5" />
            <path d="M10 2.75v2.5M10 14.75v2.5M2.75 10h2.5M14.75 10h2.5M4.9 4.9l1.75 1.75M13.35 13.35l1.75 1.75M4.9 15.1l1.75-1.75M13.35 6.65l1.75-1.75" />
        </>
    ),
    chevronDown: <path d="m6 8 4 4 4-4" />,
    chevronUp: <path d="m6 12 4-4 4 4" />,
    pause: <path d="M7.5 5v10M12.5 5v10" />,
    play: <path d="M7 5.5v9l7-4.5z" />,
    globe: (
        <>
            <circle cx="10" cy="10" r="7" />
            <path d="M3 10h14M10 3c2 2 2.8 4.4 2.8 7s-.8 5-2.8 7c-2-2-2.8-4.4-2.8-7S8 5 10 3z" />
        </>
    ),
    logout: (
        <>
            <path d="M11 4H5.5A1.5 1.5 0 0 0 4 5.5v9A1.5 1.5 0 0 0 5.5 16H11" />
            <path d="m13.5 7 3 3-3 3M16.5 10H8.5" />
        </>
    ),
    check: <path d="m5 10.5 3 3 7-7" />,
    lock: (
        <>
            <rect x="4.5" y="9" width="11" height="8" rx="1.5" />
            <path d="M7 9V6.5a3 3 0 0 1 6 0V9" />
        </>
    ),
    director: (
        <>
            <circle cx="10" cy="10" r="7" />
            <circle cx="10" cy="10" r="3" />
            <path d="M10 3v2M10 15v2M3 10h2M15 10h2" />
        </>
    ),
    close: <path d="m5.5 5.5 9 9M14.5 5.5l-9 9" />,
    history: (
        <>
            <path d="M3.5 10a6.5 6.5 0 1 0 1.9-4.6L3.5 7.3" />
            <path d="M3.5 3.8v3.5H7M10 6.5V10l2.5 1.5" />
        </>
    ),
    outputs: (
        <>
            <path d="M5.5 3h6l3 3v11h-9z" />
            <path d="M11.5 3v3h3M8 10h4.5M8 13h4.5" />
        </>
    ),
    handoff: (
        <>
            <path d="M3 7h11M11 4l3 3-3 3" />
            <path d="M17 13H6M9 10l-3 3 3 3" />
        </>
    ),
    dot: <circle cx="10" cy="10" r="3" fill="currentColor" stroke="none" />,
    gauge: (
        <>
            <path d="M3.5 14a6.5 6.5 0 1 1 13 0" />
            <path d="m10 14 3-4" />
        </>
    ),
} as const;

export type IconName = keyof typeof paths;

export function Icon({
    name,
    size = 20,
    ...rest
}: { name: IconName; size?: number } & Omit<SVGProps<SVGSVGElement>, "name">) {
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
            {...rest}
        >
            {paths[name]}
        </svg>
    );
}
